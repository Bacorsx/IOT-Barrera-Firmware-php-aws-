#!/bin/bash
# Corre todas las pruebas del servidor. BORRA la base indicada, cuyo nombre debe terminar en _prueba.
# Necesita TRANQUERA_BD_USUARIO, _BD_CLAVE, _BD_NOMBRE, _APP_CLAVE, _TARJETAS_CLAVE y _DEMO_CLAVE.
set -e
cd "$(dirname "$0")/../.."
for archivo in $(find servidor -name '*.php'); do php -l "$archivo" >/dev/null; done
php servidor/pruebas/reglas.php
php servidor/pruebas/placa.php
php -r 'require "servidor/pruebas/preparar.php"; vaciar(false);'
php servidor/herramientas/instalar.php --demo >/dev/null
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t servidor/publico servidor/publico/index.php >/dev/null 2>&1 &
trap "kill $!" EXIT
sleep 1
php servidor/pruebas/web.php
