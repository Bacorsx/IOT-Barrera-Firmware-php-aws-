<?php
declare(strict_types=1);

final class Pases
{
    private const DIAS_MAXIMOS = 7;

    /** @return array{id:int, codigo:string} El código se muestra una sola vez. */
    public static function crear(Actor $actor, array $datos, DateTimeImmutable $ahora): array
    {
        $unidadId = (int)($datos['unidad'] ?? 0);
        // Conserjería puede anotar un pase, pero siempre a nombre del responsable que lo confirmó.
        $autoriza = $actor->esConserjeria() ? (int)($datos['autoriza'] ?? 0) : $actor->personaId;
        if ($actor->esAdministracion()) {
            throw new Aviso('Los pases los crea quien vive en la unidad.', 403);
        }
        $vinculo = Vinculos::paraInvitar($autoriza, $unidadId, $ahora)
            ?? throw new Aviso($actor->esConserjeria() ? 'Esa persona no puede autorizar visitas a esa unidad.' : 'No puedes invitar a esa unidad.', 403);

        $nombre = trim((string)($datos['nombre'] ?? ''));
        if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 80) {
            throw new Aviso('Escribe el nombre de la visita.');
        }
        $patente = self::patente((string)($datos['patente'] ?? ''));
        $desde = leerFecha((string)($datos['desde'] ?? ''), 'Y-m-d\TH:i');
        $hasta = leerFecha((string)($datos['hasta'] ?? ''), 'Y-m-d\TH:i');
        $usos = (int)($datos['usos'] ?? 1);
        if ($hasta <= $desde || $hasta <= $ahora) {
            throw new Aviso('La hora de término debe ser posterior al inicio y a este momento.');
        }
        if ($hasta > $desde->modify('+' . self::DIAS_MAXIMOS . ' days')) {
            throw new Aviso('Un pase puede durar hasta ' . self::DIAS_MAXIMOS . ' días.');
        }
        if ($vinculo['hasta'] !== null && $hasta->format('Y-m-d') > $vinculo['hasta']) {
            throw new Aviso('El pase no puede durar más que tu contrato.');
        }
        if ($usos < 1 || $usos > 10) {
            throw new Aviso('Un pase permite entre 1 y 10 entradas.');
        }
        return self::guardar($unidadId, $autoriza, $actor->esConserjeria() ? $actor->personaId : null, $nombre, $patente, $desde, $hasta, $usos, $ahora);
    }

    public static function guardar(int $unidadId, int $autoriza, ?int $operador, string $nombre, ?string $patente, DateTimeImmutable $desde, DateTimeImmutable $hasta, int $usos, DateTimeImmutable $ahora): array
    {
        $datos = ['unidad_id' => $unidadId, 'autorizado_por' => $autoriza, 'operador_id' => $operador, 'nombre' => $nombre, 'patente' => $patente,
            'desde' => sello($desde), 'hasta' => sello($hasta), 'usos_max' => $usos, 'creado_en' => sello($ahora)];
        for ($i = 0; ; $i++) {
            $codigo = str_pad((string)random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
            try {
                return ['id' => insertar('pase_visita', $datos + ['codigo_hash' => Cuentas::llave("pase|$codigo")]), 'codigo' => $codigo];
            } catch (PDOException $e) {
                if ($i > 5 || ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
    }

    public static function patente(string $texto): ?string
    {
        $patente = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $texto));
        if ($patente === '') {
            return null;
        }
        if (!preg_match('/^[A-Z0-9]{5,8}$/', $patente)) {
            throw new Aviso('La patente debe tener entre 5 y 8 letras o números.');
        }
        return $patente;
    }

    public static function decidir(array $pase, DateTimeImmutable $ahora): string
    {
        return match (true) {
            $pase['anulado_en'] !== null => 'PASE_ANULADO',
            sello($ahora) < $pase['desde'] => 'PASE_ANTES_DE_HORA',
            sello($ahora) > $pase['hasta'] => 'PASE_VENCIDO',
            $pase['usos'] >= $pase['usos_max'] => 'PASE_SIN_USOS',
            Vinculos::paraInvitar((int)$pase['autorizado_por'], (int)$pase['unidad_id'], $ahora) === null => 'AUTORIZADOR_SIN_VIGENCIA',
            default => 'PASE_VIGENTE',
        };
    }

    /** La visita llega a conserjería con su código, o conserjería la encuentra en la lista. */
    public static function ingresar(Actor $actor, ?int $paseId, string $codigo, int $equipoId, DateTimeImmutable $ahora): array
    {
        $actor->exigir('CONSERJERIA');
        $llave = [Cuentas::llave("pase|{$actor->cuentaId}")];
        Cuentas::frenar($llave, $ahora);
        $r = transaccion(function () use ($actor, $paseId, $codigo, $equipoId, $ahora) {
            Placa::exigirConectada($equipoId, $ahora);
            // El bloqueo evita que dos ingresos simultáneos gasten el mismo uso.
            $pase = $paseId !== null
                ? fila('SELECT * FROM pase_visita WHERE id = ? FOR UPDATE', [$paseId])
                : fila('SELECT * FROM pase_visita WHERE codigo_hash = ? FOR UPDATE', [Cuentas::llave('pase|' . preg_replace('/\D/', '', $codigo))]);
            if (!$pase) {
                return null;
            }
            $evento = self::registrarEntrada($pase, $equipoId, $actor->personaId, $ahora, $regla);
            return ['permitido' => $regla === 'PASE_VIGENTE', 'motivo' => Accesos::REGLAS[$regla],
                'orden' => $regla === 'PASE_VIGENTE' ? Placa::ordenar($equipoId, $evento, $ahora) : null];
        });
        if ($r === null) {
            Cuentas::anotarFallo($llave, $ahora);
            throw new Aviso('No existe un pase con ese código.', 404);
        }
        return $r;
    }

    /** Usa las mismas reglas en la operación real y en la simulación. */
    public static function registrarEntrada(array $pase, int $equipoId, ?int $operadorId, DateTimeImmutable $ahora, ?string &$regla = null): int
    {
        $regla = self::decidir($pase, $ahora);
        $evento = Accesos::registrar($equipoId, Accesos::claveServidor(), 'ENTRADA', Accesos::decision($regla, [
            'medio' => 'PASE', 'pase_id' => $pase['id'], 'unidad_id' => $pase['unidad_id'],
            'autorizado_por' => $pase['autorizado_por'], 'operador_id' => $operadorId,
        ]), $ahora, $ahora);
        if ($regla === 'PASE_VIGENTE') {
            consultar('UPDATE pase_visita SET usos = usos + 1 WHERE id = ?', [$pase['id']]);
            insertar('estadia', ['pase_id' => $pase['id'], 'unidad_id' => $pase['unidad_id'], 'entrada_en' => sello($ahora)]);
        }
        return $evento;
    }

    /** Una salida nunca se rechaza: si la placa no responde, se abre con el botón y la estadía se cierra igual. */
    public static function salir(Actor $actor, int $estadiaId, int $equipoId, DateTimeImmutable $ahora): ?int
    {
        $actor->exigir('CONSERJERIA');
        return transaccion(function () use ($actor, $estadiaId, $equipoId, $ahora) {
            $e = fila('SELECT s.*, p.autorizado_por FROM estadia s JOIN pase_visita p ON p.id = s.pase_id WHERE s.id = ? FOR UPDATE', [$estadiaId])
                ?? throw new Aviso('La visita no existe.', 404);
            if ($e['salida_en'] !== null) {
                throw new Aviso('Esa visita ya había salido.', 409);
            }
            $evento = self::registrarSalida($e, $equipoId, $actor->personaId, $ahora);
            return Placa::conectada($equipoId, $ahora) ? Placa::ordenar($equipoId, $evento, $ahora) : null;
        });
    }

    public static function registrarSalida(array $estadia, int $equipoId, ?int $operadorId, DateTimeImmutable $ahora): int
    {
        consultar('UPDATE estadia SET salida_en = ? WHERE id = ?', [sello($ahora), $estadia['id']]);
        return Accesos::registrar($equipoId, Accesos::claveServidor(), 'SALIDA', Accesos::decision('SALIDA_LIBRE', [
            'medio' => 'PASE', 'pase_id' => $estadia['pase_id'], 'unidad_id' => $estadia['unidad_id'],
            'autorizado_por' => $estadia['autorizado_por'], 'operador_id' => $operadorId,
        ]), $ahora, $ahora);
    }

    public static function anular(Actor $actor, int $paseId, string $motivo, DateTimeImmutable $ahora): void
    {
        $pase = fila('SELECT * FROM pase_visita WHERE id = ?', [$paseId]);
        $puede = $pase && ($actor->esAdministracion() || (int)$pase['autorizado_por'] === $actor->personaId
            || ($actor->rol === 'COMUNIDAD' && Vinculos::paraInvitar($actor->personaId, (int)$pase['unidad_id'], $ahora)));
        if (!$puede) {
            throw new Aviso('El pase no existe.', 404);
        }
        if ($actor->esAdministracion() && mb_strlen(trim($motivo)) < 4) {
            throw new Aviso('Escribe el motivo de la anulación.');
        }
        transaccion(function () use ($actor, $paseId, $motivo, $ahora) {
            consultar('UPDATE pase_visita SET anulado_en = ? WHERE id = ? AND anulado_en IS NULL', [sello($ahora), $paseId]);
            auditar($actor->personaId, 'PASE_ANULADO', "Pase $paseId. " . trim($motivo), $ahora);
        });
    }

    /** Pases que terminan hoy o después. Administración los ve sin patente completa. */
    public static function listar(Actor $actor, DateTimeImmutable $ahora): array
    {
        $datos = ['ahora' => $ahora->format('Y-m-d 00:00:00')];
        $donde = 'p.hasta >= :ahora';
        if ($actor->esConserjeria()) {
            $donde .= ' AND p.desde <= :fin';
            $datos['fin'] = $ahora->format('Y-m-d 23:59:59');
        } elseif (!$actor->esAdministracion()) {
            $unidades = array_map(fn($v) => (int)$v['unidad_id'], array_filter(Vinculos::vigentes($actor->personaId, $ahora), fn($v) => $v['responsable']));
            $donde .= ' AND (p.autorizado_por = :yo' . ($unidades ? ' OR p.unidad_id IN (' . implode(',', $unidades) . ')' : '') . ')';
            $datos['yo'] = $actor->personaId;
        }
        $lista = filas("SELECT p.*, u.codigo AS unidad, CONCAT(a.nombre, ' ', a.apellido) AS autorizo FROM pase_visita p
                        JOIN unidad u ON u.id = p.unidad_id JOIN persona a ON a.id = p.autorizado_por
                        WHERE $donde ORDER BY p.anulado_en IS NOT NULL, p.desde LIMIT 200", $datos);
        // Quien llega a vivir a una unidad no ve los pases que dejó la persona anterior.
        if ($actor->rol === 'COMUNIDAD') {
            $lista = array_filter($lista, fn($p) => (int)$p['autorizado_por'] === $actor->personaId || Vinculos::paraInvitar((int)$p['autorizado_por'], (int)$p['unidad_id'], $ahora));
        }
        return array_map(function ($p) use ($actor, $ahora) {
            $regla = self::decidir($p, $ahora);
            return ['id' => (int)$p['id'], 'nombre' => $p['nombre'], 'unidad' => $p['unidad'], 'autorizo' => $p['autorizo'], 'desde' => $p['desde'], 'hasta' => $p['hasta'],
                'usos' => (int)$p['usos'], 'usos_max' => (int)$p['usos_max'], 'patente' => self::patenteVisible($actor, $p, false), 'regla' => $regla,
                'estado' => ['PASE_VIGENTE' => 'Vigente', 'PASE_ANTES_DE_HORA' => 'Programado', 'PASE_ANULADO' => 'Anulado', 'PASE_SIN_USOS' => 'Usado', 'PASE_VENCIDO' => 'Vencido'][$regla] ?? 'Sin efecto'];
        }, array_values($lista));
    }

    /** Completa solo para quien la ingresó, y para conserjería mientras la visita está dentro. */
    public static function patenteVisible(Actor $actor, array $pase, bool $dentro): ?string
    {
        if ($pase['patente'] === null) {
            return null;
        }
        $completa = (int)$pase['autorizado_por'] === $actor->personaId || ($dentro && $actor->esConserjeria());
        return $completa ? $pase['patente'] : '••••' . substr($pase['patente'], -2);
    }

    public static function dentro(Actor $actor, DateTimeImmutable $ahora): array
    {
        $datos = [];
        $donde = 's.salida_en IS NULL';
        if ($actor->rol === 'COMUNIDAD') {
            $unidades = array_map(fn($v) => (int)$v['unidad_id'], array_filter(Vinculos::vigentes($actor->personaId, $ahora), fn($v) => $v['responsable']));
            $donde .= ' AND (p.autorizado_por = :yo' . ($unidades ? ' OR s.unidad_id IN (' . implode(',', $unidades) . ')' : '') . ')';
            $datos['yo'] = $actor->personaId;
        }
        $lista = filas("SELECT s.id, s.entrada_en, p.nombre, p.patente, p.hasta, p.autorizado_por, u.codigo AS unidad FROM estadia s
                        JOIN pase_visita p ON p.id = s.pase_id JOIN unidad u ON u.id = s.unidad_id WHERE $donde ORDER BY s.entrada_en", $datos);
        return array_map(fn($e) => ['id' => (int)$e['id'], 'nombre' => $e['nombre'], 'unidad' => $e['unidad'], 'entrada_en' => $e['entrada_en'], 'hasta' => $e['hasta'],
            'atrasada' => $e['hasta'] < sello($ahora), 'patente' => self::patenteVisible($actor, $e, true)], $lista);
    }
}
