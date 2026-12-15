<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\Suscripcion;
use Database\Connection;
use DateTimeImmutable;
use PDO;

/**
 * Los números del panel de ventas del propietario.
 *
 * Dos miradas, las dos sobre TODAS las agencias (por eso cada consulta va
 * marcada tenant-ok: es el único lugar del CRM que suma entre empresas, y
 * solo lo abre Roles::EMPRESAS_VER):
 *
 *   plataforma()  lo que vende Libertyfin: altas, pruebas, pagos, ingresos,
 *                 vencimientos y distribuidores.
 *   agencias()    lo que venden las agencias: leads, cotizaciones, pólizas
 *                 emitidas y prima, por agencia, ramo, aseguradora y asesor.
 *
 * Las fechas se calculan en PHP y viajan como parámetros: así las consultas
 * no dependen de funciones de fecha de un motor en particular.
 */
final class PlataformaModel
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Connection::getConnection();
    }

    // ── Ventas de la plataforma ───────────────────────────────────────────────

    /** @return array<string,mixed> */
    public function plataforma(?DateTimeImmutable $hoy = null): array
    {
        $hoy = ($hoy ?? new DateTimeImmutable('today'))->setTime(0, 0);

        // tenant-ok: panel del propietario, todas las agencias
        $empresas = $this->db->query(
            "SELECT e.id, e.nombre, e.origen, e.ref_distribuidor, e.correo_contacto, e.contacto_nombre,
                    e.telefono, e.prueba_hasta, e.pagado_hasta, e.creado_en
               FROM empresas e
              WHERE e.activo = 1 AND e.eliminado_en IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);

        // Último pago de cada agencia, para el ingreso mensual recurrente.
        // tenant-ok: panel del propietario, todas las agencias
        $ultimos = $this->db->query(
            'SELECT p.empresa_id, p.monto, p.meses FROM suscripcion_pagos p
              WHERE p.id IN (SELECT MAX(id) FROM suscripcion_pagos GROUP BY empresa_id)'
        )->fetchAll(PDO::FETCH_ASSOC);
        $mensualDe = [];
        foreach ($ultimos as $u) {
            $mensualDe[(int) $u['empresa_id']] = $u['monto'] !== null && (int) $u['meses'] > 0
                ? (float) $u['monto'] / (int) $u['meses'] : 0.0;
        }

        $conteo = array_fill_keys([Suscripcion::PRUEBA, Suscripcion::ACTIVA, Suscripcion::VENCIDA, Suscripcion::SIN_VENCIMIENTO], 0);
        $mrr = 0.0;
        $porVencer = [];
        foreach ($empresas as $e) {
            $s = Suscripcion::estadoDe($e, $hoy);
            $conteo[$s['estado']]++;
            if ($s['estado'] === Suscripcion::ACTIVA) {
                $mrr += $mensualDe[(int) $e['id']] ?? 0.0;
            }
            if (in_array($s['estado'], [Suscripcion::PRUEBA, Suscripcion::ACTIVA], true) && $s['dias'] !== null && $s['dias'] <= 7) {
                $porVencer[] = $e + ['suscripcion' => $s];
            }
        }
        usort($porVencer, static fn(array $a, array $b): int => $a['suscripcion']['dias'] <=> $b['suscripcion']['dias']);

        // Conversión: de las pruebas que ya terminaron (últimos 180 días),
        // cuántas pagaron alguna vez.
        $desde180 = $hoy->modify('-180 days')->format('Y-m-d');
        // tenant-ok: panel del propietario, todas las agencias
        $conv = $this->db->prepare(
            "SELECT COUNT(*) AS terminadas,
                    SUM(CASE WHEN EXISTS (SELECT 1 FROM suscripcion_pagos p WHERE p.empresa_id = e.id AND p.monto > 0) THEN 1 ELSE 0 END) AS pagaron
               FROM empresas e
              WHERE e.origen = 'landing' AND e.eliminado_en IS NULL
                AND e.prueba_hasta IS NOT NULL AND e.prueba_hasta < ? AND e.prueba_hasta >= ?"
        );
        $conv->execute([$hoy->format('Y-m-d'), $desde180]);
        $c = $conv->fetch(PDO::FETCH_ASSOC) ?: ['terminadas' => 0, 'pagaron' => 0];

        // Series de 12 meses (altas por origen e ingresos).
        $meses = [];
        $inicio = $hoy->modify('first day of this month')->modify('-11 months');
        for ($i = 0; $i < 12; $i++) {
            $meses[$inicio->modify("+{$i} months")->format('Y-m')] = ['landing' => 0, 'panel' => 0, 'ingreso' => 0.0];
        }
        $desdeSerie = $inicio->format('Y-m-d');

        // tenant-ok: panel del propietario, todas las agencias
        $altas = $this->db->prepare(
            "SELECT SUBSTR(creado_en, 1, 7) AS mes, origen, COUNT(*) AS n
               FROM empresas WHERE eliminado_en IS NULL AND creado_en >= ?
              GROUP BY SUBSTR(creado_en, 1, 7), origen"
        );
        $altas->execute([$desdeSerie]);
        foreach ($altas->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if (isset($meses[$a['mes']])) {
                $meses[$a['mes']][$a['origen'] === 'landing' ? 'landing' : 'panel'] += (int) $a['n'];
            }
        }

        // tenant-ok: panel del propietario, todas las agencias
        $ing = $this->db->prepare(
            'SELECT SUBSTR(pagado_en, 1, 7) AS mes, SUM(COALESCE(monto, 0)) AS total
               FROM suscripcion_pagos WHERE pagado_en >= ?
              GROUP BY SUBSTR(pagado_en, 1, 7)'
        );
        $ing->execute([$desdeSerie]);
        foreach ($ing->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($meses[$r['mes']])) {
                $meses[$r['mes']]['ingreso'] = (float) $r['total'];
            }
        }

        // Distribuidores: cuántas agencias trajo cada uno y cuántas pagan.
        $dist = [];
        foreach ($empresas as $e) {
            $ref = (string) ($e['ref_distribuidor'] ?? '');
            if ($ref === '') {
                continue;
            }
            $dist[$ref] ??= ['ref' => $ref, 'altas' => 0, 'pagando' => 0];
            $dist[$ref]['altas']++;
            if (Suscripcion::estadoDe($e, $hoy)['estado'] === Suscripcion::ACTIVA) {
                $dist[$ref]['pagando']++;
            }
        }
        usort($dist, static fn(array $a, array $b): int => [$b['pagando'], $b['altas']] <=> [$a['pagando'], $a['altas']]);

        // tenant-ok: panel del propietario, todas las agencias
        $pagos = $this->db->query(
            'SELECT p.pagado_en, p.monto, p.meses, p.origen, p.metodo, p.referencia, p.cubre_hasta, e.nombre AS agencia
               FROM suscripcion_pagos p JOIN empresas e ON e.id = p.empresa_id
              ORDER BY p.pagado_en DESC, p.id DESC LIMIT 10'
        )->fetchAll(PDO::FETCH_ASSOC);

        $mesActual = $hoy->format('Y-m');

        return [
            'agencias'        => count($empresas),
            'estados'         => $conteo,
            'mrr'             => round($mrr, 2),
            'ingreso_mes'     => $meses[$mesActual]['ingreso'] ?? 0.0,
            'ingreso_12m'     => array_sum(array_column($meses, 'ingreso')),
            'pruebas_terminadas' => (int) $c['terminadas'],
            'pruebas_pagaron'    => (int) $c['pagaron'],
            'conversion'      => (int) $c['terminadas'] > 0 ? round(100 * (int) $c['pagaron'] / (int) $c['terminadas'], 1) : null,
            'meses'           => $meses,
            'por_vencer'      => array_slice($porVencer, 0, 15),
            'distribuidores'  => array_slice($dist, 0, 15),
            'ultimos_pagos'   => $pagos,
        ];
    }

    // ── Ventas de las agencias ────────────────────────────────────────────────

    /**
     * @param int $dias ventana hacia atrás desde hoy (7, 30, 90, 365)
     * @return array<string,mixed>
     */
    public function agencias(int $dias = 30, ?DateTimeImmutable $hoy = null): array
    {
        $hoy   = ($hoy ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $desde = $hoy->modify('-' . ($dias - 1) . ' days')->format('Y-m-d 00:00:00');
        $hasta = $hoy->modify('+1 day')->format('Y-m-d 00:00:00');

        // Pólizas emitidas en la ventana, con su prima (la de su cotización).
        // tenant-ok: panel del propietario, todas las agencias
        $polizasSql = "FROM polizas p
                       LEFT JOIN cotizaciones c ON c.id = p.cotizacion_id
                      WHERE p.eliminado_en IS NULL AND COALESCE(p.estado, '') <> 'cancelada'
                        AND COALESCE(p.emitido_en, p.subido_en) >= ? AND COALESCE(p.emitido_en, p.subido_en) < ?";

        $porEmpresa = [];
        $fila = static function (int $id) use (&$porEmpresa): void {
            $porEmpresa[$id] ??= ['leads' => 0, 'cotizaciones' => 0, 'polizas' => 0, 'prima' => 0.0];
        };

        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare('SELECT empresa_id, COUNT(*) AS n FROM clientes WHERE fecha_registro >= ? AND fecha_registro < ? GROUP BY empresa_id');
        $q->execute([$desde, $hasta]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $fila((int) $r['empresa_id']); $porEmpresa[(int) $r['empresa_id']]['leads'] = (int) $r['n']; }

        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare('SELECT empresa_id, COUNT(*) AS n FROM cotizaciones WHERE eliminado_en IS NULL AND fecha_creacion >= ? AND fecha_creacion < ? GROUP BY empresa_id');
        $q->execute([$desde, $hasta]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $fila((int) $r['empresa_id']); $porEmpresa[(int) $r['empresa_id']]['cotizaciones'] = (int) $r['n']; }

        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare("SELECT p.empresa_id, COUNT(*) AS n, SUM(COALESCE(c.precio, 0)) AS prima {$polizasSql} GROUP BY p.empresa_id");
        $q->execute([$desde, $hasta]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fila((int) $r['empresa_id']);
            $porEmpresa[(int) $r['empresa_id']]['polizas'] = (int) $r['n'];
            $porEmpresa[(int) $r['empresa_id']]['prima']   = (float) $r['prima'];
        }

        // Datos de cada agencia (también las que no vendieron nada).
        // tenant-ok: panel del propietario, todas las agencias
        $empresas = $this->db->query(
            "SELECT e.id, e.nombre, e.prueba_hasta, e.pagado_hasta,
                    (SELECT COUNT(*) FROM agentes a WHERE a.empresa_id = e.id AND COALESCE(a.activo,1) = 1) AS usuarios,
                    (SELECT MAX(a.ultimo_acceso) FROM agentes a WHERE a.empresa_id = e.id) AS ultimo_acceso
               FROM empresas e WHERE e.activo = 1 AND e.eliminado_en IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);

        $tabla = [];
        foreach ($empresas as $e) {
            $n = $porEmpresa[(int) $e['id']] ?? ['leads' => 0, 'cotizaciones' => 0, 'polizas' => 0, 'prima' => 0.0];
            $tabla[] = $n + [
                'id'            => (int) $e['id'],
                'nombre'        => (string) $e['nombre'],
                'usuarios'      => (int) $e['usuarios'],
                'ultimo_acceso' => $e['ultimo_acceso'],
                'suscripcion'   => Suscripcion::estadoDe($e, $hoy),
                'conversion'    => $n['leads'] > 0 ? round(100 * $n['polizas'] / $n['leads'], 1) : null,
            ];
        }
        usort($tabla, static fn(array $a, array $b): int => [$b['prima'], $b['polizas'], $b['leads']] <=> [$a['prima'], $a['polizas'], $a['leads']]);

        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare("SELECT COALESCE(NULLIF(c.ramo, ''), 'sin_ramo') AS clave, COUNT(*) AS n, SUM(COALESCE(c.precio, 0)) AS prima {$polizasSql}
                                  GROUP BY COALESCE(NULLIF(c.ramo, ''), 'sin_ramo') ORDER BY prima DESC");
        $q->execute([$desde, $hasta]);
        $ramos = $q->fetchAll(PDO::FETCH_ASSOC);

        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare("SELECT COALESCE(NULLIF(p.compania, ''), NULLIF(c.compania, ''), 'Sin aseguradora') AS clave,
                                        COUNT(*) AS n, SUM(COALESCE(c.precio, 0)) AS prima {$polizasSql}
                                  GROUP BY COALESCE(NULLIF(p.compania, ''), NULLIF(c.compania, ''), 'Sin aseguradora')
                                  ORDER BY prima DESC LIMIT 12");
        $q->execute([$desde, $hasta]);
        $aseguradoras = $q->fetchAll(PDO::FETCH_ASSOC);

        $conAgente = str_replace(
            'LEFT JOIN cotizaciones c ON c.id = p.cotizacion_id',
            'LEFT JOIN cotizaciones c ON c.id = p.cotizacion_id
                       LEFT JOIN agentes a ON a.id = p.agente_id
                       LEFT JOIN empresas e ON e.id = p.empresa_id',
            $polizasSql
        );
        // tenant-ok: panel del propietario, todas las agencias
        $q = $this->db->prepare("SELECT p.agente_id, a.nombre, a.apellido, e.nombre AS agencia,
                                        COUNT(*) AS n, SUM(COALESCE(c.precio, 0)) AS prima
                                   {$conAgente} AND p.agente_id IS NOT NULL
                                  GROUP BY p.agente_id, a.nombre, a.apellido, e.nombre
                                  ORDER BY prima DESC, n DESC LIMIT 10");
        $q->execute([$desde, $hasta]);
        $asesores = $q->fetchAll(PDO::FETCH_ASSOC);

        $tot = ['leads' => 0, 'cotizaciones' => 0, 'polizas' => 0, 'prima' => 0.0];
        foreach ($tabla as $t) {
            foreach ($tot as $k => $_) {
                $tot[$k] += $t[$k];
            }
        }

        return [
            'dias'         => $dias,
            'desde'        => substr($desde, 0, 10),
            'totales'      => $tot + ['conversion' => $tot['leads'] > 0 ? round(100 * $tot['polizas'] / $tot['leads'], 1) : null],
            'por_agencia'  => $tabla,
            'ramos'        => $ramos,
            'aseguradoras' => $aseguradoras,
            'asesores'     => $asesores,
        ];
    }
}
