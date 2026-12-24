<?php
declare(strict_types=1);

/** Unidades, personas, arriendos y tarjetas. Todo cambio queda en auditoría. */
final class Gestion
{
    public static function unidades(Actor $actor, DateTimeImmutable $ahora): array
    {
        $hoy = $ahora->format('Y-m-d');
        $donde = '1 = 1';
        $datos = ['h1' => $hoy, 'h2' => $hoy, 'h3' => $hoy, 'h4' => $hoy];
        if ($actor->rol === 'COMUNIDAD') {
            $ids = array_unique(array_map('intval', [...array_column(Vinculos::vigentes($actor->personaId, $ahora), 'unidad_id'), ...array_column(Vinculos::propiedades($actor->personaId, $ahora), 'unidad_id')]));
            $donde = $ids ? 'u.id IN (' . implode(',', $ids) . ')' : '1 = 0';
        }
        return filas("SELECT u.id, u.codigo, u.torre,
              (SELECT GROUP_CONCAT(CONCAT(p.nombre, ' ', p.apellido) ORDER BY pr.id SEPARATOR ', ') FROM propiedad pr JOIN persona p ON p.id = pr.persona_id
               WHERE pr.unidad_id = u.id AND pr.desde <= :h1 AND (pr.hasta IS NULL OR pr.hasta >= :h2)) AS duenos,
              (SELECT GROUP_CONCAT(CONCAT(p.nombre, ' ', p.apellido) ORDER BY o.id SEPARATOR ', ') FROM ocupacion o JOIN persona p ON p.id = o.persona_id
               WHERE o.unidad_id = u.id AND o.revocada_en IS NULL AND o.desde <= :h3 AND (o.hasta IS NULL OR o.hasta >= :h4)) AS viven
              FROM unidad u WHERE $donde AND u.activa = 1 ORDER BY u.codigo", $datos);
    }

    /** Ficha de una unidad, recortada a lo que el actor puede saber. */
    public static function unidad(Actor $actor, int $id, DateTimeImmutable $ahora): array
    {
        $visibles = array_column(self::unidades($actor, $ahora), null, 'id');
        $u = $visibles[$id] ?? throw new Aviso('La unidad no existe.', 404);
        $actor->rol === 'CONSERJERIA' && throw new Aviso('Tu cuenta no tiene permiso para esto.', 403);
        $hoy = $ahora->format('Y-m-d');
        $dueno = Vinculos::esDueno($actor->personaId, $id, $ahora);
        $gestiona = $actor->esAdministracion() || $dueno;
        $arrendada = (bool)valor("SELECT EXISTS(SELECT 1 FROM ocupacion WHERE unidad_id = ? AND tipo = 'ARRIENDO' AND revocada_en IS NULL AND desde <= ? AND hasta >= ?)", [$id, $hoy, $hoy]);
        return [
            'id' => $id, 'codigo' => $u['codigo'], 'gestiona' => $gestiona, 'arrendada' => $arrendada,
            'duenos' => filas("SELECT pr.id, CONCAT(p.nombre, ' ', p.apellido) AS nombre, pr.porcentaje, pr.desde FROM propiedad pr JOIN persona p ON p.id = pr.persona_id
                               WHERE pr.unidad_id = ? AND pr.desde <= ? AND (pr.hasta IS NULL OR pr.hasta >= ?) ORDER BY pr.id", [$id, $hoy, $hoy]),
            // El dueño ve el contrato, pero no a quienes viven con quien arrienda.
            'ocupaciones' => filas("SELECT o.*, CONCAT(p.nombre, ' ', p.apellido) AS nombre, CONCAT(a.nombre, ' ', a.apellido) AS autorizo FROM ocupacion o
                               JOIN persona p ON p.id = o.persona_id JOIN persona a ON a.id = o.autorizada_por
                               WHERE o.unidad_id = ? AND o.revocada_en IS NULL AND (o.hasta IS NULL OR o.hasta >= ?)
                               " . ($dueno && $arrendada && !$actor->esAdministracion() ? "AND o.tipo = 'ARRIENDO'" : '') . ' ORDER BY o.id', [$id, $hoy]),
            'entradas_semana' => (int)valor("SELECT COUNT(*) FROM evento_acceso WHERE unidad_id = ? AND sentido = 'ENTRADA' AND resultado = 'PERMITIDO' AND ocurrido_en >= ?", [$id, sello($ahora->modify('-7 days'))]),
        ];
    }

    public static function crearPersona(Actor $actor, string $nombre, string $apellido, string $correo, string $rol, DateTimeImmutable $ahora): int
    {
        $actor->exigir('ADMINISTRACION');
        [$nombre, $apellido, $correo] = [trim($nombre), trim($apellido), mb_strtolower(trim($correo))];
        if ($nombre === '' || $apellido === '' || mb_strlen($nombre) > 60 || mb_strlen($apellido) > 60) {
            throw new Aviso('Escribe nombre y apellido.');
        }
        if ($correo !== '' && (!filter_var($correo, FILTER_VALIDATE_EMAIL) || strlen($correo) > 120)) {
            throw new Aviso('El correo no es válido.');
        }
        if (!in_array($rol, ['ADMINISTRACION', 'CONSERJERIA', 'COMUNIDAD'], true)) {
            throw new Aviso('Elige un perfil.');
        }
        if ($correo !== '' && valor('SELECT 1 FROM cuenta WHERE correo = ?', [$correo])) {
            throw new Aviso('Ese correo ya tiene una cuenta.', 409);
        }
        return transaccion(function () use ($actor, $nombre, $apellido, $correo, $rol, $ahora) {
            $id = insertar('persona', ['nombre' => $nombre, 'apellido' => $apellido, 'creada_en' => sello($ahora)]);
            if ($correo !== '') {
                insertar('cuenta', ['persona_id' => $id, 'correo' => $correo, 'rol' => $rol]);
            }
            auditar($actor->personaId, 'PERSONA_CREADA', "$nombre $apellido, perfil $rol", $ahora);
            return $id;
        });
    }

    /** Desactivar corta todo de una vez: tarjetas, app y sesiones abiertas. */
    public static function activarPersona(Actor $actor, int $id, bool $activa, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION');
        if ($id === $actor->personaId) {
            throw new Aviso('No puedes desactivarte a ti.');
        }
        transaccion(function () use ($actor, $id, $activa, $ahora) {
            if (consultar('UPDATE persona SET activa = ? WHERE id = ?', [(int)$activa, $id])->rowCount() === 0) {
                throw new Aviso('La persona no existe.', 404);
            }
            if (!$activa) {
                consultar('DELETE s FROM sesion s JOIN cuenta c ON c.id = s.cuenta_id WHERE c.persona_id = ?', [$id]);
            }
            auditar($actor->personaId, $activa ? 'PERSONA_ACTIVADA' : 'PERSONA_DESACTIVADA', "Persona $id", $ahora);
        });
    }

    /** Un dueño indica el correo de quien arrienda; así no puede recorrer la lista de personas. */
    public static function personaPorCorreo(string $correo): int
    {
        return (int)valor('SELECT c.persona_id FROM cuenta c JOIN persona p ON p.id = c.persona_id WHERE c.correo = ? AND p.activa = 1', [mb_strtolower(trim($correo))])
            ?: throw new Aviso('Ese correo no está registrado. Pide a administración que registre primero a la persona.');
    }

    public static function agregarOcupacion(Actor $actor, int $unidadId, int $personaId, string $tipo, string $desde, string $hasta, bool $responsable, DateTimeImmutable $ahora): void
    {
        $dueno = Vinculos::esDueno($actor->personaId, $unidadId, $ahora);
        if (!$actor->esAdministracion() && !$dueno) {
            throw new Aviso('La unidad no existe.', 404);
        }
        // La persona debe existir antes: la identidad la revisa administración.
        if (!valor('SELECT 1 FROM persona WHERE id = ? AND activa = 1', [$personaId]) || !valor('SELECT 1 FROM unidad WHERE id = ? AND activa = 1', [$unidadId])) {
            throw new Aviso('Elige una persona y una unidad activas.');
        }
        if (!in_array($tipo, ['RESIDENTE', 'ARRIENDO'], true)) {
            throw new Aviso('Elige residente o arriendo.');
        }
        $desde = leerFecha($desde)->format('Y-m-d');
        $hasta = $hasta === '' ? null : leerFecha($hasta)->format('Y-m-d');
        if ($tipo === 'ARRIENDO' && $hasta === null) {
            throw new Aviso('Un arriendo necesita fecha de término.');
        }
        if ($hasta !== null && $hasta < $desde) {
            throw new Aviso('La fecha de término es anterior al inicio.');
        }
        transaccion(function () use ($actor, $unidadId, $personaId, $tipo, $desde, $hasta, $responsable, $ahora) {
            fila('SELECT id FROM unidad WHERE id = ? FOR UPDATE', [$unidadId]);
            $choca = valor("SELECT 1 FROM ocupacion WHERE unidad_id = ? AND revocada_en IS NULL AND desde <= ? AND (hasta IS NULL OR hasta >= ?)
                            AND (persona_id = ? OR (tipo = 'ARRIENDO' AND ? = 'ARRIENDO' AND responsable = 1 AND ? = 1)) LIMIT 1",
                [$unidadId, $hasta ?? '9999-12-31', $desde, $personaId, $tipo, (int)$responsable]);
            if ($choca) {
                throw new Aviso('Esas fechas se cruzan con otro contrato o con la misma persona.', 409);
            }
            insertar('ocupacion', ['persona_id' => $personaId, 'unidad_id' => $unidadId, 'tipo' => $tipo, 'responsable' => (int)$responsable,
                'desde' => $desde, 'hasta' => $hasta, 'autorizada_por' => $actor->personaId]);
            auditar($actor->personaId, 'OCUPACION_CREADA', "Persona $personaId en unidad $unidadId, $tipo hasta " . ($hasta ?? 'sin término'), $ahora);
        });
    }

    /** Solo administración corta un arriendo antes de tiempo: un dueño no puede dejar afuera a quien arrienda. */
    public static function terminarOcupacion(Actor $actor, int $id, DateTimeImmutable $ahora): void
    {
        $o = fila('SELECT * FROM ocupacion WHERE id = ? AND revocada_en IS NULL', [$id]) ?? throw new Aviso('El registro no existe.', 404);
        $dueno = Vinculos::esDueno($actor->personaId, (int)$o['unidad_id'], $ahora);
        if (!$actor->esAdministracion() && !($dueno && $o['tipo'] === 'RESIDENTE' && Vinculos::paraInvitar($actor->personaId, (int)$o['unidad_id'], $ahora))) {
            throw new Aviso('Solo administración puede terminar este registro.', 403);
        }
        transaccion(function () use ($actor, $id, $ahora) {
            consultar('UPDATE ocupacion SET revocada_en = ? WHERE id = ?', [sello($ahora), $id]);
            auditar($actor->personaId, 'OCUPACION_TERMINADA', "Registro $id", $ahora);
        });
    }

    public static function agregarDueno(Actor $actor, int $unidadId, int $personaId, float $porcentaje, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION');
        transaccion(function () use ($actor, $unidadId, $personaId, $porcentaje, $ahora) {
            fila('SELECT id FROM unidad WHERE id = ? FOR UPDATE', [$unidadId]) ?? throw new Aviso('La unidad no existe.', 404);
            valor('SELECT 1 FROM persona WHERE id = ? AND activa = 1', [$personaId]) ?: throw new Aviso('Elige una persona activa.');
            $hoy = $ahora->format('Y-m-d');
            $actuales = filas('SELECT persona_id, porcentaje FROM propiedad WHERE unidad_id = ? AND (hasta IS NULL OR hasta >= ?)', [$unidadId, $hoy]);
            if (in_array($personaId, array_map('intval', array_column($actuales, 'persona_id')), true)) {
                throw new Aviso('Esa persona ya es dueña de la unidad.', 409);
            }
            if ($porcentaje <= 0 || round(array_sum(array_column($actuales, 'porcentaje')) + $porcentaje, 2) > 100) {
                throw new Aviso('La suma de los porcentajes no puede pasar de 100.');
            }
            insertar('propiedad', ['persona_id' => $personaId, 'unidad_id' => $unidadId, 'porcentaje' => $porcentaje, 'desde' => $hoy, 'registrada_por' => $actor->personaId]);
            auditar($actor->personaId, 'DUENO_AGREGADO', "Persona $personaId en unidad $unidadId con $porcentaje %", $ahora);
        });
    }

    /** Deja de ser dueño desde hoy; el registro se conserva con su fecha de término. */
    public static function quitarDueno(Actor $actor, int $propiedadId, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION');
        transaccion(function () use ($actor, $propiedadId, $ahora) {
            $p = fila('SELECT * FROM propiedad WHERE id = ? AND hasta IS NULL', [$propiedadId]) ?? throw new Aviso('El registro no existe.', 404);
            $ayer = $ahora->modify('-1 day')->format('Y-m-d');
            $p['desde'] > $ayer
                ? consultar('DELETE FROM propiedad WHERE id = ?', [$propiedadId])
                : consultar('UPDATE propiedad SET hasta = ? WHERE id = ?', [$ayer, $propiedadId]);
            auditar($actor->personaId, 'DUENO_QUITADO', "Persona {$p['persona_id']} de unidad {$p['unidad_id']}", $ahora);
        });
    }

    /** Registra una tarjeta por su número, o desde un rechazo reciente sin copiar el número. */
    public static function registrarTarjeta(Actor $actor, int $personaId, string $tipo, string $numero, int $eventoId, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION');
        if (!in_array($tipo, ['TARJETA', 'LLAVERO'], true)) {
            throw new Aviso('Elige tarjeta o llavero.');
        }
        $huella = $eventoId > 0
            ? (string)valor("SELECT huella_desconocida FROM evento_acceso WHERE id = ? AND regla = 'CREDENCIAL_DESCONOCIDA'", [$eventoId])
            : Accesos::huella($numero);
        if ($huella === '' || !valor('SELECT 1 FROM persona WHERE id = ? AND activa = 1', [$personaId])) {
            throw new Aviso('Elige una persona activa y una tarjeta.');
        }
        if (valor('SELECT 1 FROM credencial WHERE huella = ?', [$huella])) {
            throw new Aviso('Esa tarjeta ya está registrada.', 409);
        }
        transaccion(function () use ($actor, $personaId, $tipo, $huella, $ahora) {
            $id = insertar('credencial', ['persona_id' => $personaId, 'tipo' => $tipo, 'huella' => $huella, 'creada_en' => sello($ahora)]);
            auditar($actor->personaId, 'TARJETA_REGISTRADA', "Tarjeta $id para persona $personaId", $ahora);
        });
    }

    public static function activarTarjeta(Actor $actor, int $id, bool $activa, DateTimeImmutable $ahora): void
    {
        $actor->exigir('ADMINISTRACION');
        transaccion(function () use ($actor, $id, $activa, $ahora) {
            if (consultar('UPDATE credencial SET activa = ? WHERE id = ?', [(int)$activa, $id])->rowCount() === 0) {
                throw new Aviso('La tarjeta no existe.', 404);
            }
            auditar($actor->personaId, $activa ? 'TARJETA_ACTIVADA' : 'TARJETA_DESACTIVADA', "Tarjeta $id", $ahora);
        });
    }

    /** Personas que la conserjería puede anotar como quien autoriza cada visita. */
    public static function responsables(DateTimeImmutable $ahora): array
    {
        $lista = [];
        foreach (filas('SELECT id, nombre, apellido FROM persona WHERE activa = 1 ORDER BY nombre, apellido') as $p) {
            foreach (Vinculos::vigentes((int)$p['id'], $ahora) as $v) {
                if ($v['responsable']) {
                    $lista[] = ['valor' => "{$v['unidad_id']}:{$p['id']}", 'texto' => "{$v['codigo']}, {$p['nombre']} {$p['apellido']}"];
                }
            }
        }
        usort($lista, fn($a, $b) => strcmp($a['texto'], $b['texto']));
        return $lista;
    }

    /**
     * Retención: a los 90 días el detalle pasa a totales sin personas, y a los 30 días
     * de terminado un pase se borran el nombre y la patente de la visita.
     */
    public static function purgar(DateTimeImmutable $ahora, int $diasDetalle = 90, int $diasVisita = 30): array
    {
        return transaccion(function () use ($ahora, $diasDetalle, $diasVisita) {
            $corte = $ahora->modify("-$diasDetalle days")->format('Y-m-d 00:00:00');
            consultar("INSERT INTO acceso_diario (fecha, hora, unidad, medio, sentido, resultado, regla, cantidad)
                       SELECT DATE(e.ocurrido_en), HOUR(e.ocurrido_en), COALESCE(u.codigo, ''), e.medio, e.sentido, e.resultado, e.regla, COUNT(*)
                       FROM evento_acceso e LEFT JOIN unidad u ON u.id = e.unidad_id WHERE e.ocurrido_en < ?
                       GROUP BY DATE(e.ocurrido_en), HOUR(e.ocurrido_en), COALESCE(u.codigo, ''), e.medio, e.sentido, e.resultado, e.regla
                       ON DUPLICATE KEY UPDATE cantidad = cantidad + VALUES(cantidad)", [$corte]);
            $eventos = consultar('DELETE FROM evento_acceso WHERE ocurrido_en < ?', [$corte])->rowCount();
            $visitas = consultar("UPDATE pase_visita p SET p.nombre = 'Visita', p.patente = NULL, p.anonimizado_en = ? WHERE p.hasta < ? AND p.anonimizado_en IS NULL
                                  AND NOT EXISTS (SELECT 1 FROM estadia s WHERE s.pase_id = p.id AND (s.salida_en IS NULL OR s.salida_en >= ?))",
                [sello($ahora), sello($ahora->modify("-$diasVisita days")), sello($ahora->modify("-$diasVisita days"))])->rowCount();
            consultar('DELETE FROM sesion WHERE vence_en < ?', [sello($ahora)]);
            consultar('DELETE FROM intento_fallido WHERE en < ?', [sello($ahora->modify('-1 day'))]);
            consultar('DELETE FROM auditoria WHERE en < ?', [sello($ahora->modify('-1 year'))]);
            return ['eventos' => $eventos, 'visitas' => $visitas];
        });
    }
}
