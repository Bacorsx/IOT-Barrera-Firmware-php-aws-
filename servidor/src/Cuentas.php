<?php
declare(strict_types=1);

/** Quién está usando el sistema. El rol sale siempre de la base, nunca del teléfono. */
final class Actor
{
    public function __construct(
        public readonly int $cuentaId,
        public readonly int $personaId,
        public readonly string $nombre,
        public readonly string $rol,
        public readonly string $token,
    ) {
    }

    public function esAdministracion(): bool
    {
        return $this->rol === 'ADMINISTRACION';
    }

    public function esConserjeria(): bool
    {
        return $this->rol === 'CONSERJERIA';
    }

    public function exigir(string ...$roles): void
    {
        if (!in_array($this->rol, $roles, true)) {
            throw new Aviso('Tu cuenta no tiene permiso para esto.', 403);
        }
    }

    public function csrf(): string
    {
        return hash_hmac('sha256', 'csrf|' . $this->token, secreto('APP_CLAVE'));
    }
}

final class Cuentas
{
    private const MAX_FALLOS = 5;
    private const MAX_FALLOS_IP = 30; // una misma red puede tener a muchas personas
    private const VENTANA = '-15 minutes';

    public static function ingresar(string $correo, string $clave, string $canal, string $ip, DateTimeImmutable $ahora): string
    {
        $correo = mb_strtolower(trim($correo));
        $llaves = [self::llave("correo|$correo"), self::llave("ip|$ip")];
        self::frenar([$llaves[0]], $ahora);
        self::frenar([$llaves[1]], $ahora, self::MAX_FALLOS_IP);

        $cuenta = fila('SELECT c.*, p.activa AS persona_activa FROM cuenta c JOIN persona p ON p.id = c.persona_id WHERE c.correo = ?', [$correo]);
        // Se comprueba siempre un hash, para no revelar por el tiempo qué correos existen.
        $hash = $cuenta['clave_hash'] ?? '$2y$10$DFmVpFt/wB5uOdFIdKbAQeaZ0LUsPbzArJV7SHjCLVo1i1AUwIr0q';
        $vale = password_verify($clave, $hash);
        if (!$cuenta || !$vale || !$cuenta['clave_hash'] || !$cuenta['activa'] || !$cuenta['persona_activa']) {
            self::anotarFallo($llaves, $ahora);
            throw new Aviso('Correo o clave incorrectos.', 401);
        }
        consultar('DELETE FROM intento_fallido WHERE llave = ?', [$llaves[0]]);
        if (password_needs_rehash($cuenta['clave_hash'], PASSWORD_DEFAULT)) {
            consultar('UPDATE cuenta SET clave_hash = ? WHERE id = ?', [password_hash($clave, PASSWORD_DEFAULT), $cuenta['id']]);
        }
        $token = bin2hex(random_bytes(32));
        insertar('sesion', [
            'cuenta_id' => $cuenta['id'], 'token_hash' => hash('sha256', $token), 'canal' => $canal,
            'creada_en' => sello($ahora), 'vence_en' => sello($ahora->modify($canal === 'APP' ? '+30 days' : '+12 hours')),
        ]);
        return $token;
    }

    public static function actor(string $token, DateTimeImmutable $ahora): ?Actor
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $f = fila('SELECT c.id, c.persona_id, c.rol, p.nombre, p.apellido FROM sesion s
                   JOIN cuenta c ON c.id = s.cuenta_id JOIN persona p ON p.id = c.persona_id
                   WHERE s.token_hash = ? AND s.vence_en > ? AND c.activa = 1 AND p.activa = 1', [hash('sha256', $token), sello($ahora)]);
        return $f ? new Actor((int)$f['id'], (int)$f['persona_id'], "{$f['nombre']} {$f['apellido']}", $f['rol'], $token) : null;
    }

    public static function salir(string $token): void
    {
        consultar('DELETE FROM sesion WHERE token_hash = ?', [hash('sha256', $token)]);
    }

