-- Preguntas de análisis sobre los accesos. Todas leen datos sin nombrar personas.

-- 1. ¿A qué hora se concentran las entradas en días laborales?
SELECT HOUR(ocurrido_en) AS hora, COUNT(*) AS entradas,
       ROUND(100 * COUNT(*) / SUM(COUNT(*)) OVER (), 1) AS porcentaje
FROM evento_acceso
WHERE sentido = 'ENTRADA' AND resultado = 'PERMITIDO' AND WEEKDAY(ocurrido_en) < 5
GROUP BY hora ORDER BY hora;

-- 2. ¿Qué unidades reciben más visitas por semana y cómo cambian respecto de la anterior?
WITH semanal AS (
  SELECT u.codigo AS unidad, YEARWEEK(s.entrada_en, 3) AS semana, COUNT(*) AS visitas
  FROM estadia s JOIN unidad u ON u.id = s.unidad_id
  GROUP BY u.codigo, semana
)
SELECT unidad, semana, visitas,
       CAST(visitas AS SIGNED) - LAG(CAST(visitas AS SIGNED)) OVER (PARTITION BY unidad ORDER BY semana) AS cambio
FROM semanal ORDER BY unidad, semana;

-- 3. ¿Qué parte de los intentos se rechaza, y por qué?
SELECT regla, COUNT(*) AS rechazos,
       ROUND(100 * COUNT(*) / (SELECT COUNT(*) FROM evento_acceso WHERE sentido = 'ENTRADA'), 2) AS porcentaje_de_entradas
FROM evento_acceso
WHERE resultado = 'RECHAZADO'
GROUP BY regla ORDER BY rechazos DESC;

-- 4. ¿Cuánto dura una visita? Mediana y percentil 90, porque el promedio se mueve con pocos casos largos.
WITH duracion AS (
  SELECT TIMESTAMPDIFF(MINUTE, entrada_en, salida_en) AS minutos,
         ROW_NUMBER() OVER (ORDER BY TIMESTAMPDIFF(MINUTE, entrada_en, salida_en)) AS n,
         COUNT(*) OVER () AS total
  FROM estadia WHERE salida_en IS NOT NULL
)
SELECT MAX(CASE WHEN n = CEIL(total * 0.5) THEN minutos END) AS mediana,
       MAX(CASE WHEN n = CEIL(total * 0.9) THEN minutos END) AS percentil_90,
       MAX(total) AS visitas
FROM duracion;

-- 5. ¿Quién ocupa cada unidad hoy: su dueño o un arrendatario? Incluye cuántos dueños tiene.
SELECT u.codigo, COUNT(DISTINCT p.persona_id) AS duenos,
       MAX(CASE WHEN o.tipo = 'ARRIENDO' THEN o.hasta END) AS arrendada_hasta
FROM unidad u
LEFT JOIN propiedad p ON p.unidad_id = u.id AND p.desde <= CURDATE() AND (p.hasta IS NULL OR p.hasta >= CURDATE())
LEFT JOIN ocupacion o ON o.unidad_id = u.id AND o.revocada_en IS NULL AND o.desde <= CURDATE() AND (o.hasta IS NULL OR o.hasta >= CURDATE())
GROUP BY u.codigo ORDER BY u.codigo;

-- 6. ¿Cuánto estuvo sin conexión la barrera y cuántas personas entraron en ese tiempo?
SELECT c.desde, TIMESTAMPDIFF(MINUTE, c.desde, c.hasta) AS minutos,
       (SELECT COUNT(*) FROM evento_acceso e WHERE e.equipo_id = c.equipo_id AND e.sin_conexion = 1
          AND e.resultado = 'PERMITIDO' AND e.sentido = 'ENTRADA' AND e.ocurrido_en BETWEEN c.desde AND c.hasta) AS entradas_sin_conexion
FROM corte_equipo c ORDER BY c.desde;
