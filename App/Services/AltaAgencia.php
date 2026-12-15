<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\EmpresaModel;
use App\Models\InvitacionModel;
use App\Security\Roles;
use Database\Connection;
use PDO;

/**
 * Alta de una agencia desde la landing: la prueba gratis.
 *
 * Igual que Escuelas: la agencia queda creada al momento, con
 * PRUEBA_DIAS de prueba, y a quien se registró le llega un correo con el
 * enlace para crear su contraseña (una invitación de administrador). Nadie
 * más que esa persona conoce nunca su contraseña.
 *
 * Una cuenta por correo. Si ya se registró y no ha creado su contraseña, se
 * le reenvía el correo en vez de crear otra agencia.
 */
final class AltaAgencia
{
    /** Altas por IP en una hora. */
    private const TOPE_IP_HORA = 5;

    /** Altas en toda la plataforma por día (freno ante un robot). */
    private const TOPE_DIA_DEFECTO = 100;

    /**
     * @param array{nombre:string,correo:string,telefono:string,agencia:string,ref?:string} $d
     * @return array{success:bool,mensaje:string,campo?:string,correo_enviado?:bool,activacion_liga?:string,reenviado?:bool,agencia?:string,prueba_hasta?:string,codigo?:string}
     */
    public static function registrar(array $d, string $ip): array
    {
        $nombre   = trim((string) preg_replace('/\s+/u', ' ', (string) ($d['nombre'] ?? '')));
        $correo   = mb_strtolower(trim((string) ($d['correo'] ?? '')));
        $telefono = (string) preg_replace('/[^0-9+]/', '', (string) ($d['telefono'] ?? ''));
        $agencia  = trim((string) preg_replace('/\s+/u', ' ', (string) ($d['agencia'] ?? '')));
        $ref      = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($d['ref'] ?? ''));

