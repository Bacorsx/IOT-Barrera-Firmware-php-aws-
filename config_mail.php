<?php
// Correo: los datos salen de config.local.php (no se sube a Git) o de variables de entorno
$cfgMail = is_file(__DIR__ . '/config.local.php') ? require __DIR__ . '/config.local.php' : [];
if (!defined('SMTP_HOST'))       define('SMTP_HOST', 'smtp.gmail.com');
if (!defined('SMTP_PORT'))       define('SMTP_PORT', 587);
if (!defined('SMTP_USER'))       define('SMTP_USER', $cfgMail['SMTP_USER'] ?? (getenv('SMTP_USER') ?: ''));
if (!defined('SMTP_PASS'))       define('SMTP_PASS', $cfgMail['SMTP_PASS'] ?? (getenv('SMTP_PASS') ?: ''));
if (!defined('SMTP_FROM'))       define('SMTP_FROM', SMTP_USER);
if (!defined('SMTP_FROM_NAME'))  define('SMTP_FROM_NAME', 'Soporte CelularIoT');
