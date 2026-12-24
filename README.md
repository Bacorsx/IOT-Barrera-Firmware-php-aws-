# Tranquera

Control de acceso con barrera para un condominio donde cada unidad tiene su propio dueño. Responde dos preguntas en cada entrada: **quién la autorizó y a qué unidad va**.

Una placa ESP8266 lee tarjetas y mueve la barrera, un servidor PHP decide con los datos en MySQL, un panel web lo administra y una app Android en Kotlin permite abrir e invitar.

![Portería: visitas esperadas, visitas dentro y últimos accesos](docs/porteria.jpg)

*Todas las personas, unidades y patentes de las imágenes son ficticias.*

## Qué hace

- **Permisos repartidos.** Una persona puede tener varias unidades y una unidad varios dueños. Si está arrendada, entra e invita quien la arrienda, y el dueño ve el contrato y un total semanal, no el detalle de su arrendatario.
- **Arriendos con término.** El permiso termina solo en la fecha del contrato.
- **Pases de visita.** Quien vive en la unidad entrega un código. La visita lo dice en conserjería y no instala nada.
- **Monitoreo.** Rechazos, visitas que no han salido, órdenes sin confirmar y cortes de conexión.
- **Funciona sin internet.** La placa guarda por 24 horas una lista de residentes y envía después lo que ocurrió.
- **Análisis.** Entradas por hora, unidad y tipo, con [consultas SQL comentadas](servidor/sql/consultas.sql) y un CSV sin nombres.

![Análisis: entradas por día y hora](docs/analisis.jpg)

## Pruébalo sin la placa

Necesitas PHP 8.2 o superior con `pdo_mysql`, MySQL 8 o MariaDB 10.11, y Python 3. En Windows funciona dentro de WSL.

1. Crea una base vacía y un usuario:

   ```sql
   CREATE DATABASE tranquera CHARACTER SET utf8mb4;
   CREATE USER 'tranquera'@'localhost' IDENTIFIED BY 'elige-una-clave';
   GRANT ALL ON tranquera.* TO 'tranquera'@'localhost';
   ```

2. Crea la configuración y escribe en `servidor/config.local.php` ese usuario y su clave:

   ```bash
   php servidor/herramientas/instalar.php --config
   ```

3. Crea las tablas y 90 días de movimiento ficticio:

   ```bash
   php servidor/herramientas/instalar.php --demo
   ```

4. Inicia el servidor y, en otra terminal, la placa simulada:

   ```bash
   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t servidor/publico servidor/publico/index.php
   python3 simulador/placa.py
   ```

Abre <http://127.0.0.1:8080>. La clave de las cuentas ficticias está en `DEMO_CLAVE`, dentro de `servidor/config.local.php`.

| Cuenta | Qué muestra |
|---|---|
| `raul@ejemplo.cl` | Administración: personas, unidades, análisis y auditoría |
| `elena@ejemplo.cl` | Conserjería: ingreso y salida de visitas |
| `marta@ejemplo.cl` | Dueña de A-12, donde vive, y de B-21, que arrienda |
| `camila@ejemplo.cl` | Arrendataria de B-21 |

En la placa simulada escribe `tarjeta Marta`, `tarjeta Andrés` (su arriendo terminó), `cortar` y `boton`.

Para empezar con datos propios usa `instalar.php --admin Nombre Apellido correo` en lugar de `--demo`, y programa `servidor/herramientas/purgar.php` una vez al día.

## Cómo está armado

```
firmware/     placa ESP8266 (Arduino, C++) y pruebas de su lógica
servidor/     PHP sin framework: reglas, panel, API, esquema y pruebas
app-android/  app en Kotlin, sin bibliotecas externas
simulador/    placa simulada en Python, con el mismo protocolo
```

```mermaid
flowchart LR
  tarjeta([Tarjeta]) --> placa[Placa ESP8266]
  boton([Botón de salida]) --> placa
  placa <-->|mensajes firmados| servidor[Servidor PHP]
  app[App Android] --> servidor
  panel[Panel web] --> servidor
  servidor --> bd[(MySQL)]
```

