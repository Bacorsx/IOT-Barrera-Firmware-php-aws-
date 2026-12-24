// Tranquera: lector de la barrera para NodeMCU (ESP8266), RC522, servo y anillo NeoPixel.
// La placa no decide permisos: pregunta al servidor. Sin conexión usa una lista local que vence en 24 horas.
// El botón de salida abre siempre, con o sin servidor.
#include <Arduino.h>
#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <bearssl/bearssl_hmac.h>
#include <SPI.h>
#include <MFRC522.h>
#include <Adafruit_NeoPixel.h>
#include <Servo.h>

#include "secrets.h"
#include "reglas.h"

#define VERSION "2.0"

// ---- Conexiones. RC522, anillo y servo usan los mismos pines que la versión anterior.
#define PIN_RST D1
#define PIN_SS D2
#define PIN_ANILLO D4
#define PIN_SERVO D0
#define PIN_SALIDA 3                  // RX: botón entre este pin y GND. No lo pulses mientras cargas el programa.
#define CON_INTERRUPTOR_EMERGENCIA 0  // 1 si hay un interruptor entre A0 y 3V3, con resistencia de 10 kΩ a GND

const int ANGULO_ABIERTA = 90;
const int ANGULO_CERRADA = 0;
const int LUCES = 12;
const uint32_t MS_ABIERTA = 10000;
const uint32_t MS_LATIDO = 2000;
const uint32_t MS_REINTENTO = 6000;  // con el servidor caído, espera más para no trabar el lector
const uint16_t MS_HTTP = 1500;

MFRC522 lector(PIN_SS, PIN_RST);
Adafruit_NeoPixel anillo(LUCES, PIN_ANILLO, NEO_GRB + NEO_KHZ800);
Servo servo;
Barrera barrera(MS_ABIERTA);
ListaLocal lista;
Cola cola;

uint32_t contador = 0;
bool contadorListo = false;
bool conectada = false;
uint32_t ultimoLatido = 0;
uint32_t horaBase = 0, horaMillis = 0;  // hora del servidor y el instante en que llegó
char arranque[9];
uint32_t numeroEvento = 0;
String hechas;  // órdenes cumplidas que falta confirmar
uint32_t rojoDesde = 0;
bool rojo = false;
bool emergenciaServidor = false;
volatile bool salidaPulsada = false;

void IRAM_ATTR alPulsarSalida() { salidaPulsada = true; }

// ---- Firma
String hmac(const char *clave, const String &texto) {
  br_hmac_key_context llave;
  br_hmac_context ctx;
  uint8_t resumen[32];
  br_hmac_key_init(&llave, &br_sha256_vtable, clave, strlen(clave));
  br_hmac_init(&ctx, &llave, 0);
  br_hmac_update(&ctx, texto.c_str(), texto.length());
  br_hmac_out(&ctx, resumen);
  char hex[65];
  for (int i = 0; i < 32; i++) snprintf(hex + i * 2, 3, "%02x", resumen[i]);
  return String(hex);
}

String azar() {
  char hex[33];
  for (int i = 0; i < 4; i++) snprintf(hex + i * 8, 9, "%08x", (unsigned)ESP.random());
  return String(hex);
}

// ---- Servidor
// Devuelve true solo si la respuesta llegó firmada para este mismo mensaje.
bool enviar(const char *ruta, const String &cuerpo, const String &numero, const String &firmaDe, String &texto) {
  if (WiFi.status() != WL_CONNECTED) return false;
  WiFiClient cliente;
  HTTPClient http;
  http.setTimeout(MS_HTTP);
  cliente.setTimeout(MS_HTTP);
  if (!http.begin(cliente, String(SERVIDOR) + "/placa/" + ruta)) return false;
  const char *guardar[] = {"X-Firma"};
  http.collectHeaders(guardar, 1);
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");
  http.addHeader("X-Equipo", EQUIPO);
  http.addHeader("X-Contador", numero);
  http.addHeader("X-Firma", hmac(EQUIPO_CLAVE, String(ruta) + "\n" + numero + "\n" + cuerpo));
  const int estado = http.POST(cuerpo);
  bool vale = false;
  if (estado == 200) {
    texto = http.getString();
    vale = igualSeguro(hmac(EQUIPO_CLAVE, firmaDe + "\n" + texto).c_str(), http.header("X-Firma").c_str(), 64);
    if (!vale) Serial.println(F("Respuesta sin firma válida: descartada"));
  } else if (estado == 409) {
    contadorListo = false;  // el servidor va más adelante: hay que preguntarle de nuevo
  } else {
    Serial.printf("Servidor: %s respondió %d\n", ruta, estado);
  }
  http.end();
  return vale;
}

