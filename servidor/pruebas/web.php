<?php
declare(strict_types=1);

// Panel y API por HTTP, con los datos de demostración. Revisa lo que ve cada perfil.
require __DIR__ . '/preparar.php';
$base = getenv('TRANQUERA_URL') ?: 'http://127.0.0.1:8080';
$clave = config('DEMO_CLAVE');

function pedir(string $metodo, string $ruta, ?array $datos = null, array $cabeceras = [], bool $json = false): array
{
    global $base;
    $cuerpo = $datos === null ? '' : ($json ? json_encode($datos) : http_build_query($datos));
    $cabeceras[] = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded');
    $texto = (string)file_get_contents("$base/$ruta", false, stream_context_create(['http' => ['method' => $metodo, 'content' => $cuerpo, 'header' => $cabeceras, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]));
    $recibidas = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
    return ['estado' => (int)substr($recibidas[0], 9, 3), 'texto' => $texto, 'json' => json_decode($texto, true), 'cabeceras' => implode("\n", $recibidas)];
}
function entrarWeb(string $quien): array
{
    global $clave;
    preg_match('/tq_sesion=([0-9a-f]+)[^\n]*/', pedir('POST', 'ingresar', ['correo' => "$quien@ejemplo.cl", 'clave' => $clave])['cabeceras'], $m);
    return ["Cookie: tq_sesion={$m[1]}", $m[0]];
}
function entrarApp(string $quien): array
{
    global $clave;
    return ['Authorization: Bearer ' . (pedir('POST', 'api/sesion', ['correo' => "$quien@ejemplo.cl", 'clave' => $clave], [], true)['json']['token'] ?? '')];
}
$id = fn(string $codigo) => (int)valor('SELECT id FROM unidad WHERE codigo = ?', [$codigo]);

echo "Sin sesión\n";
prueba('el panel lleva a ingresar', str_contains(pedir('GET', 'accesos')['cabeceras'], 'Location: /ingresar'));
foreach (['GET api/yo', 'GET api/accesos', 'GET api/pases', 'POST api/abrir', 'POST api/pases'] as $r) {
    [$m, $ruta] = explode(' ', $r);
    prueba("$r responde 401", pedir($m, $ruta, $m === 'POST' ? [] : null, [], true)['estado'] === 401);
}
prueba('la placa sin firma recibe 401', pedir('POST', 'placa/latido', [])['estado'] === 401);
prueba('los archivos internos no se publican', pedir('GET', '../config.local.php')['estado'] !== 200 && pedir('GET', 'src/Base.php')['estado'] !== 200);

echo "Panel\n";
[$raul, $galleta] = entrarWeb('raul');
prueba('la sesión viaja en una cookie que JavaScript no lee', stripos($galleta, 'httponly') !== false && stripos($galleta, 'samesite=lax') !== false);
prueba('un formulario sin su clave se rechaza', pedir('POST', 'barrera/emergencia', ['activa' => 1], [$raul])['estado'] === 403 && (int)valor('SELECT emergencia FROM equipo') === 0);
$paginas = ['', 'accesos', 'visitas', 'unidades', "unidades/{$id('A-12')}", "unidades/{$id('B-21')}", 'personas', 'analisis', 'analisis/accesos.csv', 'equipo', 'auditoria', 'cuenta'];
$espera = ['raul' => array_fill(0, 12, 200), 'elena' => [200, 200, 200, 403, 403, 403, 403, 403, 403, 200, 403, 200],
    'marta' => [200, 200, 200, 200, 200, 200, 403, 200, 403, 403, 403, 200], 'camila' => [200, 200, 200, 200, 404, 200, 403, 200, 403, 403, 403, 200]];
foreach ($espera as $quien => $estados) {
    [$g] = entrarWeb($quien);
    $malas = [];
    foreach ($paginas as $i => $p) {
        $r = pedir('GET', $p, null, [$g]);
        if ($r['estado'] !== $estados[$i] || preg_match('/(Warning|Notice|Deprecated|Fatal error)<?/', $r['texto'])) {
            $malas[] = "/$p dio {$r['estado']}";
        }
    }
    prueba("$quien ve solo sus páginas" . ($malas ? ': ' . implode(', ', $malas) : ''), !$malas);
}
[$marta] = entrarWeb('marta');
prueba('la dueña no ve las visitas de B-21', !str_contains(pedir('GET', 'visitas', null, [$marta])['texto'], 'Pedro Lagos') && !str_contains(pedir('GET', 'accesos?unidad=B-21', null, [$marta])['texto'], 'Camila Soto</b>'));
$csv = pedir('GET', 'analisis/accesos.csv', null, [$raul])['texto'];
prueba('el CSV no lleva nombres', str_starts_with($csv, 'fecha,hora,unidad') && !preg_match('/Marta|Camila|Lagos|DEMO/', $csv));
prueba('un nombre con HTML se muestra como texto', (function () use ($raul) {
    preg_match('/name="csrf" value="(\w+)"/', pedir('GET', 'personas', null, [$raul])['texto'], $m);
    pedir('POST', 'personas/crear', ['csrf' => $m[1], 'nombre' => '<script>x</script>', 'apellido' => 'Prueba', 'correo' => '', 'rol' => 'COMUNIDAD'], [$raul]);
    $t = pedir('GET', 'personas', null, [$raul])['texto'];
    return str_contains($t, '&lt;script&gt;x') && !str_contains($t, '<script>x');
})());

echo "App\n";
$camila = entrarApp('camila');
$yo = pedir('GET', 'api/yo', null, $camila)['json'];
prueba('Camila recibe su unidad', array_column($yo['unidades'], 'codigo') === ['B-21'] && $yo['unidades'][0]['puede_invitar']);
consultar('UPDATE equipo SET ultima_senal = ?', [sello(new DateTimeImmutable('+30 seconds'))]);
$r = pedir('POST', 'api/abrir', ['unidad' => $id('B-21')], $camila, true);
prueba('Camila abre para su unidad', ($r['json']['permitido'] ?? false) && $r['json']['orden'] > 0);
prueba('y no para otra', pedir('POST', 'api/abrir', ['unidad' => $id('A-12')], $camila, true)['json']['permitido'] === false);
prueba('no consulta la orden de otra persona', pedir('GET', "api/orden/{$r['json']['orden']}", null, entrarApp('marta'))['estado'] === 404);
$ahora = new DateTimeImmutable();
$pase = ['unidad' => $id('B-21'), 'nombre' => 'Visita App', 'desde' => $ahora->format('Y-m-d\TH:i'), 'hasta' => $ahora->modify('+2 hours')->format('Y-m-d\TH:i'), 'usos' => 1];
$r = pedir('POST', 'api/pases', $pase, $camila, true);
prueba('Camila crea un pase', $r['estado'] === 201 && strlen($r['json']['codigo']) === 8);
prueba('mandar otro autor no cambia nada', (int)valor('SELECT autorizado_por FROM pase_visita WHERE id = ?', [pedir('POST', 'api/pases', $pase + ['autoriza' => 1], $camila, true)['json']['id']]) !== 1);
prueba('Marta no invita a la unidad que arrienda', pedir('POST', 'api/pases', $pase, entrarApp('marta'), true)['estado'] === 403);
prueba('Camila anula su pase', pedir('POST', "api/pases/{$r['json']['id']}/anular", [], $camila, true)['estado'] === 200);
$otros = array_filter(pedir('GET', 'api/accesos', null, $camila)['json']['accesos'], fn($a) => $a['unidad'] !== 'B-21' && $a['persona'] !== 'Camila Soto');
prueba('su historial trae solo B-21 y sus propios intentos', $otros === []);
pedir('POST', 'api/salir', [], $camila, true);
prueba('al salir, la sesión deja de servir', pedir('GET', 'api/yo', null, $camila)['estado'] === 401);

cerrarPruebas();
