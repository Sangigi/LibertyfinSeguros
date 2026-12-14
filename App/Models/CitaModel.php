<?php
declare(strict_types=1);

namespace App\Models;

class CitaModel extends BaseModel
{
    protected string $table = 'citas';

    protected array $defaultColumns = [
        'id', 'cliente_id', 'agente_id', 'tipo', 'fecha',
        'hora', 'estado', 'ramo', 'comentarios',
    ];

    protected array $fillable = [
        'cliente_id'       => 'int',
        'agente_id'        => 'int',
        'tipo'             => 'string',
        'fecha'            => 'string',
        'hora'             => 'string',
        'estado'           => 'string',
        'ramo'             => 'string',
        'comentarios'      => 'string',
    ];

    // ── Disponibilidad ────────────────────────────────────────────────────────

    public function horaDisponible(int $agenteId, string $fecha, string $hora): bool
    {
        $stmt = $this->db()->prepare(
            "SELECT 1 FROM citas
             WHERE agente_id = :agente_id AND fecha = :fecha AND hora = :hora
               AND estado IN ('programada','pendiente')" . $this->sqlEmpresa() . "
             LIMIT 1"
        );
        $stmt->execute($this->bindEmpresa([
            'agente_id' => $agenteId, 'fecha' => $fecha, 'hora' => $hora,
        ]));
        return !$stmt->fetch();
    }

    public function getHorasOcupadas(int $agenteId, string $fecha): array
    {
        $stmt = $this->db()->prepare(
            "SELECT hora FROM citas
             WHERE agente_id = :agente_id AND fecha = :fecha
               AND estado IN ('pendiente','programada')" . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId, 'fecha' => $fecha]));
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function getHorasDisponibles(int $agenteId, string $fecha): array
    {
        // Horario real: mañana 9-14h, tarde 16-18h (sin 13:30, 14:30 que no existen)
        $todas    = ['09:00','09:30','10:00','10:30','11:00','11:30',
                     '12:00','12:30','13:00','13:30','14:00',
                     '16:00','16:30','17:00','17:30'];
        $ocupadas = $this->getHorasOcupadas($agenteId, $fecha);
        return array_values(array_diff($todas, $ocupadas));
    }

    // ── Consultas ─────────────────────────────────────────────────────────────

    public function getByMes(int $agenteId, string $fechaIni, string $fechaFin): array
    {
        $stmt = $this->db()->prepare(
            "SELECT ci.*,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.correo AS cliente_correo, cl.telefono AS cliente_telefono
             FROM citas ci JOIN clientes cl ON cl.id = ci.cliente_id
             WHERE cl.agente_id = :agente_id
               AND ci.fecha BETWEEN :fecha_ini AND :fecha_fin" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha ASC, ci.hora ASC"
        );
        $stmt->execute($this->bindEmpresa([
            'agente_id' => $agenteId, 'fecha_ini' => $fechaIni, 'fecha_fin' => $fechaFin,
        ]));
        return $stmt->fetchAll();
    }

    public function getByMesYRamo(int $agenteId, string $fechaIni, string $fechaFin, ?string $ramo = null): array
    {
        // Si ramo es null devuelve todas (equivale a getByMes)
        if ($ramo === null) {
            return $this->getByMes($agenteId, $fechaIni, $fechaFin);
        }

        $stmt = $this->db()->prepare(
            "SELECT ci.*,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.correo AS cliente_correo, cl.telefono AS cliente_telefono
             FROM citas ci JOIN clientes cl ON cl.id = ci.cliente_id
             WHERE cl.agente_id = :agente_id AND ci.ramo = :ramo
               AND ci.fecha BETWEEN :fecha_ini AND :fecha_fin" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha ASC, ci.hora ASC"
        );
        $stmt->execute($this->bindEmpresa([
            'agente_id' => $agenteId, 'ramo' => $ramo,
            'fecha_ini' => $fechaIni, 'fecha_fin' => $fechaFin,
        ]));
        return $stmt->fetchAll();
    }

    public function getProximas(int $agenteId, int $limit = 8): array
    {
        $stmt = $this->db()->prepare(
            "SELECT ci.*,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.telefono AS cliente_telefono
             FROM citas ci JOIN clientes cl ON cl.id = ci.cliente_id
             WHERE cl.agente_id = :agente_id AND ci.estado = 'programada'
               AND ci.fecha >= CURDATE()" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha ASC, ci.hora ASC LIMIT :limit"
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId, 'limit' => $limit]));
        return $stmt->fetchAll();
    }

    public function getProximasYRamo(int $agenteId, ?string $ramo = null, int $limit = 8): array
    {
        if ($ramo === null) {
            return $this->getProximas($agenteId, $limit);
        }

        $stmt = $this->db()->prepare(
            "SELECT ci.*,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.telefono AS cliente_telefono
             FROM citas ci JOIN clientes cl ON cl.id = ci.cliente_id
             WHERE cl.agente_id = :agente_id AND ci.ramo = :ramo
               AND ci.estado = 'programada' AND ci.fecha >= CURDATE()" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha ASC, ci.hora ASC LIMIT :limit"
        );
        $stmt->execute($this->bindEmpresa([
            'agente_id' => $agenteId, 'ramo' => $ramo, 'limit' => $limit,
        ]));
        return $stmt->fetchAll();
    }

