<?php
declare(strict_types=1);

/** Preguntas sobre los accesos, respondidas con SQL. Respeta los permisos de quien consulta. */
final class Analisis
{
    public static function resumen(Actor $actor, DateTimeImmutable $ahora, int $dias = 90, string $unidad = '', string $medio = ''): array
    {
        $dias = max(7, min(90, $dias));
        $desde = $ahora->modify("-$dias days")->format('Y-m-d 00:00:00');
        $hoy = $ahora->format('Y-m-d 00:00:00');
        [$permiso, $datos] = Vinculos::filtroEventos($actor, $ahora);
        $donde = "$permiso AND e.ocurrido_en >= :desde AND e.ocurrido_en < :hoy AND e.sentido = 'ENTRADA'";
        $datos += ['desde' => $desde, 'hoy' => $hoy];
        if ($unidad !== '') {
            $donde .= ' AND u.codigo = :unidad';
            $datos['unidad'] = $unidad;
        }
        if ($medio !== '') {
            $donde .= ' AND e.medio = :medio';
            $datos['medio'] = $medio;
        }
        $de = "FROM evento_acceso e LEFT JOIN unidad u ON u.id = e.unidad_id WHERE $donde";
        $si = "e.resultado = 'PERMITIDO'";

        $calor = array_fill(0, 7, array_fill(0, 24, 0));
        foreach (filas("SELECT WEEKDAY(e.ocurrido_en) AS dia, HOUR(e.ocurrido_en) AS hora, COUNT(*) AS n $de AND $si GROUP BY dia, hora", $datos) as $f) {
            $calor[$f['dia']][$f['hora']] = (int)$f['n'];
        }
        $horas = array_map(fn($h) => array_sum(array_column($calor, $h)), range(0, 23));
        $punta = 0;
        for ($h = 1; $h <= 21; $h++) {
            if (array_sum(array_slice($horas, $h, 3)) > array_sum(array_slice($horas, $punta, 3))) {
                $punta = $h;
            }
        }
        $par = fn(string $sql) => array_map('intval', consultar($sql, $datos)->fetchAll(PDO::FETCH_KEY_PAIR));
        $total = array_sum($horas);
        $r = [
            'dias' => $dias, 'desde' => $desde, 'calor' => $calor, 'entradas' => $total,
            'punta' => $punta, 'punta_porcentaje' => $total ? (int)round(array_sum(array_slice($horas, $punta, 3)) / $total * 100) : 0,
            'por_unidad' => $par("SELECT u.codigo, COUNT(*) $de AND $si AND u.id IS NOT NULL GROUP BY u.codigo ORDER BY u.codigo"),
            'por_medio' => $par("SELECT e.medio, COUNT(*) $de AND $si GROUP BY e.medio ORDER BY COUNT(*) DESC"),
            'rechazos' => $par("SELECT e.regla, COUNT(*) $de AND e.resultado = 'RECHAZADO' GROUP BY e.regla ORDER BY COUNT(*) DESC"),
        ];
        if ($actor->esAdministracion()) {
            $filtroU = $unidad !== '' ? 'AND u.codigo = :unidad' : '';
            $datosU = ['desde' => $desde, 'hoy' => $hoy] + ($unidad !== '' ? ['unidad' => $unidad] : []);
            $r['minutos_visita'] = (int)round((float)valor("SELECT AVG(TIMESTAMPDIFF(MINUTE, s.entrada_en, s.salida_en)) FROM estadia s JOIN unidad u ON u.id = s.unidad_id
                WHERE s.entrada_en >= :desde AND s.entrada_en < :hoy AND s.salida_en IS NOT NULL $filtroU", $datosU));
            $r['minutos_sin_conexion'] = (int)valor('SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE, desde, hasta)), 0) FROM corte_equipo WHERE desde >= ? AND desde < ?', [$desde, $hoy]);
        }
        return $r;
    }

    /** Totales por día, hora, unidad y medio. Sin nombres ni patentes. */
    public static function csv(Actor $actor, DateTimeImmutable $ahora): iterable
    {
        $actor->exigir('ADMINISTRACION');
        yield ['fecha', 'hora', 'unidad', 'medio', 'resultado', 'regla', 'cantidad'];
        foreach (consultar("SELECT DATE(e.ocurrido_en), HOUR(e.ocurrido_en), COALESCE(u.codigo, ''), e.medio, e.resultado, e.regla, COUNT(*) FROM evento_acceso e
                            LEFT JOIN unidad u ON u.id = e.unidad_id WHERE e.sentido = 'ENTRADA' AND e.ocurrido_en >= ? GROUP BY 1, 2, 3, 4, 5, 6 ORDER BY 1, 2, 3",
            [$ahora->modify('-90 days')->format('Y-m-d 00:00:00')])->getIterator() as $f) {
            yield array_values($f);
        }
    }
}
