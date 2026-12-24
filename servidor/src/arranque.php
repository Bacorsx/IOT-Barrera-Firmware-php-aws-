<?php
declare(strict_types=1);

date_default_timezone_set('America/Santiago');

foreach (['Base', 'Cuentas', 'Vinculos', 'Accesos', 'Pases', 'Placa', 'Gestion', 'Analisis'] as $archivo) {
    require_once __DIR__ . "/$archivo.php";
}
