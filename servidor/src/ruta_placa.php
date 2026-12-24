<?php
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
try {
    if ($metodo !== 'POST') {
        throw new Aviso('error=metodo', 405);
    }
    $cuerpo = (string)file_get_contents('php://input', false, null, 0, 2048);
    $r = Placa::atender(substr($ruta, 6), [
        'equipo' => $_SERVER['HTTP_X_EQUIPO'] ?? '', 'contador' => $_SERVER['HTTP_X_CONTADOR'] ?? '', 'firma' => $_SERVER['HTTP_X_FIRMA'] ?? '',
    ], $cuerpo, $ahora);
    http_response_code($r['estado']);
    if ($r['firma'] !== null) {
        header("X-Firma: {$r['firma']}");
    }
    echo $r['cuerpo'];
} catch (Aviso $e) {
    http_response_code($e->getCode());
    echo "error=datos\n";
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    echo "error=servidor\n";
}
