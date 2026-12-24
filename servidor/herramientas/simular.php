<?php
declare(strict_types=1);

/**
 * Crea un condominio ficticio y 90 días de movimiento.
 * No inventa resultados: cada paso se decide con las mismas reglas que usa la barrera.
 */
final class Simulacion
{
    private const DIAS = 90;
    private const UNIDADES = ['A-11', 'A-12', 'A-21', 'A-22', 'B-11', 'B-12', 'B-21', 'B-22', 'C-11', 'C-12', 'C-21', 'C-22'];
    private const VISITAS = ['Pedro Lagos', 'Ana Torres', 'Jorge Silva', 'Paula Muñoz', 'Reparto de agua', 'Técnico de gas', 'Carla Peña', 'Iván Castro', 'Mudanzas Sur', 'Rosa Araya'];

    private array $personas = [];
    private array $huellas = [];
    private array $tarjetas = [];
    private array $unidades = [];
    private array $cuentas = [];
    private array $cortes = [];
    private int $equipo;
    private DateTimeImmutable $inicio;

    public function __construct(private readonly DateTimeImmutable $ahora)
    {
        $this->inicio = $ahora->modify('-' . self::DIAS . ' days')->setTime(0, 0);
        mt_srand(2026);
    }

    public function correr(string $clave): array
    {
        $this->crearCondominio(password_hash($clave, PASSWORD_DEFAULT));
        $this->crearCortes();
        for ($dia = $this->inicio; $dia <= $this->ahora; $dia = $dia->modify('+1 day')) {
            $this->simularDia($dia);
        }
        $this->dejarPendientes();
        $this->auditar();
        return ['eventos' => (int)valor('SELECT COUNT(*) FROM evento_acceso'), 'cuentas' => $this->cuentas, 'tarjetas' => $this->tarjetas];
    }