void ponerHora(const char *valor) {
  horaBase = strtoul(valor, nullptr, 10);
  horaMillis = millis();
}

uint32_t horaActual() { return horaBase ? horaBase + (millis() - horaMillis) / 1000 : 0; }

bool saludar() {
  const String unico = azar();
  String texto;
  if (!enviar("hola", "azar=" + unico, "0", "hola\n" + unico, texto)) return false;
  const char *p = texto.c_str();
  char clave[12], valor[48];
  while (siguienteLinea(p, clave, sizeof clave, valor, sizeof valor)) {
    if (!strcmp(clave, "contador")) contador = strtoul(valor, nullptr, 10);
    if (!strcmp(clave, "hora")) ponerHora(valor);
  }
  contadorListo = true;
  return true;
}

bool pedir(const char *ruta, const String &cuerpo, String &texto) {
  if (!contadorListo && !saludar()) return false;
  const String numero(++contador);
  return enviar(ruta, cuerpo, numero, "respuesta\n" + numero, texto);
}

void latir() {
  String cuerpo = "firmware=" VERSION "&estado=";
  cuerpo += barrera.enEmergencia() ? "EMERGENCIA" : barrera.arriba() ? "ABIERTA" : "CERRADA";
  cuerpo += "&hechas=" + hechas;
  String texto;
  conectada = pedir("latido", cuerpo, texto);
  ultimoLatido = millis();
  if (!conectada) return;
  hechas = "";

  char version[20] = "";
  const char *p = texto.c_str();
  char clave[12], valor[48];
  while (siguienteLinea(p, clave, sizeof clave, valor, sizeof valor)) {
    if (!strcmp(clave, "hora")) ponerHora(valor);
    else if (!strcmp(clave, "emergencia")) emergenciaServidor = valor[0] == '1';
    else if (!strcmp(clave, "lista") && strlen(valor) < sizeof version) strcpy(version, valor);
    else if (!strcmp(clave, "abrir")) {
      barrera.abrir(millis());
      hechas += (hechas.length() ? "," : "") + String(valor);
    }
  }
  if (version[0] && lista.hayQueBajar(version, horaActual()) && pedir("lista", "", texto)) {
    Serial.println(lista.cargar(texto.c_str()) ? F("Lista local al día") : F("Lista local dañada: queda vacía"));
  }
}

// Envía un registro por vuelta, para que el lector siga atendiendo.
void vaciarCola() {
  if (!cola.total()) return;
  const Evento &e = cola.primero();
  String cuerpo = String("evento=") + e.id + "&hora=" + String(e.hora) + "&sin_conexion=" + (e.sinConexion ? "1" : "0");
  if (e.boton) cuerpo += "&tipo=boton";
  else cuerpo += String("&huella=") + e.huella + "&abrio=" + (e.abrio ? "1" : "0");
  String texto;
  if (pedir("pendiente", cuerpo, texto)) cola.quitar();
  else conectada = false;
}

// ---- Accesos
Evento nuevoEvento() {
  Evento e = {};
  snprintf(e.id, sizeof e.id, "%s-%lu", arranque, (unsigned long)++numeroEvento);
  e.hora = horaActual();
  return e;
}

void rechazar() {
  rojo = true;
  rojoDesde = millis();
}

