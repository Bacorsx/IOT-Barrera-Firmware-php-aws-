<?php
declare(strict_types=1);

// Único punto de entrada: panel web, API de la app y mensajes de la placa.
if (PHP_SAPI === 'cli-server') {
    $archivo = realpath(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($archivo && is_file($archivo) && str_starts_with($archivo, __DIR__) && preg_match('/\.(css|js|svg)$/', $archivo)) {
        return false;
    }
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
require dirname(__DIR__) . '/src/arranque.php';

$ruta = trim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$metodo = $_SERVER['REQUEST_METHOD'];
$ahora = new DateTimeImmutable();

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('Cache-Control: no-store');

if (str_starts_with($ruta, 'placa/')) {
    require dirname(__DIR__) . '/src/ruta_placa.php';
} elseif (str_starts_with($ruta, 'api/')) {
    require dirname(__DIR__) . '/src/ruta_api.php';
} else {
    require dirname(__DIR__) . '/src/ruta_web.php';
}
