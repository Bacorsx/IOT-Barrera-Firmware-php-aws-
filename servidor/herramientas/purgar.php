<?php
declare(strict_types=1);

// Aplica los plazos de retención. Prográmalo una vez al día.
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/arranque.php';
$r = Gestion::purgar(new DateTimeImmutable());
echo "Accesos pasados a totales: {$r['eventos']}. Visitas sin datos personales: {$r['visitas']}.\n";