void atenderTarjeta() {
  char numero[21] = "";
  for (byte i = 0; i < lector.uid.size && i < 10; i++) snprintf(numero + i * 2, 3, "%02X", lector.uid.uidByte[i]);
  Evento e = nuevoEvento();
  strcpy(e.huella, hmac(TARJETAS_CLAVE, numero).c_str());

  // El mismo evento se envía hasta dos veces: el servidor lo registra una sola.
  const String cuerpo = String("evento=") + e.id + "&huella=" + e.huella;
  String texto;
  for (int intento = 0; intento < 2 && WiFi.status() == WL_CONNECTED; intento++) {
    if (!pedir("acceso", cuerpo, texto)) continue;
    conectada = true;
    if (texto.startsWith("abre=1\n")) barrera.abrir(millis());
    else rechazar();
    return;
  }

  conectada = false;
  uint8_t huella[ListaLocal::BYTES];
  e.sinConexion = true;
  e.abrio = leerHex(e.huella, huella, sizeof huella) && lista.permite(huella, horaActual());
  if (e.abrio) barrera.abrir(millis());
  else rechazar();
  cola.agregar(e);
}

void atenderSalida() {
  static uint32_t ultima = 0;
  if (!salidaPulsada) return;
  salidaPulsada = false;
  barrera.abrir(millis());  // abre primero y avisa después: la salida no espera a la red
  if (ultima && millis() - ultima < 1500) return;  // rebote del botón: un solo registro
  ultima = millis();
  Evento e = nuevoEvento();
  e.boton = true;
  e.sinConexion = !conectada;
  cola.agregar(e);
}

// ---- Servo y luces
void mover() {
  static int angulo = -1;
  static uint32_t color = 1;
  bool emergencia = emergenciaServidor;
#if CON_INTERRUPTOR_EMERGENCIA
  emergencia = emergencia || analogRead(A0) > 512;
#endif
  if (emergencia != barrera.enEmergencia()) barrera.emergencia(emergencia, millis());

  const bool arriba = barrera.actualizar(millis());
  const int nuevoAngulo = arriba ? ANGULO_ABIERTA : ANGULO_CERRADA;
  if (nuevoAngulo != angulo) {
    angulo = nuevoAngulo;
    servo.write(angulo);
  }
  if (rojo && millis() - rojoDesde > 1500) rojo = false;
  // Verde: abierta. Rojo: rechazo. Naranjo tenue: sin conexión.
  const uint32_t nuevo = arriba ? anillo.Color(0, 40, 0) : rojo ? anillo.Color(40, 0, 0) : conectada ? 0 : anillo.Color(6, 2, 0);
  if (nuevo != color) {
    color = nuevo;
    anillo.fill(color);
    anillo.show();
  }
}

void setup() {
  Serial.begin(115200, SERIAL_8N1, SERIAL_TX_ONLY);  // deja libre RX para el botón
  Serial.println(F("\nTranquera " VERSION));
  snprintf(arranque, sizeof arranque, "%08x", (unsigned)ESP.random());
  servo.attach(PIN_SERVO);
  anillo.begin();
  mover();
  pinMode(PIN_SALIDA, INPUT_PULLUP);
  attachInterrupt(digitalPinToInterrupt(PIN_SALIDA), alPulsarSalida, FALLING);
  SPI.begin();
  lector.PCD_Init();
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_NOMBRE, WIFI_CLAVE);  // no espera: el botón de salida funciona desde el primer segundo
}

void loop() {
  atenderSalida();
  mover();
  if (lector.PICC_IsNewCardPresent() && lector.PICC_ReadCardSerial()) {
    atenderTarjeta();
    lector.PICC_HaltA();
    lector.PCD_StopCrypto1();
    mover();
  }
  if (millis() - ultimoLatido >= (conectada ? MS_LATIDO : MS_REINTENTO) || !ultimoLatido) {
    latir();
    mover();
    if (conectada) vaciarCola();
  }
  delay(5);
}
