<?php
declare(strict_types=1);

/**
 * Decide y registra cada paso por la barrera.
 * Las reglas reciben la hora como dato: así el simulador y las pruebas usan las mismas que la placa.
 */
final class Accesos
{
    public const REGLAS = [
        'VINCULO_VIGENTE' => 'Vínculo vigente con la unidad',
        'PASE_VIGENTE' => 'Pase de visita vigente',
        'SALIDA_LIBRE' => 'Salida libre',
        'APERTURA_MANUAL' => 'Apertura manual de conserjería',
        'CREDENCIAL_DESCONOCIDA' => 'Tarjeta desconocida',
        'CREDENCIAL_DESACTIVADA' => 'Tarjeta desactivada',
        'CREDENCIAL_VENCIDA' => 'Tarjeta vencida',
        'PERSONA_DESACTIVADA' => 'Persona desactivada',
        'ARRIENDO_TERMINADO' => 'Arriendo terminado',
        'SIN_VINCULO' => 'Sin vínculo vigente con una unidad',
        'PASE_ANULADO' => 'Pase anulado',
        'PASE_ANTES_DE_HORA' => 'Pase antes de su horario',
        'PASE_VENCIDO' => 'Pase vencido',
        'PASE_SIN_USOS' => 'Pase ya utilizado',
        'AUTORIZADOR_SIN_VIGENCIA' => 'Quien autorizó ya no tiene la unidad',
        'LISTA_DESACTUALIZADA' => 'Entró sin conexión con un permiso ya terminado',
        'SIN_CONEXION' => 'Rechazado sin conexión',
    ];

