<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\NotificacionModel;
use PDO;

/**
 * Reparto de leads entre asesores: UNA sola regla para todos los canales.
 *
 * Antes cada canal tenía la suya:
 *   - formulario web: menos citas ese día, roles asesor y agente;
 *   - vida/GMM/empresas/campaña y Meta: menos clientes, solo rol asesor
 *     (un usuario con rol "agente" nunca recibía esos leads).
 * Y la del formulario web tenía una trampa: excluía a los asesores ocupados
 * con `a.id NOT IN (SELECT agente_id FROM citas …)`. Si esa subconsulta
 * devolvía un solo NULL (una cita sin asesor, incluso de otra empresa, porque
 * no filtraba empresa), NOT IN no excluía a nadie, la consulta salía vacía y
 * el respaldo asignaba sin mirar la hora: dos citas a la misma hora para el
 * mismo asesor. Aquí se usa NOT EXISTS, que no tiene ese problema.
 *
 * Regla:
 *   1. Con fecha y hora de cita: asesores activos de la empresa sin cita a
 *      esa hora; gana el que tenga menos citas ese día.
 *   2. Si todos están ocupados a esa hora, o no hay fecha: gana el que tenga
 *      menos clientes asignados.
 *   Empates: al azar, para no cargar siempre al mismo.
 */
final class AsignadorAsesor
{
    /** Roles que atienden leads. */
    public const ROLES = ['asesor', 'agente'];

    /** Roles que deben enterarse de un lead que no se pudo asignar. */
    private const RESPONSABLES = ['coordinador', 'administrador', 'superadmin'];

    /**
     * Devuelve el id del asesor elegido, o null si la empresa no tiene
     * asesores activos.
     */
    public static function elegir(PDO $db, int $empresaId, ?string $fecha = null, ?string $hora = null): ?int
    {
        $roles = "'" . implode("','", self::ROLES) . "'";

        if ($fecha && $hora) {
            $stmt = $db->prepare(
                "SELECT a.id
                 FROM agentes a
                 LEFT JOIN citas ci
                        ON ci.agente_id = a.id
                       AND ci.empresa_id = :e_citas
                       AND ci.fecha = :fecha
                       AND ci.estado = 'programada'
                 WHERE a.empresa_id = :e_agentes
                   AND a.rol IN ({$roles})
                   AND COALESCE(a.activo, 1) = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM citas ocupada
                       WHERE ocupada.agente_id  = a.id
                         AND ocupada.empresa_id = :e_ocupada
                         AND ocupada.fecha      = :fecha_ocupada
                         AND ocupada.hora       = :hora
                         AND ocupada.estado     = 'programada'
                   )
                 GROUP BY a.id
                 ORDER BY COUNT(ci.id) ASC, RAND()
                 LIMIT 1"
            );
            $stmt->execute([
                'e_citas'       => $empresaId,
                'fecha'         => $fecha,
                'e_agentes'     => $empresaId,
                'e_ocupada'     => $empresaId,
                'fecha_ocupada' => $fecha,
                'hora'          => $hora,
            ]);

            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        $stmt = $db->prepare(
            "SELECT a.id
             FROM agentes a
             LEFT JOIN clientes c
                    ON c.agente_id = a.id
                   AND c.empresa_id = :e_clientes
             WHERE a.empresa_id = :e_agentes
               AND a.rol IN ({$roles})
               AND COALESCE(a.activo, 1) = 1
             GROUP BY a.id
             ORDER BY COUNT(c.id) ASC, RAND()
             LIMIT 1"
        );
        $stmt->execute(['e_clientes' => $empresaId, 'e_agentes' => $empresaId]);

        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Avisa a coordinadores y administradores de la empresa que entró un lead
     * sin asesor. Antes, sin asesores activos, el lead simplemente no se
     * guardaba: en una instalación nueva se perdían los primeros clientes.
     */
    public static function avisarLeadSinAsesor(PDO $db, int $empresaId, int $clienteId, string $nombre, string $origen): void
    {
        try {
            $roles = "'" . implode("','", self::RESPONSABLES) . "'";
            $stmt  = $db->prepare(
                "SELECT id FROM agentes
                 WHERE empresa_id = ? AND rol IN ({$roles}) AND COALESCE(activo, 1) = 1"
            );
            $stmt->execute([$empresaId]);

            $notif = new NotificacionModel();
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $agenteId) {
                $notif->crear(
                    (int) $agenteId,
                    'sistema',
                    '⚠️ Lead sin asesor asignado',
                    trim($nombre) . " llegó por {$origen} y no hay asesores activos para asignarlo. Asígnalo desde Clientes.",
                    "cliente:{$clienteId}"
                );
            }
        } catch (\Throwable $e) {
            error_log('[AsignadorAsesor] No se pudo avisar del lead sin asesor: ' . $e->getMessage());
        }

        // Además por correo al buzón de la empresa: hoy la campana de
        // notificaciones del CRM solo la ven los asesores.
        try {
            $buzon = \App\Support\CorreoEmpresa::avisos();
            if ($buzon !== '') {
                $nombreHtml = htmlspecialchars(trim($nombre), ENT_QUOTES, 'UTF-8');
                MailQueue::push(
                    to:      $buzon,
                    toName:  \App\Support\CorreoEmpresa::nombre(),
                    subject: '[' . \App\Support\CorreoEmpresa::nombre() . '] Lead sin asesor asignado — ' . trim($nombre),
                    body:    "<p><strong>{$nombreHtml}</strong> llegó por {$origen} y no hay asesores activos para asignarlo.</p>"
                           . '<p>Entra al CRM, da de alta o reactiva un asesor y asígnale el cliente desde Clientes.</p>'
                           . '<p><a href="' . htmlspecialchars(url('/cliente/' . $clienteId), ENT_QUOTES, 'UTF-8') . '">Abrir el cliente</a></p>',
                );
            }
        } catch (\Throwable $e) {
            error_log('[AsignadorAsesor] No se pudo encolar el correo del lead sin asesor: ' . $e->getMessage());
        }
    }
}
