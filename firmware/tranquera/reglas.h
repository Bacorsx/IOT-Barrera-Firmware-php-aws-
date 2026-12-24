// Decisiones de la placa que no dependen del hardware. Se prueban en el computador: firmware/pruebas/reglas.cpp
#pragma once
#include <stdint.h>
#include <stdlib.h>
#include <string.h>

// Lee "clave=valor\n" y avanza. Devuelve false al terminar el texto o si la línea no cabe.
inline bool siguienteLinea(const char *&p, char *clave, size_t maxClave, char *valor, size_t maxValor) {
  if (!*p) return false;
  const char *fin = strchr(p, '\n');
  if (!fin) fin = p + strlen(p);
  const char *igual = static_cast<const char *>(memchr(p, '=', fin - p));
  if (!igual || size_t(igual - p) >= maxClave || size_t(fin - igual - 1) >= maxValor) return false;
  memcpy(clave, p, igual - p);
  clave[igual - p] = 0;
  memcpy(valor, igual + 1, fin - igual - 1);
  valor[fin - igual - 1] = 0;
  p = *fin ? fin + 1 : fin;
  return true;
}

inline bool leerHex(const char *texto, uint8_t *salida, size_t bytes) {
  for (size_t i = 0; i < bytes * 2; i++) {
    const char c = texto[i];
    uint8_t n;
    if (c >= '0' && c <= '9') n = c - '0';
    else if (c >= 'a' && c <= 'f') n = c - 'a' + 10;
    else return false;
    salida[i / 2] = i % 2 ? uint8_t(salida[i / 2] | n) : uint8_t(n << 4);
  }
  return true;
}

// Compara sin cortar antes, para no dar pistas por el tiempo de respuesta.
inline bool igualSeguro(const char *a, const char *b, size_t largo) {
  if (strlen(a) != largo || strlen(b) != largo) return false;
  uint8_t dif = 0;
  for (size_t i = 0; i < largo; i++) dif |= uint8_t(a[i] ^ b[i]);
  return dif == 0;
}

// Residentes que pueden entrar cuando no hay conexión.
class ListaLocal {
 public:
  static const size_t MAXIMO = 200;
  static const size_t BYTES = 16;  // mitad de la huella: basta para reconocer, no para copiar la tarjeta

  // Si una línea viene mal, la lista queda vacía: es preferible no abrir a abrir por error.
  bool cargar(const char *texto) {
    vaciar();
    char clave[12], valor[48], nueva[20] = "";
    uint32_t termina = 0;
    while (*texto) {
      if (!siguienteLinea(texto, clave, sizeof clave, valor, sizeof valor)) return vaciar();
      if (!strcmp(clave, "version")) {
        if (strlen(valor) >= sizeof nueva) return vaciar();
        strcpy(nueva, valor);
      } else if (!strcmp(clave, "vence")) {
        termina = strtoul(valor, nullptr, 10);
      } else if (!strcmp(clave, "t")) {
        if (total_ >= MAXIMO || strlen(valor) < BYTES * 2 + 2 || valor[BYTES * 2] != ',' || !leerHex(valor, permisos_[total_].huella, BYTES)) return vaciar();
        permisos_[total_++].hasta = strtoul(valor + BYTES * 2 + 1, nullptr, 10);
      }
    }
    if (!nueva[0] || !termina) return vaciar();
    strcpy(version_, nueva);
    vence_ = termina;
    return true;
  }

  // hora = 0 significa que la placa aún no sabe qué hora es: entonces no puede comprobar un término.
  bool permite(const uint8_t *huella, uint32_t hora) const {
    if (!hora || hora >= vence_) return false;
    for (size_t i = 0; i < total_; i++)
      if (!memcmp(permisos_[i].huella, huella, BYTES)) return permisos_[i].hasta == 0 || hora <= permisos_[i].hasta;
    return false;
  }

  bool hayQueBajar(const char *version, uint32_t hora) const {
    return strcmp(version, version_) != 0 || vence_ < hora + 12UL * 3600UL;
  }
  size_t total() const { return total_; }

 private:
  struct Permiso { uint8_t huella[BYTES]; uint32_t hasta; };
  bool vaciar() { total_ = 0; vence_ = 0; version_[0] = 0; return false; }
  Permiso permisos_[MAXIMO];
  size_t total_ = 0;
  uint32_t vence_ = 0;
  char version_[20] = "";
};

// Cuándo está arriba la barrera. Usa millis(), que vuelve a cero cada 49 días sin afectar la resta.
class Barrera {
 public:
  explicit Barrera(uint32_t duracion) : duracion_(duracion) {}
  void abrir(uint32_t ahora) { abierta_ = true; desde_ = ahora; }
  void emergencia(bool activa, uint32_t ahora) {
    if (emergencia_ && !activa) abrir(ahora);  // al terminar, baja con el mismo aviso que siempre
    emergencia_ = activa;
  }
  bool actualizar(uint32_t ahora) {
    if (abierta_ && ahora - desde_ >= duracion_) abierta_ = false;
    return arriba();
  }
  bool arriba() const { return emergencia_ || abierta_; }
  bool enEmergencia() const { return emergencia_; }

 private:
  uint32_t duracion_, desde_ = 0;
  bool abierta_ = false, emergencia_ = false;
};

// Registro de lo que pasó sin conexión. Si se llena, descarta lo más antiguo.
struct Evento {
  char id[20];
  char huella[65];
  uint32_t hora;
  bool boton, abrio, sinConexion;
};

class Cola {
 public:
  static const size_t MAXIMO = 40;
  void agregar(const Evento &e) {
    if (total_ == MAXIMO) quitar();
    datos_[(inicio_ + total_++) % MAXIMO] = e;
  }
  const Evento &primero() const { return datos_[inicio_]; }
  void quitar() { if (total_) { inicio_ = (inicio_ + 1) % MAXIMO; total_--; } }
  size_t total() const { return total_; }

 private:
  Evento datos_[MAXIMO];
  size_t inicio_ = 0, total_ = 0;
};
