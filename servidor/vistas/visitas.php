<?php $titulo = 'Pases'; $inicio = $ahora->format('Y-m-d\TH:i'); $fin = $ahora->modify('+4 hours')->format('Y-m-d\TH:i') ?>
<h1>Pases de visita</h1>
<?php if ($destinos): ?><section class="mesa"><h2><?= $actor->esConserjeria() ? 'Anotar un pase confirmado por la unidad' : 'Invitar a alguien' ?></h2><form method="post" action="/visitas/crear" class="linea"><?= Vista::csrf($actor) ?>
<label class="crece">Nombre <input name="nombre" id="nombre" maxlength="80" required></label>
<label><?= $actor->esConserjeria() ? 'Unidad y quién autoriza' : 'Unidad' ?> <select name="destino" id="destino" required><?= Vista::opciones(array_column($destinos, 'texto', 'valor')) ?></select></label>
<label>Desde <input type="datetime-local" name="desde" id="desde" value="<?= $inicio ?>" required></label><label>Hasta <input type="datetime-local" name="hasta" id="hasta" value="<?= $fin ?>" required></label>
<label>Entradas <input type="number" name="usos" id="usos" min="1" max="10" value="1" required></label><label>Patente (opcional) <input name="patente" id="patente" maxlength="8" size="9"></label><button>Crear pase</button></form></section>
<?php elseif ($actor->rol === 'COMUNIDAD'): ?><p>No tienes una unidad a la que puedas invitar. Si está arrendada, invita quien vive ahí.</p><?php endif ?>
<?php if (!$pases): ?><p class="suave">No hay pases vigentes ni programados.</p><?php else: ?>
<table class="apila"><thead><tr><th>Visita</th><th>Destino</th><th>Horario</th><th>Autorizó</th><th>Estado</th><th></th></tr></thead><tbody><?php foreach ($pases as $p): ?><tr>
<td data-l="Visita"><b><?= e($p['nombre']) ?></b> <?php if ($p['patente']): ?><span class="chapa"><?= e($p['patente']) ?></span><?php endif ?></td><td data-l="Destino"><?= e($p['unidad']) ?></td>
<td data-l="Horario"><?= e(Vista::momento($p['desde'])) ?> a <?= e(Vista::momento($p['hasta'])) ?></td><td data-l="Autorizó"><?= e($p['autorizo']) ?></td>
<td data-l="Estado"><span class="marca <?= in_array($p['estado'], ['Vigente', 'Programado'], true) ? '' : 'gris' ?>"><?= e($p['estado']) ?></span><small><?= $p['usos'] ?> de <?= $p['usos_max'] ?> <?= Vista::plural($p['usos_max'], 'entrada', 'entradas') ?></small></td>
<td><?php if ($p['regla'] !== 'PASE_ANULADO' && $p['regla'] !== 'PASE_VENCIDO' && !$actor->esConserjeria()): ?><form method="post" action="/visitas/anular" class="uno" data-confirmar="¿Anular este pase?"><?= Vista::csrf($actor) ?><input type="hidden" name="id" value="<?= $p['id'] ?>">
<?php if ($actor->esAdministracion()): ?><input name="motivo" aria-label="Motivo" placeholder="Motivo" required minlength="4" maxlength="100"><?php endif ?><button class="claro">Anular</button></form><?php endif ?></td></tr><?php endforeach ?></tbody></table><?php endif ?>
