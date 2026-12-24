<?php
// Cópialo como config.local.php, o créalo con: php servidor/herramientas/instalar.php --config
// config.local.php está en .gitignore: nunca lo subas.
return [
    'BD_HOST'        => '127.0.0.1',
    'BD_PUERTO'      => 3306,
    'BD_NOMBRE'      => 'tranquera',
    'BD_USUARIO'     => '',
    'BD_CLAVE'       => '',
    // Firma sesiones y pases, y de ella se deriva la clave de cada placa (64 caracteres hexadecimales).
    'APP_CLAVE'      => '',
    // Convierte el número de cada tarjeta en una huella. La placa usa la misma.
    'TARJETAS_CLAVE' => '',
];
