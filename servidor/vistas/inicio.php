<?php
$conserje = $actor->esConserjeria();
$entradas = count(array_filter($eventos, fn($ev) => $ev['sentido'] === 'ENTRADA' && $ev['resultado'] === 'PERMITIDO'));
$rechazos = count(array_filter($eventos, fn($ev) => $ev['resultado'] === 'RECHAZADO'));
$atrasadas = count(array_filter($dentro, fn($v) => $v['atrasada']));
if (!$parcial): $titulo = $conserje ? 'Portería' : 'Hoy' ?>
<div class="titular"><h1><?= $conserje ? 'Portería' : ($actor->esAdministracion() ? 'Hoy en el condominio' : 'Hoy en tus unidades') ?></h1><p class="suave"><?= $ahora->format('d-m-Y') ?></p></div>
<?php if ($conserje): ?>
<section class="mesa"><form method="post" action="/visitas/ingresar" class="codigo-form"><?= Vista::csrf($actor) ?><label for="codigo">Código de la visita</label><div class="junto"><input name="codigo" id="codigo" inputmode="numeric" autocomplete="off" placeholder="0000 0000" required autofocus><button>Ingresar</button></div></form>
<details><summary>Abrir a mano</summary><form method="post" action="/barrera/abrir" class="linea"><?= Vista::csrf($actor) ?>
<label>Sentido <select name="sentido" id="sentido"><option value="ENTRADA">Entrada</option><option value="SALIDA">Salida</option></select></label>
<label>Unidad <select name="unidad" id="unidad"><option value="">Sin unidad</option><?= Vista::opciones(array_column($unidades, 'codigo', 'id')) ?></select></label>
<label class="crece">Motivo <input name="motivo" id="motivo" maxlength="120" required></label><button>Abrir</button></form></details></section>
<?php endif ?>
<div id="vivo" data-cada="5"><?php endif ?>
<?php if ($equipo['emergencia'] || $equipo['estado'] === 'EMERGENCIA'): ?><div class="alarma"><b>Emergencia: la barrera está abierta.</b>
<?php if ($equipo['emergencia'] && $actor->rol !== 'COMUNIDAD') { echo Vista::boton($actor, '/barrera/emergencia', ['activa' => 0], 'Terminar emergencia', 'claro', '¿Terminar la emergencia? La barrera volverá a cerrarse.'); } elseif (!$equipo['emergencia']) { echo '<span>Se activó con el interruptor de la barrera.</span>'; } ?></div><?php endif ?>
<?php if (!$equipo['conectada']): ?><div class="alarma"><b>La barrera está sin conexión<?= $equipo['ultima_senal'] ? ' desde ' . Vista::momento($equipo['ultima_senal']) : '' ?>.</b> <span>Los residentes entran con su tarjeta. Las visitas y salidas se abren con el botón de la barrera.</span></div><?php endif ?>
<div class="cifras"><div><b><?= Vista::n($entradas) ?></b><?= Vista::plural($entradas, 'entrada', 'entradas') ?></div><div<?= $rechazos ? ' class="no"' : '' ?>><b><?= Vista::n($rechazos) ?></b><?= Vista::plural($rechazos, 'rechazo', 'rechazos') ?></div><div><b><?= count($dentro) ?></b><?= Vista::plural(count($dentro), 'visita dentro', 'visitas dentro') ?></div>
<?php if ($atrasadas): ?><div class="no"><b><?= $atrasadas ?></b>con el pase vencido</div><?php endif ?></div>
<div class="dos"><section><?php if ($conserje): ?><h2>Visitas esperadas</h2><?php if (!$esperadas): ?><p class="suave">No quedan pases por usar hoy.</p><?php else: ?>
<table class="apila"><thead><tr><th>Horario</th><th>Visita</th><th>Destino</th><th></th></tr></thead><tbody><?php foreach ($esperadas as $p): ?>
<tr><td data-l="Horario"><?= e(Vista::momento($p['desde'])) ?> a <?= e(Vista::momento($p['hasta'])) ?></td><td data-l="Visita"><b><?= e($p['nombre']) ?></b><small>Autorizó <?= e($p['autorizo']) ?></small></td><td data-l="Destino"><b><?= e($p['unidad']) ?></b></td><td><?= Vista::boton($actor, '/visitas/ingresar', ['id' => $p['id']], 'Ingresar') ?></td></tr><?php endforeach ?></tbody></table><?php endif ?><?php endif ?>
<h2><?= $conserje ? 'Últimos accesos' : 'Quién entró y quién autorizó' ?></h2><?= Vista::eventos(array_slice($eventos, 0, $conserje ? 10 : 20), false) ?>
<?php if (count($eventos) > 10): ?><p><a href="/accesos">Ver todos</a></p><?php endif ?></section>
<aside><h2>Visitas dentro</h2><?php if (!$dentro): ?><p class="suave">No hay visitas dentro.</p><?php endif ?>
<ul class="lista"><?php foreach ($dentro as $v): ?><li><div><b><?= e($v['nombre']) ?></b> en <?= e($v['unidad']) ?> <?php if ($v['patente']): ?><span class="chapa"><?= e($v['patente']) ?></span><?php endif ?>
<small class="<?= $v['atrasada'] ? 'no' : '' ?>">Entró <?= e(Vista::momento($v['entrada_en'])) ?>. <?= $v['atrasada'] ? 'Aún no sale y su pase venció ' : 'Pase hasta ' ?><?= e(Vista::momento($v['hasta'])) ?></small></div>
<?php if ($conserje) { echo Vista::boton($actor, '/visitas/salir', ['id' => $v['id']], 'Salida', 'claro'); } ?></li><?php endforeach ?></ul>
<?php foreach ($propias as $u): ?><h2><?= e($u['codigo']) ?></h2><p><?php if ($u['arrendada'] && $u['gestiona']): ?>Arrendada. <b><?= Vista::n($u['entradas_semana']) ?></b> entradas en 7 días. El detalle pertenece a quien vive ahí.<?php else: ?><b><?= Vista::n($u['entradas_semana']) ?></b> entradas en 7 días.<?php endif ?> <a href="/unidades/<?= $u['id'] ?>">Ver unidad</a></p><?php endforeach ?>
<?php if ($actor->rol !== 'COMUNIDAD'): ?><h2>Barrera</h2><p><?= $equipo['conectada'] ? 'Conectada. ' . ($equipo['estado'] === 'CERRADA' ? 'Cerrada.' : 'Abierta.') : 'Sin conexión.' ?></p>
<?php if (!$equipo['emergencia']) { echo Vista::boton($actor, '/barrera/emergencia', ['activa' => 1], 'Emergencia: abrir', 'peligro', '¿Abrir la barrera y mantenerla abierta?'); } ?><?php endif ?></aside></div>
<?php if (!$parcial): ?></div><?php endif ?>
