<?php
declare(strict_types=1);

require_once __DIR__ . '/Vista.php';
header('Content-Type: text/html; charset=utf-8');

$seguro = ($_SERVER['HTTPS'] ?? '') === 'on';
$galleta = fn(string $nombre, string $valor, int $vence) => setcookie($nombre, $valor, ['expires' => $vence, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $seguro]);
$ir = function (string $a, string $aviso = '', string $tipo = 'bien') use ($galleta, $ahora): void {
    if ($aviso !== '') {
        $galleta('tq_aviso', "$tipo|$aviso", $ahora->getTimestamp() + 60);
    }
    header("Location: $a", true, 303);
};
$aviso = null;
if (is_string($_COOKIE['tq_aviso'] ?? null)) {
    $aviso = array_pad(explode('|', $_COOKIE['tq_aviso'], 2), 2, '');
    if (!isset($_GET['parcial'])) {
        $galleta('tq_aviso', '', 1);
    }
}
$dato = fn(string $llave) => is_string($_POST[$llave] ?? null) ? $_POST[$llave] : '';
$busca = fn(string $llave) => is_string($_GET[$llave] ?? null) ? $_GET[$llave] : '';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$actor = null;

try {
    $actor = Cuentas::actor(is_string($_COOKIE['tq_sesion'] ?? null) ? $_COOKIE['tq_sesion'] : '', $ahora);
    $partes = explode('/', $ruta);

    if (!$actor) {
        if ($metodo === 'POST' && in_array($ruta, ['ingresar', 'activar'], true)) {
            try {
                if ($ruta === 'ingresar') {
                    $galleta('tq_sesion', Cuentas::ingresar($dato('correo'), $dato('clave'), 'WEB', $ip, $ahora), $ahora->getTimestamp() + 43200);
                    $ir('/');
                } else {
                    Cuentas::activar($dato('codigo'), $dato('clave'), $ip, $ahora);
                    $ir('/ingresar', 'Clave guardada. Ya puedes ingresar.');
                }
            } catch (Aviso $e) {
                http_response_code($e->getCode());
                Vista::mostrar($ruta, ['aviso' => ['mal', $e->getMessage()], 'correo' => $dato('correo')]);
            }
            return;
        }
        if (in_array($ruta, ['ingresar', 'activar'], true)) {
            Vista::mostrar($ruta, ['aviso' => $aviso, 'correo' => '']);
        } elseif (isset($_GET['parcial'])) {
            http_response_code(401);
        } else {
            $ir('/ingresar');
        }
        return;
    }

    $equipo = fila('SELECT * FROM equipo ORDER BY id LIMIT 1') ?? throw new Aviso('Falta instalar el equipo de la barrera.', 500);
    $equipoId = (int)$equipo['id'];
    $base = ['actor' => $actor, 'aviso' => $aviso, 'ahora' => $ahora, 'equipo' => $equipo + ['conectada' => Placa::conectada($equipoId, $ahora)]];

    if ($metodo === 'POST') {
        if (!hash_equals($actor->csrf(), $dato('csrf'))) {
            throw new Aviso('El formulario venció. Vuelve a intentarlo.', 403);
        }
        $id = (int)$dato('id');
        try {
            switch ($ruta) {
                case 'salir':
                    Cuentas::salir($actor->token);
                    $galleta('tq_sesion', '', 1);
                    $ir('/ingresar');
                    break;
                case 'cuenta':
                    Cuentas::cambiarClave($actor, $dato('actual'), $dato('nueva'), $ahora);
                    $galleta('tq_sesion', '', 1);
                    $ir('/ingresar', 'Clave cambiada. Ingresa con la nueva.');
                    break;
                case 'visitas/ingresar':
                    $r = Pases::ingresar($actor, $id ?: null, $dato('codigo'), $equipoId, $ahora);
                    $ir('/', $r['permitido'] ? 'Pase vigente. Orden de apertura enviada.' : "No abre: {$r['motivo']}.", $r['permitido'] ? 'bien' : 'mal');
                    break;
                case 'visitas/salir':
                    $orden = Pases::salir($actor, $id, $equipoId, $ahora);
                    $ir('/', $orden ? 'Salida registrada. Orden de apertura enviada.' : 'Salida registrada. La placa no responde: abre con el botón de salida.', $orden ? 'bien' : 'mal');
                    break;
                case 'visitas/crear':
                    [$unidad, $autoriza] = array_pad(explode(':', $dato('destino')), 2, '');
                    $r = Pases::crear($actor, ['unidad' => $unidad, 'autoriza' => $autoriza] + $_POST, $ahora);
                    Vista::mostrar('codigo', $base + ['titulo' => 'Pase creado', 'codigo' => chunk_split($r['codigo'], 4, ' '), 'texto' => 'Entrega este código a la visita. Lo dice en conserjería y no necesita instalar nada.', 'volver' => '/visitas']);
                    break;
                case 'visitas/anular':
                    Pases::anular($actor, $id, $dato('motivo'), $ahora);
                    $ir('/visitas', 'Pase anulado.');
                    break;
                case 'barrera/abrir':
                    Accesos::abrirManual($actor, $equipoId, $dato('sentido'), (int)$dato('unidad') ?: null, $dato('motivo'), $ahora);
                    $ir('/', 'Orden de apertura enviada.');
                    break;
                case 'barrera/emergencia':
                    Placa::emergencia($actor, $equipoId, $dato('activa') === '1', $ahora);
                    $ir('/', $dato('activa') === '1' ? 'Emergencia activada: la barrera queda abierta.' : 'Emergencia terminada.');
                    break;
                case 'equipo/clave':
                    Vista::mostrar('codigo', $base + ['titulo' => 'Clave nueva de la placa', 'codigo' => Placa::renovarClave($actor, $equipoId, $ahora), 'texto' => 'Cópiala en firmware/tranquera/secrets.h y vuelve a cargar la placa. La anterior ya no sirve.', 'volver' => '/equipo']);
                    break;
                case 'unidades/ocupacion':
                    Gestion::agregarOcupacion($actor, (int)$dato('unidad'), $actor->esAdministracion() ? (int)$dato('persona') : Gestion::personaPorCorreo($dato('correo')), $dato('tipo'), $dato('desde'), $dato('hasta'), $dato('responsable') === '1', $ahora);
                    $ir('/unidades/' . (int)$dato('unidad'), 'Registro guardado.');
                    break;
                case 'unidades/terminar':
                    Gestion::terminarOcupacion($actor, $id, $ahora);
                    $ir('/unidades/' . (int)$dato('unidad'), 'Permiso terminado.');
                    break;
                case 'unidades/dueno':
                    Gestion::agregarDueno($actor, (int)$dato('unidad'), (int)$dato('persona'), (float)str_replace(',', '.', $dato('porcentaje')), $ahora);
                    $ir('/unidades/' . (int)$dato('unidad'), 'Dueño agregado.');
                    break;
                case 'unidades/quitar-dueno':
                    Gestion::quitarDueno($actor, $id, $ahora);
                    $ir('/unidades/' . (int)$dato('unidad'), 'Dueño quitado.');
                    break;
                case 'personas/crear':
                    Gestion::crearPersona($actor, $dato('nombre'), $dato('apellido'), $dato('correo'), $dato('rol'), $ahora);
                    $ir('/personas', 'Persona creada.');
                    break;
                case 'personas/activar':
                    Gestion::activarPersona($actor, $id, $dato('activa') === '1', $ahora);
                    $ir('/personas', $dato('activa') === '1' ? 'Persona activada.' : 'Persona desactivada. Sus tarjetas y sesiones ya no sirven.');
                    break;
                case 'personas/codigo':
                    Vista::mostrar('codigo', $base + ['titulo' => 'Código para crear la clave', 'codigo' => chunk_split(Cuentas::crearCodigo($actor, $id, $ahora), 5, ' '), 'texto' => 'Entrégalo en persona. Sirve una vez durante 48 horas, en «Tengo un código».', 'volver' => '/personas']);
                    break;
                case 'personas/tarjeta':
                    Gestion::registrarTarjeta($actor, (int)$dato('persona'), $dato('tipo'), $dato('numero'), (int)$dato('evento'), $ahora);
                    $ir('/personas', 'Tarjeta registrada.');
                    break;
                case 'personas/activar-tarjeta':
                    Gestion::activarTarjeta($actor, $id, $dato('activa') === '1', $ahora);
                    $ir('/personas', $dato('activa') === '1' ? 'Tarjeta activada.' : 'Tarjeta desactivada.');
                    break;
                default:
                    throw new Aviso('La página no existe.', 404);
            }
        } catch (Aviso $e) {
            // Vuelve a la página del formulario. Solo se acepta una ruta de este mismo sitio.
            $origen = (string)parse_url($_SERVER['HTTP_REFERER'] ?? '/', PHP_URL_PATH);
            $ir(preg_match('#^/[a-z0-9/-]*$#', $origen) && !str_starts_with($origen, '//') && $origen !== "/$ruta" ? $origen : '/', $e->getMessage(), 'mal');
        }
        return;
    }

    $personas = fn() => $actor->esAdministracion()
        ? filas("SELECT id, CONCAT(nombre, ' ', apellido) AS nombre FROM persona WHERE activa = 1 ORDER BY nombre, apellido") : [];
    switch ($partes[0]) {
        case '':
            $hoy = $ahora->format('Y-m-d');
            $eventos = Accesos::listar($actor, $ahora, ['dia' => $hoy], 200);
            $propias = $actor->rol === 'COMUNIDAD' ? array_map(fn($u) => Gestion::unidad($actor, (int)$u['id'], $ahora), Gestion::unidades($actor, $ahora)) : [];
            Vista::mostrar('inicio', $base + ['eventos' => $eventos, 'dentro' => Pases::dentro($actor, $ahora), 'propias' => $propias, 'parcial' => isset($_GET['parcial']),
                'esperadas' => $actor->esConserjeria() ? array_filter(Pases::listar($actor, $ahora), fn($p) => in_array($p['regla'], ['PASE_VIGENTE', 'PASE_ANTES_DE_HORA'], true)) : [],
                'unidades' => $actor->esConserjeria() ? filas('SELECT id, codigo FROM unidad WHERE activa = 1 ORDER BY codigo') : []]);
            break;
        case 'accesos':
            $pagina = max(1, (int)$busca('pagina'));
            $filtros = ['unidad' => $busca('unidad'), 'resultado' => $busca('resultado'), 'dia' => $busca('dia')];
            $eventos = Accesos::listar($actor, $ahora, $filtros, 51, ($pagina - 1) * 50);
            if ($actor->esAdministracion()) {
                auditar($actor->personaId, 'VER_ACCESOS', trim('Filtros: ' . implode(' ', $filtros)) . ", página $pagina", $ahora);
            }
            Vista::mostrar('accesos', $base + ['eventos' => array_slice($eventos, 0, 50), 'hay_mas' => count($eventos) > 50, 'pagina' => $pagina, 'filtros' => $filtros]);
            break;
        case 'visitas':
            $destinos = $actor->esConserjeria() ? Gestion::responsables($ahora) : ($actor->esAdministracion() ? [] : array_map(
                fn($v) => ['valor' => "{$v['unidad_id']}:", 'texto' => $v['codigo']], array_filter(Vinculos::vigentes($actor->personaId, $ahora), fn($v) => $v['responsable'])));
            Vista::mostrar('visitas', $base + ['pases' => Pases::listar($actor, $ahora), 'destinos' => $destinos]);
            break;
        case 'unidades':
            $actor->exigir('ADMINISTRACION', 'COMUNIDAD');
            isset($partes[1])
                ? Vista::mostrar('unidad', $base + ['u' => Gestion::unidad($actor, (int)$partes[1], $ahora), 'personas' => $personas()])
                : Vista::mostrar('unidades', $base + ['unidades' => Gestion::unidades($actor, $ahora)]);
            break;
        case 'personas':
            $actor->exigir('ADMINISTRACION');
            Vista::mostrar('personas', $base + [
                'personas' => filas('SELECT p.*, c.id AS cuenta_id, c.correo, c.rol, c.clave_hash IS NOT NULL AS con_clave FROM persona p LEFT JOIN cuenta c ON c.persona_id = p.id ORDER BY p.activa DESC, p.nombre, p.apellido'),
                'tarjetas' => filas("SELECT c.*, CONCAT(p.nombre, ' ', p.apellido) AS nombre FROM credencial c JOIN persona p ON p.id = c.persona_id ORDER BY p.nombre, c.id"),
                'desconocidas' => filas("SELECT MAX(e.id) AS id, MAX(e.ocurrido_en) AS en, COUNT(*) AS veces FROM evento_acceso e LEFT JOIN credencial c ON c.huella = e.huella_desconocida
                                         WHERE e.regla = 'CREDENCIAL_DESCONOCIDA' AND c.id IS NULL AND e.ocurrido_en >= ? GROUP BY e.huella_desconocida ORDER BY en DESC LIMIT 8", [sello($ahora->modify('-7 days'))])]);
            break;
        case 'analisis':
            $actor->exigir('ADMINISTRACION', 'COMUNIDAD');
            if (($partes[1] ?? '') === 'accesos.csv') {
                $lineas = Analisis::csv($actor, $ahora);
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="accesos-90-dias.csv"');
                $salida = fopen('php://output', 'w');
                foreach ($lineas as $linea) {
                    fputcsv($salida, $linea, ',', '"', '');
                }
                break;
            }
            Vista::mostrar('analisis', $base + ['a' => Analisis::resumen($actor, $ahora, (int)($busca('dias') ?: 90), $busca('unidad'), $busca('medio')),
                'unidades' => array_column(Gestion::unidades($actor, $ahora), 'codigo'), 'unidad' => $busca('unidad'), 'medio' => $busca('medio')]);
            break;
        case 'equipo':
            $actor->exigir('ADMINISTRACION', 'CONSERJERIA');
            Vista::mostrar('equipo', $base + ['cortes' => filas('SELECT *, TIMESTAMPDIFF(MINUTE, desde, hasta) AS minutos FROM corte_equipo WHERE equipo_id = ? ORDER BY desde DESC LIMIT 20', [$equipoId]),
                'pendientes' => (int)valor('SELECT COUNT(*) FROM evento_acceso WHERE equipo_id = ? AND sin_conexion = 1 AND recibido_en >= ?', [$equipoId, sello($ahora->modify('-7 days'))]),
                'sin_confirmar' => (int)valor('SELECT COUNT(*) FROM orden_equipo WHERE equipo_id = ? AND confirmada_en IS NULL AND vence_en < ? AND creada_en >= ?', [$equipoId, sello($ahora), sello($ahora->modify('-7 days'))])]);
            break;
        case 'auditoria':
            $actor->exigir('ADMINISTRACION');
            Vista::mostrar('auditoria', $base + ['lista' => filas("SELECT a.*, CONCAT(p.nombre, ' ', p.apellido) AS nombre FROM auditoria a LEFT JOIN persona p ON p.id = a.persona_id ORDER BY a.id DESC LIMIT 200")]);
            break;
        case 'cuenta':
            Vista::mostrar('cuenta', $base);
            break;
        case 'ingresar':
        case 'activar':
            $ir('/');
            break;
        default:
            throw new Aviso('La página no existe.', 404);
    }
} catch (Aviso $e) {
    http_response_code($e->getCode());
    Vista::mostrar('problema', ['actor' => $actor, 'aviso' => null, 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    Vista::mostrar('problema', ['actor' => null, 'aviso' => null, 'mensaje' => 'Algo falló en el servidor. Intenta de nuevo.']);
}
