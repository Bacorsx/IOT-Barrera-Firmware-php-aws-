<?php
declare(strict_types=1);

/** Escapa todo texto antes de mostrarlo. */
function e(mixed $texto): string
{
    return htmlspecialchars((string)$texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

final class Vista
{
    public const MEDIOS = ['TARJETA' => 'Tarjeta', 'LLAVERO' => 'Llavero', 'APP' => 'App', 'PASE' => 'Pase de visita', 'CONSERJERIA' => 'Conserjería', 'BOTON' => 'Botón de salida', 'DESCONOCIDO' => 'Tarjeta desconocida'];

    public static function mostrar(string $vista, array $datos): void
    {
        extract($datos, EXTR_SKIP);
        $actor ??= null;
        ob_start();
        try {
            require dirname(__DIR__) . "/vistas/$vista.php";
            $contenido = ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        if (!empty($parcial)) {
            echo $contenido;
            return;
        }
        $titulo ??= 'Tranquera';
        require dirname(__DIR__) . '/vistas/_marco.php';
    }

    public static function csrf(Actor $actor): string
    {
        return '<input type="hidden" name="csrf" value="' . $actor->csrf() . '">';
    }

    /** Botón que envía un formulario de una sola acción. */
    public static function boton(Actor $actor, string $ruta, array $datos, string $texto, string $clase = '', string $confirmar = ''): string
    {
        $campos = '';
        foreach ($datos as $k => $v) {
            $campos .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
        }
        return '<form method="post" action="' . e($ruta) . '" class="uno"' . ($confirmar ? ' data-confirmar="' . e($confirmar) . '"' : '') . '>' . self::csrf($actor) . $campos . '<button class="' . e($clase) . '">' . e($texto) . '</button></form>';
    }

    public static function opciones(array $opciones, string $elegida = ''): string
    {
        $html = '';
        foreach ($opciones as $valor => $texto) {
            $html .= '<option value="' . e($valor) . '"' . ((string)$valor === $elegida ? ' selected' : '') . '>' . e($texto) . '</option>';
        }
        return $html;
    }

    public static function dia(?string $fecha): string
    {
        return $fecha ? (new DateTimeImmutable($fecha))->format('d-m-Y') : 'sin término';
    }

    public static function momento(string $fecha): string
    {
        return (new DateTimeImmutable($fecha))->format('d-m H:i');
    }

    public static function n(int|float $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    public static function plural(int $n, string $uno, string $varios): string
    {
        return $n === 1 ? $uno : $varios;
    }

    public static function barras(array $valores, array $nombres = []): string
    {
        if (!$valores) {
            return '<p class="suave">Sin registros en este período.</p>';
        }
        $max = max(1, ...array_values($valores));
        $html = '<table class="barras"><tbody>';
        foreach ($valores as $k => $v) {
            $html .= '<tr><th>' . e($nombres[$k] ?? $k) . '</th><td class="pista"><i style="width:' . round($v / $max * 100, 1) . '%"></i></td><td class="num">' . self::n($v) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    public static function eventos(array $eventos, bool $conDia): string
    {
        if (!$eventos) {
            return '<p class="suave">Todavía no hay accesos que mostrar.</p>';
        }
        $html = '<table class="apila"><thead><tr><th>Hora</th><th>Persona</th><th>Destino</th><th>Autorizó</th><th>Resultado</th></tr></thead><tbody>';
        foreach ($eventos as $ev) {
            $ok = $ev['resultado'] === 'PERMITIDO';
            $autorizo = $ev['autorizo'] ?? ($ev['operador'] ? "{$ev['operador']}, conserjería" : ($ev['sentido'] === 'SALIDA' ? 'No necesita' : 'Nadie'));
            $detalle = $ev['motivo'] ?? ($ok && $ev['regla'] !== 'LISTA_DESACTUALIZADA' ? '' : (Accesos::REGLAS[$ev['regla']] ?? $ev['regla']));
            $html .= '<tr><td data-l="Hora">' . e($conDia ? self::momento($ev['ocurrido_en']) : substr($ev['ocurrido_en'], 11, 5)) . '</td>'
                . '<td data-l="Persona"><b>' . e($ev['persona'] ?? 'Sin identificar') . '</b><small>' . e(($ev['sentido'] === 'ENTRADA' ? 'Entrada, ' : 'Salida, ') . mb_strtolower(self::MEDIOS[$ev['medio']])) . '</small></td>'
                . '<td data-l="Destino">' . e($ev['unidad'] ?? 'Sin dato') . '</td><td data-l="Autorizó">' . e($autorizo) . '</td>'
                . '<td data-l="Resultado"><span class="marca ' . ($ok ? '' : 'no') . '">' . ($ok ? 'Permitido' : 'Rechazado') . '</span>'
                . ($detalle ? '<small>' . e($detalle) . '</small>' : '') . ($ev['sin_conexion'] ? '<small>Decidido sin conexión</small>' : '') . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }
}
