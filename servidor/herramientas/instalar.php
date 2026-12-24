<?php
declare(strict_types=1);

// Uso:
//   php instalar.php --config                               crea config.local.php con claves nuevas
//   php instalar.php --admin Nombre Apellido correo         crea las tablas y la primera cuenta
//   php instalar.php --demo                                 crea las tablas y 90 días ficticios
//   php instalar.php --placa                                guarda la clave de la placa para el simulador
if (PHP_SAPI !== 'cli') {
    exit;
}
$accion = $argv[1] ?? '';
$raiz = dirname(__DIR__, 2);
$config = dirname(__DIR__) . '/config.local.php';

function terminar(string $texto, int $codigo = 1): never
{
    fwrite($codigo ? STDERR : STDOUT, "$texto\n");
    exit($codigo);
}

if ($accion === '--config') {
    if (is_file($config)) {
        terminar('config.local.php ya existe. No lo cambié.');
    }
    $texto = file_get_contents(dirname(__DIR__) . '/config.local.example.php');
    $texto = preg_replace_callback("/('(?:APP|TARJETAS)_CLAVE'\s*=> )''/", fn($m) => "$m[1]'" . bin2hex(random_bytes(32)) . "'", $texto);
    $texto = str_replace('];', "    // Clave de las cuentas de demostración, solo si usas --demo.\n    'DEMO_CLAVE'     => '" . bin2hex(random_bytes(6)) . "',\n];", $texto);
    file_put_contents($config, $texto);
    chmod($config, 0600);
    terminar('Creé servidor/config.local.php. Escribe ahí el usuario y la clave de MySQL.', 0);
}

require dirname(__DIR__) . '/src/arranque.php';

function crearTablas(): void
{
    if (filas('SHOW TABLES')) {
        terminar('La base de datos ya tiene tablas. Usa una base vacía.');
    }
    bd()->exec(file_get_contents(dirname(__DIR__) . '/sql/esquema.sql'));
}

/** El simulador lee este archivo, que está en .gitignore. */
function guardarPlaca(string $raiz, array $tarjetas = []): string
{
    $equipo = fila('SELECT * FROM equipo ORDER BY id LIMIT 1') ?? terminar('No hay equipo registrado.');
    $ruta = "$raiz/simulador/placa.local.json";
    $previo = is_file($ruta) ? json_decode(file_get_contents($ruta), true) : [];
    is_dir(dirname($ruta)) || mkdir(dirname($ruta));
    file_put_contents($ruta, json_encode(['equipo' => $equipo['codigo'], 'clave' => Placa::clave($equipo), 'tarjetas_clave' => secreto('TARJETAS_CLAVE'),
        'tarjetas' => $tarjetas ?: ($previo['tarjetas'] ?? new stdClass())], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    chmod($ruta, 0600);
    return 'simulador/placa.local.json';
}

$ahora = new DateTimeImmutable();
switch ($accion) {
    case '--admin':
        [, , $nombre, $apellido, $correo] = array_pad($argv, 5, '');
        if ($nombre === '' || $apellido === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            terminar('Escribe: php instalar.php --admin Nombre Apellido correo');
        }
        crearTablas();
        $codigo = transaccion(function () use ($nombre, $apellido, $correo, $ahora) {
            $persona = insertar('persona', ['nombre' => $nombre, 'apellido' => $apellido, 'creada_en' => sello($ahora)]);
            $cuenta = insertar('cuenta', ['persona_id' => $persona, 'correo' => mb_strtolower($correo), 'rol' => 'ADMINISTRACION']);
            insertar('equipo', ['codigo' => 'acceso-principal', 'nombre' => 'Acceso principal']);
            return Cuentas::crearCodigo(new Actor($cuenta, $persona, "$nombre $apellido", 'ADMINISTRACION', ''), $cuenta, $ahora);
        });
        terminar("Listo. Entra a /activar y crea tu clave con este código, que dura 48 horas: $codigo", 0);
    case '--demo':
        if (!config('DEMO_CLAVE')) {
            terminar('Falta DEMO_CLAVE en config.local.php.');
        }
        crearTablas();
        require __DIR__ . '/simular.php';
        $r = transaccion(fn() => (new Simulacion($ahora))->correr(config('DEMO_CLAVE')));
        $archivo = guardarPlaca($raiz, $r['tarjetas']);
        terminar("Creé 90 días ficticios: {$r['eventos']} accesos.\nLa clave de las cuentas está en config.local.php (DEMO_CLAVE).\nCuentas:\n  " . implode("\n  ", $r['cuentas']) . "\nDatos de la placa simulada: $archivo", 0);
    case '--placa':
        terminar('Guardé la clave en ' . guardarPlaca($raiz), 0);
    default:
        terminar("Uso: php instalar.php --config | --admin Nombre Apellido correo | --demo | --placa");
}
