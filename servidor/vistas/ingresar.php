<?php $titulo = 'Ingresar' ?>
<section class="angosto"><h1>Ingresa a tu condominio</h1>
<form method="post" action="/ingresar" class="pila"><label>Correo <input type="email" name="correo" id="correo" value="<?= e($correo) ?>" autocomplete="username" required autofocus></label>
<label>Clave <input type="password" name="clave" id="clave" autocomplete="current-password" required></label><button>Ingresar</button></form>
<p><a href="/activar">Tengo un código para crear mi clave</a></p><p class="suave">¿Olvidaste tu clave? Pide un código en administración.</p></section>