    private function crearCondominio(string $hash): void
    {
        $gente = [
            'raul' => ['Raúl', 'Morales', 'ADMINISTRACION'], 'elena' => ['Elena', 'Fuentes', 'CONSERJERIA'],
            'marta' => ['Marta', 'Rojas', 'COMUNIDAD'], 'diego' => ['Diego', 'Rojas', 'COMUNIDAD'], 'camila' => ['Camila', 'Soto', 'COMUNIDAD'],
            'luis' => ['Luis', 'Pino', 'COMUNIDAD'], 'andres' => ['Andrés', 'Vega', 'COMUNIDAD'], 'sofia' => ['Sofía', 'Herrera', 'COMUNIDAD'],
            'tomas' => ['Tomás', 'Reyes', 'COMUNIDAD'], 'julia' => ['Julia', 'Campos', ''], 'pablo' => ['Pablo', 'Núñez', 'COMUNIDAD'],
            'laura' => ['Laura', 'Vidal', ''], 'hugo' => ['Hugo', 'Salas', ''], 'ines' => ['Inés', 'Bravo', 'COMUNIDAD'], 'oscar' => ['Óscar', 'Leiva', ''],
            'nora' => ['Nora', 'Pizarro', 'COMUNIDAD'], 'felipe' => ['Felipe', 'Arce', ''], 'emilia' => ['Emilia', 'Cortés', ''],
        ];
        $antes = $this->inicio->modify('-1 year');
        foreach ($gente as $k => [$nombre, $apellido, $rol]) {
            $id = $this->personas[$k] = insertar('persona', ['nombre' => $nombre, 'apellido' => $apellido, 'creada_en' => sello($antes)]);
            if ($rol !== '') {
                insertar('cuenta', ['persona_id' => $id, 'correo' => "$k@ejemplo.cl", 'clave_hash' => $hash, 'rol' => $rol]);
                $this->cuentas[] = "$k@ejemplo.cl  $nombre $apellido, " . mb_strtolower($rol);
            }
            if (!in_array($k, ['raul', 'elena'], true)) {
                $numero = sprintf('D0%06X', mt_rand(0, 0xFFFFFF));
                $this->tarjetas["$nombre $apellido"] = $numero;
                $this->huellas[$k] = Accesos::huella($numero);
                insertar('credencial', ['persona_id' => $id, 'tipo' => $id % 3 ? 'TARJETA' : 'LLAVERO', 'huella' => $this->huellas[$k], 'activa' => (int)($k !== 'felipe'), 'creada_en' => sello($antes)]);
            }
        }
        foreach (self::UNIDADES as $codigo) {
            $this->unidades[$codigo] = insertar('unidad', ['codigo' => $codigo, 'torre' => $codigo[0]]);
        }
        $this->equipo = insertar('equipo', ['codigo' => 'acceso-principal', 'nombre' => 'Acceso principal', 'ultima_senal' => sello($this->ahora), 'firmware' => 'simulada']);

        // Unidad => dueños con su porcentaje. Marta y Luis tienen más de una; A-12 y C-12 son compartidas.
        $duenos = ['A-11' => ['sofia' => 100], 'A-12' => ['marta' => 50, 'diego' => 50], 'A-21' => ['tomas' => 100], 'A-22' => ['pablo' => 100], 'B-11' => ['ines' => 100], 'B-12' => ['luis' => 100],
            'B-21' => ['marta' => 100], 'B-22' => ['nora' => 100], 'C-11' => ['luis' => 100], 'C-12' => ['sofia' => 60, 'tomas' => 40], 'C-21' => ['nora' => 100], 'C-22' => ['ines' => 100]];
        foreach ($duenos as $codigo => $partes) {
            foreach ($partes as $k => $porcentaje) {
                insertar('propiedad', ['persona_id' => $this->personas[$k], 'unidad_id' => $this->unidades[$codigo], 'porcentaje' => $porcentaje, 'desde' => $antes->format('Y-m-d'), 'registrada_por' => $this->personas['raul']]);
            }
        }
        $vive = [['marta', 'A-12'], ['diego', 'A-12'], ['sofia', 'A-11'], ['tomas', 'A-21'], ['julia', 'A-21', 0], ['pablo', 'A-22'], ['laura', 'A-22', 0], ['ines', 'B-11'], ['luis', 'B-12'], ['nora', 'B-22'], ['felipe', 'B-22', 0]];
        foreach ($vive as $v) {
            $this->ocupar($v[0], $v[1], 'RESIDENTE', $v[2] ?? 1, $antes, null, 'raul');
        }
        $this->ocupar('camila', 'B-21', 'ARRIENDO', 1, $antes->modify('+3 months'), $this->ahora->modify('+97 days'), 'marta');
        $this->ocupar('andres', 'C-11', 'ARRIENDO', 1, $antes, $this->ahora->modify('-4 days'), 'luis');
        $this->ocupar('hugo', 'C-21', 'ARRIENDO', 1, $antes, $this->ahora->modify('+200 days'), 'nora');
        $this->ocupar('oscar', 'C-22', 'ARRIENDO', 1, $this->inicio->modify('+20 days'), $this->ahora->modify('+250 days'), 'ines');
        $this->ocupar('emilia', 'C-22', 'RESIDENTE', 0, $this->inicio->modify('+20 days'), $this->ahora->modify('+250 days'), 'oscar');
    }

    private function ocupar(string $quien, string $unidad, string $tipo, int $responsable, DateTimeImmutable $desde, ?DateTimeImmutable $hasta, string $autoriza): void
    {
        insertar('ocupacion', ['persona_id' => $this->personas[$quien], 'unidad_id' => $this->unidades[$unidad], 'tipo' => $tipo, 'responsable' => $responsable,
            'desde' => $desde->format('Y-m-d'), 'hasta' => $hasta?->format('Y-m-d'), 'autorizada_por' => $this->personas[$autoriza]]);
    }

    private function crearCortes(): void
    {
        foreach ([[12, '19:10', 35], [37, '03:20', 140], [58, '08:05', 18], [81, '18:40', 52]] as [$dia, $hora, $minutos]) {
            $desde = $this->inicio->modify("+$dia days $hora");
            $this->cortes[] = [$desde, $hasta = $desde->modify("+$minutos minutes")];
            insertar('corte_equipo', ['equipo_id' => $this->equipo, 'desde' => sello($desde), 'hasta' => sello($hasta)]);
        }
    }

    private function corte(DateTimeImmutable $hora): ?DateTimeImmutable
    {
        foreach ($this->cortes as [$desde, $hasta]) {
            if ($hora >= $desde && $hora < $hasta) {
                return $hasta;
            }
        }
        return null;
    }

