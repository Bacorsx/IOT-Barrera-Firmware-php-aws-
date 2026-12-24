<?php $titulo = 'Crear clave' ?>
<section class="angosto"><h1>Crea tu clave</h1>
<form method="post" action="/activar" class="pila"><label>Código de administración <input name="codigo" id="codigo" autocomplete="one-time-code" required></label>
<label>Clave nueva <input type="password" name="clave" id="nueva" minlength="10" autocomplete="new-password" required><small>Al menos 10 caracteres.</small></label><button>Guardar clave</button></form>
<p><a href="/ingresar">Volver a ingresar</a></p></section>
