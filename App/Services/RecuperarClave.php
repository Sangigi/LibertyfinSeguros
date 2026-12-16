<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AgentModel;
use App\Models\InvitacionModel;
use App\Security\RateLimiter;
use App\Security\SecurityLogger;
use Database\Connection;

/**
 * "¿Olvidaste tu contraseña?"
 *
 * 1. /recuperar: la persona escribe su correo. Si tiene una cuenta activa le
 *    llega un enlace que sirve una vez y vence en una hora. La pantalla dice
 *    lo mismo exista o no la cuenta: no es un buscador de correos.
 * 2. /restablecer?token=…: escribe su contraseña nueva. Se guarda en todas
 *    las cuentas de ese correo (el propietario y su agencia, por ejemplo),
 *    se cierran los dispositivos recordados y se anulan los otros enlaces.
 *
 * En la base solo se guarda el hash del token.
 */
final class RecuperarClave
{
    public const MINUTOS = 60;

    /** Enlaces por correo y por IP en una hora (lo demás se ignora en silencio). */
    private const TOPE_CORREO_HORA = 3;
    private const TOPE_IP_HORA     = 10;

    /** ¿Esta conexión ya pidió demasiados enlaces en la última hora? */
    public static function topeIp(string $ip): bool
    {
        $st = Connection::getConnection()->prepare(
            'SELECT COUNT(*) FROM recuperaciones WHERE ip = ? AND creado_en > ?'
        );
        $st->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
        return (int) $st->fetchColumn() >= self::TOPE_IP_HORA;
    }

    /** Manda el enlace si el correo tiene una cuenta activa. No dice si la tiene. */
    public static function solicitar(string $correo, string $ip): void
    {
        $correo = mb_strtolower(trim($correo));
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $cuentas = array_values(array_filter(
            (new AgentModel())->cuentasPorCorreo($correo),
            static fn(array $c): bool => (int) $c['activo'] === 1
                && ($c['empresa_id'] === null || (int) $c['empresa_activa'] === 1)
        ));
        if ($cuentas === []) {
            SecurityLogger::log('recuperar_sin_cuenta', ['ip' => $ip]);
            return;
        }

        $db = Connection::getConnection();
        $st = $db->prepare('SELECT COUNT(*) FROM recuperaciones WHERE correo = ? AND creado_en > ?');
        $st->execute([$correo, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $st->fetchColumn() >= self::TOPE_CORREO_HORA) {
            SecurityLogger::log('recuperar_tope_correo', ['ip' => $ip]);
            return;
        }

        $token  = self::crear($correo, $ip);
        $enlace = url('/restablecer?token=' . $token);

        if (!BienvenidaCorreo::recuperar($correo, (string) $cuentas[0]['nombre'], $enlace, self::MINUTOS)) {
            SecurityLogger::log('recuperar_correo_fallo', ['ip' => $ip]);
            return;
        }
        SecurityLogger::log('recuperar_enviado', ['agente_id' => (int) $cuentas[0]['id']]);
    }

    /** Crea el enlace (anula los anteriores sin usar) y devuelve el token en claro. */
    public static function crear(string $correo, string $ip): string
    {
        $db    = Connection::getConnection();
        $ahora = date('Y-m-d H:i:s');

        $db->prepare('UPDATE recuperaciones SET usado_en = ? WHERE correo = ? AND usado_en IS NULL')
           ->execute([$ahora, $correo]);
        $db->prepare('DELETE FROM recuperaciones WHERE expira_en < ?')
           ->execute([date('Y-m-d H:i:s', time() - 7 * 86400)]);

        $token = bin2hex(random_bytes(32));
        $db->prepare(
            'INSERT INTO recuperaciones (correo, token_hash, ip, creado_en, expira_en) VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $correo,
            hash('sha256', $token),
            mb_substr($ip, 0, 45),
            $ahora,
            date('Y-m-d H:i:s', time() + self::MINUTOS * 60),
        ]);

        return $token;
    }

    /** El correo del enlace, si sigue sirviendo. */
    public static function correoDe(string $token): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $st = Connection::getConnection()->prepare(
            'SELECT correo FROM recuperaciones WHERE token_hash = ? AND usado_en IS NULL AND expira_en > ?'
        );
        $st->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
        $correo = $st->fetchColumn();
        return $correo === false ? null : (string) $correo;
    }

    /**
     * Gasta el enlace y fija la contraseña nueva.
     *
     * @return array{ok:bool, error?:string, correo?:string}
     */
    public static function restablecer(string $token, string $password, string $ip): array
    {
        if (($error = InvitacionModel::validarPassword($password)) !== null) {
            return ['ok' => false, 'error' => $error];
        }
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return ['ok' => false, 'error' => 'El enlace ya no es válido. Pide uno nuevo.'];
        }

        $db    = Connection::getConnection();
        $hash  = hash('sha256', $token);
        $ahora = date('Y-m-d H:i:s');

        $db->beginTransaction();
        try {
            // Se gasta primero: dos envíos a la vez no pueden usarlo los dos.
            $gasta = $db->prepare(
                'UPDATE recuperaciones SET usado_en = ? WHERE token_hash = ? AND usado_en IS NULL AND expira_en > ?'
            );
            $gasta->execute([$ahora, $hash, $ahora]);
            if ($gasta->rowCount() !== 1) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'El enlace ya no es válido. Pide uno nuevo.'];
            }

            $st = $db->prepare('SELECT correo FROM recuperaciones WHERE token_hash = ?');
            $st->execute([$hash]);
            $correo = (string) $st->fetchColumn();

            // tenant-ok: la contraseña es de la persona (su correo), en todas sus cuentas
            $db->prepare('UPDATE agentes SET contrasena = ?, debe_cambiar_password = 0 WHERE correo = ?')
               ->execute([password_hash($password, PASSWORD_BCRYPT), $correo]);
            $db->prepare('UPDATE recuperaciones SET usado_en = ? WHERE correo = ? AND usado_en IS NULL')
               ->execute([$ahora, $correo]);

            $ids = $db->prepare('SELECT id FROM agentes WHERE correo = ?');
            $ids->execute([$correo]);
            $agentes = array_map('intval', $ids->fetchAll(\PDO::FETCH_COLUMN));

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        foreach ($agentes as $id) {
            SesionRecordada::revocarDe($id);
        }
        RateLimiter::clear($correo, $ip);
        SecurityLogger::log('clave_restablecida', ['agentes' => $agentes]);

        return ['ok' => true, 'correo' => $correo];
    }
}