        if (mb_strlen($nombre) < 3) {
            return self::falla('Escribe tu nombre.', 'nombre');
        }
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || mb_strlen($correo) > 150) {
            return self::falla('Escribe un correo válido.', 'correo');
        }
        if (strlen((string) preg_replace('/\D/', '', $telefono)) < 10) {
            return self::falla('Escribe un teléfono de 10 dígitos.', 'telefono');
        }
        if (mb_strlen($agencia) < 3) {
            return self::falla('Escribe el nombre de tu agencia o promotoría.', 'agencia');
        }

        $db = Connection::getConnection();

        if (self::topeAlcanzado($db, $ip)) {
            self::anotar($db, $correo, $ip, null, 'tope');
            return self::falla('Recibimos demasiados registros. Intenta más tarde o escríbenos.', '', 'tope');
        }

        // ¿Ya se registró y no ha creado su contraseña? Se le reenvía.
        $pendiente = self::invitacionPendiente($db, $correo);
        if ($pendiente !== null) {
            $inv = (new InvitacionModel())->reenviar((int) $pendiente['id'], (int) $pendiente['empresa_id']);
            if ($inv !== null) {
                $enlace  = url('/registro?token=' . urlencode($inv['token']));
                $hasta   = (string) ($pendiente['prueba_hasta'] ?: Suscripcion::finDePruebaNueva());
                $enviado = BienvenidaCorreo::prueba($correo, $inv['nombre'], (string) $pendiente['agencia'], $enlace, $hasta);
                self::anotar($db, $correo, $ip, (int) $pendiente['empresa_id'], 'reenviada');

                return array_filter([
                    'success'         => true,
                    'reenviado'       => true,
                    'correo_enviado'  => $enviado,
                    'activacion_liga' => $enviado ? null : $enlace,
                    'agencia'         => (string) $pendiente['agencia'],
                    'prueba_hasta'    => $hasta,
                    'mensaje'         => $enviado
                        ? 'Ya te habías registrado: te reenviamos el correo para crear tu contraseña.'
                        : 'Ya te habías registrado, pero no pudimos reenviar el correo.',
                ], static fn($v) => $v !== null);
            }
        }

        // ¿Ya tiene cuenta? Entonces debe entrar, no registrarse otra vez.
        // tenant-ok: una cuenta por correo en toda la plataforma
        $existe = $db->prepare('SELECT 1 FROM agentes WHERE correo = ? AND COALESCE(activo,1) = 1 LIMIT 1');
        $existe->execute([$correo]);
        if ($existe->fetchColumn()) {
            self::anotar($db, $correo, $ip, null, 'existe');
            return self::falla('Ya tienes una cuenta con ese correo. Inicia sesión con tu contraseña.', 'correo', 'correo_existe');
        }

        // ── La agencia ──────────────────────────────────────────────────────
        $empresas  = new EmpresaModel();
        $empresaId = $empresas->crear([
            'nombre'          => mb_substr($agencia, 0, 150),
            'correo_contacto' => $correo,
            'telefono'        => mb_substr($telefono, 0, 30),
            'plan'            => Suscripcion::CLAVE_PLAN,
            'max_usuarios'    => Suscripcion::maxUsuarios(),
        ]);
        if ($empresaId === 0) {
            self::anotar($db, $correo, $ip, null, 'error');
            return self::falla('No pudimos crear tu cuenta. Intenta en un momento.', '', 'error');
        }

        $pruebaHasta = Suscripcion::finDePruebaNueva();
        // tenant-ok: la empresa que se acaba de crear, por id
        $db->prepare(
            "UPDATE empresas SET prueba_hasta = ?, origen = 'landing', ref_distribuidor = ?, contacto_nombre = ? WHERE id = ?"
        )->execute([$pruebaHasta, $ref !== '' ? mb_substr($ref, 0, 40) : null, mb_substr($nombre, 0, 150), $empresaId]);

        // ── Su administrador (invitación: la contraseña la pone él) ──────────
        [$pila, $apellidos] = array_pad(explode(' ', $nombre, 2), 2, '');
        $inv = (new InvitacionModel())->invitar(
            [
                'correo'   => $correo,
                'nombre'   => $pila,
                'apellido' => $apellidos,
                'telefono' => $telefono,
                'rol'      => Roles::SUPERADMIN,
            ],
            $empresaId,
            0,
            Roles::PROPIETARIO
        );

        if (!($inv['ok'] ?? false)) {
            $empresas->eliminar($empresaId);
            self::anotar($db, $correo, $ip, null, 'error');
            error_log('[AltaAgencia] invitación: ' . ($inv['error'] ?? '?'));
            return self::falla('No pudimos crear tu cuenta. Intenta en un momento.', '', 'error');
        }

        $enlace  = url('/registro?token=' . urlencode($inv['token']));
        $enviado = BienvenidaCorreo::prueba($correo, $nombre, $agencia, $enlace, $pruebaHasta);
        self::anotar($db, $correo, $ip, $empresaId, 'creada');
        self::avisarPlataforma($agencia, $nombre, $correo, $telefono, $ref);

        return array_filter([
            'success'         => true,
            'correo_enviado'  => $enviado,
            'activacion_liga' => $enviado ? null : $enlace,
            'agencia'         => $agencia,
            'prueba_hasta'    => $pruebaHasta,
            'mensaje'         => $enviado
                ? 'Listo. Te enviamos un correo para crear tu contraseña.'
                : 'Tu cuenta quedó creada, pero no pudimos enviar el correo.',
        ], static fn($v) => $v !== null);
    }

    // ── Piezas ────────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|null */
    private static function invitacionPendiente(PDO $db, string $correo): ?array
    {
        // tenant-ok: busca por correo la invitación de una agencia creada desde la landing
        $stmt = $db->prepare(
            "SELECT i.id, i.empresa_id, e.nombre AS agencia, e.prueba_hasta
               FROM invitaciones i
               JOIN empresas e ON e.id = i.empresa_id
              WHERE i.correo = ? AND i.estado IN ('pendiente', 'expirada') AND i.rol = ?
                AND e.origen = 'landing' AND e.activo = 1 AND e.eliminado_en IS NULL
              ORDER BY i.id DESC LIMIT 1"
        );
        $stmt->execute([$correo, Roles::SUPERADMIN]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        // Si ya hay un usuario con ese correo en esa agencia, ya no está pendiente.
        $u = $db->prepare('SELECT 1 FROM agentes WHERE correo = ? AND empresa_id = ? LIMIT 1');
        $u->execute([$correo, (int) $fila['empresa_id']]);

        return $u->fetchColumn() ? null : $fila;
    }

    private static function topeAlcanzado(PDO $db, string $ip): bool
    {
        $hora = $db->prepare(
            "SELECT COUNT(*) FROM registros_landing WHERE ip = ? AND creado_en > ? AND resultado IN ('creada', 'reenviada', 'error')"
        );
        $hora->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $hora->fetchColumn() >= self::TOPE_IP_HORA) {
            return true;
        }

        $tope = (int) (getenv('REGISTROS_DIA_MAX') ?: self::TOPE_DIA_DEFECTO);
        $dia  = $db->prepare("SELECT COUNT(*) FROM registros_landing WHERE creado_en > ? AND resultado = 'creada'");
        $dia->execute([date('Y-m-d H:i:s', time() - 86400)]);

        return (int) $dia->fetchColumn() >= max(1, $tope);
    }

    private static function anotar(PDO $db, string $correo, string $ip, ?int $empresaId, string $resultado): void
    {
        try {
            $db->prepare(
                'INSERT INTO registros_landing (correo, ip, empresa_id, resultado, creado_en) VALUES (?, ?, ?, ?, ?)'
            )->execute([mb_substr($correo, 0, 160), mb_substr($ip, 0, 45), $empresaId, $resultado, date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            error_log('[AltaAgencia] registro: ' . $e->getMessage());
        }
    }

    /** Aviso al correo de la plataforma (CONTACT_EMAIL): llegó una agencia nueva. */
    private static function avisarPlataforma(string $agencia, string $nombre, string $correo, string $tel, string $ref): void
    {
        $destino = (string) (getenv('CONTACT_EMAIL') ?: '');
        if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        try {
            MailQueue::push(
                $destino,
                CRM_MARCA,
                'Nueva agencia en prueba: ' . $agencia,
                '<p>Se registró una agencia desde la landing.</p><ul>'
                . '<li>Agencia: <strong>' . $h($agencia) . '</strong></li>'
                . '<li>Contacto: ' . $h($nombre) . ' · ' . $h($correo) . ' · ' . $h($tel) . '</li>'
                . ($ref !== '' ? '<li>Distribuidor: ' . $h($ref) . '</li>' : '')
                . '</ul>',
                null,
                3,
                null
            );
        } catch (\Throwable $e) {
            error_log('[AltaAgencia] aviso: ' . $e->getMessage());
        }
    }

    /** @return array{success:false,mensaje:string,error:string,campo:string,codigo:string} */
    private static function falla(string $msg, string $campo = '', string $codigo = 'invalido'): array
    {
        return ['success' => false, 'mensaje' => $msg, 'error' => $msg, 'campo' => $campo, 'codigo' => $codigo];
    }
}
