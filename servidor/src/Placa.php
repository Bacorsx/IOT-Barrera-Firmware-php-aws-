<?php
declare(strict_types=1);

/**
 * Conversación con la placa. Va por HTTP porque el ESP8266 tiene poca memoria, así que cada
 * mensaje se firma en ambos sentidos y lleva un contador que impide repetirlo.
 */
final class Placa
{
    public const SEGUNDOS_ORDEN = 10;
    public const SEGUNDOS_SIN_SENAL = 15;
    private const SEGUNDOS_CORTE = 60;
    private const HORAS_LISTA = 24;
    private const MAX_LISTA = 200;

    public static function clave(array $equipo): string
    {
        return hash_hmac('sha256', "placa|{$equipo['codigo']}|{$equipo['clave_version']}", secreto('APP_CLAVE'));
    }

    public static function firma(string $clave, string ...$partes): string
    {
        return hash_hmac('sha256', implode("\n", $partes), $clave);
    }

    public static function conectada(int $equipoId, DateTimeImmutable $ahora): bool
    {
        $senal = valor('SELECT ultima_senal FROM equipo WHERE id = ?', [$equipoId]);
        return $senal && $senal >= sello($ahora->modify('-' . self::SEGUNDOS_SIN_SENAL . ' seconds'));
    }

    public static function exigirConectada(int $equipoId, DateTimeImmutable $ahora): void
    {
        if (!self::conectada($equipoId, $ahora)) {
            throw new Aviso('La barrera está sin conexión. Pide ayuda en conserjería.', 503);
        }
    }

    public static function ordenar(int $equipoId, int $eventoId, DateTimeImmutable $ahora): int
    {
        return insertar('orden_equipo', ['equipo_id' => $equipoId, 'evento_id' => $eventoId, 'creada_en' => sello($ahora),
            'vence_en' => sello($ahora->modify('+' . self::SEGUNDOS_ORDEN . ' seconds'))]);
    }

    public static function estadoOrden(int $ordenId, Actor $actor, DateTimeImmutable $ahora): string
    {
        $o = fila('SELECT o.* FROM orden_equipo o JOIN evento_acceso e ON e.id = o.evento_id WHERE o.id = ? AND (e.persona_id = ? OR e.operador_id = ?)',
            [$ordenId, $actor->personaId, $actor->personaId]) ?? throw new Aviso('La orden no existe.', 404);
        return match (true) {
            $o['confirmada_en'] !== null => 'ABIERTA',
            $o['vence_en'] < sello($ahora) => 'SIN_CONFIRMAR',
            default => 'ESPERANDO',
        };
    }

    public static function emergencia(Actor $actor, int $equipoId, bool $activa, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION', 'CONSERJERIA');
        transaccion(function () use ($actor, $equipoId, $activa, $ahora) {
            consultar('UPDATE equipo SET emergencia = ? WHERE id = ?', [(int)$activa, $equipoId]);
            auditar($actor->personaId, $activa ? 'EMERGENCIA_ACTIVADA' : 'EMERGENCIA_TERMINADA', "Equipo $equipoId", $ahora);
        });
    }

    public static function renovarClave(Actor $actor, int $equipoId, DateTimeImmutable $ahora): string
    {
        $actor->exigir('ADMINISTRACION');
        return transaccion(function () use ($actor, $equipoId, $ahora) {
            consultar('UPDATE equipo SET clave_version = clave_version + 1, contador = 0 WHERE id = ?', [$equipoId]);
            auditar($actor->personaId, 'CLAVE_PLACA', "Clave nueva para el equipo $equipoId", $ahora);
            return self::clave(fila('SELECT * FROM equipo WHERE id = ?', [$equipoId]) ?? throw new Aviso('El equipo no existe.', 404));
        });
    }

