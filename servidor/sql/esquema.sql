-- Tranquera: control de acceso para un condominio de varios dueños.
-- Compatible con MySQL 8 y MariaDB 10.11. Las horas se guardan en America/Santiago.

CREATE TABLE persona (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre    VARCHAR(60) NOT NULL,
  apellido  VARCHAR(60) NOT NULL,
  activa    TINYINT(1) NOT NULL DEFAULT 1,
  creada_en DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- El rol COMUNIDAD no da permisos por sí solo: salen de propiedad y ocupacion.
CREATE TABLE cuenta (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  persona_id INT UNSIGNED NOT NULL UNIQUE,
  correo     VARCHAR(120) NOT NULL UNIQUE,
  clave_hash VARCHAR(255) NULL,
  rol        ENUM('ADMINISTRACION','CONSERJERIA','COMUNIDAD') NOT NULL DEFAULT 'COMUNIDAD',
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT fk_cuenta_persona FOREIGN KEY (persona_id) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sesion (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_id  INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  canal      ENUM('WEB','APP') NOT NULL,
  creada_en  DATETIME NOT NULL,
  vence_en   DATETIME NOT NULL,
  CONSTRAINT fk_sesion_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuenta(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Código de un solo uso para crear o recuperar la clave. Lo entrega administración.
CREATE TABLE codigo_activacion (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_id   INT UNSIGNED NOT NULL,
  codigo_hash CHAR(64) NOT NULL UNIQUE,
  vence_en    DATETIME NOT NULL,
  usado_en    DATETIME NULL,
  CONSTRAINT fk_codigo_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuenta(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Intentos fallidos, para frenar a quien prueba claves o códigos.
CREATE TABLE intento_fallido (
  id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  llave CHAR(64) NOT NULL,
  en    DATETIME NOT NULL,
  KEY ix_intento (llave, en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE unidad (
  id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(10) NOT NULL UNIQUE,
  torre  VARCHAR(10) NOT NULL,
  activa TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Varios a varios: una unidad con copropietarios, una persona con varias unidades.
CREATE TABLE propiedad (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  persona_id     INT UNSIGNED NOT NULL,
  unidad_id      INT UNSIGNED NOT NULL,
  porcentaje     DECIMAL(5,2) NOT NULL,
  desde          DATE NOT NULL,
  hasta          DATE NULL,
  registrada_por INT UNSIGNED NOT NULL,
  KEY ix_propiedad_unidad (unidad_id, desde),
  KEY ix_propiedad_persona (persona_id),
  CONSTRAINT ck_porcentaje CHECK (porcentaje > 0 AND porcentaje <= 100),
  CONSTRAINT ck_propiedad_fechas CHECK (hasta IS NULL OR hasta >= desde),
  CONSTRAINT fk_propiedad_persona FOREIGN KEY (persona_id) REFERENCES persona(id),
  CONSTRAINT fk_propiedad_unidad FOREIGN KEY (unidad_id) REFERENCES unidad(id),
  CONSTRAINT fk_propiedad_registra FOREIGN KEY (registrada_por) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quién vive en la unidad. El responsable puede invitar y ver el historial de su período.
CREATE TABLE ocupacion (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  persona_id     INT UNSIGNED NOT NULL,
  unidad_id      INT UNSIGNED NOT NULL,
  tipo           ENUM('RESIDENTE','ARRIENDO') NOT NULL,
  responsable    TINYINT(1) NOT NULL DEFAULT 1,
  desde          DATE NOT NULL,
  hasta          DATE NULL,
  autorizada_por INT UNSIGNED NOT NULL,
  revocada_en    DATETIME NULL,
  KEY ix_ocupacion_unidad (unidad_id, desde),
  KEY ix_ocupacion_persona (persona_id),
  CONSTRAINT ck_arriendo_termina CHECK (tipo <> 'ARRIENDO' OR hasta IS NOT NULL),
  CONSTRAINT ck_ocupacion_fechas CHECK (hasta IS NULL OR hasta >= desde),
  CONSTRAINT fk_ocupacion_persona FOREIGN KEY (persona_id) REFERENCES persona(id),
  CONSTRAINT fk_ocupacion_unidad FOREIGN KEY (unidad_id) REFERENCES unidad(id),
  CONSTRAINT fk_ocupacion_autoriza FOREIGN KEY (autorizada_por) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- No guarda el número de la tarjeta, solo su huella.
CREATE TABLE credencial (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  persona_id INT UNSIGNED NOT NULL,
  tipo       ENUM('TARJETA','LLAVERO') NOT NULL,
  huella     CHAR(64) NOT NULL UNIQUE,
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  vence      DATE NULL,
  creada_en  DATETIME NOT NULL,
  CONSTRAINT fk_credencial_persona FOREIGN KEY (persona_id) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE pase_visita (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  unidad_id      INT UNSIGNED NOT NULL,
  autorizado_por INT UNSIGNED NOT NULL,
  operador_id    INT UNSIGNED NULL,
  nombre         VARCHAR(80) NOT NULL,
  patente        VARCHAR(8) NULL,
  codigo_hash    CHAR(64) NOT NULL UNIQUE,
  desde          DATETIME NOT NULL,
  hasta          DATETIME NOT NULL,
  usos_max       TINYINT UNSIGNED NOT NULL DEFAULT 1,
  usos           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  creado_en      DATETIME NOT NULL,
  anulado_en     DATETIME NULL,
  anonimizado_en DATETIME NULL,
  KEY ix_pase_unidad (unidad_id, desde),
  KEY ix_pase_hasta (hasta),
  CONSTRAINT ck_pase_fechas CHECK (hasta > desde),
  CONSTRAINT ck_pase_usos CHECK (usos <= usos_max),
  CONSTRAINT fk_pase_unidad FOREIGN KEY (unidad_id) REFERENCES unidad(id),
  CONSTRAINT fk_pase_autoriza FOREIGN KEY (autorizado_por) REFERENCES persona(id),
  CONSTRAINT fk_pase_operador FOREIGN KEY (operador_id) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE equipo (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  codigo       VARCHAR(30) NOT NULL UNIQUE,
  nombre       VARCHAR(60) NOT NULL,
  clave_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  contador     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ultima_senal DATETIME NULL,
  estado       ENUM('CERRADA','ABIERTA','EMERGENCIA') NOT NULL DEFAULT 'CERRADA',
  emergencia   TINYINT(1) NOT NULL DEFAULT 0,
  firmware     VARCHAR(20) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE corte_equipo (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  equipo_id INT UNSIGNED NOT NULL,
  desde     DATETIME NOT NULL,
  hasta     DATETIME NOT NULL,
  KEY ix_corte (equipo_id, desde),
  CONSTRAINT fk_corte_equipo FOREIGN KEY (equipo_id) REFERENCES equipo(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE evento_acceso (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  equipo_id      INT UNSIGNED NOT NULL,
  clave_evento   VARCHAR(40) NOT NULL,
  ocurrido_en    DATETIME NOT NULL,
  recibido_en    DATETIME NOT NULL,
  sentido        ENUM('ENTRADA','SALIDA') NOT NULL,
  medio          ENUM('TARJETA','LLAVERO','APP','PASE','CONSERJERIA','BOTON','DESCONOCIDO') NOT NULL,
  resultado      ENUM('PERMITIDO','RECHAZADO') NOT NULL,
  regla          VARCHAR(40) NOT NULL,
  persona_id     INT UNSIGNED NULL,
  credencial_id  INT UNSIGNED NULL,
  pase_id        INT UNSIGNED NULL,
  unidad_id      INT UNSIGNED NULL,
  autorizado_por INT UNSIGNED NULL,
  operador_id    INT UNSIGNED NULL,
  motivo         VARCHAR(120) NULL,
  huella_desconocida CHAR(64) NULL,
  sin_conexion   TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_evento (equipo_id, clave_evento),
  KEY ix_evento_hora (ocurrido_en),
  KEY ix_evento_unidad (unidad_id, ocurrido_en),
  KEY ix_evento_persona (persona_id, ocurrido_en),
  CONSTRAINT fk_evento_equipo FOREIGN KEY (equipo_id) REFERENCES equipo(id),
  CONSTRAINT fk_evento_persona FOREIGN KEY (persona_id) REFERENCES persona(id),
  CONSTRAINT fk_evento_credencial FOREIGN KEY (credencial_id) REFERENCES credencial(id),
  CONSTRAINT fk_evento_pase FOREIGN KEY (pase_id) REFERENCES pase_visita(id),
  CONSTRAINT fk_evento_unidad FOREIGN KEY (unidad_id) REFERENCES unidad(id),
  CONSTRAINT fk_evento_autoriza FOREIGN KEY (autorizado_por) REFERENCES persona(id),
  CONSTRAINT fk_evento_operador FOREIGN KEY (operador_id) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Solo visitas: no se sigue si un residente está o no en su casa.
CREATE TABLE estadia (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pase_id    INT UNSIGNED NOT NULL,
  unidad_id  INT UNSIGNED NOT NULL,
  entrada_en DATETIME NOT NULL,
  salida_en  DATETIME NULL,
  KEY ix_estadia_abierta (salida_en),
  KEY ix_estadia_entrada (entrada_en),
  CONSTRAINT fk_estadia_pase FOREIGN KEY (pase_id) REFERENCES pase_visita(id),
  CONSTRAINT fk_estadia_unidad FOREIGN KEY (unidad_id) REFERENCES unidad(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cada orden se entrega una sola vez y vence a los 10 segundos.
CREATE TABLE orden_equipo (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  equipo_id     INT UNSIGNED NOT NULL,
  evento_id     BIGINT UNSIGNED NOT NULL,
  creada_en     DATETIME NOT NULL,
  vence_en      DATETIME NOT NULL,
  entregada_en  DATETIME NULL,
  confirmada_en DATETIME NULL,
  KEY ix_orden_pendiente (equipo_id, entregada_en, vence_en),
  CONSTRAINT fk_orden_equipo FOREIGN KEY (equipo_id) REFERENCES equipo(id),
  CONSTRAINT fk_orden_evento FOREIGN KEY (evento_id) REFERENCES evento_acceso(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE auditoria (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  persona_id INT UNSIGNED NULL,
  accion     VARCHAR(40) NOT NULL,
  detalle    VARCHAR(200) NOT NULL,
  en         DATETIME NOT NULL,
  KEY ix_auditoria (en),
  CONSTRAINT fk_auditoria_persona FOREIGN KEY (persona_id) REFERENCES persona(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Totales sin personas: lo único que queda cuando vence el detalle.
CREATE TABLE acceso_diario (
  fecha     DATE NOT NULL,
  hora      TINYINT UNSIGNED NOT NULL,
  unidad    VARCHAR(10) NOT NULL,
  medio     VARCHAR(12) NOT NULL,
  sentido   VARCHAR(8) NOT NULL,
  resultado VARCHAR(10) NOT NULL,
  regla     VARCHAR(40) NOT NULL,
  cantidad  INT UNSIGNED NOT NULL,
  PRIMARY KEY (fecha, hora, unidad, medio, sentido, resultado, regla)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
