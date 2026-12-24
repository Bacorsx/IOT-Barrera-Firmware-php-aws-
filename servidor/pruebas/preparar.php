<?php
declare(strict_types=1);

// Las pruebas borran la base: solo aceptan una cuyo nombre termine en "_prueba".
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/arranque.php';
if (!str_ends_with(config('BD_NOMBRE'), '_prueba')) {
    fwrite(STDERR, "La base de pruebas debe terminar en _prueba. Define TRANQUERA_BD_NOMBRE.\n");
    exit(1);
}

$fallas = 0;
$total = 0;

function prueba(string $nombre, bool $vale): void
{
    global $fallas, $total;
    $total++;
    if (!$vale) {
        $fallas++;
    }
    echo ($vale ? '  bien  ' : '  FALLA ') . $nombre . "\n";
}

function rechaza(string $nombre, callable $tarea, int $estado): void
{
    try {
        $tarea();
        prueba("$nombre (no lo rechazó)", false);
    } catch (Aviso $e) {
        prueba($nombre . ($e->getCode() === $estado ? '' : " (respondió {$e->getCode()}: {$e->getMessage()})"), $e->getCode() === $estado);
    }
}

function cerrarPruebas(): never
{
    global $fallas, $total;
    echo "\n$total pruebas, $fallas fallas\n";
    exit($fallas ? 1 : 0);
}

function vaciar(bool $crear = true): void
{
    bd()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (consultar('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabla) {
        bd()->exec("DROP TABLE `$tabla`");
    }
    bd()->exec('SET FOREIGN_KEY_CHECKS = 1');
    if ($crear) {
        bd()->exec(file_get_contents(dirname(__DIR__) . '/sql/esquema.sql'));
    }
}
