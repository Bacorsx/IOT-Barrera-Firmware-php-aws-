// Pruebas de reglas.h en el computador, sin placa.
//   g++ -std=c++17 firmware/pruebas/reglas.cpp -o reglas && ./reglas
#include "../tranquera/reglas.h"
#include <cstdio>
#include <string>

static int fallas = 0, total = 0;
static void prueba(const char *nombre, bool vale) {
  total++;
  if (!vale) fallas++;
  printf("  %s %s\n", vale ? "bien " : "FALLA", nombre);
}

int main() {
  static ListaLocal lista;
  uint8_t ana[16], otra[16];
  leerHex("00112233445566778899aabbccddeeff", ana, 16);
  leerHex("ffffffffffffffffffffffffffffffff", otra, 16);
  const std::string texto = "version=abc123\nvence=5000\nt=00112233445566778899aabbccddeeff,3000\nt=0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f,0\n";

  prueba("carga la lista", lista.cargar(texto.c_str()) && lista.total() == 2);
  prueba("reconoce una tarjeta vigente", lista.permite(ana, 2999));
  prueba("respeta el término de cada permiso", lista.permite(ana, 3000) && !lista.permite(ana, 3001));
  prueba("no abre a una tarjeta que no está", !lista.permite(otra, 1000));
  uint8_t siempre[16];
  leerHex("0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f", siempre, 16);
  prueba("la lista completa vence", lista.permite(siempre, 4999) && !lista.permite(siempre, 5000));
  prueba("sin hora conocida no abre", !lista.permite(siempre, 0));
  prueba("pide la lista si cambia la versión o falta poco", lista.hayQueBajar("otra", 1000) && lista.hayQueBajar("abc123", 4000));
  prueba("una lista dañada queda vacía", !lista.cargar("version=x\nvence=5000\nt=zz,0\n") && lista.total() == 0 && !lista.permite(ana, 1000));
  prueba("una lista sin término no se acepta", !lista.cargar("version=x\nt=00112233445566778899aabbccddeeff,0\n"));
  std::string larga = "version=x\nvence=5000\n";
  for (int i = 0; i < 201; i++) larga += "t=00112233445566778899aabbccddeeff,0\n";
  prueba("no escribe más allá del máximo", !lista.cargar(larga.c_str()) && lista.total() == 0);

  Barrera b(10000);
  prueba("parte cerrada tras reiniciarse", !b.actualizar(0));
  b.abrir(0xFFFFF000u);
  prueba("cierra a los 10 segundos aunque millis() dé la vuelta", b.actualizar(0xFFFFF000u + 9999u) && !b.actualizar(0xFFFFF000u + 10000u));
  b.emergencia(true, 100);
  prueba("en emergencia no se cierra sola", b.actualizar(90000000u));
  b.emergencia(false, 90000000u);
  prueba("al terminar la emergencia espera antes de bajar", b.actualizar(90009999u) && !b.actualizar(90010000u));

  static Cola cola;
  Evento e{};
  for (int i = 0; i < 45; i++) { snprintf(e.id, sizeof e.id, "%d", i); cola.agregar(e); }
  prueba("la cola conserva lo más reciente", cola.total() == 40 && std::string(cola.primero().id) == "5");

  char clave[4], valor[4];
  const char *p = "clavelarga=1\n";
  prueba("una línea que no cabe se rechaza", !siguienteLinea(p, clave, sizeof clave, valor, sizeof valor));
  prueba("compara firmas completas", igualSeguro("abcd", "abcd", 4) && !igualSeguro("abcd", "abce", 4) && !igualSeguro("", "", 4));

  printf("\n%d pruebas, %d fallas\n", total, fallas);
  return fallas ? 1 : 0;
}
