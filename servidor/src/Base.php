<?php
declare(strict_types=1);

/** Error que se puede mostrar a la persona. El código es el estado HTTP. */
final class Aviso extends RuntimeException
{
    public function __construct(string $mensaje, int $estado = 400)
    {
        parent::__construct($mensaje, $estado);
    }
}

function config(string $llave): string
{
    static $valores = null;
    if ($valores === null) {
        $ruta = dirname(__DIR__) . '/config.local.php';
        $valores = is_file($ruta) ? require $ruta : [];
    }
    $entorno = getenv("TRANQUERA_$llave");
    return (string)($entorno !== false ? $entorno : ($valores[$llave] ?? ''));
}

/** Clave secreta de 64 caracteres. Sin ella el sistema no parte: no hay valor por defecto. */
function secreto(string $llave): string
{
    $valor = config($llave);
    if (!preg_match('/^[0-9a-f]{64}$/', $valor)) {
        throw new RuntimeException("Falta $llave en config.local.php (64 caracteres hexadecimales).");
    }
    return $valor;
}

function bd(): PDO
{
    static $pdo = null;
    return $pdo ??= new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', config('BD_HOST') ?: '127.0.0.1', (int)(config('BD_PUERTO') ?: 3306), config('BD_NOMBRE') ?: 'tranquera'),
        config('BD_USUARIO'),
        config('BD_CLAVE'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_FOUND_ROWS => true,
        ]
    );
}

/** Toda consulta pasa por aquí, siempre con parámetros. */
function consultar(string $sql, array $datos = []): PDOStatement
{
    $st = bd()->prepare($sql);
    $st->execute($datos);
    return $st;
}

function filas(string $sql, array $datos = []): array
{
    return consultar($sql, $datos)->fetchAll();
}

function fila(string $sql, array $datos = []): ?array
{
    return consultar($sql, $datos)->fetch() ?: null;
}

function valor(string $sql, array $datos = []): mixed
{
    return consultar($sql, $datos)->fetchColumn();
}

function insertar(string $tabla, array $datos): int
{
    $campos = array_keys($datos);
    consultar("INSERT INTO $tabla (" . implode(', ', $campos) . ') VALUES (:' . implode(', :', $campos) . ')', $datos);
    return (int)bd()->lastInsertId();
}

function transaccion(callable $tarea): mixed
{
    if (bd()->inTransaction()) {
        return $tarea();
    }
    bd()->beginTransaction();
    try {
        $resultado = $tarea();
        bd()->commit();
        return $resultado;
    } catch (Throwable $e) {
        bd()->rollBack();
        throw $e;
    }
}

function sello(DateTimeImmutable $momento): string
{
    return $momento->format('Y-m-d H:i:s');
}

function auditar(?int $personaId, string $accion, string $detalle, DateTimeImmutable $ahora): void
{
    insertar('auditoria', ['persona_id' => $personaId, 'accion' => $accion, 'detalle' => mb_substr($detalle, 0, 200), 'en' => sello($ahora)]);
}

/** Lee una fecha escrita por una persona y rechaza las imposibles, como 31-02. */
function leerFecha(string $texto, string $formato = 'Y-m-d'): DateTimeImmutable
{
    $fecha = DateTimeImmutable::createFromFormat("!$formato", $texto);
    if (!$fecha || $fecha->format($formato) !== $texto) {
        throw new Aviso('Revisa la fecha: no es válida.');
    }
    return $fecha;
}
