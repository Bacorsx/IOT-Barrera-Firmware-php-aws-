<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titulo === 'Tranquera' ? $titulo : "$titulo | Tranquera") ?></title>
<link rel="stylesheet" href="/estilo.css"><link rel="icon" href="/marca.svg"></head><body>
<?php if ($actor): $menu = match ($actor->rol) {
    'ADMINISTRACION' => ['' => 'Hoy', 'accesos' => 'Accesos', 'visitas' => 'Pases', 'unidades' => 'Unidades', 'personas' => 'Personas', 'analisis' => 'Análisis', 'equipo' => 'Barrera', 'auditoria' => 'Auditoría'],
    'CONSERJERIA' => ['' => 'Portería', 'visitas' => 'Pases', 'accesos' => 'Accesos de hoy', 'equipo' => 'Barrera'],
    default => ['' => 'Hoy', 'visitas' => 'Mis visitas', 'accesos' => 'Accesos', 'unidades' => 'Mis unidades', 'analisis' => 'Análisis'],
}; $aqui = explode('/', trim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/'))[0]; ?>
<header class="cab"><div class="cab-1"><a class="logo" href="/">Tranquera</a><a href="/cuenta"><?= e($actor->nombre) ?></a><?= Vista::boton($actor, '/salir', [], 'Salir', 'claro') ?></div>
<nav aria-label="Principal"><?php foreach ($menu as $r => $t): ?><a href="/<?= $r ?>"<?= $aqui === $r ? ' aria-current="page"' : '' ?>><?= $t ?></a><?php endforeach ?></nav></header>
<?php else: ?><header class="cab"><div class="cab-1"><a class="logo" href="/">Tranquera</a></div></header><?php endif ?>
<div class="franja"></div>
<main><?php if ($aviso && $aviso[1] !== ''): ?><p class="aviso <?= $aviso[0] === 'mal' ? 'mal' : '' ?>" role="status"><?= e($aviso[1]) ?></p><?php endif ?>
<?= $contenido ?></main><script src="/panel.js"></script></body></html>