    private function simularDia(DateTimeImmutable $dia): void
    {
        $laboral = (int)$dia->format('N') <= 5;
        $pasos = [];
        $poner = function (int $minuto, callable $tarea) use (&$pasos, $dia) {
            $hora = $dia->modify('+' . max(0, min(1439, $minuto)) . ' minutes')->modify('+' . mt_rand(0, 59) . ' seconds');
            if ($hora <= $this->ahora) {
                $pasos[] = [$hora, $tarea];
            }
        };
        foreach ($this->huellas as $k => $huella) {
            // El arrendatario anterior lo intenta una vez más después del término.
            $termino = $k === 'andres' && $dia > $this->ahora->modify('-4 days');
            $viajes = $termino ? (int)($dia->format('Y-m-d') === $this->ahora->modify('-2 days')->format('Y-m-d'))
                : ($k === 'felipe' ? (int)(mt_rand(1, 100) <= 4) : ($laboral ? 1 + (int)(mt_rand(1, 100) <= 35) : mt_rand(0, 2)));
            if ($k === 'oscar' || $k === 'emilia') {
                $viajes = $dia < $this->inicio->modify('+20 days') ? 0 : $viajes;
            }
            for ($i = 0; $i < $viajes; $i++) {
                $vuelta = $laboral && $i === 0 ? $this->cerca(18 * 60 + 35, 55) : mt_rand(10 * 60, 22 * 60 + 30);
                $poner($laboral && $i === 0 ? $this->cerca(7 * 60 + 40, 35) : $vuelta - mt_rand(30, 200), fn($h) => $this->boton($h));
                $poner($vuelta, fn($h) => mt_rand(1, 100) <= 18 ? $this->app($k, $h) : $this->tarjeta($huella, $h));
            }
        }
        if (mt_rand(1, 100) <= 12) {
            $poner(mt_rand(9 * 60, 21 * 60), fn($h) => $this->tarjeta(Accesos::huella(sprintf('F0%06X', mt_rand(0, 0xFFFFFF))), $h));
        }
        for ($i = mt_rand(2, $laboral ? 6 : 9); $i > 0; $i--) {
            $llega = $laboral ? $this->cerca(16 * 60, 190) : $this->cerca(14 * 60, 170);
            $poner($llega, fn($h) => $this->visita($h));
        }
        if (mt_rand(1, 100) <= 25) {
            $poner(mt_rand(8 * 60, 20 * 60), fn($h) => $this->manual($h));
        }
        $orden = fn($a, $b) => $a[0] <=> $b[0];
        usort($pasos, $orden);
        while ($pasos) {
            [$hora, $tarea] = array_shift($pasos);
            $despues = $tarea($hora);
            if (is_array($despues) && $despues[0] <= $this->ahora) {
                $pasos[] = $despues;
                usort($pasos, $orden);
            }
        }
    }

    private function cerca(int $minuto, int $ancho): int
    {
        return $minuto + intdiv(mt_rand(-$ancho, $ancho) + mt_rand(-$ancho, $ancho), 2);
    }

    private function tarjeta(string $huella, DateTimeImmutable $hora): void
    {
        $vuelve = $this->corte($hora);
        $d = Accesos::decidirTarjeta($huella, $hora) + ['sin_conexion' => (int)($vuelve !== null)];
        Accesos::registrar($this->equipo, Accesos::claveServidor(), 'ENTRADA', $d, $hora, $vuelve ?? $hora);
    }

    private function app(string $quien, DateTimeImmutable $hora): void
    {
        // La app necesita conexión: durante un corte la persona usa su tarjeta.
        if ($this->corte($hora)) {
            $this->tarjeta($this->huellas[$quien], $hora);
            return;
        }
        Accesos::registrar($this->equipo, Accesos::claveServidor(), 'ENTRADA', Accesos::decidirPersona($this->personas[$quien], null, $hora, ['medio' => 'APP']), $hora, $hora);
    }

    private function boton(DateTimeImmutable $hora): void
    {
        $vuelve = $this->corte($hora);
        Accesos::registrar($this->equipo, Accesos::claveServidor(), 'SALIDA', Accesos::decision('SALIDA_LIBRE', ['medio' => 'BOTON', 'sin_conexion' => (int)($vuelve !== null)]), $hora, $vuelve ?? $hora);
    }