    public function getStatsByMes(int $agenteId, string $fechaIni, string $fechaFin, ?string $ramo = null): array
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(estado='programada') AS programadas,
                    SUM(estado='completada') AS completadas,
                    SUM(estado='cancelada')  AS canceladas,
                    SUM(estado='vencida')    AS vencidas
             FROM citas
             WHERE agente_id = :agente_id
               AND fecha BETWEEN :fecha_ini AND :fecha_fin {$ramoFilter}" . $this->sqlEmpresa()
        );
        $params = ['agente_id' => $agenteId, 'fecha_ini' => $fechaIni, 'fecha_fin' => $fechaFin];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        $d = $stmt->fetch();
        return [
            'total'       => (int)($d['total']       ?? 0),
            'programadas' => (int)($d['programadas'] ?? 0),
            'completadas' => (int)($d['completadas'] ?? 0),
            'canceladas'  => (int)($d['canceladas']  ?? 0),
            'vencidas'    => (int)($d['vencidas']    ?? 0),
        ];
    }

    public function countPendientes(int $agenteId, ?string $ramo = null): int
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) FROM citas
             WHERE agente_id = :agente_id AND estado = 'programada'
               AND fecha >= CURDATE() {$ramoFilter}" . $this->sqlEmpresa()
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        return (int) $stmt->fetchColumn();
    }

    public function countCompletadas(int $agenteId): int
    {
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) FROM citas
             WHERE agente_id = :agente_id AND estado = 'completada'" . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId]));
        return (int) $stmt->fetchColumn();
    }

    public function getCitaActivaByClienteId(int $clienteId): ?array
    {
        $stmt = $this->db()->prepare(
            "SELECT ci.id, ci.fecha, ci.hora, ci.tipo, ci.estado, ci.agente_id,
                    CONCAT(a.nombre,' ',a.apellido) AS agente_nombre
             FROM citas ci JOIN agentes a ON a.id = ci.agente_id
             WHERE ci.cliente_id = :cliente_id AND ci.estado = 'programada'
               AND ci.fecha >= CURDATE()" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha ASC, ci.hora ASC LIMIT 1"
        );
        $stmt->execute($this->bindEmpresa(['cliente_id' => $clienteId]));
        return $stmt->fetch() ?: null;
    }

    public function getByClienteId(int $clienteId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT ci.*, CONCAT(a.nombre,' ',a.apellido) AS agente_nombre
             FROM citas ci
             LEFT JOIN agentes a ON a.id = ci.agente_id
             WHERE ci.cliente_id = :cliente_id" . $this->sqlEmpresa('ci') . "
             ORDER BY ci.fecha DESC, ci.hora DESC"
        );
        $stmt->execute($this->bindEmpresa(['cliente_id' => $clienteId]));
        return $stmt->fetchAll() ?: [];
    }

    public function getClientesParaSelector(int $agenteId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, nombre, apellido_paterno, apellido_materno
             FROM clientes WHERE agente_id = :agente_id' . $this->sqlEmpresa() . '
             ORDER BY nombre ASC'
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId]));
        return $stmt->fetchAll();
    }

    // ── Mutaciones ────────────────────────────────────────────────────────────

    public function crear(int $clienteId, int $agenteId, string $tipo, string $fecha, string $hora, string $comentarios = '', string $ramo = 'autos', string $estado = 'programada'): int
    {
        return $this->insert([
            'cliente_id'  => $clienteId,
            'agente_id'   => $agenteId,
            'tipo'        => $tipo,
            'fecha'       => $fecha,
            'hora'        => $hora,
            'comentarios' => $comentarios,
            'ramo'        => $ramo,
            'estado'      => $estado
        ]);
    }

    public function updateEstado(int $citaId, int $agenteId, string $estado): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE citas SET estado = :estado WHERE id = :id AND agente_id = :agente_id'
            . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa([
            'estado' => $estado, 'id' => $citaId, 'agente_id' => $agenteId,
        ]));
        return $stmt->rowCount() > 0;
    }

    public function clientePerteneceAAgente(int $clienteId, int $agenteId): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT id FROM clientes WHERE id = :id AND agente_id = :agente_id' . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['id' => $clienteId, 'agente_id' => $agenteId]));
        return (bool) $stmt->fetch();
    }

    /**
     * Marca como 'vencida' todas las citas 'programada' cuya fecha+hora ya pasó.
     * Llamar desde el cron VencerCitas.php (cada hora o diariamente).
     * Requiere que la columna estado incluya 'vencida' en el ENUM.
     *
     * @return int Número de citas vencidas en esta ejecución.
     */
    public function vencerCitasPasadas(): int
    {
        $stmt = $this->db()->prepare(
            "UPDATE citas
             SET estado = 'vencida'
             WHERE estado = 'programada'
               AND TIMESTAMP(fecha, hora) < NOW()" . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa());
        return $stmt->rowCount();
    }

}