    /**
     * Atiende una petición. Las respuestas son líneas clave=valor, fáciles de leer en la placa.
     * @return array{estado:int, cuerpo:string, firma:?string}
     */
    public static function atender(string $ruta, array $cabeceras, string $cuerpo, DateTimeImmutable $ahora): array
    {
        $equipo = fila('SELECT * FROM equipo WHERE codigo = ?', [$cabeceras['equipo'] ?? '']);
        $contador = $cabeceras['contador'] ?? '';
        $clave = $equipo ? self::clave($equipo) : str_repeat('0', 64);
        $vale = hash_equals(self::firma($clave, $ruta, $contador, $cuerpo), $cabeceras['firma'] ?? '');
        if (!$equipo || !$vale || !preg_match('/^[0-9]{1,18}$/', $contador)) {
            return ['estado' => 401, 'cuerpo' => "error=firma\n", 'firma' => null];
        }
        parse_str($cuerpo, $datos);
        $datos = array_filter($datos, 'is_string');

        if ($ruta === 'hola') {
            // Tras reiniciarse, la placa pregunta por dónde va el contador. El azar evita respuestas viejas.
            $texto = "contador={$equipo['contador']}\nhora={$ahora->getTimestamp()}\n";
            return ['estado' => 200, 'cuerpo' => $texto, 'firma' => self::firma($clave, 'hola', $datos['azar'] ?? '', $texto)];
        }
        // Una sola sentencia comprueba y avanza el contador: un mensaje repetido no pasa.
        $nuevo = consultar('UPDATE equipo SET contador = ? WHERE id = ? AND contador < ? AND clave_version = ?', [$contador, $equipo['id'], $contador, $equipo['clave_version']]);
        if ($nuevo->rowCount() === 0) {
            return ['estado' => 409, 'cuerpo' => "error=contador\n", 'firma' => null];
        }
        $texto = match ($ruta) {
            'latido' => self::latido($equipo, $datos, $ahora),
            'acceso' => self::acceso($equipo, $datos, $ahora),
            'pendiente' => self::pendiente($equipo, $datos, $ahora),
            'lista' => self::lista($ahora),
            default => null,
        };
        if ($texto === null) {
            return ['estado' => 404, 'cuerpo' => "error=ruta\n", 'firma' => null];
        }
        return ['estado' => 200, 'cuerpo' => $texto, 'firma' => self::firma($clave, 'respuesta', $contador, $texto)];
    }

    private static function latido(array $equipo, array $datos, DateTimeImmutable $ahora): string
    {
        return transaccion(function () use ($equipo, $datos, $ahora) {
            $id = (int)$equipo['id'];
            $senal = $equipo['ultima_senal'];
            if ($senal && $senal < sello($ahora->modify('-' . self::SEGUNDOS_CORTE . ' seconds'))) {
                insertar('corte_equipo', ['equipo_id' => $id, 'desde' => $senal, 'hasta' => sello($ahora)]);
            }
            $estado = in_array($datos['estado'] ?? '', ['CERRADA', 'ABIERTA', 'EMERGENCIA'], true) ? $datos['estado'] : 'CERRADA';
            consultar('UPDATE equipo SET ultima_senal = ?, estado = ?, firmware = ? WHERE id = ?',
                [sello($ahora), $estado, mb_substr(preg_replace('/[^\w.-]/', '', $datos['firmware'] ?? ''), 0, 20), $id]);
            foreach (array_slice(array_filter(explode(',', $datos['hechas'] ?? ''), 'ctype_digit'), 0, 10) as $orden) {
                consultar('UPDATE orden_equipo SET confirmada_en = ? WHERE id = ? AND equipo_id = ? AND entregada_en IS NOT NULL AND confirmada_en IS NULL', [sello($ahora), $orden, $id]);
            }
            $texto = "hora={$ahora->getTimestamp()}\nemergencia={$equipo['emergencia']}\nlista=" . self::versionLista($ahora) . "\n";
            foreach (filas('SELECT id FROM orden_equipo WHERE equipo_id = ? AND entregada_en IS NULL AND vence_en >= ? ORDER BY id LIMIT 5 FOR UPDATE', [$id, sello($ahora)]) as $o) {
                consultar('UPDATE orden_equipo SET entregada_en = ? WHERE id = ?', [sello($ahora), $o['id']]);
                $texto .= "abrir={$o['id']}\n";
            }
            return $texto;
        });
    }

    private static function acceso(array $equipo, array $datos, DateTimeImmutable $ahora): string
    {
        [$clave, $huella] = self::leerEvento($datos);
        $previo = self::repetido((int)$equipo['id'], $clave);
        if (!$previo) {
            $previo = Accesos::decidirTarjeta($huella, $ahora);
            Accesos::registrar((int)$equipo['id'], $clave, 'ENTRADA', $previo, $ahora, $ahora);
        }
        return 'abre=' . ($previo['resultado'] === 'PERMITIDO' ? 1 : 0) . "\nregla={$previo['regla']}\n";
    }