- **El servidor decide.** La app y la placa no envían quién manda ni qué rol tiene: los permisos salen de los vínculos vigentes en la base ([Vinculos.php](servidor/src/Vinculos.php), [Accesos.php](servidor/src/Accesos.php)).
- **Mensajes firmados.** La placa habla por HTTP. Cada mensaje y cada respuesta llevan una firma HMAC-SHA256 y un contador, así que no se pueden inventar ni repetir ([Placa.php](servidor/src/Placa.php)). No van cifrados.
- **Órdenes de un solo uso.** Una orden de apertura se entrega una vez y vence a los 10 segundos: reiniciar la placa no repite aperturas.
- **Una sola fuente de reglas.** Los 90 días de demostración pasan por las mismas funciones que una entrada real.

## Salida y emergencias

- Salir nunca pide permiso. El botón de la barrera abre primero y avisa después, aun sin servidor. Si la placa está esperando una respuesta, puede tardar unos segundos.
- Conserjería o administración pueden dejar la barrera abierta en una emergencia. El firmware admite además un interruptor físico.
- Este prototipo usa un servo pequeño. Una barrera real necesita sensor de presencia, apertura manual y liberación al cortarse la luz, y no debe ser la única salida.

## Privacidad

- El número de la tarjeta no se guarda, solo una huella calculada con una clave.
- La patente se ve completa solo mientras la visita está dentro, en conserjería, y para quien invitó.
- El detalle de accesos dura 90 días y luego queda en totales sin personas. El nombre y la patente de una visita se borran a los 30 días. Son plazos propuestos por este proyecto, no exigidos por ley.
- Las consultas de administración al historial quedan en auditoría.

Referencias: [Ley 19.628](https://www.bcn.cl/leychile/navegar?idNorma=141599) y [Ley 21.719](https://www.bcn.cl/leychile/navegar?idNorma=1209272), sobre datos personales, y [Ley 21.442](https://www.bcn.cl/leychile/navegar?idNorma=1174663), de copropiedad inmobiliaria.

## Instalar la placa

Materiales: NodeMCU ESP8266, lector RC522, servo, anillo NeoPixel de 12 luces y un botón.

| Pieza | Pines |
|---|---|
| RC522 | RST D1, SDA D2, SCK D5, MISO D6, MOSI D7, 3V3 |
| NeoPixel | D4 |
| Servo | D0 |
| Botón de salida | RX y GND |

Copia `firmware/tranquera/secrets.example.h` como `secrets.h`, complétalo y carga `firmware/tranquera/tranquera.ino` desde Arduino IDE con el soporte ESP8266 y las bibliotecas MFRC522 y Adafruit NeoPixel. La clave de la placa se crea en el panel, en Barrera. Para que la placa llegue a tu computador, inicia el servidor en `0.0.0.0:8080` y solo dentro de tu red.

## App

Abre `app-android/` en Android Studio. La dirección del servidor se escribe al ingresar; en el emulador es `http://10.0.2.2:8080`. La versión publicada solo acepta HTTPS.

## Pruebas

```bash
bash servidor/pruebas/todas.sh
g++ -std=c++17 firmware/pruebas/reglas.cpp -o reglas && ./reglas
```

Las del servidor borran la base que indiques, cuyo nombre debe terminar en `_prueba`. Cubren permisos, pases, retención, protocolo de la placa, panel y API. GitHub Actions las repite con MySQL y además compila el firmware y la app.

## Límites conocidos

- Las tarjetas RFID comunes se pueden clonar. Un condominio real debería usar tarjetas con cifrado.
- Tras un corte de luz sin servidor, la placa no sabe la hora: funciona el botón, no las tarjetas.
- Las visitas entran por conserjería. La app no comprueba que la persona esté frente a la barrera: pide confirmarlo y lo registra.
- Fuera de una red local, el servidor debe usar HTTPS.

## Si fueran varios condominios

Hoy la base representa uno solo. Habría que agregar una tabla `condominio`, asociar a ella las unidades y los equipos, dar el rol por condominio en lugar de por cuenta, filtrar por condominio cada consulta de administración y conserjería, y usar claves de tarjetas distintas en cada uno. Las reglas de dueños, arriendos y pases no cambiarían.

## Autores

Isaac Catalán y Alonzo Oviedo, INACAP, 2025. La primera versión de la app está en [IOT-Barrera-APP](https://github.com/Bacorsx/IOT-Barrera-APP). La segunda versión, de diciembre de 2026, se escribió con ayuda de Claude Code.

Licencia MIT.
