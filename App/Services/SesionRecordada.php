<?php
declare(strict_types=1);

namespace App\Services;

use App\Security\SecurityLogger;
use Database\Connection;

/**
 * "Recordar sesión en este dispositivo".
 *
 * La cookie lleva selector:validador. En la base solo queda el hash del
 * validador, así que una copia de la tabla no sirve para entrar. Cada vez que
 * se usa se cambia por una nueva (la vieja deja de existir), y está atada al
 * navegador con el que se pidió: la misma huella que ya exige la sesión.
 *
 * Se borra al salir, al cambiar o restablecer la contraseña y cuando la
 * cuenta o su agencia dejan de estar activas. Dura 30 días.
 */
final class SesionRecordada
{
    public const COOKIE = 'crm_recordar';
    public const DIAS   = 30;

    /** Deja recordado este dispositivo para esa cuenta. */
    public static function emitir(int $agenteId): void
    {
        $db = Connection::getConnection();
        $ahora = time();

        // tenant-ok: tabla de plataforma, por agente
        $db->prepare('DELETE FROM sesiones_recordadas WHERE expira_en < ?')
           ->execute([date('Y-m-d H:i:s', $ahora)]);

        $selector  = bin2hex(random_bytes(12));
        $validador = bin2hex(random_bytes(32));
        $vence     = $ahora + self::DIAS * 86400;

        $db->prepare(
            'INSERT INTO sesiones_recordadas (selector, validador_hash, agente_id, ua_hash, creado_en, expira_en)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $selector,
            hash('sha256', $validador),
            $agenteId,
            self::ua(),
            date('Y-m-d H:i:s', $ahora),
            date('Y-m-d H:i:s', $vence),
        ]);

        self::cookie($selector . ':' . $validador, $vence);
    }

    /**
     * Canjea la cookie de este navegador. Devuelve la cuenta lista para
     * SessionManager::login() (y deja una cookie nueva), o null.
     */
    public static function canjear(): ?array
    {
        $valor = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($valor === '') {
            return null;
        }
        if (preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $valor, $m) !== 1) {
            self::borrarCookie();
            return null;
        }

        $db = Connection::getConnection();
        $st = $db->prepare('SELECT id, agente_id, validador_hash, ua_hash, expira_en FROM sesiones_recordadas WHERE selector = ?');
        $st->execute([$m[1]]);
        $fila = $st->fetch(\PDO::FETCH_ASSOC);

        if (!$fila) {
            self::borrarCookie();
            return null;
        }

        // Usada o no, esta ya no vuelve a servir: se rota o se descarta.
        $db->prepare('DELETE FROM sesiones_recordadas WHERE id = ?')->execute([(int) $fila['id']]);

        if (!hash_equals((string) $fila['validador_hash'], hash('sha256', $m[2]))) {
            SecurityLogger::log('recordar_invalido', ['agente_id' => (int) $fila['agente_id']]);
            self::borrarCookie();
            return null;
        }
        if (strtotime((string) $fila['expira_en']) < time() || !hash_equals((string) $fila['ua_hash'], self::ua())) {
            self::borrarCookie();
            return null;
        }

        $agente = self::cuentaUtilizable((int) $fila['agente_id']);
        if ($agente === null) {
            self::revocarDe((int) $fila['agente_id']);
            self::borrarCookie();
            return null;
        }

        self::emitir((int) $agente['id']);
        return $agente;
    }

    /** Olvida este dispositivo (al salir, o al entrar sin "Recordar sesión"). */
    public static function olvidarEste(): void
    {
        $valor = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($valor === '') {
            return;
        }
        $selector = substr($valor, 0, 24);
        if (preg_match('/^[a-f0-9]{24}$/', $selector) === 1) {
            Connection::getConnection()
                ->prepare('DELETE FROM sesiones_recordadas WHERE selector = ?')
                ->execute([$selector]);
        }
        self::borrarCookie();
    }

    /** Olvida todos los dispositivos de esa cuenta (cambio de contraseña). */
    public static function revocarDe(int $agenteId): void
    {
        // tenant-ok: por agente, tabla de plataforma
        Connection::getConnection()
            ->prepare('DELETE FROM sesiones_recordadas WHERE agente_id = ?')
            ->execute([$agenteId]);
    }

    /** La cuenta, si sigue activa y su agencia también (mismas reglas que el login). */
    private static function cuentaUtilizable(int $agenteId): ?array
    {
        // tenant-ok: el login ocurre antes de que exista contexto de empresa
        $st = Connection::getConnection()->prepare(
            'SELECT a.id, a.empresa_id, a.nombre, a.apellido, a.correo, a.rol, a.puesto,
                    COALESCE(a.activo, 1) AS activo, COALESCE(e.activo, 1) AS empresa_activa
             FROM agentes a
             LEFT JOIN empresas e ON e.id = a.empresa_id
             WHERE a.id = ?'
        );
        $st->execute([$agenteId]);
        $a = $st->fetch(\PDO::FETCH_ASSOC);

        if (!$a || (int) $a['activo'] !== 1 || ($a['empresa_id'] !== null && (int) $a['empresa_activa'] !== 1)) {
            return null;
        }
        return $a;
    }

    private static function ua(): string
    {
        return hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }

    private static function cookie(string $valor, int $vence): void
    {
        if (headers_sent()) {
            return;
        }
        $seguro = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || getenv('APP_ENV') === 'production';
        setcookie(self::COOKIE, $valor, [
            'expires'  => $vence,
            'path'     => '/',
            'secure'   => $seguro,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $valor;
    }

    private static function borrarCookie(): void
    {
        unset($_COOKIE[self::COOKIE]);
        if (!headers_sent()) {
            $seguro = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || getenv('APP_ENV') === 'production';
            setcookie(self::COOKIE, '', [
                'expires'  => time() - 3600,
                'path'     => '/',
                'secure'   => $seguro,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