    /** Lo que la placa decidió sola. Se vuelve a evaluar para detectar entradas que ya no correspondían. */
    private static function pendiente(array $equipo, array $datos, DateTimeImmutable $ahora): string
    {
        $boton = ($datos['tipo'] ?? '') === 'boton';
        [$clave, $huella] = self::leerEvento($datos, $boton);
        if (!self::repetido((int)$equipo['id'], $clave)) {
            $ocurrido = $ahora->setTimestamp((int)($datos['hora'] ?? 0));
            if ($ocurrido > $ahora || $ocurrido < $ahora->modify('-7 days')) {
                $ocurrido = $ahora;
            }
            if ($boton) {
                $d = Accesos::decision('SALIDA_LIBRE', ['medio' => 'BOTON']);
            } else {
                $d = Accesos::decidirTarjeta($huella, $ocurrido);
                $abrio = ($datos['abrio'] ?? '0') === '1';
                if ($abrio && $d['resultado'] === 'RECHAZADO') {
                    $d = ['regla' => 'LISTA_DESACTUALIZADA', 'resultado' => 'PERMITIDO'] + $d;
                } elseif (!$abrio && $d['resultado'] === 'PERMITIDO') {
                    $d = ['regla' => 'SIN_CONEXION', 'resultado' => 'RECHAZADO'] + $d;
                }
            }
            $d['sin_conexion'] = (int)(($datos['sin_conexion'] ?? '1') === '1');
            Accesos::registrar((int)$equipo['id'], $clave, $boton ? 'SALIDA' : 'ENTRADA', $d, $ocurrido, $ahora);
        }
        return "recibido=$clave\n";
    }

    private static function leerEvento(array $datos, bool $sinTarjeta = false): array
    {
        $clave = $datos['evento'] ?? '';
        $huella = $datos['huella'] ?? '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9]{1,10}$/', $clave) || (!$sinTarjeta && !preg_match('/^[0-9a-f]{64}$/', $huella))) {
            throw new Aviso('Evento mal formado.');
        }
        return [$clave, $huella];
    }

    private static function repetido(int $equipoId, string $clave): ?array
    {
        return fila('SELECT resultado, regla FROM evento_acceso WHERE equipo_id = ? AND clave_evento = ?', [$equipoId, $clave]);
    }

    /** Residentes que la placa puede reconocer sin internet, cada uno con su propio vencimiento. */
    private static function permitidos(DateTimeImmutable $ahora): array
    {
        $lineas = [];
        foreach (filas('SELECT c.huella, c.persona_id, c.vence FROM credencial c JOIN persona p ON p.id = c.persona_id
                        WHERE c.activa = 1 AND p.activa = 1 AND (c.vence IS NULL OR c.vence >= ?) ORDER BY c.id LIMIT ' . self::MAX_LISTA, [$ahora->format('Y-m-d')]) as $c) {
            $fechas = [];
            foreach (Vinculos::vigentes((int)$c['persona_id'], $ahora) as $v) {
                $fechas[] = $v['hasta'] ?? '9999-12-31';
            }
            if ($fechas) {
                $hasta = min(max($fechas), $c['vence'] ?? '9999-12-31');
                $fin = $hasta === '9999-12-31' ? 0 : (new DateTimeImmutable("$hasta 23:59:59"))->getTimestamp();
                $lineas[] = substr($c['huella'], 0, 32) . ",$fin";
            }
        }
        return $lineas;
    }

    private static function versionLista(DateTimeImmutable $ahora): string
    {
        return substr(hash('sha256', implode("\n", self::permitidos($ahora))), 0, 16);
    }

    private static function lista(DateTimeImmutable $ahora): string
    {
        $permitidos = self::permitidos($ahora);
        $texto = 'version=' . substr(hash('sha256', implode("\n", $permitidos)), 0, 16) . "\nvence={$ahora->modify('+' . self::HORAS_LISTA . ' hours')->getTimestamp()}\n";
        foreach ($permitidos as $linea) {
            $texto .= "t=$linea\n";
        }
        return $texto;
    }
}
