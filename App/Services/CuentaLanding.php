<?php
declare(strict_types=1);

namespace App\Services;

use Database\Connection;
use PDO;

/**
 * Códigos de un solo uso y tokens de cuenta para la landing de Libertyfin.
 *
 * CÓDIGOS (sso_codigos)
 *   'sso'      el CRM le dice a la landing "esta persona ya entró aquí". Viaja
 *              en la URL de vuelta y la landing lo canjea de servidor a
 *              servidor por un token. Vive 2 minutos.
 *   'entrada'  la landing le pide al CRM dejar entrar a alguien sin volver a
 *              escribir su contraseña. Viaja en el #fragmento de /entrar (no
 *              llega a los registros del servidor ni al Referer). Vive 1 minuto.
 *   'elegir'   la contraseña abrió varias agencias: uno por agencia, para que
 *              la landing pida entrar a la que la persona escoja sin volver a
 *              mandar la contraseña. No sale de los servidores. Vive 5 minutos.
 *
 * TOKENS DE CUENTA (cuenta_tokens)
 *   Lo que la landing guarda en su sesión del lado del servidor. Solo abre la
 *   API de la landing (resumen, cobro, entrada, cierre); NO es una sesión del
 *   CRM. Con "recordar": 30 días que se renuevan con el uso, tope 90. Sin
 *   "recordar": 12 horas.
 *
 * De los dos solo se guarda el hash: quien lea la base no puede usarlos.
 */
final class CuentaLanding
{
    public const SSO     = 'sso';
    public const ENTRADA = 'entrada';
    public const ELEGIR  = 'elegir';

    private const VIDA_CODIGO = [self::SSO => 120, self::ENTRADA => 60, self::ELEGIR => 300];

    private const TOKEN_CORTO = 12 * 3600;
    private const TOKEN_LARGO = 30 * 86400;
    private const TOKEN_TOPE  = 90 * 86400;

    // ── Códigos ───────────────────────────────────────────────────────────────

    public static function emitirCodigo(int $agenteId, string $tipo, string $cliente, bool $recordar = false): string
    {
        $codigo = bin2hex(random_bytes(32));
        $ahora  = time();

        self::db()->prepare(
            'INSERT INTO sso_codigos (codigo_hash, agente_id, tipo, cliente, recordar, creado_en, expira_en)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            hash('sha256', $codigo),
            $agenteId,
            $tipo,
            $cliente,
            $recordar ? 1 : 0,
            date('Y-m-d H:i:s', $ahora),
            date('Y-m-d H:i:s', $ahora + (self::VIDA_CODIGO[$tipo] ?? 60)),
        ]);

