<?php $titulo = 'Unidades' ?>
<h1><?= $actor->esAdministracion() ? 'Unidades' : 'Mis unidades' ?></h1>
<?php if (!$unidades): ?><p class="suave">No tienes unidades vigentes. Consulta en administración.</p><?php else: ?>
<table class="apila"><thead><tr><th>Unidad</th><?php if ($actor->esAdministracion()): ?><th>Dueños</th><th>Viven ahí</th><?php endif ?><th></th></tr></thead><tbody><?php foreach ($unidades as $u): ?><tr><td data-l="Unidad"><b><?= e($u['codigo']) ?></b></td>
<?php if ($actor->esAdministracion()): ?><td data-l="Dueños"><?= e($u['duenos'] ?? 'Sin registro') ?></td><td data-l="Viven ahí"><?= e($u['viven'] ?? 'Nadie registrado') ?></td><?php endif ?><td><a href="/unidades/<?= (int)$u['id'] ?>">Ver unidad</a></td></tr><?php endforeach ?></tbody></table><?php endif ?>
