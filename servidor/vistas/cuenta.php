<?php $titulo = 'Mi cuenta' ?>
<section class="angosto"><h1>Mi cuenta</h1><p><?= e($actor->nombre) ?></p>
<form method="post" action="/cuenta" class="pila"><?= Vista::csrf($actor) ?><label>Clave actual <input type="password" name="actual" id="actual" autocomplete="current-password" required></label>
<label>Clave nueva <input type="password" name="nueva" id="nueva" minlength="10" autocomplete="new-password" required><small>Al menos 10 caracteres. Se cerrarán todas tus sesiones.</small></label><button>Cambiar clave</button></form></section>