    public static function huella(string $numeroTarjeta): string
    {
        $numero = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $numeroTarjeta));
        if (!in_array(strlen($numero), [8, 14, 20], true)) {
            throw new Aviso('El número de tarjeta debe tener 8, 14 o 20 caracteres hexadecimales.');
        }
        return hash_hmac('sha256', $numero, secreto('TARJETAS_CLAVE'));
    }

    /** ¿Puede entrar quien presenta esta tarjeta? No registra nada. */
    public static function decidirTarjeta(string $huella, DateTimeImmutable $ahora): array
    {
        $c = fila('SELECT c.*, p.activa AS persona_activa FROM credencial c JOIN persona p ON p.id = c.persona_id WHERE c.huella = ?', [$huella]);
        if (!$c) {
            return self::decision('CREDENCIAL_DESCONOCIDA', ['medio' => 'DESCONOCIDO', 'huella_desconocida' => $huella]);
        }
        $base = ['medio' => $c['tipo'], 'credencial_id' => $c['id'], 'persona_id' => $c['persona_id']];
        $falla = match (true) {
            !$c['persona_activa'] => 'PERSONA_DESACTIVADA',
            !$c['activa'] => 'CREDENCIAL_DESACTIVADA',
            $c['vence'] !== null && $c['vence'] < $ahora->format('Y-m-d') => 'CREDENCIAL_VENCIDA',
            default => null,
        };
        if ($falla) {
            return self::decision($falla, $base + self::ultimaUnidad((int)$c['persona_id'], $ahora));
        }
        return self::decidirPersona((int)$c['persona_id'], null, $ahora, $base);
    }

    /** Regla común a la tarjeta y a la app: hace falta un vínculo vigente con una unidad activa. */
    public static function decidirPersona(int $personaId, ?int $unidadId, DateTimeImmutable $ahora, array $base): array
    {
        $vinculos = Vinculos::vigentes($personaId, $ahora);
        if ($unidadId !== null) {
            $vinculos = array_values(array_filter($vinculos, fn($v) => (int)$v['unidad_id'] === $unidadId));
        }
        $base['persona_id'] = $personaId;
        if (!$vinculos) {
            // El rechazo guarda la unidad que se pidió, aunque sea ajena.
            $ultima = self::ultimaUnidad($personaId, $ahora, $unidadId) + ($unidadId !== null ? ['unidad_id' => $unidadId] : []);
            return self::decision(($ultima['tipo'] ?? '') === 'ARRIENDO' ? 'ARRIENDO_TERMINADO' : 'SIN_VINCULO', $base + $ultima);
        }
        return self::decision('VINCULO_VIGENTE', $base + ['unidad_id' => $vinculos[0]['unidad_id'], 'autorizado_por' => $vinculos[0]['autorizada_por']]);
    }

    private static function ultimaUnidad(int $personaId, DateTimeImmutable $ahora, ?int $unidadId = null): array
    {
        return fila('SELECT unidad_id, autorizada_por AS autorizado_por, tipo FROM ocupacion WHERE persona_id = ? AND desde <= ? AND unidad_id = COALESCE(?, unidad_id) ORDER BY desde DESC, id DESC LIMIT 1',
            [$personaId, $ahora->format('Y-m-d'), $unidadId]) ?? [];
    }

    public static function decision(string $regla, array $datos = []): array
    {
        unset($datos['tipo']);
        $permitidas = ['VINCULO_VIGENTE', 'PASE_VIGENTE', 'SALIDA_LIBRE', 'APERTURA_MANUAL', 'LISTA_DESACTUALIZADA'];
        return ['regla' => $regla, 'resultado' => in_array($regla, $permitidas, true) ? 'PERMITIDO' : 'RECHAZADO'] + $datos;
    }

    public static function registrar(int $equipoId, string $claveEvento, string $sentido, array $decision, DateTimeImmutable $ocurrido, DateTimeImmutable $recibido): int
    {
        return insertar('evento_acceso', [
            'equipo_id' => $equipoId, 'clave_evento' => $claveEvento, 'sentido' => $sentido,
            'ocurrido_en' => sello($ocurrido), 'recibido_en' => sello($recibido),
        ] + $decision);
    }

    /** Apertura pedida desde la app: la persona elige a cuál de sus unidades va. */
    public static function abrirDesdeApp(Actor $actor, int $unidadId, int $equipoId, DateTimeImmutable $ahora): array
    {
        $llave = [Cuentas::llave("abrir|{$actor->cuentaId}")];
        Cuentas::frenar($llave, $ahora);
        return transaccion(function () use ($actor, $unidadId, $equipoId, $ahora, $llave) {
            Placa::exigirConectada($equipoId, $ahora);
            $unidad = fila('SELECT id FROM unidad WHERE id = ?', [$unidadId]) ?? throw new Aviso('La unidad no existe.', 404);
            $d = self::decidirPersona($actor->personaId, (int)$unidad['id'], $ahora, ['medio' => 'APP']);
            $evento = self::registrar($equipoId, self::claveServidor(), 'ENTRADA', $d, $ahora, $ahora);
            if ($d['resultado'] === 'RECHAZADO') {
                Cuentas::anotarFallo($llave, $ahora);
                return ['permitido' => false, 'motivo' => self::REGLAS[$d['regla']]];
            }
            return ['permitido' => true, 'orden' => Placa::ordenar($equipoId, $evento, $ahora)];
        });
    }

    /** Conserjería abre a mano: siempre queda quién abrió y por qué. */
    public static function abrirManual(Actor $actor, int $equipoId, string $sentido, ?int $unidadId, string $motivo, DateTimeImmutable $ahora): int
    {
        $actor->exigir('CONSERJERIA');
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 4 || mb_strlen($motivo) > 120) {
            throw new Aviso('Escribe el motivo, de 4 a 120 caracteres.');
        }
        if (!in_array($sentido, ['ENTRADA', 'SALIDA'], true)) {
            throw new Aviso('Elige entrada o salida.');
        }
        if ($unidadId !== null && !valor('SELECT 1 FROM unidad WHERE id = ? AND activa = 1', [$unidadId])) {
            throw new Aviso('La unidad no existe.', 404);
        }
        return transaccion(function () use ($actor, $equipoId, $sentido, $unidadId, $motivo, $ahora) {
            Placa::exigirConectada($equipoId, $ahora);
            $d = self::decision('APERTURA_MANUAL', ['medio' => 'CONSERJERIA', 'unidad_id' => $unidadId, 'operador_id' => $actor->personaId, 'motivo' => $motivo]);
            return Placa::ordenar($equipoId, self::registrar($equipoId, self::claveServidor(), $sentido, $d, $ahora, $ahora), $ahora);
        });
    }

    public static function claveServidor(): string
    {
        return 'S-' . bin2hex(random_bytes(12));
    }

    /** Eventos visibles para el actor. Los filtros solo pueden achicar lo que ya puede ver. */
    public static function listar(Actor $actor, DateTimeImmutable $ahora, array $filtros = [], int $limite = 50, int $saltar = 0): array
    {
        [$donde, $datos] = Vinculos::filtroEventos($actor, $ahora);
        if (!empty($filtros['unidad'])) {
            $donde .= ' AND u.codigo = :f_unidad';
            $datos['f_unidad'] = $filtros['unidad'];
        }
        if (in_array($filtros['resultado'] ?? '', ['PERMITIDO', 'RECHAZADO'], true)) {
            $donde .= ' AND e.resultado = :f_resultado';
            $datos['f_resultado'] = $filtros['resultado'];
        }
        if (!empty($filtros['dia'])) {
            $dia = leerFecha($filtros['dia']);
            $donde .= ' AND e.ocurrido_en >= :f_dia AND e.ocurrido_en < :f_dia2';
            $datos += ['f_dia' => sello($dia), 'f_dia2' => sello($dia->modify('+1 day'))];
        }
        $limite = max(1, min(200, $limite));
        $saltar = max(0, $saltar);
        return filas("SELECT e.id, e.ocurrido_en, e.sentido, e.medio, e.resultado, e.regla, e.sin_conexion, e.motivo, u.codigo AS unidad,
                        COALESCE(CONCAT(p.nombre, ' ', p.apellido), pv.nombre) AS persona,
                        CONCAT(a.nombre, ' ', a.apellido) AS autorizo, CONCAT(o.nombre, ' ', o.apellido) AS operador
                      FROM evento_acceso e
                      LEFT JOIN unidad u ON u.id = e.unidad_id LEFT JOIN persona p ON p.id = e.persona_id
                      LEFT JOIN pase_visita pv ON pv.id = e.pase_id LEFT JOIN persona a ON a.id = e.autorizado_por
                      LEFT JOIN persona o ON o.id = e.operador_id
                      WHERE $donde ORDER BY e.ocurrido_en DESC, e.id DESC LIMIT $limite OFFSET $saltar", $datos);
    }
}
