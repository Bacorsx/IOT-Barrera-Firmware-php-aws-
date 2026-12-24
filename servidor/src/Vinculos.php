<?php
declare(strict_types=1);

/** Relación entre personas y unidades. De aquí salen todos los permisos de la comunidad. */
final class Vinculos
{
    private const OCUPACION_VIGENTE = 'o.desde <= :hoy AND (o.hasta IS NULL OR o.hasta >= :hoy2) AND o.revocada_en IS NULL';

    /**
     * Unidades a las que la persona puede entrar en una fecha. Quien vive ahí va primero.
     * El dueño de una unidad arrendada no aparece: solo su arrendatario entra con credencial.
     */
    public static function vigentes(int $personaId, DateTimeImmutable $ahora): array
    {
        $hoy = $ahora->format('Y-m-d');
        $ocupa = filas('SELECT o.unidad_id, u.codigo, o.tipo, o.responsable, o.hasta, o.autorizada_por FROM ocupacion o
                        JOIN unidad u ON u.id = o.unidad_id AND u.activa = 1
                        WHERE o.persona_id = :p AND ' . self::OCUPACION_VIGENTE . ' ORDER BY o.id', ['p' => $personaId, 'hoy' => $hoy, 'hoy2' => $hoy]);
        $lista = [];
        foreach ($ocupa as $f) {
            $lista[$f['unidad_id']] ??= $f;
        }
        foreach (self::propiedades($personaId, $ahora) as $f) {
            if (!$f['arrendada']) {
                $lista[$f['unidad_id']] ??= ['unidad_id' => $f['unidad_id'], 'codigo' => $f['codigo'], 'tipo' => 'DUENO', 'responsable' => 1, 'hasta' => null, 'autorizada_por' => $f['registrada_por']];
            }
        }
        return array_values($lista);
    }

    public static function propiedades(int $personaId, DateTimeImmutable $ahora): array
    {
        $hoy = $ahora->format('Y-m-d');
        return filas("SELECT p.unidad_id, u.codigo, p.porcentaje, p.registrada_por,
                        EXISTS(SELECT 1 FROM ocupacion o WHERE o.unidad_id = p.unidad_id AND o.tipo = 'ARRIENDO' AND " . self::OCUPACION_VIGENTE . ") AS arrendada
                      FROM propiedad p JOIN unidad u ON u.id = p.unidad_id AND u.activa = 1
                      WHERE p.persona_id = :p AND p.desde <= :hoy3 AND (p.hasta IS NULL OR p.hasta >= :hoy4) ORDER BY u.codigo",
            ['p' => $personaId, 'hoy' => $hoy, 'hoy2' => $hoy, 'hoy3' => $hoy, 'hoy4' => $hoy]);
    }

    /** Vínculo que permite invitar: responsable de la vivienda, o dueño si no está arrendada. */
    public static function paraInvitar(int $personaId, int $unidadId, DateTimeImmutable $ahora): ?array
    {
        foreach (self::vigentes($personaId, $ahora) as $v) {
            if ((int)$v['unidad_id'] === $unidadId && $v['responsable']) {
                return $v;
            }
        }
        return null;
    }

    public static function esDueno(int $personaId, int $unidadId, DateTimeImmutable $ahora): bool
    {
        return in_array($unidadId, array_map('intval', array_column(self::propiedades($personaId, $ahora), 'unidad_id')), true);
    }

    /**
     * Condición SQL con los eventos (alias e) que el actor puede ver en detalle.
     * Cada persona ve solo el período en que tuvo derecho: quien arrienda no ve al anterior,
     * y el dueño no ve lo que pasó mientras la unidad estuvo arrendada.
     */
    public static function filtroEventos(Actor $actor, DateTimeImmutable $ahora): array
    {
        if ($actor->esAdministracion()) {
            return ['1 = 1', []];
        }
        if ($actor->esConserjeria()) {
            return ['e.ocurrido_en >= :fe_hoy', ['fe_hoy' => $ahora->format('Y-m-d 00:00:00')]];
        }
        $cubre = fn(string $t) => "$t.desde <= DATE(e.ocurrido_en) AND ($t.hasta IS NULL OR $t.hasta >= DATE(e.ocurrido_en))";
        $sql = "(e.persona_id = :fe_p1
            OR e.pase_id IN (SELECT pv.id FROM pase_visita pv WHERE pv.autorizado_por = :fe_p2)
            OR EXISTS(SELECT 1 FROM ocupacion o WHERE o.persona_id = :fe_p3 AND o.unidad_id = e.unidad_id AND o.responsable = 1
                      AND {$cubre('o')} AND (o.revocada_en IS NULL OR o.revocada_en >= e.ocurrido_en))
            OR (EXISTS(SELECT 1 FROM propiedad pr WHERE pr.persona_id = :fe_p4 AND pr.unidad_id = e.unidad_id AND {$cubre('pr')})
                AND NOT EXISTS(SELECT 1 FROM ocupacion a WHERE a.unidad_id = e.unidad_id AND a.tipo = 'ARRIENDO'
                               AND {$cubre('a')} AND (a.revocada_en IS NULL OR a.revocada_en >= e.ocurrido_en))))";
        return [$sql, ['fe_p1' => $actor->personaId, 'fe_p2' => $actor->personaId, 'fe_p3' => $actor->personaId, 'fe_p4' => $actor->personaId]];
    }
}
