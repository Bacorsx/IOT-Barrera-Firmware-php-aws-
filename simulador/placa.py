#!/usr/bin/env python3
"""Placa simulada: habla con el servidor igual que el ESP8266, sin hardware.

    python simulador/placa.py                      modo interactivo
    python simulador/placa.py --guion "tarjeta Marta Rojas; esperar 3"

Solo usa la biblioteca estándar.
"""
import argparse, hashlib, hmac, json, pathlib, secrets, threading, time, urllib.error, urllib.parse, urllib.request

AYUDA = """Órdenes:
  tarjeta <nombre o número>   acerca una tarjeta
  boton                       botón de salida
  cortar / volver             quita o devuelve la conexión
  reiniciar                   apaga y enciende la placa
  estado                      muestra la barrera
  tarjetas                    lista las tarjetas de demostración
  salir"""


class Placa:
    ABIERTA_SEG = 10

    def __init__(self, url, datos):
        self.url, self.equipo = url.rstrip("/"), datos["equipo"]
        self.clave, self.tarjetas_clave = datos["clave"].encode(), datos["tarjetas_clave"].encode()
        self.candado = threading.RLock()
        self.sin_red = False
        self.encender()

    def encender(self):
        self.contador, self.arranque, self.numero = None, secrets.token_hex(4), 0
        self.cierra_en, self.emergencia, self.hechas, self.cola = 0.0, False, [], []
        self.desfase = None  # sin hora hasta hablar con el servidor
        self.lista, self.version, self.lista_vence = {}, "", 0  # en memoria: tras un corte de luz se pide de nuevo

    # Mensajes firmados -------------------------------------------------
    def firma(self, *partes):
        return hmac.new(self.clave, "\n".join(partes).encode(), hashlib.sha256).hexdigest()

    def pedir(self, ruta, datos=None):
        """Devuelve las líneas de la respuesta, o None si no hay red o la firma no calza."""
        if self.sin_red:
            return None
        if ruta != "hola" and self.contador is None and not self.saludar():
            return None
        datos = datos or {}
        if ruta != "hola":
            self.contador += 1
        contador = str(self.contador or 0)
        cuerpo = urllib.parse.urlencode(datos)
        pedido = urllib.request.Request(f"{self.url}/placa/{ruta}", cuerpo.encode(), {
            "X-Equipo": self.equipo, "X-Contador": contador, "X-Firma": self.firma(ruta, contador, cuerpo)})
        try:
            with urllib.request.urlopen(pedido, timeout=4) as r:
                texto, recibida = r.read().decode(), r.headers.get("X-Firma", "")
        except urllib.error.HTTPError as e:
            if e.code == 409:
                self.contador = None
            return None
        except OSError:
            return None
        espera = self.firma("hola", datos["azar"], texto) if ruta == "hola" else self.firma("respuesta", contador, texto)
        if not hmac.compare_digest(espera, recibida):
            print("! Respuesta sin firma válida: descartada")
            return None
        return [linea.split("=", 1) for linea in texto.splitlines() if "=" in linea]

    def saludar(self):
        lineas = self.pedir("hola", {"azar": secrets.token_hex(16)})
        if lineas is None:
            return False
        d = dict(lineas)
        self.contador, self.desfase = int(d["contador"]), int(d["hora"]) - time.time()
        return True

    def hora(self):
        return None if self.desfase is None else int(time.time() + self.desfase)

    # Barrera -----------------------------------------------------------
    def abierta(self):
        return self.emergencia or time.time() < self.cierra_en

    def abrir(self, motivo):
        self.cierra_en = time.time() + self.ABIERTA_SEG
        print(f"  BARRERA ABIERTA {self.ABIERTA_SEG} s ({motivo})")

    def evento(self):
        self.numero += 1
        return f"{self.arranque}-{self.numero}"

    def latido(self):
        with self.candado:
            estado = "EMERGENCIA" if self.emergencia else "ABIERTA" if self.abierta() else "CERRADA"
            enviadas = list(self.hechas)
            lineas = self.pedir("latido", {"estado": estado, "firmware": "simulada", "hechas": ",".join(enviadas)})
            if lineas is None:
                return False
            self.hechas = [h for h in self.hechas if h not in enviadas]
            for clave, valor in lineas:
                if clave == "hora":
                    self.desfase = int(valor) - time.time()
                elif clave == "emergencia" and (valor == "1") != self.emergencia:
                    self.emergencia = valor == "1"
                    print("  EMERGENCIA: barrera abierta" if self.emergencia else "  Emergencia terminada")
                elif clave == "abrir":
                    self.abrir(f"orden {valor}")
                    self.hechas.append(valor)
                elif clave == "lista" and valor != self.version or clave == "lista" and self.lista_vence - self.hora() < 12 * 3600:
                    self.bajar_lista()
            while self.cola and self.pedir("pendiente", self.cola[0]) is not None:
                self.cola.pop(0)
            return True

    def bajar_lista(self):
        lineas = self.pedir("lista")
        if lineas is None:
            return
        d = dict(lineas)
        self.lista = {p.split(",")[0]: int(p.split(",")[1]) for c, p in lineas if c == "t"}
        self.version, self.lista_vence = d["version"], int(d["vence"])

    def tarjeta(self, numero):
        with self.candado:
            huella = hmac.new(self.tarjetas_clave, numero.upper().encode(), hashlib.sha256).hexdigest()
            evento = self.evento()
            for _ in range(2):  # el mismo evento se reintenta sin duplicarse
                lineas = self.pedir("acceso", {"evento": evento, "huella": huella})
                if lineas is not None:
                    d = dict(lineas)
                    self.abrir(d["regla"]) if d["abre"] == "1" else print(f"  RECHAZADO ({d['regla']})")
                    return d["abre"] == "1"
            hora = self.hora()
            fin = self.lista.get(huella[:32])
            abre = hora is not None and hora < self.lista_vence and fin is not None and (fin == 0 or hora <= fin)
            self.abrir("lista local, sin conexión") if abre else print("  RECHAZADO (sin conexión y fuera de la lista)")
            self.guardar({"evento": evento, "huella": huella, "abrio": int(abre), "hora": hora or 0, "sin_conexion": 1})
            return abre

    def boton(self):
        with self.candado:
            self.abrir("botón de salida")  # abre antes de avisar: nunca depende de la red
            self.guardar({"tipo": "boton", "evento": self.evento(), "hora": self.hora() or 0, "sin_conexion": int(self.sin_red)})

    def guardar(self, evento):
        self.cola = (self.cola + [evento])[-40:]

    # Uso ---------------------------------------------------------------
    def ejecutar(self, texto, tarjetas):
        orden, _, resto = texto.strip().partition(" ")
        if orden == "tarjeta":
            nombre = next((n for n in tarjetas if resto and n.lower().startswith(resto.strip().lower())), None)
            self.tarjeta(tarjetas[nombre] if nombre else resto.strip())
        elif orden == "boton":
            self.boton()
        elif orden in ("cortar", "volver"):
            self.sin_red = orden == "cortar"
            print("  Sin conexión" if self.sin_red else "  Conexión devuelta")
        elif orden == "reiniciar":
            with self.candado:
                self.encender()
            print("  Placa reiniciada: barrera cerrada")
        elif orden == "estado":
            print(f"  {'Abierta' if self.abierta() else 'Cerrada'}. {len(self.lista)} tarjetas en la lista local. {len(self.cola)} eventos por enviar.")
        elif orden == "tarjetas":
            print("\n".join(f"  {n}" for n in tarjetas))
        elif orden == "esperar":
            time.sleep(float(resto or 1))
        elif orden:
            print(AYUDA)


def main():
    p = argparse.ArgumentParser(description="Placa simulada de Tranquera")
    p.add_argument("--url", default="http://127.0.0.1:8080")
    p.add_argument("--datos", default=str(pathlib.Path(__file__).with_name("placa.local.json")))
    p.add_argument("--guion", help="órdenes separadas por punto y coma")
    a = p.parse_args()
    datos = json.loads(pathlib.Path(a.datos).read_text(encoding="utf-8"))
    placa, tarjetas = Placa(a.url, datos), datos.get("tarjetas") or {}
    print("Conectada." if placa.latido() else "Sin respuesta del servidor. Reintentando.")

    def latir():
        while True:
            time.sleep(2)
            placa.latido()
    threading.Thread(target=latir, daemon=True).start()
    if a.guion:
        for orden in a.guion.split(";"):
            print(">", orden.strip())
            placa.ejecutar(orden, tarjetas)
        return
    print(AYUDA)
    try:
        while (orden := input("> ")).strip() != "salir":
            placa.ejecutar(orden, tarjetas)
    except (EOFError, KeyboardInterrupt):
        pass


if __name__ == "__main__":
    main()
