<?php
declare(strict_types=1);

// API de la app. La sesión viaja en Authorization: Bearer. No usa cookies ni acepta otros orígenes.
header('Content-Type: application/json; charset=utf-8');
$responder = function (array $datos, int $estado = 200): void {
    http_response_code($estado);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
};

try {
    $datos = [];
    if ($metodo === 'POST') {
        $datos = json_decode((string)file_get_contents('php://input', false, null, 0, 8192) ?: '{}', true);
        if (!is_array($datos)) {
            throw new Aviso('La solicitud no es válida.');
        }
        $datos = array_filter($datos, 'is_scalar');
    }
    $partes = explode('/', substr($ruta, 4));
    $accion = "$metodo {$partes[0]}" . (isset($partes[2]) ? "/{$partes[2]}" : '');
    $id = (int)($partes[1] ?? 0);

    if ($accion === 'POST sesion') {
        $token = Cuentas::ingresar((string)($datos['correo'] ?? ''), (string)($datos['clave'] ?? ''), 'APP', $_SERVER['REMOTE_ADDR'] ?? '', $ahora);
        $responder(['token' => $token]);
        return;
    }
    if ($accion === 'POST activar') {
        Cuentas::activar((string)($datos['codigo'] ?? ''), (string)($datos['clave'] ?? ''), $_SERVER['REMOTE_ADDR'] ?? '', $ahora);
        $responder(['ok' => true]);
        return;
    }
    preg_match('/^Bearer ([0-9a-f]{64})$/', $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '', $m);
    $actor = Cuentas::actor($m[1] ?? '', $ahora) ?? throw new Aviso('Tu sesión terminó. Ingresa de nuevo.', 401);
    $equipoId = (int)valor('SELECT id FROM equipo ORDER BY id LIMIT 1');

    switch ($accion) {
        case 'GET yo':
            $entra = array_column(Vinculos::vigentes($actor->personaId, $ahora), null, 'unidad_id');
            $unidades = array_map(function ($u) use ($actor, $ahora, $entra) {
                $f = Gestion::unidad($actor, (int)$u['id'], $ahora);
                $v = $entra[$u['id']] ?? null;
                return ['id' => (int)$u['id'], 'codigo' => $u['codigo'], 'puede_entrar' => $v !== null, 'puede_invitar' => (bool)($v['responsable'] ?? false),
                    'arrendada' => $f['arrendada'], 'vinculo' => $v['tipo'] ?? 'DUENO', 'hasta' => $v['hasta'] ?? null, 'entradas_semana' => $f['entradas_semana']];
            }, $actor->rol === 'COMUNIDAD' ? Gestion::unidades($actor, $ahora) : []);
            $responder(['nombre' => $actor->nombre, 'rol' => $actor->rol, 'unidades' => $unidades, 'barrera_conectada' => Placa::conectada($equipoId, $ahora)]);
            break;
        case 'POST abrir':
            $responder(Accesos::abrirDesdeApp($actor, (int)($datos['unidad'] ?? 0), $equipoId, $ahora));
            break;
        case 'GET orden':
            $responder(['estado' => Placa::estadoOrden($id, $actor, $ahora)]);
            break;
        case 'GET pases':
            $responder(['pases' => Pases::listar($actor, $ahora)]);
            break;
        case 'POST pases':
            $responder(Pases::crear($actor, $datos, $ahora), 201);
            break;
        case 'POST pases/anular':
            Pases::anular($actor, $id, (string)($datos['motivo'] ?? ''), $ahora);
            $responder(['ok' => true]);
            break;
        case 'GET accesos':
            $responder(['accesos' => array_map(fn($e) => ['regla' => Accesos::REGLAS[$e['regla']] ?? $e['regla']] + $e, Accesos::listar($actor, $ahora, ['unidad' => (string)($_GET['unidad'] ?? '')]))]);
            break;
        case 'POST salir':
            Cuentas::salir($actor->token);
            $responder(['ok' => true]);
            break;
        default:
            throw new Aviso('No existe.', 404);
    }
} catch (Aviso $e) {
    $responder(['error' => $e->getMessage()], $e->getCode());
} catch (Throwable $e) {
    error_log((string)$e);
    $responder(['error' => 'Algo falló en el servidor. Intenta de nuevo.'], 500);
}