    /** Administración entrega el código en persona; la clave la escribe solo su dueño. */
    public static function crearCodigo(Actor $actor, int $cuentaId, DateTimeImmutable $ahora): string
    {
        $actor->exigir('ADMINISTRACION');
        $cuenta = fila('SELECT correo FROM cuenta WHERE id = ?', [$cuentaId]) ?? throw new Aviso('La cuenta no existe.', 404);
        $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codigo = '';
        for ($i = 0; $i < 10; $i++) {
            $codigo .= $letras[random_int(0, strlen($letras) - 1)];
        }
        transaccion(function () use ($actor, $cuentaId, $cuenta, $codigo, $ahora) {
            consultar('UPDATE codigo_activacion SET usado_en = ? WHERE cuenta_id = ? AND usado_en IS NULL', [sello($ahora), $cuentaId]);
            insertar('codigo_activacion', ['cuenta_id' => $cuentaId, 'codigo_hash' => self::llave("codigo|$codigo"), 'vence_en' => sello($ahora->modify('+48 hours'))]);
            auditar($actor->personaId, 'CODIGO_CLAVE', "Código de clave para {$cuenta['correo']}", $ahora);
        });
        return $codigo;
    }

    public static function activar(string $codigo, string $clave, string $ip, DateTimeImmutable $ahora): void
    {
        $llaves = [self::llave("activar|$ip")];
        self::frenar($llaves, $ahora);
        self::validarClave($clave);
        $codigo = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo));
        $vale = transaccion(function () use ($codigo, $clave, $ahora) {
            $f = fila('SELECT * FROM codigo_activacion WHERE codigo_hash = ? AND usado_en IS NULL AND vence_en > ? FOR UPDATE', [self::llave("codigo|$codigo"), sello($ahora)]);
            if (!$f) {
                return false;
            }
            consultar('UPDATE codigo_activacion SET usado_en = ? WHERE id = ?', [sello($ahora), $f['id']]);
            self::guardarClave((int)$f['cuenta_id'], $clave);
            return true;
        });
        if (!$vale) {
            self::anotarFallo($llaves, $ahora);
            throw new Aviso('El código no sirve o ya venció. Pide otro en administración.');
        }
    }

    public static function cambiarClave(Actor $actor, string $actual, string $nueva, DateTimeImmutable $ahora): void
    {
        $llaves = [self::llave("cambio|{$actor->cuentaId}")];
        self::frenar($llaves, $ahora);
        if (!password_verify($actual, (string)valor('SELECT clave_hash FROM cuenta WHERE id = ?', [$actor->cuentaId]))) {
            self::anotarFallo($llaves, $ahora);
            throw new Aviso('La clave actual no es correcta.');
        }
        self::validarClave($nueva);
        transaccion(fn() => self::guardarClave($actor->cuentaId, $nueva));
    }

    /** Cambiar la clave cierra todas las sesiones abiertas. */
    private static function guardarClave(int $cuentaId, string $clave): void
    {
        consultar('UPDATE cuenta SET clave_hash = ? WHERE id = ?', [password_hash($clave, PASSWORD_DEFAULT), $cuentaId]);
        consultar('DELETE FROM sesion WHERE cuenta_id = ?', [$cuentaId]);
    }

    private static function validarClave(string $clave): void
    {
        if (mb_strlen($clave) < 10 || strlen($clave) > 72) {
            throw new Aviso('La clave debe tener entre 10 y 72 caracteres.');
        }
    }

    public static function llave(string $texto): string
    {
        return hash_hmac('sha256', $texto, secreto('APP_CLAVE'));
    }

    public static function frenar(array $llaves, DateTimeImmutable $ahora, int $maximo = self::MAX_FALLOS): void
    {
        foreach ($llaves as $llave) {
            if ((int)valor('SELECT COUNT(*) FROM intento_fallido WHERE llave = ? AND en > ?', [$llave, sello($ahora->modify(self::VENTANA))]) >= $maximo) {
                throw new Aviso('Demasiados intentos. Espera 15 minutos.', 429);
            }
        }
    }

    public static function anotarFallo(array $llaves, DateTimeImmutable $ahora): void
    {
        foreach ($llaves as $llave) {
            insertar('intento_fallido', ['llave' => $llave, 'en' => sello($ahora)]);
        }
    }
}
