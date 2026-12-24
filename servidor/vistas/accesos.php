<?php $titulo = 'Accesos'; $consulta = fn(int $p) => '/accesos?' . http_build_query(array_filter($filtros) + ['pagina' => $p]) ?>
<h1><?= $actor->esConserjeria() ? 'Accesos de hoy' : 'Accesos' ?></h1>
<form class="linea" method="get" action="/accesos"><?php if (!$actor->esConserjeria()): ?><label>Día <input type="date" name="dia" id="dia" value="<?= e($filtros['dia']) ?>"></label><?php endif ?>
<label>Unidad <input name="unidad" id="unidad" value="<?= e($filtros['unidad']) ?>" size="7" placeholder="A-12"></label>
<label>Resultado <select name="resultado" id="resultado"><?= Vista::opciones(['' => 'Todos', 'PERMITIDO' => 'Permitidos', 'RECHAZADO' => 'Rechazados'], $filtros['resultado']) ?></select></label><button>Filtrar</button></form>
<?= Vista::eventos($eventos, true) ?>
<p class="paginas"><?php if ($pagina > 1): ?><a href="<?= e($consulta($pagina - 1)) ?>">Más recientes</a><?php endif ?> <?php if ($hay_mas): ?><a href="<?= e($consulta($pagina + 1)) ?>">Anteriores</a><?php endif ?></p>
<p class="suave"><?= $actor->esAdministracion() ? 'Esta consulta queda en auditoría. ' : '' ?>El detalle se conserva 90 días.</p>