        return $codigo;
    }

    /**
     * Canjea un código: sirve UNA vez, aunque lleguen dos peticiones juntas
     * (el UPDATE exige que siga sin usar y solo una afecta la fila).
     *
     * @return array{agente_id:int,recordar:bool}|null
     */
    public static function canjearCodigo(string $codigo, string $tipo, string $cliente): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $codigo)) {
            return null;
        }

        $hash  = hash('sha256', $codigo);
        $ahora = date('Y-m-d H:i:s');
        $db    = self::db();

        $upd = $db->prepare(
            'UPDATE sso_codigos SET usado_en = ?
              WHERE codigo_hash = ? AND tipo = ? AND cliente = ? AND usado_en IS NULL AND expira_en > ?'
        );
        $upd->execute([$ahora, $hash, $tipo, $cliente, $ahora]);

        if ($upd->rowCount() !== 1) {
            return null;
        }

        $sel = $db->prepare('SELECT agente_id, recordar FROM sso_codigos WHERE codigo_hash = ?');
        $sel->execute([$hash]);
        $fila = $sel->fetch(PDO::FETCH_ASSOC);

        return $fila ? ['agente_id' => (int) $fila['agente_id'], 'recordar' => (bool) $fila['recordar']] : null;
    }

    // ── Tokens de cuenta ──────────────────────────────────────────────────────

    /** @return array{token:string,expira:string,recordar:bool} */
    public static function emitirToken(int $agenteId, string $cliente, bool $recordar): array
    {
        $token = bin2hex(random_bytes(32));
        $ahora = time();
        $vida  = $recordar ? self::TOKEN_LARGO : self::TOKEN_CORTO;
        $tope  = $recordar ? self::TOKEN_TOPE : self::TOKEN_CORTO;

        self::db()->prepare(
            'INSERT INTO cuenta_tokens (token_hash, agente_id, cliente, recordar, creado_en, expira_en, tope_en)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            hash('sha256', $token),
            $agenteId,
            $cliente,
            $recordar ? 1 : 0,
            date('Y-m-d H:i:s', $ahora),
            date('Y-m-d H:i:s', $ahora + $vida),
            date('Y-m-d H:i:s', $ahora + $tope),
        ]);

        return ['token' => $token, 'expira' => date('c', $ahora + $vida), 'recordar' => $recordar];
    }

    /**
     * El agente dueño de un token vigente, o null. Con "recordar" estira la
     * vigencia otros 30 días (nunca más allá del tope).
     *
     * @return array<string,mixed>|null fila del agente con empresa_nombre y
     *         empresa_activa, y token_recordar (si marcó "Recordar sesión")
     */
    public static function agenteDeToken(string $token, string $cliente): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $db    = self::db();
        $ahora = time();
        $stmt  = $db->prepare(
            'SELECT id, agente_id, recordar, tope_en FROM cuenta_tokens
              WHERE token_hash = ? AND cliente = ? AND revocado_en IS NULL AND expira_en > ? LIMIT 1'
        );
        $stmt->execute([hash('sha256', $token), $cliente, date('Y-m-d H:i:s', $ahora)]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($t === false) {
            return null;
        }

        $agente = self::agente((int) $t['agente_id']);
        if ($agente === null || !self::puedeEntrar($agente)) {
            return null;
        }

        $expira = (bool) $t['recordar']
            ? min($ahora + self::TOKEN_LARGO, (int) strtotime((string) $t['tope_en']))
            : null;

        $db->prepare('UPDATE cuenta_tokens SET usado_en = ?' . ($expira ? ', expira_en = ?' : '') . ' WHERE id = ?')
           ->execute(array_merge(
               [date('Y-m-d H:i:s', $ahora)],
               $expira ? [date('Y-m-d H:i:s', $expira)] : [],
               [(int) $t['id']]
           ));

        return $agente + ['token_recordar' => (bool) $t['recordar']];
    }

    public static function revocarToken(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return;
        }
        self::db()->prepare('UPDATE cuenta_tokens SET revocado_en = ? WHERE token_hash = ? AND revocado_en IS NULL')
            ->execute([date('Y-m-d H:i:s'), hash('sha256', $token)]);
    }

    // ── Agentes ───────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null con la forma de AgentModel::cuentasPorCorreo (sin contraseña) */
    public static function agente(int $id): ?array
    {
        // tenant-ok: la landing identifica al agente por id antes de que haya
        // contexto de empresa; la empresa sale de la propia fila
        $stmt = self::db()->prepare(
            'SELECT a.id, a.empresa_id, a.nombre, a.apellido, a.correo, a.rol, a.puesto,
                    COALESCE(a.activo,1) AS activo,
                    e.nombre AS empresa_nombre, COALESCE(e.activo,1) AS empresa_activa
             FROM agentes a
             LEFT JOIN empresas e ON e.id = a.empresa_id
             WHERE a.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /**
     * ¿Puede entrar por la landing? Cuenta activa, de una agencia activa. El
     * propietario no: no tiene agencia que enseñar ni plan que pagar.
     */
    public static function puedeEntrar(array $agente): bool
    {
        return (int) ($agente['activo'] ?? 0) === 1
            && !empty($agente['empresa_id'])
            && (int) ($agente['empresa_activa'] ?? 0) === 1;
    }

    /** ¿Administra la agencia? Es quien ve el plan, los pagos y puede pagar. */
    public static function esDueno(array $agente): bool
    {
        return ($agente['rol'] ?? '') === \App\Security\Roles::SUPERADMIN;
    }

    /** Códigos y tokens que ya no sirven. Lo llama el cron diario. */
    public static function purgar(): int
    {
        $db    = self::db();
        $antes = date('Y-m-d H:i:s', time() - 86400);
        $n  = $db->prepare('DELETE FROM sso_codigos WHERE expira_en < ?');
        $n->execute([$antes]);
        $m  = $db->prepare('DELETE FROM cuenta_tokens WHERE expira_en < ? OR revocado_en < ?');
        $m->execute([$antes, $antes]);

        return $n->rowCount() + $m->rowCount();
    }

    private static function db(): PDO
    {
        return Connection::getConnection();
    }
}