    private function visita(DateTimeImmutable $hora): ?array
    {
        $invita = [['marta', 'A-12'], ['diego', 'A-12'], ['camila', 'B-21'], ['camila', 'B-21'], ['camila', 'B-21'], ['andres', 'C-11'], ['sofia', 'A-11'], ['tomas', 'A-21'], ['pablo', 'A-22'], ['ines', 'B-11'], ['nora', 'B-22'], ['hugo', 'C-21'], ['oscar', 'C-22']];
        [$quien, $unidad] = $invita[array_rand($invita)];
        if ($this->corte($hora) || !Vinculos::paraInvitar($this->personas[$quien], $this->unidades[$unidad], $hora)) {
            return null;
        }
        $atrasada = mt_rand(1, 100) <= 5;
        $desde = $hora->modify('-' . mt_rand(5, 60) . ' minutes');
        $hasta = $atrasada ? $hora->modify('-2 minutes') : $hora->modify('+' . mt_rand(2, 5) . ' hours');
        $p = Pases::guardar($this->unidades[$unidad], $this->personas[$quien], null, self::VISITAS[array_rand(self::VISITAS)],
            mt_rand(0, 1) ? 'DEMO' . mt_rand(10, 99) : null, $desde, $hasta, 1, $hora->modify('-1 day'));
        $pase = fila('SELECT * FROM pase_visita WHERE id = ?', [$p['id']]);
        Pases::registrarEntrada($pase, $this->equipo, $this->personas['elena'], $hora, $regla);
        if ($regla !== 'PASE_VIGENTE') {
            return null;
        }
        $estadia = fila('SELECT s.*, ? AS autorizado_por FROM estadia s WHERE s.pase_id = ?', [$pase['autorizado_por'], $pase['id']]);
        return [$hora->modify('+' . mt_rand(15, 170) . ' minutes'), function ($h) use ($estadia) {
            Pases::registrarSalida($estadia, $this->equipo, $this->personas['elena'], $h);
        }];
    }

    private function manual(DateTimeImmutable $hora): void
    {
        if ($this->corte($hora)) {
            return;
        }
        $motivos = ['Retiro de basura', 'Ambulancia', 'Residente sin tarjeta', 'Mantención del portón'];
        Accesos::registrar($this->equipo, Accesos::claveServidor(), 'ENTRADA', Accesos::decision('APERTURA_MANUAL', ['medio' => 'CONSERJERIA', 'operador_id' => $this->personas['elena'], 'motivo' => $motivos[array_rand($motivos)]]), $hora, $hora);
    }

    /** Situaciones abiertas, para que el panel tenga algo que atender al instalarlo. */
    private function dejarPendientes(): void
    {
        $h = $this->ahora;
        $pase = fn($quien, $unidad, $nombre, $patente, $desde, $hasta) => Pases::guardar($this->unidades[$unidad], $this->personas[$quien], null, $nombre, $patente, $h->modify($desde), $h->modify($hasta), 1, $h->modify('-1 day'))['id'];
        foreach ([[$pase('camila', 'B-21', 'Pedro Lagos', 'DEMO24', '-5 hours', '-40 minutes'), '-5 hours'], [$pase('marta', 'A-12', 'Ana Torres', null, '-1 hour', '+3 hours'), '-50 minutes']] as [$id, $cuando]) {
            Pases::registrarEntrada(fila('SELECT * FROM pase_visita WHERE id = ?', [$id]), $this->equipo, $this->personas['elena'], $h->modify($cuando));
        }
        $pase('camila', 'B-21', 'Técnico de gas', 'DEMO71', '-30 minutes', '+4 hours');
        $pase('nora', 'B-22', 'Rosa Araya', null, '+1 hour', '+6 hours');
        $pase('andres', 'C-11', 'Mudanzas Sur', 'DEMO50', '-1 hour', '+5 hours');
    }

    private function auditar(): void
    {
        auditar($this->personas['raul'], 'TARJETA_DESACTIVADA', 'Tarjeta de Felipe Arce, informada como perdida', $this->inicio);
        auditar($this->personas['ines'], 'OCUPACION_CREADA', 'Arriendo de C-22 para Óscar Leiva', $this->inicio->modify('+18 days'));
        auditar($this->personas['raul'], 'CODIGO_CLAVE', 'Código de clave para nora@ejemplo.cl', $this->ahora->modify('-6 days'));
    }
}
