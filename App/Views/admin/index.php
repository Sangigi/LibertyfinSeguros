<?php
declare(strict_types=1);

use App\Security\SessionManager;
use App\Models\{AgentModel, CatalogoModel, CotizacionModel};
use Database\Connection;

// Capturar cualquier excepción PHP en peticiones AJAX y devolver JSON legible
// SIN filtrar detalles internos (stack trace, nombre de archivo, mensaje de BD).
set_exception_handler(function(\Throwable $e) {
    // Registrar siempre el detalle completo en el log del servidor
    error_log('[admin exception] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    if (!headers_sent()) header('Content-Type: application/json');
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($isPost) {
        // JSON: solo un mensaje genérico, nunca detalles de BD o rutas internas
        echo json_encode([
            'ok'  => false,
            'msg' => 'Error interno del servidor. Inténtalo de nuevo.',
        ]);
    } else {
        // Vista HTML (navegación normal): mensaje genérico sin stacktrace
        echo '<div style="background:#fee2e2;color:#7f1d1d;padding:20px;font-family:monospace;border-radius:8px;margin:20px;">
              <b>Error interno.</b> Consulta el log del servidor para más detalles.</div>';
    }
    exit;
});

SessionManager::requireRole('coordinador', '/login');

$agenteId    = SessionManager::getAgentId();
$agente      = SessionManager::getAgentData();
$isSuperadmin= SessionManager::isSuperadmin();
$_agenteRol  = $agente['rol'] ?? 'coordinador';

// Roles que esta persona puede dar o tocar: solo los que están por debajo
// del suyo. Un administrador de empresa no puede crear, ascender ni editar a
// otro administrador, ni fabricar un propietario de plataforma.
$rolesAsignables = \App\Security\Roles::asignablesPor($_agenteRol);
$puestosAsignables = array_filter(
    AgentModel::PUESTOS,
    static fn(array $p): bool => in_array($p['rol_base'], $rolesAsignables, true)
);

// Empresa activa: el SQL a mano de esta vista se acota explícitamente a ella.
$empresaId   = \App\Security\Tenant::requireId();

$agentModel  = new AgentModel();
$cotModel    = new CotizacionModel();

// ── PASO 5 — PDF Checklist Emisión ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['accion'] ?? '') === 'emi_pdf_checklist') {
    $cotId = (int)($_GET['cotizacion_id'] ?? 0);
    if (!$cotId) { header('Location: /admin?tab=emision'); exit; }

    $db = Connection::getConnection();

    $stCot = $db->prepare(
        "SELECT c.id, c.folio, c.ramo, c.compania, c.tipo_cobertura,
                c.periodicidad,
                CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',COALESCE(cl.apellido_materno,'')) AS cliente_nombre,
                CONCAT(a.nombre,' ',a.apellido) AS asesor_nombre,
                -- Detectar si es renovación por folio terminado en -R o tipo_cobertura que empiece con Renovación
                (CASE WHEN c.folio LIKE '%-R' OR c.tipo_cobertura LIKE 'Renovación%' THEN 1 ELSE 0 END) AS es_renovacion,
                -- Número de póliza anterior (extraído del tipo_cobertura \"Renovación - XXXXX\")
                TRIM(REPLACE(c.tipo_cobertura, 'Renovación - ', '')) AS num_poliza_anterior
         FROM cotizaciones c
         JOIN clientes cl ON cl.id = c.cliente_id
         JOIN agentes  a  ON a.id  = c.agente_id
         WHERE c.id = ? AND c.empresa_id = ?"
    );
    $stCot->execute([$cotId, $empresaId]);
    $cot = $stCot->fetch(\PDO::FETCH_ASSOC);
    if (!$cot) { header('Location: /admin?tab=emision'); exit; }

    $stDocs = $db->prepare(
        "SELECT tipo_documento, nombre_original, nombre_archivo, subido_en
         FROM cotizacion_archivos
         WHERE cotizacion_id = ? AND empresa_id = ? AND eliminado_en IS NULL
         ORDER BY subido_en ASC"
    );
    $stDocs->execute([$cotId, $empresaId]);
    $docs = $stDocs->fetchAll(\PDO::FETCH_ASSOC);
    $docsMap = [];
    foreach ($docs as $d) {
        $docsMap[$d['tipo_documento']] = $d;
    }
    if (!isset($docsMap['comprobante_pago'])) {
        $syn = CotizacionModel::syntheticComprobantePagoDesdeTablaPagos($db, $cotId);
        if ($syn) {
            $docsMap['comprobante_pago'] = $syn;
        }
    }

    if (!isset($docsMap['comprobante_pago'])) {
        $stComp2 = $db->prepare(
            "SELECT nombre_original, nombre_archivo, creado_en AS subido_en
             FROM cotizacion_comprobantes_pago
             WHERE cotizacion_id = ? AND empresa_id = ? AND eliminado_en IS NULL
             ORDER BY creado_en DESC LIMIT 1"
        );
        $stComp2->execute([$cotId, $empresaId]);
        $comp2 = $stComp2->fetch(\PDO::FETCH_ASSOC);
        if ($comp2) {
            $docsMap['comprobante_pago'] = $comp2;
        }
    }
    
    $stCk = $db->prepare(
        "SELECT doc_tipo, estado, nota, actualizado_en AS revisado_en
         FROM emi_checklist
         WHERE cotizacion_id = ? AND empresa_id = ?"
    );
    $stCk->execute([$cotId, $empresaId]);
    $ck = $stCk->fetchAll(\PDO::FETCH_ASSOC);
    $ckMap = [];
    foreach ($ck as $c) $ckMap[$c['doc_tipo']] = $c;

    $esRenovacion = !empty($cot['es_renovacion']);
    $numPolizaAnterior = $cot['num_poliza_anterior'] ?? '';
    // Si es renovación, el cliente ya tiene sus documentos personales de la emisión anterior
    // Solo se requiere la póliza nueva y el comprobante de pago
    $REQS_RENOVACION = [
        'autos'          => ['comprobante_pago'],
        'vida'           => ['comprobante_pago'],
        'gastos_medicos' => ['comprobante_pago'],
    ];
    $ramo = $cot['ramo'] ?: 'autos';
    // Póliza nueva: los documentos que el catálogo de la empresa exige en el
    // ramo, más el comprobante de pago. Los nombres, también del catálogo.
    $requeridos = $esRenovacion
        ? ($REQS_RENOVACION[$ramo] ?? $REQS_RENOVACION['autos'])
        : CotizacionModel::documentosEmision($ramo);
    $tipoLabel  = CotizacionModel::etiquetasDocumento($ramo);
    $all = array_values(array_unique(array_merge($requeridos, array_keys($docsMap))));

    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= asset_url('images/logo.png') ?>">
    <title>Checklist <?= $esRenovacion ? 'Renovación' : 'de Emisión' ?> — <?= htmlspecialchars($cot['folio'] ?? ('#'.$cotId)) ?></title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 12px; color: #1e293b; background: #f8fafc; }
        .toolbar-screen { background: #0a0f1c; padding: 10px 32px; display: flex; gap: 12px; align-items: center; border-bottom: 3px solid #f3c332; }
        .toolbar-screen button { padding: 8px 20px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; border: none; transition: opacity .15s; }
        .toolbar-screen button:hover { opacity: .85; }
        .btn-print { background: #f3c332; color: #0a0f1c; }
        .btn-back  { background: rgba(255,255,255,.1); color: #fff; border: 1px solid rgba(255,255,255,.2) !important; }
        .toolbar-screen span { font-size: 11px; color: rgba(255,255,255,.5); margin-left: 8px; }
        .doc-header { background: linear-gradient(135deg, #0a0f1c 0%, #1a2744 100%); padding: 28px 40px; display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap; }
        .brand { display: flex; align-items: center; gap: 16px; }
        .brand-text h1 { font-size: 22px; font-weight: 900; color: #fff; letter-spacing: -.5px; }
        .brand-text p { font-size: 11px; color: rgba(255,255,255,.45); letter-spacing: .8px; text-transform: uppercase; margin-top: 2px; }
        .doc-meta { text-align: right; }
        .doc-meta .folio-badge { display: inline-block; background: #f3c332; color: #0a0f1c; font-family: 'Courier New', monospace; font-size: 14px; font-weight: 900; padding: 6px 16px; border-radius: 6px; letter-spacing: .5px; margin-bottom: 6px; }
        .doc-meta p { font-size: 11px; color: rgba(255,255,255,.55); line-height: 1.6; }
        .info-strip { background: #fff; border-bottom: 2px solid #f3c332; padding: 16px 40px; display: flex; gap: 40px; flex-wrap: wrap; }
        .info-strip .item { display: flex; flex-direction: column; gap: 2px; }
        .info-strip .label { font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; letter-spacing: .6px; }
        .info-strip .value { font-size: 13px; font-weight: 600; color: #0f172a; }
        .content { padding: 28px 40px; }
        .section-title { font-size: 11px; font-weight: 800; color: #f3c332; text-transform: uppercase; letter-spacing: .8px; margin-bottom: 14px; padding-bottom: 6px; border-bottom: 2px solid #f3c332; display: flex; align-items: center; gap: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        thead tr { background: linear-gradient(90deg, #0a0f1c, #1a2744); }
        thead th { padding: 11px 14px; text-align: left; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: rgba(255,255,255,.85); }
        tbody tr:nth-child(even) { background: #f8fafc; }
        tbody tr:hover { background: #fef9e7; }
        tbody td { padding: 10px 14px; border-bottom: 1px solid #e2e8f0; font-size: 12px; vertical-align: middle; }
        tbody tr:last-child td { border-bottom: none; }
        .pill { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .4px; }
        .pill-ok   { background: #dcfce7; color: #166534; }
        .pill-pend { background: #f1f5f9; color: #334155; }
        .pill-rej  { background: #fff7ed; color: #9a3412; }
        .pill-miss { background: #fee2e2; color: #991b1b; }
        .req-star  { color: #dc2626; font-weight: 900; margin-left: 3px; }
        .doc-footer { margin: 0 40px 24px; padding: 14px 0; border-top: 2px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; }
        .doc-footer span { font-size: 10px; color: #94a3b8; }
        .doc-footer .gold { color: #b8960a; font-weight: 700; }
        .progress-bar-wrap { background: #f1f5f9; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
        .progress-stat { display: flex; flex-direction: column; align-items: center; }
        .progress-stat .num { font-size: 22px; font-weight: 900; color: #0a0f1c; line-height: 1; }
        .progress-stat .lbl { font-size: 9px; color: #94a3b8; text-transform: uppercase; letter-spacing: .5px; margin-top: 2px; }
        .progress-bar-outer { flex: 1; min-width: 120px; height: 8px; background: #e2e8f0; border-radius: 99px; overflow: hidden; }
        .progress-bar-inner { height: 100%; background: linear-gradient(90deg, #f3c332, #e0a800); border-radius: 99px; }
        @media print { body { background: #fff; } .toolbar-screen { display: none !important; } .doc-header, thead tr, .pill { -webkit-print-color-adjust: exact; print-color-adjust: exact; } @page { margin: 8mm; size: A4 portrait; } }
    </style>
</head>
<body>
<div class="toolbar-screen">
    <button class="btn-back"  id="emiCkBack">← Volver</button>
    <button class="btn-print" id="emiCkPrint"><?= icono('printer') ?> Guardar como PDF</button>
    <span>Imprimir → Destino: «Guardar como PDF»</span>
</div>
<script src="<?= asset_url('js/emi_checklist_pdf.js') ?>" defer></script>
<div class="doc-header">
    <div class="brand">
        <div style="background:none;box-shadow:none;padding:0;width:auto;height:auto;">
            <img src="<?= asset_url('images/logo_blanco.png') ?>" alt="LuxSeguros" style="height:52px;width:auto;object-fit:contain;">
        </div>
        <div class="brand-text">
            <h1>CRM Seguros</h1>
            <p>Sistema de Gestión de Seguros</p>
        </div>
    </div>
    <div class="doc-meta">
        <div class="folio-badge"><?= htmlspecialchars($cot['folio'] ?? ('#'.$cotId)) ?></div>
        <p><?= $esRenovacion ? icono('arrow-repeat') . ' Checklist de Renovación' : 'Checklist de Emisión' ?></p>
        <p>Generado: <?= date('d/m/Y H:i') ?></p>
        <p>Coordinador: <?= htmlspecialchars(($agente['nombre'] ?? '') . ' ' . ($agente['apellido'] ?? '')) ?></p>
    </div>
</div>
<?php if ($esRenovacion): ?>
<div style="background:#fef3c7;border-left:4px solid #f59e0b;padding:12px 40px;display:flex;align-items:center;gap:12px;font-size:13px;color:#92400e;">
    <span style="font-size:18px;"><?= icono('arrow-repeat') ?></span>
    <div>
        <strong>Renovación de póliza</strong> — Esta emisión es una renovación.
        <?php if ($numPolizaAnterior && strpos($numPolizaAnterior, 'Renovación') === false): ?>
        Póliza anterior: <span style="font-family:'Courier New',monospace;font-weight:800;background:rgba(0,0,0,.08);padding:2px 8px;border-radius:4px;"><?= htmlspecialchars($numPolizaAnterior) ?></span>.
        <?php endif; ?>
        Los documentos del cliente (INE, domicilio, etc.) ya obran en el expediente de la emisión original.
    </div>
</div>
<?php endif; ?>
<div class="info-strip">
    <div class="item"><span class="label">Cliente</span><span class="value"><?= htmlspecialchars((string) ($cot['cliente_nombre'] ?? '')) ?></span></div>
    <div class="item"><span class="label">Asesor</span><span class="value"><?= htmlspecialchars((string) ($cot['asesor_nombre'] ?? '')) ?></span></div>
    <div class="item"><span class="label">Ramo</span><span class="value"><?= htmlspecialchars(CotizacionModel::etiquetasRamo()[$ramo] ?? ucfirst(str_replace('_',' ', $ramo))) ?></span></div>
    <div class="item"><span class="label">Compañía</span><span class="value"><?= htmlspecialchars($cot['compania'] ?? '—') ?></span></div>
    <div class="item">
        <span class="label"><?= $esRenovacion ? 'Tipo' : 'Tipo de cobertura' ?></span>
        <span class="value" style="<?= $esRenovacion ? 'color:#d97706;font-weight:800;' : '' ?>">
            <?php if ($esRenovacion): ?>
                <?= icono('arrow-repeat') ?> Renovación
                <?php if ($numPolizaAnterior && strpos($numPolizaAnterior, 'Renovación') === false): ?>
                <br><span style="font-size:11px;font-weight:600;font-family:'Courier New',monospace;color:#92400e;">Póliza ant.: <?= htmlspecialchars($numPolizaAnterior) ?></span>
                <?php endif; ?>
            <?php else: ?>
                <?= htmlspecialchars($cot['tipo_cobertura'] ?? '—') ?>
            <?php endif; ?>
        </span>
    </div>
    <div class="item"><span class="label">Periodicidad</span><span class="value"><?= ucfirst(htmlspecialchars($cot['periodicidad'] ?? '—')) ?></span></div>
</div>
<div class="content">
    <?php
    $totalReq  = count($requeridos);
    $presentes = count(array_filter($requeridos, fn($t) => isset($docsMap[$t])));
    $okCount = count(array_filter($all, fn($t) => isset($docsMap[$t]) && ($ckMap[$t]['estado'] ?? 'ok') !== 'rechazado'));
    $pct = $totalReq > 0 ? round($presentes / $totalReq * 100) : 0;
    ?>
    <div class="progress-bar-wrap">
        <div class="progress-stat"><span class="num"><?= $presentes ?>/<?= $totalReq ?></span><span class="lbl">Docs requeridos</span></div>
        <div class="progress-bar-outer"><div class="progress-bar-inner" style="width:<?= $pct ?>%;"></div></div>
        <div class="progress-stat"><span class="num" style="color:#16a34a;"><?= $okCount ?></span><span class="lbl">Marcados OK</span></div>
        <div class="progress-stat"><span class="num" style="color:#dc2626;"><?= count(array_filter($all, fn($t) => ($ckMap[$t]['estado'] ?? '') === 'rechazado')) ?></span><span class="lbl">Con observaciones</span></div>
    </div>
    <div class="section-title">Documentos del Expediente</div>
    <table>
        <thead><tr><th>Documento</th><th>Req.</th><th>Archivo subido</th><th>Fecha subida</th><th>Estado revisión</th><th>Nota del coordinador</th></tr></thead>
        <tbody>
        <?php foreach ($all as $tipo):
            $isReq  = in_array($tipo, $requeridos, true);
            $doc    = $docsMap[$tipo] ?? null;
            $ckr    = $ckMap[$tipo]   ?? null;
            $estado = $ckr['estado']  ?? 'pendiente';
            $hasDoc = (bool)$doc;
            $label  = $tipoLabel[$tipo] ?? $tipo;
            if (!$hasDoc && $isReq)        { $pillClass='pill-miss'; $pillTxt='⚠ Falta'; }
            elseif (!$hasDoc)              { $pillClass='pill-pend'; $pillTxt='—'; }
            elseif ($estado==='rechazado') { $pillClass='pill-rej';  $pillTxt='⚠ Obs.'; }
            else                           { $pillClass='pill-ok';   $pillTxt='✓ Subido'; }
        ?>
            <tr>
                <td><strong><?= htmlspecialchars($label) ?></strong><?php if ($isReq): ?><span class="req-star">*</span><?php endif; ?></td>
                <td><?= $isReq ? '<span style="color:red;font-weight:800;">●</span>' : '<span style="color:#cbd5e1;">○</span>' ?></td>
                <td style="font-size:11px;color:#475569;max-width:160px;word-break:break-word;"><?= $hasDoc ? htmlspecialchars($doc['nombre_original'] ?? $doc['nombre_archivo'] ?? '—') : '<em style="color:#94a3b8;">No subido</em>' ?></td>
                <td style="font-size:11px;white-space:nowrap;color:#64748b;"><?= !empty($doc['subido_en']) ? date('d/m/Y H:i', strtotime($doc['subido_en'])) : '—' ?></td>
                <td><span class="pill <?= $pillClass ?>"><?= $pillTxt ?></span></td>
                <td style="font-size:11px;color:#64748b;"><?= !empty($ckr['nota']) ? htmlspecialchars((string) ($ckr['nota'] ?? '')) : '<span style="color:#cbd5e1;">—</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<div class="doc-footer">
    <span><span class="gold">CRM Seguros</span> — Documento generado el <?= date('d/m/Y H:i') ?></span>
    <span style="color:#dc2626;font-size:9px;">● Requerido &nbsp;</span>
    <span>Confidencial — Uso interno</span>
</div>
</body>
</html>
    <?php
    exit;
}
// ─────────────────────────────────────────────────────────────────────────────

// ── AJAX ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion'])) {
    header('Content-Type: application/json');
    $a      = $_POST['accion'];
    $db     = Connection::getConnection();
    $soloSA = ['crear_agente','cambiar_rol','eliminar_agente','reactivar_agente','eliminar_cotizacion'];

    if (in_array($a, $soloSA, true) && !$isSuperadmin) {
        echo json_encode(['ok'=>false,'msg'=>'Solo el superadmin puede realizar esta acción.']); exit;
    }

    // ── MÓDULO EMISIÓN ────────────────────────────────────────────────────────
    if (str_starts_with($a, 'emi_')) {
        require __DIR__ . '/_ajax_emision.php';
        echo json_encode(['ok'=>false,'msg'=>'Acción de emisión no reconocida.']);
        exit;
    }

    // ── Desglose (drill-down) de origen de clientes y de leads por periodo ─────
    if ($a === 'detalle_origen_clientes') {
        $bucket = $_POST['bucket'] ?? '';
        if (!in_array($bucket, ['campana', 'formulario', 'manual'], true)) {
            echo json_encode(['ok'=>false,'msg'=>'Bucket inválido.']); exit;
        }
        $detalle = $agentModel->getDetalleOrigenMes($bucket);
        echo json_encode(['ok'=>true,'detalle'=>$detalle]); exit;
    }

    if ($a === 'detalle_leads_periodo') {
        $periodo = $_POST['periodo'] ?? '';
        if (!in_array($periodo, ['hoy','ayer','semana','semana_pasada','quincena','mes','mes_pasado'], true)) {
            echo json_encode(['ok'=>false,'msg'=>'Periodo inválido.']); exit;
        }
        $detalle = $agentModel->getDetalleClientesPeriodo($periodo);
        echo json_encode(['ok'=>true,'detalle'=>$detalle]); exit;
    }

    // ── Historial de pólizas (coordinador / SA) ────────────────────────────────
    if ($a === 'get_polizas_resumen') {
        $filtroAsesor = (int)($_POST['asesor_id'] ?? 0);
        $sql = 'SELECT p.id, p.cliente_id, p.cotizacion_id, p.agente_id,
                       p.compania, p.numero_poliza, p.fecha_inicio, p.fecha_fin,
                       p.frecuencia_renovacion, p.estado, p.notas,
                       p.nombre_original, p.subido_en, p.eliminado_en,
                       CONCAT(c.nombre," ",c.apellido_paterno) AS cliente_nombre,
                       c.id AS cliente_id_ref,
                       CONCAT(a.nombre," ",a.apellido) AS asesor_nombre,
                       DATEDIFF(p.fecha_fin, CURDATE()) AS dias_restantes,
                       CASE
                           WHEN cot.estado = "pagado"           THEN 1
                           WHEN cot.estado_pago = "confirmado"  THEN 1
                           WHEN ccp.id IS NOT NULL              THEN 1
                           WHEN cp.id IS NOT NULL               THEN 1
                           ELSE 0
                       END AS pago_confirmado,
                       COALESCE(ccp.metodo_pago, cot.metodo_pago) AS metodo_pago,
                       COALESCE(ccp.creado_en, cp.creado_en)      AS fecha_pago
                FROM polizas p
                JOIN clientes c   ON c.id  = p.cliente_id
                JOIN agentes  a   ON a.id  = p.agente_id
                LEFT JOIN cotizaciones                cot ON cot.id  = p.cotizacion_id
                LEFT JOIN cotizacion_comprobantes_pago ccp ON ccp.cotizacion_id = p.cotizacion_id AND ccp.eliminado_en IS NULL
                LEFT JOIN (SELECT cotizacion_id, MAX(id) AS max_id FROM cotizacion_pagos
                           WHERE empresa_id = ? GROUP BY cotizacion_id) cpmax
                          ON cpmax.cotizacion_id = p.cotizacion_id
                LEFT JOIN cotizacion_pagos cp ON cp.id = cpmax.max_id';

        // ▶ APLICAR EL TOGGLE DE PAPELERA AQUÍ
        $verEliminadas = !empty($_POST['ver_eliminadas']) && $isSuperadmin;
        $sql .= ' WHERE p.empresa_id = ? AND ' . ($verEliminadas ? 'p.eliminado_en IS NOT NULL' : 'p.eliminado_en IS NULL');

        // 1º el parámetro de la subconsulta del FROM, 2º el del WHERE principal.
        $params = [$empresaId, $empresaId];
        if ($filtroAsesor) { $sql .= ' AND p.agente_id = ?'; $params[] = $filtroAsesor; }
        $sql .= ' ORDER BY p.fecha_fin ASC LIMIT 500';
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            $polizas = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[admin/polizas PDO] ' . $e->getMessage());
            echo json_encode(['ok'=>false, 'msg'=>'Error al consultar pólizas.']);
            exit;
        } catch (Throwable $e) {
            error_log('[admin/polizas] ' . $e->getMessage());
            echo json_encode(['ok'=>false, 'msg'=>'Error interno.']);
            exit;
        }
        $pagadas    = array_values(array_filter($polizas, fn($p) => !empty($p['pago_confirmado'])));
        $pendientes = array_values(array_filter($polizas, fn($p) => empty($p['pago_confirmado']) && ($p['estado'] ?? '') !== 'vencida'));
        $vencer     = array_values(array_filter($polizas, fn($p) => is_numeric($p['dias_restantes']) && (int)$p['dias_restantes'] >= 0 && (int)$p['dias_restantes'] <= 30));
        echo json_encode([
            'ok'         => true,
            'total'      => count($polizas),
            'pagadas'    => count($pagadas),
            'pendientes' => count($pendientes),
            'por_vencer' => count($vencer),
            'polizas'    => array_values($polizas),
        ]);
        exit;
    }

    // ── Router de acciones POST ──────────────────────────────────────────────────

    if ($a === 'editar_agente_nombre') {
        $tid    = (int)($_POST['agente_id'] ?? 0);
        $nombre = trim($_POST['nombre'] ?? '');
        $apell  = trim($_POST['apellido'] ?? '');
        if (!$tid || !$nombre) { echo json_encode(['ok'=>false,'msg'=>'Datos inválidos.']); exit; }
        $rolObjetivo = $agentModel->getRol($tid);
        $puedeEditar = ($isSuperadmin && in_array($rolObjetivo, $rolesAsignables, true))
                    || ($_agenteRol === 'coordinador' && $rolObjetivo === 'asesor');
        if (!$puedeEditar) { echo json_encode(['ok'=>false,'msg'=>'Sin permiso.']); exit; }
        $db->prepare('UPDATE agentes SET nombre=?, apellido=? WHERE id=? AND empresa_id=?')->execute([$nombre, $apell, $tid, $empresaId]);
        echo json_encode(['ok'=>true]);

    } elseif ($a === 'cambiar_password_agente') {
        $tid = (int)($_POST['agente_id'] ?? 0);
        $pw  = trim($_POST['password'] ?? '');
        if (!$tid || strlen($pw) < 6) { echo json_encode(['ok'=>false,'msg'=>'Contraseña mínimo 6 caracteres.']); exit; }
        $rolObjetivo = $agentModel->getRol($tid);
        $puedeEditar = ($isSuperadmin && in_array($rolObjetivo, $rolesAsignables, true))
                    || ($_agenteRol === 'coordinador' && $rolObjetivo === 'asesor');
        if (!$puedeEditar) { echo json_encode(['ok'=>false,'msg'=>'Sin permiso.']); exit; }
        $db->prepare('UPDATE agentes SET contrasena=? WHERE id=? AND empresa_id=?')->execute([password_hash($pw, PASSWORD_BCRYPT), $tid, $empresaId]);
        // Contraseña nueva: los dispositivos que tenía recordados dejan de entrar solos.
        try { \App\Services\SesionRecordada::revocarDe($tid); } catch (\Throwable $e) { error_log('[admin] revocar recordadas: ' . $e->getMessage()); }
        echo json_encode(['ok'=>true]);

    } elseif ($a === 'get_historial_coordinador') {
        if (!$isSuperadmin) { echo json_encode(['ok'=>false,'msg'=>'Acceso denegado.']); exit; }
        $tid   = (int)($_POST['agente_id'] ?? 0);
        $limit = min((int)($_POST['limit'] ?? 50), 200);
        if (!$tid) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        try {
            $st = $db->prepare(
                "SELECT h.tipo, h.titulo, h.descripcion,
                        COALESCE(h.fecha, NOW()) AS fecha_registro,
                        c.folio,
                        CONCAT(cl.nombre,' ',cl.apellido_paterno) AS cliente_nombre
                 FROM historial_coordinador h
                 LEFT JOIN cotizaciones c  ON c.id  = h.cotizacion_id
                 LEFT JOIN clientes    cl ON cl.id = h.cliente_id
                 WHERE h.coordinador_id = ? AND h.empresa_id = ?
                 ORDER BY h.fecha DESC
                 LIMIT ?"
            );
            $st->execute([$tid, $empresaId, $limit]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['fecha_fmt'] = $r['fecha_registro']
                    ? date('d/m/Y H:i', strtotime($r['fecha_registro']))
                    : '—';
            }
            unset($r);
            echo json_encode(['ok'=>true,'historial'=>$rows]);
        } catch (\Throwable $eH) {
            error_log('[admin/historial] ' . $eH->getMessage());
            echo json_encode(['ok'=>false,'msg'=>'Error al consultar historial.']);
        }

    } elseif ($a === 'cambiar_rol') {
        $tid    = (int)($_POST['agente_id']??0);
        $puesto = trim($_POST['puesto']??$_POST['rol']??''); // 'rol' se acepta por compatibilidad
        if (!$tid || !isset(\App\Models\AgentModel::PUESTOS[$puesto])) { echo json_encode(['ok'=>false,'msg'=>'Datos inválidos.']); exit; }
        if ($tid === $agenteId) { echo json_encode(['ok'=>false,'msg'=>'No puedes cambiar tu propio rol.']); exit; }
        if (!isset($puestosAsignables[$puesto]) || !in_array($agentModel->getRol($tid), $rolesAsignables, true)) {
            echo json_encode(['ok'=>false,'msg'=>'No puedes asignar ese puesto ni cambiar el de alguien de tu nivel o superior.']); exit;
        }
        $agentModel->cambiarPuesto($tid, $puesto);
        echo json_encode(['ok'=>true]);

    } elseif ($a === 'crear_agente') {
        $n=trim($_POST['nombre']??''); $ap=trim($_POST['apellido']??'');
        $co=trim($_POST['correo']??''); $te=trim($_POST['telefono']??'');
        $pw=trim($_POST['password']??''); $puesto=trim($_POST['rol']??'asesor');
        if (!$n||!$ap||!$co||!$pw) { echo json_encode(['ok'=>false,'msg'=>'Faltan campos obligatorios.']); exit; }
        if (!filter_var($co, FILTER_VALIDATE_EMAIL)) { echo json_encode(['ok'=>false,'msg'=>'El correo no es válido.']); exit; }
        if (!isset($puestosAsignables[$puesto])) { echo json_encode(['ok'=>false,'msg'=>'No puedes asignar ese puesto.']); exit; }
        $errPw = \App\Models\InvitacionModel::validarPassword($pw);
        if ($errPw !== null) { echo json_encode(['ok'=>false,'msg'=>$errPw]); exit; }
        $rolBase = \App\Models\AgentModel::rolBaseDePuesto($puesto, 'asesor');
        $id = $agentModel->crear($n,$ap,strtolower($co),$te,$pw,$rolBase,$puesto);
        if ($id === 0) { echo json_encode(['ok'=>false,'msg'=>'No se creó: ya hay un usuario con ese correo en la empresa, o se alcanzó el máximo de usuarios del plan.']); exit; }
        echo json_encode(['ok'=>true,'id'=>$id]);

    } elseif ($a === 'eliminar_agente') {
        $tid=(int)($_POST['agente_id']??0);
        if (!$tid||$tid===$agenteId) { echo json_encode(['ok'=>false,'msg'=>'No puedes desactivarte a ti mismo.']); exit; }
        // Se reemplaza desactivar() por eliminar() para coincidir con AgentModel
        $agentModel->eliminar($tid);
        echo json_encode(['ok'=>true,'msg'=>'Asesor desactivado.']);

    } elseif ($a === 'reactivar_agente') {
        $tid=(int)($_POST['agente_id']??0);
        if (!$tid) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        $agentModel->reactivar($tid);
        echo json_encode(['ok'=>true,'msg'=>'Asesor reactivado.']);

    } elseif ($a === 'eliminar_cotizacion') {
        $cid=(int)($_POST['cotizacion_id']??0);
        if (!$cid) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        $cotModel->eliminar($cid, 0); // 0 = coordinador puede borrar cualquier cotización
        echo json_encode(['ok'=>true]);

    // ▶ NUEVO PARCHE I2: Restaurar póliza (Solo SA)
    } elseif ($a === 'restaurar_poliza') {
        if (!$isSuperadmin) { echo json_encode(['ok'=>false,'msg'=>'Solo SA.']); exit; }
        $pm = new \App\Models\PolizaModel();
        $ok = $pm->restaurar((int)($_POST['poliza_id'] ?? 0));
        echo json_encode(['ok' => $ok]);

    } elseif ($a === 'forzar_estado_cotizacion') {
        if (!$isSuperadmin) { echo json_encode(['ok'=>false,'msg'=>'Solo SA.']); exit; }
        $cotId        = (int)($_POST['cotizacion_id'] ?? 0);
        $estado       = trim($_POST['estado']        ?? '');
        $emisionEstado= trim($_POST['emision_estado']?? '');
        if (!$cotId) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        
        // Obtener la información ANTES de forzar para poder notificar
        $stInfo = $db->prepare("SELECT folio, agente_id, cliente_id FROM cotizaciones WHERE id = ? AND empresa_id = ?");
        $stInfo->execute([$cotId, $empresaId]);
        $infoCot = $stInfo->fetch(\PDO::FETCH_ASSOC);

        $ok = $cotModel->forzarEstado($cotId, $estado, $emisionEstado);
        
        if ($ok && $infoCot) {
            // Revertir estado del cliente si se des-pagó
            if ($estado !== 'pagado') {
                $db->prepare(
                    "UPDATE clientes SET estado_cliente='con_cotizacion'
                     WHERE id = ? AND empresa_id = ? AND estado_cliente = 'cerrado'"
                )->execute([$infoCot['cliente_id'], $empresaId]);
            }
            
            // Registrar Historial y Notificar
            $folioDesc = $infoCot['folio'] ?? "#$cotId";
            $msg = "El Superadmin ha forzado el estado de tu cotización a: {$estado} (Emisión: {$emisionEstado}).";
            
            $db->prepare(
                "INSERT INTO historial_cliente (cliente_id, agente_id, tipo, titulo, descripcion, fecha, empresa_id)
                 VALUES (?, ?, 'cambio_estado', ?, ?, NOW(), ?)"
            )->execute([$infoCot['cliente_id'], $agenteId, "Estado forzado: $folioDesc", $msg, $empresaId]);

            $db->prepare(
                "INSERT INTO notificaciones (agente_id, tipo, titulo, mensaje, urgente, color, url_accion, leida, creada_en, empresa_id)
                 VALUES (?, 'sistema', 'Estado de cotización forzado', ?, 1, 'orange', ?, 0, NOW(), ?)"
            )->execute([$infoCot['agente_id'], $msg, "/cliente/{$infoCot['cliente_id']}", $empresaId]);
        }
        
        echo json_encode(['ok' => $ok]);

    } elseif ($a === 'get_documentos_admin') {
        $cotId=(int)($_POST['cotizacion_id']??0);
        if (!$cotId) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        // find() filtra por la empresa activa (CotizacionModel no tiene getById()).
        $cot=$cotModel->find($cotId, ['id','folio','ramo']);
        if (!$cot) { echo json_encode(['ok'=>false,'msg'=>'Cotización no encontrada.']); exit; }
        $tipoLabel=CotizacionModel::etiquetasDocumento((string)($cot['ramo'] ?? ''));
        $docs=array_map(function($a) use($tipoLabel,$cotId){
            $ext=strtolower(pathinfo($a['nombre_original']??'',PATHINFO_EXTENSION));
            $esImg=in_array($ext,['jpg','jpeg','png','gif','webp'],true);
            $ruta=dirname(__DIR__,3).'/'.$a['ruta'];
            return [
                'id'          => (int)$a['id'],
                // Escapado aquí: el JS lo pinta tal cual con innerHTML, y el nombre lo edita la empresa.
                'tipo_label'  => htmlspecialchars($tipoLabel[$a['tipo_documento']] ?? ucfirst(str_replace('_',' ',$a['tipo_documento']))),
                'nombre_orig' => $a['nombre_original'],
                'url_local'   => file_exists($ruta) ? '/archivo?file='.preg_replace('#^uploads/#','',$a['ruta']) : null,
                'en_idrive'   => !empty($a['idrive_key']),
                'es_imagen'   => $esImg,
                'es_pdf'      => $ext==='pdf',
            ];
        }, $cotModel->getArchivos($cotId));
        echo json_encode(['ok'=>true,'folio'=>$cot['folio']??'','docs'=>$docs]);

    } elseif ($a === 'reasignar_clientes') {
        $ids     = array_filter(array_map('intval', explode(',', $_POST['cliente_ids']??'')));
        $nuevoId = (int)($_POST['nuevo_asesor_id']??0);
        if (empty($ids)||!$nuevoId) { echo json_encode(['ok'=>false,'msg'=>'Datos incompletos.']); exit; }
        $n = $agentModel->reasignarClientes($ids, $nuevoId);
        echo json_encode(['ok'=>true,'reasignados'=>$n]);

    } elseif ($a === 'renov_actualizar_poliza') {
        $polizaId    = (int)($_POST['poliza_id']   ?? 0);
        $fechaInicio = trim($_POST['fecha_inicio']  ?? '');
        $fechaFin    = trim($_POST['fecha_fin']     ?? '');
        $frecuencia  = trim($_POST['frecuencia']    ?? 'anual');
        $nuevoNumero = trim($_POST['nuevo_numero']  ?? '');
        $notas       = trim($_POST['notas']         ?? '');
        
        if (!$polizaId || !$fechaFin) { echo json_encode(['ok'=>false,'msg'=>'Faltan datos obligatorios.']); exit; }
        if (!in_array($frecuencia,['semanal','mensual','trimestral','anual'],true)) $frecuencia='anual';
        
        $db = \Database\Connection::getConnection();
        $st = $db->prepare("SELECT id, cliente_id, notas FROM polizas WHERE id = ? AND empresa_id = ?");
        $st->execute([$polizaId, $empresaId]);
        $pol = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$pol) { echo json_encode(['ok' => false, 'msg' => 'Póliza no encontrada.']); exit; }

        // El cliente sale de la póliza (ya filtrada por empresa), no del POST.
        $clienteId = (int) $pol['cliente_id'];

        $notasOriginales = $pol['notas'] ?? '';
        if ($notas) { $notasOriginales .= ($notasOriginales ? "\n" : "") . "[" . date('Y-m-d H:i') . "] " . $notas; }

        $sets = ['estado = ?', 'fecha_fin = ?', 'frecuencia_renovacion = ?', 'renovacion_notificada = 0', 'actualizado_en = NOW()'];
        $vals = ['vigente', $fechaFin, $frecuencia];
        if ($fechaInicio) { $sets[] = 'fecha_inicio = ?'; $vals[] = $fechaInicio; }
        if ($nuevoNumero) { $sets[] = 'numero_poliza = ?'; $vals[] = $nuevoNumero; }
        
        // Guardar comprobante
        $archivoGuardado = false;
        if (!empty($_FILES['nueva_poliza_archivo']['name'])) {
            // Antes se guardaba en App/uploads/ (dirname(__DIR__, 2) desde
            // esta vista apunta a App/, no a la raíz) y sin revisar el tipo
            // real: el archivo quedaba huérfano e inaccesible. Ahora va a
            // uploads/polizas/<cliente>/, que FileController sirve.
            try {
                $sub = \App\Services\Subidas::guardar(
                    $_FILES['nueva_poliza_archivo'], 'polizas/' . $clienteId, 'comprobante_renovacion',
                    ['pdf', 'jpg', 'jpeg', 'png', 'webp']
                );
                $sets[] = 'estado_pago = ?';
                $vals[] = 'confirmado';
                $sets[] = 'pago_confirmado_en = NOW()';
                $notasOriginales .= "\n[" . date('Y-m-d H:i') . "] Comprobante de pago: " . $sub['nombre_original']
                                  . ' (/archivo?file=polizas/' . $clienteId . '/' . $sub['nombre_archivo'] . ')';
                $archivoGuardado = true;
            } catch (\RuntimeException $e) {
                echo json_encode(['ok' => false, 'msg' => $e->getMessage()]); exit;
            }
        }
        
        if ($notasOriginales) { $sets[] = 'notas = ?'; $vals[] = trim($notasOriginales); }
        // Los dos parámetros del WHERE van al final, tras los de los SET.
        $vals[] = $polizaId;
        $vals[] = $empresaId;

        $db->prepare('UPDATE polizas SET '.implode(', ', $sets).' WHERE id = ? AND empresa_id = ?')->execute($vals);

        if ($clienteId) {
            $desc = 'Renovada por coordinador.' . ($nuevoNumero ? " Nueva póliza: {$nuevoNumero}." : '') . ($archivoGuardado ? ' | Comprobante adjunto.' : '');
            $db->prepare("INSERT INTO historial_cliente (cliente_id, agente_id, tipo, titulo, descripcion, fecha, empresa_id) VALUES (?, ?, 'nota', 'Póliza renovada', ?, NOW(), ?)")->execute([$clienteId, $agenteId, $desc, $empresaId]);
            $db->prepare("UPDATE historial_cliente SET titulo = 'Renovación gestionada' WHERE cliente_id = ? AND empresa_id = ? AND titulo = '🔄 Solicitud de renovación'")->execute([$clienteId, $empresaId]);
        }
        echo json_encode(['ok'=>true, 'archivo_guardado'=>$archivoGuardado]);
    } elseif ($a === 'renov_marcar_gestionada') {
        $clienteId = (int)($_POST['cliente_id'] ?? 0);
        $fecha     = trim($_POST['fecha'] ?? '');
        if (!$clienteId) { echo json_encode(['ok'=>false,'msg'=>'ID inválido.']); exit; }
        $db->prepare("UPDATE historial_cliente SET titulo = 'Renovación gestionada' WHERE cliente_id = ? AND empresa_id = ? AND titulo = '🔄 Solicitud de renovación' AND DATE(fecha) = DATE(?)")->execute([$clienteId, $empresaId, $fecha ?: date('Y-m-d')]);
        echo json_encode(['ok'=>true]);

    } else {
        echo json_encode(['ok'=>false,'msg'=>'Acción desconocida: '.$a]);
    }
    exit;
}


// ── Datos ─────────────────────────────────────────────────────────────────────
$tab             = $_GET['tab']      ?? 'resumen';
$filtroAgente    = isset($_GET['agente_id'])  ? (int)$_GET['agente_id']  : null;
$asesorSel       = isset($_GET['asesor_id'])  ? (int)$_GET['asesor_id']  : null;
$filtroActAgente = isset($_GET['act_agente']) ? (int)$_GET['act_agente'] : null;

// Solo se consulta lo que usa la pestaña abierta. Antes cada carga de /admin
// ejecutaba las 16 consultas de reportes, traía hasta 500 cotizaciones y
// varias consultas más, aunque se mostrara una sola pestaña.
$en = static fn(string ...$tabs): bool => in_array($tab, $tabs, true);

$stats       = $en('resumen')                                         ? $agentModel->getStatsGlobales()     : [];
$ranking     = $en('resumen', 'rendimiento', 'asesores')               ? $agentModel->getRankingAsesores()   : [];
$reporte     = $en('resumen')                                         ? $agentModel->getReporteFinanciero() : [];
$agLista     = $en('actividad', 'asesores', 'polizas')                ? $agentModel->getTodos()             : [];
$asesores    = $en('resumen', 'rendimiento', 'actividad', 'asesores') ? $agentModel->getSoloAsesores()      : [];
$pipeline    = $en('resumen', 'pipeline')                             ? $agentModel->getPipeline()          : [];
$leadMetrics = $en('resumen')                                         ? $agentModel->getLeadMetrics()       : [];
$origenMes   = $en('resumen')                                         ? $agentModel->getOrigenClientesMes() : [];
$actividad   = $en('actividad')   ? $agentModel->getActividadEquipo(60, $filtroActAgente) : [];
$evolucion   = $en('rendimiento') ? $agentModel->getEvolucionGlobal($filtroAgente)       : [];
$vehiculos   = $en('rendimiento') ? $agentModel->getTopVehiculos($filtroAgente)          : [];
$coberturas  = $en('rendimiento') ? $agentModel->getCoberturaGlobal($filtroAgente)       : [];

$clientesAsesor = ($asesorSel && $en('asesores')) ? $agentModel->getClientesPorAsesor($asesorSel) : [];
$asesorInfo     = $asesorSel ? (array_values(array_filter($agLista, fn($a) => (int)$a['id']===$asesorSel))[0] ?? null) : null;
$cotsGlobal     = ($isSuperadmin && $en('cotizaciones')) ? $cotModel->getRecientsGlobal(500) : [];
$agNombres      = array_unique(array_column($cotsGlobal, 'agente_nombre')); sort($agNombres);

if (!empty($cotsGlobal) && empty(array_filter(array_column($cotsGlobal, 'fecha_fin_vigencia')))) {
    $_ids2 = array_column($cotsGlobal, 'id');
    if (!empty($_ids2)) {
        $_ph2   = implode(',', array_fill(0, count($_ids2), '?'));
        $_db2   = \Database\Connection::getConnection();
        $_st2   = $_db2->prepare("SELECT id, fecha_fin_vigencia FROM cotizaciones WHERE id IN ($_ph2) AND empresa_id = ?");
        // El parámetro de empresa va al final: su marcador cierra el WHERE.
        $_st2->execute(array_merge($_ids2, [$empresaId]));
        $_vigMap2 = array_column($_st2->fetchAll(\PDO::FETCH_ASSOC), 'fecha_fin_vigencia', 'id');
        foreach ($cotsGlobal as &$_cg) {
            if (empty($_cg['fecha_fin_vigencia'])) { $_cg['fecha_fin_vigencia'] = $_vigMap2[$_cg['id']] ?? null; }
        }
        unset($_cg);
    }
}

$ingNeto   = array_sum(array_column($reporte, 'ingreso_neto'));
$ingMes    = array_sum(array_column($reporte, 'ingreso_mes'));
$ventasT   = array_sum(array_column($reporte, 'ventas'));
$totalPipe = array_sum(array_column($pipeline, 'valor_pipeline'));

$db       = Connection::getConnection();
$citasHoy = $atcData = $renovacionesPendientes = [];
if ($en('actividad')) {
$stCitas  = $db->prepare(
    "SELECT ci.hora, ci.tipo,
            CONCAT(cl.nombre,' ',cl.apellido_paterno) AS cliente,
            CONCAT(a.nombre,' ',a.apellido)            AS asesor
     FROM citas ci
     JOIN clientes cl ON cl.id = ci.cliente_id
     JOIN agentes  a  ON a.id  = ci.agente_id
     WHERE ci.empresa_id = ? AND ci.fecha = CURDATE() AND ci.estado = 'programada' AND a.rol = 'asesor'
     ORDER BY ci.hora ASC"
);
$stCitas->execute([$empresaId]);
$citasHoy = $stCitas->fetchAll();
}

if ($en('configuracion')) {

$stAtc = $db->prepare(
    "SELECT clave, valor, descripcion FROM configuracion WHERE empresa_id = ? AND clave LIKE 'atc_%' ORDER BY clave"
);
$stAtc->execute([$empresaId]);
$atcData = $stAtc->fetchAll();
}
$atcMap  = array_column($atcData, null, 'clave');

if ($en('renovaciones')) {

$stRenov = $db->prepare(
    "SELECT h.cliente_id, h.descripcion, h.fecha,
            CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',COALESCE(cl.apellido_materno,'')) AS cliente_nombre,
            cl.correo AS cliente_correo, cl.telefono AS cliente_tel,
            CONCAT(a.nombre,' ',a.apellido) AS asesor_nombre,
            a.id AS asesor_id,
            p.id AS poliza_id, p.numero_poliza, p.compania,
            p.fecha_fin, p.estado AS poliza_estado,
            p.frecuencia_renovacion,
            DATEDIFF(p.fecha_fin, CURDATE()) AS dias_vence
     FROM historial_cliente h
     JOIN clientes cl ON cl.id = h.cliente_id
     JOIN agentes  a  ON a.id  = h.agente_id
     LEFT JOIN polizas p ON p.cliente_id = h.cliente_id
                        AND p.estado IN ('por_vencer','vencida')
     WHERE h.empresa_id = ? AND h.titulo = '🔄 Solicitud de renovación'
     ORDER BY h.fecha DESC
     LIMIT 100"
);
$stRenov->execute([$empresaId]);
$renovacionesPendientes = $stRenov->fetchAll(\PDO::FETCH_ASSOC);
}

$pageTitle = $isSuperadmin ? 'Panel de administración' : 'Panel de Coordinación';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <?php require __DIR__ . '/../partials/_head.php'; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        .admin-tabs{display:flex;gap:2px;margin-bottom:24px;border-bottom:2px solid var(--border-color);overflow-x:auto;}
        .admin-tab{padding:10px 16px;font-size:13px;font-weight:600;border:none;background:none;cursor:pointer;color:var(--text-secondary);border-bottom:3px solid transparent;margin-bottom:-2px;display:flex;align-items:center;gap:6px;text-decoration:none;border-radius:6px 6px 0 0;transition:all .15s;white-space:nowrap;}
        .admin-tab:hover{background:var(--bg-secondary);color:var(--text-primary);}
        .admin-tab.active{color:var(--accent-color);border-bottom-color:var(--accent-color);background:var(--info-light);}
        .kpi4{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px;}
        @media(max-width:900px){.kpi4{grid-template-columns:repeat(2,1fr);}}
        .adt{width:100%;border-collapse:collapse;}
        .adt th{font-size:11px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.5px;padding:10px 14px;border-bottom:2px solid var(--border-color);text-align:left;white-space:nowrap;}
        .adt td{padding:11px 14px;border-bottom:1px solid var(--border-color);font-size:13px;vertical-align:middle;}
        .adt tr:last-child td{border-bottom:none;}.adt tbody tr:hover td{background:var(--bg-secondary);}
        .rol-tag{padding:2px 9px;border-radius:99px;font-size:11px;font-weight:700;text-transform:uppercase;}
        .rol-tag.asesor{background:var(--bg-secondary);color:var(--text-secondary);}
        .rol-tag.coordinador{background:var(--info-light);color:var(--accent-color);}
        .rol-tag.superadmin{background:#fef3c7;color:#92400e;}
        .medal{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:12px;}
        .medal.gold{background:#fef3c7;color:#92400e;}.medal.silver{background:#f1f5f9;color:#475569;}.medal.bronze{background:#fef0e7;color:#7c3a00;}.medal.other{background:var(--bg-secondary);color:var(--text-muted);}
        .fmono{font-family:'Courier New',monospace;font-size:11px;font-weight:700;color:var(--accent-color);background:var(--info-light);padding:2px 6px;border-radius:4px;white-space:nowrap;}
        .ava{width:34px;height:34px;border-radius:50%;background:var(--info-light);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;color:var(--accent-color);flex-shrink:0;}
        .cbar{height:6px;border-radius:99px;background:var(--border-color);min-width:60px;}.cfill{height:100%;border-radius:99px;background:var(--success-color);}
        .chart-container{height:280px;position:relative;}
        .pipe-bar{height:8px;border-radius:99px;display:flex;overflow:hidden;gap:1px;}
        .pipe-seg{height:100%;transition:width .3s;}
        .act-feed{display:flex;flex-direction:column;}
        .act-item{display:flex;gap:12px;padding:12px 16px;border-bottom:1px solid var(--border-color);}
        .act-item:last-child{border-bottom:none;}
        .act-icon{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;}
        .cb-row{display:flex;align-items:center;gap:10px;padding:8px 14px;border-bottom:1px solid var(--border-color);cursor:pointer;}
        .cb-row:hover{background:var(--bg-secondary);}
        .cb-row input[type=checkbox]{width:16px;height:16px;cursor:pointer;}
        .pagination{display:flex;gap:4px;justify-content:center;padding:16px 0;flex-wrap:wrap;}
        .page-btn{min-width:32px;height:32px;border-radius:6px;border:1px solid var(--border-color);background:var(--bg-card);color:var(--text-primary);font-size:13px;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0 8px;}
        .page-btn:hover{border-color:var(--accent-color);color:var(--accent-color);}.page-btn.active{background:var(--accent-color);color:#fff;border-color:var(--accent-color);}
        .ramo-icon{width:40px;height:40px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;}
        .pip-num{font-size:20px;font-weight:700;}
        .toolbar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;}
        .toolbar .search-bar{flex:1;min-width:200px;}
    </style>
</head>
<body>
<script nonce="<?= $cspNonce ?>">
function openModal(id){document.getElementById(id)?.classList.add('active');document.body.style.overflow='hidden';}
function closeModal(id){document.getElementById(id)?.classList.remove('active');document.body.style.overflow='';}
</script>
<div class="crm-wrapper">
<?php require __DIR__ . '/../partials/_navbar.php'; ?>
<main class="main-content">

<header class="page-header" style="margin-bottom:20px;">
    <div class="page-header-content">
        <div>
            <h1 class="page-title">
                <span class="page-title-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></span>
                <?php echo htmlspecialchars($pageTitle); ?>
            </h1>
            <p class="page-subtitle">
                <?php echo icono($isSuperadmin ? 'star-fill' : 'shield-check') . ' '
                    . htmlspecialchars(AgentModel::labelPuesto($agente['puesto'] ?? null, $_agenteRol)); ?>
                — <?php echo htmlspecialchars($agente['nombre'].' '.$agente['apellido']); ?>
            </p>
        </div>
    </div>
</header>

<?php if ($tab === 'resumen'): ?>
<div class="kpi4">
    <?php foreach([
        [count($asesores),              'Asesores Activos','accent'],
        [$stats['total_clientes'],      'Clientes Totales','info'],
        ['$'.number_format($ingNeto,0), 'Ingreso Neto Total','success'],
        ['$'.number_format($totalPipe,0),'Pipeline Activo','warning'],
    ] as [$v,$l,$c]): ?>
    <div class="stat-card <?php echo $c; ?>">
        <div class="stat-card-value"><?php echo $v; ?></div>
        <div class="stat-card-label"><?php echo $l; ?></div>
    </div>
    <?php endforeach; ?>
</div>

<?php
// ── Leads / clientes nuevos: totales por periodo + antes-y-después por asesor ─
$lm  = $leadMetrics['totales'];
$pct = static function (int $ahora, int $antes): string {
    if ($antes === 0) return $ahora > 0 ? '+100%' : '±0%';
    $d = round((($ahora - $antes) / $antes) * 100);
    return ($d > 0 ? '+' : '') . $d . '%';
};
$badge = static function (int $ahora, int $antes): string {
    if ($ahora > $antes) return 'success';
    if ($ahora < $antes) return 'danger';
    return 'neutral';
};
$arrow = static function (int $ahora, int $antes): string {
    if ($ahora > $antes) return '▲';
    if ($ahora < $antes) return '▼';
    return '▬';
};
?>
<div class="card" style="margin-bottom:24px;">
    <div class="card-header">
        <h3 class="card-title"><?= icono('plus-circle') ?> Leads / Clientes Nuevos</h3>
        <span style="font-size:12px;color:var(--text-muted);">Control de entrada de leads por periodo y por asesor</span>
    </div>
    <div class="card-body">
        <div class="kpi4" style="margin-bottom:20px;">
            <div class="stat-card accent adm-clickable" data-action="adm-detalle-leads" data-periodo="hoy" style="cursor:pointer;">
                <div class="stat-card-value"><?php echo $lm['hoy']; ?></div>
                <div class="stat-card-label">Hoy</div>
                <div class="badge badge-<?php echo $badge($lm['hoy'], $lm['ayer']); ?>" style="margin-top:6px;font-size:11px;">
                    <?php echo $arrow($lm['hoy'], $lm['ayer']); ?> vs. ayer (<?php echo $lm['ayer']; ?>)
                </div>
            </div>
            <div class="stat-card info adm-clickable" data-action="adm-detalle-leads" data-periodo="semana" style="cursor:pointer;">
                <div class="stat-card-value"><?php echo $lm['semana']; ?></div>
                <div class="stat-card-label">Esta Semana</div>
                <div class="badge badge-<?php echo $badge($lm['semana'], $lm['semana_pasada']); ?>" style="margin-top:6px;font-size:11px;">
                    <?php echo $arrow($lm['semana'], $lm['semana_pasada']); ?> vs. semana pasada (<?php echo $lm['semana_pasada']; ?>)
                </div>
            </div>
            <div class="stat-card warning adm-clickable" data-action="adm-detalle-leads" data-periodo="quincena" style="cursor:pointer;">
                <div class="stat-card-value"><?php echo $lm['quincena']; ?></div>
                <div class="stat-card-label">Quincena Actual</div>
            </div>
            <div class="stat-card success adm-clickable" data-action="adm-detalle-leads" data-periodo="mes" style="cursor:pointer;">
                <div class="stat-card-value"><?php echo $lm['mes']; ?></div>
                <div class="stat-card-label">Este Mes</div>
                <div class="badge badge-<?php echo $badge($lm['mes'], $lm['mes_pasado']); ?>" style="margin-top:6px;font-size:11px;">
                    <?php echo $arrow($lm['mes'], $lm['mes_pasado']); ?> vs. mes pasado (<?php echo $lm['mes_pasado']; ?>)
                </div>
            </div>
        </div>

        <?php $origenTotal = $origenMes['campana'] + $origenMes['formulario'] + $origenMes['manual']; ?>
        <div style="border-top:1px solid var(--border-color);padding-top:16px;margin-bottom:20px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <span style="font-size:12px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.4px;">Origen de clientes (campaña · formularios de producto · alta manual) — <?php echo date('F'); ?></span>
                <span style="font-size:11px;color:var(--text-muted);"><?php echo $origenTotal; ?> en total</span>
            </div>
            <?php
            $pctCampana = $origenTotal > 0 ? round($origenMes['campana'] / $origenTotal * 100) : 0;
            $pctForm    = $origenTotal > 0 ? round($origenMes['formulario']   / $origenTotal * 100) : 0;
            $pctManual  = max(0, 100 - $pctCampana - $pctForm);
            ?>
            <div style="display:flex;height:22px;border-radius:6px;overflow:hidden;background:var(--bg-secondary);">
                <button type="button" class="origen-bar-seg" data-action="adm-detalle-origen" data-bucket="campana"
                        style="width:<?php echo $pctCampana; ?>%;background:#8b5cf6;border:none;cursor:pointer;padding:0;"
                        title="Ver detalle de campaña (landing de anuncios)"></button>
                <button type="button" class="origen-bar-seg" data-action="adm-detalle-origen" data-bucket="formulario"
                        style="width:<?php echo $pctForm; ?>%;background:#0ea5e9;border:none;cursor:pointer;padding:0;"
                        title="Ver detalle de formularios propios del sitio"></button>
                <button type="button" class="origen-bar-seg" data-action="adm-detalle-origen" data-bucket="manual"
                        style="width:<?php echo $pctManual; ?>%;background:#f59e0b;border:none;cursor:pointer;padding:0;"
                        title="Ver detalle de alta manual"></button>
            </div>
            <div style="display:flex;gap:20px;margin-top:8px;font-size:12px;flex-wrap:wrap;">
                <button type="button" class="origen-leyenda-btn" data-action="adm-detalle-origen" data-bucket="campana"
                        style="background:none;border:none;cursor:pointer;padding:0;font-size:12px;color:inherit;">
                    <span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:#8b5cf6;margin-right:5px;"></span><?= icono('megaphone') ?> Campaña (landing de anuncios): <strong><?php echo $origenMes['campana']; ?></strong>
                </button>
                <button type="button" class="origen-leyenda-btn" data-action="adm-detalle-origen" data-bucket="formulario"
                        style="background:none;border:none;cursor:pointer;padding:0;font-size:12px;color:inherit;">
                    <span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:#0ea5e9;margin-right:5px;"></span><?= icono('clipboard') ?> Formularios propios (vida, autos, GMM, empresas): <strong><?php echo $origenMes['formulario']; ?></strong>
                </button>
                <button type="button" class="origen-leyenda-btn" data-action="adm-detalle-origen" data-bucket="manual"
                        style="background:none;border:none;cursor:pointer;padding:0;font-size:12px;color:inherit;">
                    <span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:#f59e0b;margin-right:5px;"></span><?= icono('person') ?> Alta manual (asesor): <strong><?php echo $origenMes['manual']; ?></strong>
                </button>
            </div>
        </div>

        <div style="overflow-x:auto;">
        <table class="adt">
            <thead>
                <tr>
                    <th>Asesor</th>
                    <th>Ayer</th>
                    <th>Hoy</th>
                    <th>Δ diario</th>
                    <th>Semana pasada</th>
                    <th>Esta semana</th>
                    <th>Δ semanal</th>
                    <th>Mes</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($leadMetrics['por_asesor'] as $la): ?>
                <?php
                $ayerN = (int) $la['ayer']; $hoyN = (int) $la['hoy'];
                $semP  = (int) $la['semana_pasada']; $semA = (int) $la['semana'];
                ?>
                <tr>
                    <td><div style="display:flex;align-items:center;gap:8px;">
                        <div class="ava"><?= e(strtoupper(substr($la['nombre'],0,1).substr($la['apellido'],0,1))) ?></div>
                        <span style="font-weight:600;"><?php echo htmlspecialchars($la['nombre'].' '.$la['apellido']); ?></span>
                    </div></td>
                    <td><?php echo $ayerN; ?></td>
                    <td><strong><?php echo $hoyN; ?></strong></td>
                    <td>
                        <span class="badge badge-<?php echo $badge($hoyN, $ayerN); ?>" style="font-size:11px;">
                            <?php echo $arrow($hoyN, $ayerN); ?> <?php echo $pct($hoyN, $ayerN); ?>
                        </span>
                    </td>
                    <td><?php echo $semP; ?></td>
                    <td><strong><?php echo $semA; ?></strong></td>
                    <td>
                        <span class="badge badge-<?php echo $badge($semA, $semP); ?>" style="font-size:11px;">
                            <?php echo $arrow($semA, $semP); ?> <?php echo $pct($semA, $semP); ?>
                        </span>
                    </td>
                    <td><?php echo (int) $la['mes']; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($leadMetrics['por_asesor'])): ?>
                <tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:20px;">Sin asesores activos.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:24px;">
    <div class="card">
        <div class="card-header"><h3 class="card-title">Distribución por Ramo</h3></div>
        <div class="card-body">
            <?php
            // Ramos activos del catálogo de la empresa, con su nombre. Solo los
            // que trae la estadística ($stats['por_ramo']): uno que no viene ahí
            // saldría siempre en cero.
            $coloresRamo = [
                'autos'          => ['#0ea5e9','#e0f2fe'],
                'vida'           => ['#10b981','#d1fae5'],
                'gastos_medicos' => ['#8b5cf6','#ede9fe'],
                'empresas'       => ['#f59e0b','#fef3c7'],
            ];
            $ramosInfo = array_intersect_key((new CatalogoModel())->ramos(), $stats['por_ramo'] ?? []);
            foreach ($ramosInfo as $key=>$nombre):
                [$color,$light] = $coloresRamo[$key] ?? ['#64748b','#f1f5f9'];
                $d=$stats['por_ramo'][$key]??['cotizaciones'=>0,'ventas'=>0];
                $pct=$d['cotizaciones']>0?min(100,round($d['ventas']/$d['cotizaciones']*100)):0;
            ?>
            <div style="display:flex;align-items:center;gap:14px;padding:12px 0;border-bottom:1px solid var(--border-color);">
                <div class="ramo-icon" style="background:<?php echo $light; ?>;color:<?php echo $color; ?>;"><?php echo icono(CatalogoModel::ICONOS_RAMO[$key] ?? 'clipboard'); ?></div>
                <div style="flex:1;">
                    <div style="font-weight:600;font-size:13px;margin-bottom:4px;"><?php echo htmlspecialchars($nombre); ?></div>
                    <div class="cbar"><div class="cfill" style="width:<?php echo $pct; ?>%;background:<?php echo $color; ?>;"></div></div>
                </div>
                <div style="text-align:right;">
                    <div style="font-weight:700;font-size:15px;"><?php echo $d['ventas']; ?></div>
                    <div style="font-size:11px;color:var(--text-muted);"><?php echo $d['cotizaciones']; ?> cot.</div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3 class="card-title">Asesores Este Mes</h3><span style="font-size:12px;color:var(--text-muted);"><?php echo date('F Y'); ?></span></div>
        <div class="card-body" style="padding:0;">
            <table class="adt">
                <thead><tr><th>Asesor</th><th>Clientes</th><th>Ventas</th><th>Ingreso</th></tr></thead>
                <tbody>
                <?php foreach ($ranking as $ag): ?>
                <tr>
                    <td><div style="display:flex;align-items:center;gap:8px;">
                        <div class="ava"><?= e(strtoupper(substr($ag['nombre'],0,1).substr($ag['apellido'],0,1))) ?></div>
                        <span style="font-weight:600;"><?php echo htmlspecialchars((string) ($ag['nombre'] ?? '')); ?></span>
                    </div></td>
                    <td><?php echo $ag['clientes_mes']; ?></td>
                    <td><strong style="color:var(--success-color);"><?php echo $ag['ventas_mes']; ?></strong></td>
                    <td><strong>$<?php echo number_format($ag['ingreso_mes'],0); ?></strong></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php elseif ($tab === 'rendimiento'): ?>
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:16px;">
    <div style="display:flex;align-items:center;gap:10px;padding:12px 16px;background:var(--bg-secondary);border-radius:var(--border-radius);flex-wrap:wrap;flex:1;">
        <label style="font-size:13px;font-weight:600;color:var(--text-secondary);">Ver datos de:</label>
        <select class="form-select" id="selFiltroAgente" style="width:auto;">
            <option value="">Todos los asesores</option>
            <?php foreach ($asesores as $as): ?>
            <option value="<?php echo $as['id']; ?>" <?php echo $filtroAgente===$as['id']?'selected':''; ?>>
                <?php echo htmlspecialchars($as['nombre'].' '.$as['apellido']); ?>
            </option>
            <?php endforeach; ?>
        </select>
        <?php if ($filtroAgente): ?><a href="?tab=rendimiento" class="btn btn-ghost btn-sm">✕ Ver todos</a><?php endif; ?>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <select id="expMes" class="form-select" style="width:auto;font-size:12px;">
            <option value="">Todos los meses</option>
            <?php for($_m=1;$_m<=12;$_m++): $_ms = str_pad((string)$_m, 2, '0', STR_PAD_LEFT); ?>
            <option value="<?php echo date('Y').'-'.$_ms; ?>"><?php echo date('F', mktime(0, 0, 0, $_m, 1)).' '.date('Y'); ?></option>
            <?php endfor; ?>
        </select>
        <select id="expEstado" class="form-select" style="width:auto;font-size:12px;">
            <option value="">Todos estados</option>
            <option value="pendiente">Pendiente</option><option value="enviada">Enviada</option>
            <option value="aceptada">Aceptada</option><option value="rechazada">Rechazada</option>
            <option value="pagado">Pagado</option>
        </select>
        <button id="btnExportarExcel" class="btn btn-outline btn-sm"><?= icono('bar-chart') ?> Excel</button>
        <button id="btnExportarPdf"   class="btn btn-outline btn-sm"><?= icono('file-earmark-pdf') ?> PDF</button>
        <a href="/exportar?formato=excel&tipo=ranking" class="btn btn-outline btn-sm"><?= icono('trophy') ?> Ranking</a>
    </div>
</div>
<div class="card" style="margin-bottom:24px;">
    <div class="card-header"><h3 class="card-title">Ranking — Todos los Tiempos</h3></div>
    <div class="card-body" style="padding:0;">
        <table class="adt">
            <thead><tr><th>#</th><th>Asesor</th><th>Clientes</th><th>Cotizaciones</th><th>Ventas</th><th>Conversión</th><th>Ingreso Total</th></tr></thead>
            <tbody>
            <?php $mm=['gold','silver','bronze'];
            foreach ($ranking as $i=>$ag):
                if ($filtroAgente && $ag['id']!==$filtroAgente) continue;
                $t=$ag['total_cotizaciones']>0?round($ag['total_ventas']/$ag['total_cotizaciones']*100):0; ?>
            <tr>
                <td><div class="medal <?php echo $mm[$i]??'other'; ?>"><?php echo $i+1; ?></div></td>
                <td><div style="display:flex;align-items:center;gap:10px;">
                    <div class="ava"><?= e(strtoupper(substr($ag['nombre'],0,1).substr($ag['apellido'],0,1))) ?></div>
                    <div>
                        <div style="font-weight:600;"><?php echo htmlspecialchars($ag['nombre'].' '.$ag['apellido']); ?></div>
                        <div style="font-size:11px;color:var(--text-muted);"><?php echo htmlspecialchars((string) ($ag['correo'] ?? '')); ?></div>
                    </div>
                </div></td>
                <td><?php echo $ag['total_clientes']; ?></td>
                <td><?php echo $ag['total_cotizaciones']; ?></td>
                <td><strong style="color:var(--success-color);"><?php echo $ag['total_ventas']; ?></strong></td>
                <td><div style="display:flex;align-items:center;gap:8px;">
                    <div class="cbar" style="flex:1;"><div class="cfill" style="width:<?php echo $t; ?>%"></div></div>
                    <span style="font-size:12px;font-weight:600;min-width:32px;"><?php echo $t; ?>%</span>
                </div></td>
                <td><strong>$<?php echo number_format($ag['ingreso_total'],0); ?></strong></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<div style="display:grid;grid-template-columns:2fr 1fr;gap:24px;margin-bottom:24px;">
    <div class="card"><div class="card-header"><h3 class="card-title">Evolución Mensual de Ventas</h3></div><div class="card-body"><div class="chart-container"><canvas id="chartEvolucion"></canvas></div></div></div>
    <div class="card"><div class="card-header"><h3 class="card-title">Coberturas Más Vendidas</h3></div><div class="card-body"><div class="chart-container"><canvas id="chartCoberturas"></canvas></div></div></div>
</div>
<div class="card"><div class="card-header"><h3 class="card-title">Top Vehículos Asegurados</h3></div><div class="card-body"><div class="chart-container"><canvas id="chartVehiculos"></canvas></div></div></div>

<?php elseif ($tab === 'pipeline'): ?>
<?php
$totPend = array_sum(array_column($pipeline,'pendientes'));
$totEnv  = array_sum(array_column($pipeline,'enviadas'));
$totCerr = array_sum(array_column($pipeline,'cerradas'));
$totPerd = array_sum(array_column($pipeline,'perdidas'));
?>
<div class="kpi4">
    <div class="stat-card warning"><div class="stat-card-value"><?php echo $totPend; ?></div><div class="stat-card-label"><?= icono('hourglass-split') ?> Pendientes</div></div>
    <div class="stat-card info">   <div class="stat-card-value"><?php echo $totEnv; ?></div>  <div class="stat-card-label"><?= icono('upload') ?> Enviadas al Cliente</div></div>
    <div class="stat-card success"><div class="stat-card-value"><?php echo $totCerr; ?></div>  <div class="stat-card-label"><?= icono('check-circle-fill') ?> Cerradas</div></div>
    <div class="stat-card danger"> <div class="stat-card-value"><?php echo $totPerd; ?></div>  <div class="stat-card-label"><?= icono('x-circle-fill') ?> Perdidas</div></div>
</div>
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Pipeline por Asesor</h3>
        <span style="font-size:12px;color:var(--text-muted);">Valor total: <strong>$<?php echo number_format($totalPipe,0); ?></strong></span>
    </div>
    <div class="card-body" style="padding:0;">
        <table class="adt">
            <thead><tr><th>Asesor</th><th title="Pendientes" aria-label="Pendientes"><?= icono('hourglass-split') ?></th><th title="Enviadas al cliente" aria-label="Enviadas al cliente"><?= icono('upload') ?></th><th title="Cerradas" aria-label="Cerradas"><?= icono('check-circle-fill') ?></th><th title="Perdidas" aria-label="Perdidas"><?= icono('x-circle-fill') ?></th><th>Valor en Proceso</th><th>Ingreso Cerrado</th><th>Barra</th></tr></thead>
            <tbody>
            <?php foreach ($pipeline as $p):
                $tot = $p['pendientes']+$p['enviadas']+$p['cerradas']+$p['perdidas'];
                $pP  = $tot>0?round($p['pendientes']/$tot*100):0;
                $pE  = $tot>0?round($p['enviadas']/$tot*100):0;
                $pC  = $tot>0?round($p['cerradas']/$tot*100):0;
                $pPr = $tot>0?round($p['perdidas']/$tot*100):0;
            ?>
            <tr>
                <td><div style="display:flex;align-items:center;gap:8px;">
                    <div class="ava"><?= e(strtoupper(substr($p['nombre'],0,1).substr($p['apellido'],0,1))) ?></div>
                    <strong><?php echo htmlspecialchars($p['nombre'].' '.$p['apellido']); ?></strong>
                </div></td>
                <td><span class="pip-num" style="color:#f59e0b;"><?php echo $p['pendientes']; ?></span></td>
                <td><span class="pip-num" style="color:#0ea5e9;"><?php echo $p['enviadas']; ?></span></td>
                <td><span class="pip-num" style="color:#10b981;"><?php echo $p['cerradas']; ?></span></td>
                <td><span class="pip-num" style="color:#ef4444;"><?php echo $p['perdidas']; ?></span></td>
                <td><strong>$<?php echo number_format((float)$p['valor_pipeline'],0); ?></strong></td>
                <td style="color:var(--success-color);">$<?php echo number_format((float)$p['valor_cerrado'],0); ?></td>
                <td style="min-width:100px;">
                    <div class="pipe-bar">
                        <div class="pipe-seg" style="width:<?php echo $pP; ?>%;background:#f59e0b;"></div>
                        <div class="pipe-seg" style="width:<?php echo $pE; ?>%;background:#0ea5e9;"></div>
                        <div class="pipe-seg" style="width:<?php echo $pC; ?>%;background:#10b981;"></div>
                        <div class="pipe-seg" style="width:<?php echo $pPr; ?>%;background:#ef4444;"></div>
                    </div>
                    <div style="font-size:10px;color:var(--text-muted);margin-top:2px;"><?php echo $pC; ?>% cierre</div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($tab === 'actividad'): ?>
<div style="display:grid;grid-template-columns:2fr 1fr;gap:24px;">
    <div class="card">
        <div class="card-header" style="flex-wrap:wrap;gap:8px;">
            <h3 class="card-title">Actividad Reciente del Equipo</h3>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <select class="form-select" id="selFiltroActividad" style="width:auto;font-size:12px;">
                    <option value="">Todos los asesores</option>
                    <?php foreach ($asesores as $as): ?>
                    <option value="<?php echo $as['id']; ?>" <?php echo (int)$filtroActAgente===$as['id']?'selected':''; ?>>
                        <?php echo htmlspecialchars($as['nombre'].' '.$as['apellido']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($filtroActAgente): ?><a href="?tab=actividad" class="btn btn-ghost btn-sm" style="font-size:11px;">✕ Ver todos</a><?php endif; ?>
                <span style="font-size:11px;color:var(--text-muted);"><?php echo count($actividad); ?> acciones</span>
            </div>
        </div>
        <div class="act-feed" id="actFeed">
        <?php
        $icons = ['registro'=>[icono('person'),'#e0f2fe'],'llamada'=>[icono('telephone'),'#f0fdf4'],'cotizacion'=>[icono('file-earmark-text'),'#fef3c7'],
                  'cita'=>[icono('calendar-event'),'#fdf4ff'],'nota'=>[icono('pencil-square'),'#f8fafc'],'venta'=>[icono('stars'),'#dcfce7'],'cambio_estado'=>[icono('arrow-repeat'),'#f1f5f9']];
        foreach ($actividad as $act):
            $ic = $icons[$act['tipo']] ?? ['•','#f8fafc'];
            $diff = time()-strtotime($act['fecha']);
            $hace = $diff<60?'Hace un momento':($diff<3600?'Hace '.round($diff/60).' min':($diff<86400?'Hace '.round($diff/3600).'h':date('d/m/Y H:i',strtotime($act['fecha']))));
        ?>
        <div class="act-item">
            <div class="act-icon" style="background:<?php echo $ic[1]; ?>;"><?php echo $ic[0]; ?></div>
            <div style="flex:1;">
                <div style="font-size:13px;font-weight:600;"><?php echo htmlspecialchars((string) ($act['titulo'] ?? '')); ?></div>
                <div style="font-size:11px;color:var(--text-muted);margin-top:2px;display:flex;gap:8px;flex-wrap:wrap;">
                    <span><?= icono('person') ?> <?php echo htmlspecialchars((string) ($act['agente_nombre'] ?? '')); ?></span>
                    <span>·</span><span><?php echo htmlspecialchars((string) ($act['cliente_nombre'] ?? '')); ?></span>
                    <span>·</span><span><?php echo $hace; ?></span>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (empty($actividad)): ?>
        <div style="text-align:center;padding:32px;color:var(--text-muted);font-size:13px;">Sin actividad registrada</div>
        <?php endif; ?>
        </div>
        <div id="actPag" style="display:flex;gap:4px;justify-content:center;padding:10px;flex-wrap:wrap;border-top:1px solid var(--border-color);"></div>
    </div>
    <div>
        <?php if ($filtroActAgente):
            $asFi = array_values(array_filter($agLista, fn($a) => (int)$a['id']===(int)$filtroActAgente))[0] ?? null;
            if ($asFi):
                $sacs = $db->prepare("SELECT COUNT(*) FROM clientes WHERE agente_id=? AND empresa_id=?"); $sacs->execute([$filtroActAgente, $empresaId]); $acs=(int)$sacs->fetchColumn();
                $scos = $db->prepare("SELECT COUNT(*) t,SUM(estado IN('aceptada','pagado')) v FROM cotizaciones WHERE agente_id=? AND empresa_id=?"); $scos->execute([$filtroActAgente, $empresaId]); $aco=$scos->fetch();
                $scis = $db->prepare("SELECT COUNT(*) FROM citas WHERE agente_id=? AND empresa_id=? AND estado='programada' AND fecha>=CURDATE()"); $scis->execute([$filtroActAgente, $empresaId]); $aci=(int)$scis->fetchColumn();
        ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h3 class="card-title"><?= icono('clipboard') ?> Perfil del Asesor</h3></div>
            <div class="card-body">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px;">
                    <div class="ava" style="width:44px;height:44px;font-size:17px;"><?= e(strtoupper(substr($asFi['nombre'],0,1).substr($asFi['apellido'],0,1))) ?></div>
                    <div>
                        <div style="font-weight:700;"><?php echo htmlspecialchars($asFi['nombre'].' '.$asFi['apellido']); ?></div>
                        <div style="font-size:11px;color:var(--text-muted);"><?php echo htmlspecialchars((string) ($asFi['correo'] ?? '')); ?></div>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                    <?php foreach([['Clientes',$acs,'var(--accent-color)'],['Ventas',(int)($aco['v']??0),'var(--success-color)'],['Cotizaciones',(int)($aco['t']??0),'var(--text-primary)'],['Citas prox.',$aci,'var(--warning-color)']] as [$lbl,$val,$col]): ?>
                    <div style="background:var(--bg-secondary);border-radius:6px;padding:10px;text-align:center;">
                        <div style="font-size:22px;font-weight:800;color:<?php echo $col; ?>"><?php echo $val; ?></div>
                        <div style="font-size:10px;color:var(--text-muted);"><?php echo $lbl; ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; endif; ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h3 class="card-title">Citas de Hoy</h3><span style="font-size:12px;color:var(--text-muted);"><?php echo date('d/m/Y'); ?></span></div>
            <div class="card-body" style="padding:0;">
                <?php if (empty($citasHoy)): ?>
                <p style="font-size:13px;color:var(--text-muted);text-align:center;padding:16px;">Sin citas programadas para hoy</p>
                <?php else: foreach ($citasHoy as $ci): ?>
                <div style="display:flex;gap:10px;padding:10px 16px;border-bottom:1px solid var(--border-color);">
                    <span style="font-size:13px;font-weight:700;color:var(--accent-color);min-width:44px;"><?php echo substr($ci['hora'],0,5); ?></span>
                    <div>
                        <div style="font-size:13px;font-weight:600;"><?php echo htmlspecialchars((string) ($ci['cliente'] ?? '')); ?></div>
                        <div style="font-size:11px;color:var(--text-muted);"><?php echo htmlspecialchars($ci['asesor'].' · '.ucfirst($ci['tipo'])); ?></div>
                    </div>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'asesores'): ?>
<div style="display:grid;grid-template-columns:<?php echo $asesorSel?'1fr 2fr':'1fr'; ?>;gap:24px;">
    <div>
        <div class="toolbar">
            <div class="search-bar">
                <span class="search-bar-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></span>
                <input type="text" id="srchA" class="search-bar-input" placeholder="Nombre, correo...">
            </div>
            <?php if ($isSuperadmin): ?>
            <button class="btn btn-primary" data-action="adm-abrirCrearAgente">+ Nuevo</button>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-header"><h3 class="card-title">Asesores <span class="badge badge-neutral" id="cntA"><?php echo count($agLista); ?></span></h3></div>
            <div class="card-body" style="padding:0;">
                <table class="adt"><thead><tr><th>Asesor</th><th>Rol</th><th>Clientes</th><th>Acciones</th></tr></thead>
                <tbody id="tbA">
                <?php foreach ($agLista as $ag):
                    $met    = array_values(array_filter($ranking,fn($r)=>$r['id']===(int)$ag['id']))[0]??[];
                    $activo = (int)($ag['activo']??1);
                    $puedeEditar = ($isSuperadmin && in_array($ag['rol'],['asesor','coordinador'],true))
                                || ($_agenteRol === 'coordinador' && $ag['rol'] === 'asesor');
                ?>
                <tr data-n="<?= e(mb_strtolower($ag['nombre'].' '.$ag['apellido'])) ?>" data-c="<?= e(mb_strtolower($ag['correo'])) ?>">
                    <td><div style="display:flex;align-items:center;gap:10px;">
                        <div class="ava" style="<?php echo !$activo?'opacity:.4;':''; ?>"><?= e(strtoupper(substr($ag['nombre'],0,1).substr($ag['apellido'],0,1))) ?></div>
                        <div>
                            <div style="font-weight:600;<?php echo !$activo?'color:var(--text-muted);':''; ?>">
                                <?php echo htmlspecialchars($ag['nombre'].' '.$ag['apellido']); ?>
                                <?php if ($ag['id']==$agenteId): ?><span style="font-size:11px;color:var(--text-muted);"> (tú)</span><?php endif; ?>
                                <?php if (!$activo): ?><span style="font-size:10px;background:#fee2e2;color:#dc2626;border-radius:4px;padding:1px 5px;margin-left:4px;">Inactivo</span><?php endif; ?>
                            </div>
                            <div style="font-size:11px;color:var(--text-muted);"><?php echo htmlspecialchars((string) ($ag['correo'] ?? '')); ?></div>
                        </div>
                    </div></td>
                    <td><span class="rol-tag <?php echo $ag['rol']; ?>"><?php echo htmlspecialchars(\App\Models\AgentModel::labelPuesto($ag['puesto'] ?? null, $ag['rol'])); ?></span></td>
                    <td><?php $nc=$met['total_clientes']??0; ?>
                        <?php if ($ag['rol']==='asesor'&&$activo&&$nc>0): ?>
                        <a href="?tab=asesores&asesor_id=<?php echo $ag['id']; ?>" class="btn btn-sm btn-ghost" style="font-size:12px;"><?php echo $nc; ?> clientes →</a>
                        <?php else: ?><span style="font-size:12px;color:var(--text-muted);"><?php echo $nc; ?></span><?php endif; ?>
                    </td>
                    <!-- PARCHE: celda de acciones con botón ✏️ editar agente -->
                    <td class="adm-stop-prop">
                        <?php if ($ag['id'] != $agenteId && ($isSuperadmin || $_agenteRol === 'coordinador')): ?>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                            <?php if ($isSuperadmin && in_array($ag['rol'], $rolesAsignables, true)): ?>
                            <?php $puestoActual = $ag['puesto'] ?? $ag['rol']; ?>
                            <select class="form-select adm-rol-select" style="font-size:11px;padding:3px 6px;width:auto;"
                                    data-agente-id="<?php echo $ag['id']; ?>">
                                <?php foreach ($puestosAsignables as $key => $info): ?>
                                <option value="<?php echo $key; ?>" <?php echo $puestoActual===$key?'selected':''; ?>><?php echo htmlspecialchars((string) ($info['label'] ?? '')); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>

                            <?php if ($puedeEditar && $activo): ?>
                            <button class="btn btn-sm btn-ghost"
                                    title="Editar nombre / contraseña"
                                    data-action="adm-editarAgente"
                                    data-id="<?php echo $ag['id']; ?>"
                                    data-nombre="<?php echo htmlspecialchars($ag['nombre'],ENT_QUOTES); ?>"
                                    data-apellido="<?php echo htmlspecialchars($ag['apellido'],ENT_QUOTES); ?>"
                                    data-rol="<?php echo htmlspecialchars($ag['rol'],ENT_QUOTES); ?>">
                                <?= icono('pencil') ?>
                            </button>
                            <?php endif; ?>

                            <?php if ($isSuperadmin): ?>
                            <button class="btn btn-sm btn-ghost"
                                    style="color:<?php echo $activo?'var(--danger-color)':'var(--success-color)'; ?>;"
                                    data-action="adm-toggleAgente"
                                    data-id="<?php echo $ag['id']; ?>"
                                    data-nombre="<?php echo htmlspecialchars($ag['nombre'],ENT_QUOTES); ?>"
                                    data-activo="<?php echo $activo; ?>">
                                <?php echo $activo ? '⊗' : '✓'; ?>
                            </button>
                            <?php endif; ?>

                            <?php if ($_agenteRol === 'coordinador' && $ag['rol'] === 'asesor'): ?>
                            <button class="btn btn-sm btn-ghost"
                                    style="color:<?php echo $activo?'var(--danger-color)':'var(--success-color)'; ?>;"
                                    data-action="adm-toggleAgente"
                                    data-id="<?php echo $ag['id']; ?>"
                                    data-nombre="<?php echo htmlspecialchars($ag['nombre'],ENT_QUOTES); ?>"
                                    data-activo="<?php echo $activo; ?>">
                                <?php echo $activo ? '⊗' : '✓'; ?>
                            </button>
                            <?php endif; ?>

                            <?php if ($isSuperadmin): ?>
                            <button class="btn btn-sm btn-ghost"
                                    title="Ver historial de actividad"
                                    data-action="adm-verHistorialCoord"
                                    data-id="<?php echo $ag['id']; ?>"
                                    data-nombre="<?php echo htmlspecialchars($ag['nombre'].' '.$ag['apellido'],ENT_QUOTES); ?>"
                                    style="<?php echo in_array($ag['rol'], ['coordinador', 'superadmin']) ? '' : 'display:none;'; ?>">
                                <?= icono('clock-history') ?>
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php else: ?><span style="font-size:12px;color:var(--text-muted);">—</span><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody></table>
                <div class="pagination" id="pgA"></div>
            </div>
        </div>
    </div>

    <?php if ($asesorSel && $asesorInfo): ?>
    <div><div class="card">
        <div class="card-header">
            <div>
                <h3 class="card-title">Clientes de <?php echo htmlspecialchars($asesorInfo['nombre'].' '.$asesorInfo['apellido']); ?> <span class="badge badge-neutral"><?php echo count($clientesAsesor); ?></span></h3>
                <p style="font-size:12px;color:var(--text-muted);margin-top:2px;">Selecciona clientes para reasignarlos</p>
            </div>
            <a href="?tab=asesores" class="btn btn-ghost btn-sm">✕ Cerrar</a>
        </div>
        <div class="card-body" style="padding:0;">
            <div id="reasignarBar" style="display:none;padding:12px 16px;background:var(--info-light);border-bottom:1px solid var(--border-color);align-items:center;gap:12px;flex-wrap:wrap;">
                <span id="selCount" style="font-size:13px;font-weight:600;color:var(--accent-color);"></span>
                <span style="font-size:13px;">→ Reasignar a:</span>
                <select class="form-select" id="nuevoAsesor" style="width:auto;">
                    <option value="">Selecciona asesor...</option>
                    <?php foreach ($asesores as $as): if ($as['id']===$asesorSel) continue; ?>
                    <option value="<?php echo $as['id']; ?>"><?php echo htmlspecialchars($as['nombre'].' '.$as['apellido']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn btn-primary btn-sm" data-action="adm-ejecutarReasignacion">Reasignar</button>
                <button class="btn btn-ghost btn-sm"   data-action="adm-deseleccionarTodos">Cancelar selección</button>
            </div>
            <div style="padding:8px 14px;background:var(--bg-secondary);border-bottom:1px solid var(--border-color);display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <input type="checkbox" id="selectAll" style="width:16px;height:16px;cursor:pointer;">
                <label for="selectAll" style="font-size:12px;font-weight:600;cursor:pointer;">Sel. todos</label>
                <input type="text" id="srchCl" placeholder="Buscar..." style="padding:4px 10px;border:1px solid var(--border-color);border-radius:6px;font-size:12px;width:160px;">
            </div>
            <div id="clientesList">
            <?php foreach ($clientesAsesor as $cl): ?>
            <div class="cb-row" data-action="adm-toggleCliente" data-id="<?php echo $cl['id']; ?>"
                 id="cbrow_<?php echo $cl['id']; ?>"
                 data-n="<?= e(mb_strtolower($cl['nombre'].' '.$cl['apellido_paterno'])) ?>">
                <input type="checkbox" id="cb_<?php echo $cl['id']; ?>" value="<?php echo $cl['id']; ?>">
                <div style="flex:1;">
                    <div style="font-size:13px;font-weight:600;"><?php echo htmlspecialchars($cl['nombre'].' '.$cl['apellido_paterno'].' '.$cl['apellido_materno']); ?></div>
                    <div style="font-size:11px;color:var(--text-muted);"><?php echo htmlspecialchars((string) ($cl['correo'] ?? '')); ?></div>
                </div>
                <div style="text-align:right;">
                    <span class="badge badge-neutral" style="font-size:10px;"><?php echo $cl['total_cotizaciones']; ?> cot.</span>
                    <div style="font-size:10px;color:var(--text-muted);margin-top:2px;"><?php echo date('d/m/Y',strtotime($cl['fecha_registro'])); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
            </div>
            <div class="pagination" id="pgClientes"></div>
        </div>
    </div></div>
    <?php endif; ?>
</div>

<?php elseif ($tab === 'emision'):
    require __DIR__ . '/_tab_emision.php'; ?>

<?php elseif ($tab === 'renovaciones'): ?>
<?php
$totalRenov = count($renovacionesPendientes);
$urgentes   = count(array_filter($renovacionesPendientes, fn($r) => isset($r['dias_vence']) && (int)$r['dias_vence'] <= 7));
?>
<div class="kpi4" style="grid-template-columns:repeat(3,1fr);margin-bottom:20px;">
    <div class="stat-card warning"><div class="stat-card-value"><?= $totalRenov ?></div><div class="stat-card-label"><?= icono('arrow-repeat') ?> Solicitudes</div></div>
    <div class="stat-card <?= $urgentes > 0 ? 'danger' : 'success' ?>"><div class="stat-card-value"><?= $urgentes ?></div><div class="stat-card-label"><?= icono('exclamation-octagon') ?> Urgentes (≤7 días)</div></div>
    <div class="stat-card info"><div class="stat-card-value"><?= $totalRenov - $urgentes ?></div><div class="stat-card-label"><?= icono('clipboard') ?> En seguimiento</div></div>
</div>
<?php if (empty($renovacionesPendientes)): ?>
<div class="card" style="text-align:center;padding:56px;">
    <div style="font-size:48px;margin-bottom:12px;color:#16a34a;"><?= icono('check-circle-fill') ?></div>
    <div style="font-size:16px;font-weight:700;color:var(--text-primary);">Sin solicitudes de renovación</div>
    <div style="font-size:13px;color:var(--text-muted);margin-top:6px;">Cuando un asesor solicite renovar una póliza, aparecerá aquí.</div>
</div>
<?php else: ?>
<div class="toolbar" style="margin-bottom:16px;">
    <div class="search-bar" style="flex:1;">
        <span class="search-bar-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></span>
        <input type="text" id="srchRenov" class="search-bar-input" placeholder="Buscar por cliente, asesor, compañía…">
    </div>
</div>
<div style="display:flex;flex-direction:column;gap:14px;" id="renovLista">
<?php foreach ($renovacionesPendientes as $r):
    $dias   = isset($r['dias_vence']) ? (int)$r['dias_vence'] : null;
    $urgente= $dias !== null && $dias <= 7;
    $vencida= $dias !== null && $dias < 0;
    $borderColor = $vencida ? 'var(--danger-color)' : ($urgente ? '#f59e0b' : 'var(--accent-color)');
    $fechaSol = $r['fecha'] ? date('d/m/Y H:i', strtotime($r['fecha'])) : '—';
    $fechaFin = !empty($r['fecha_fin']) && $r['fecha_fin'] !== '0000-00-00' ? date('d/m/Y', strtotime($r['fecha_fin'])) : null;
    $polEstLabel = ['vigente'=>'Vigente','por_vencer'=>'Por vencer','vencida'=>'Vencida','cancelada'=>'Cancelada'][$r['poliza_estado'] ?? ''] ?? '—';
    $polEstBadge = ['vigente'=>'badge-success','por_vencer'=>'badge-warning','vencida'=>'badge-danger','cancelada'=>'badge-neutral'][$r['poliza_estado'] ?? ''] ?? 'badge-neutral';
?>
<div class="card renov-card"
     data-cliente="<?= e(mb_strtolower($r['cliente_nombre'])) ?>"
     data-asesor="<?= e(mb_strtolower($r['asesor_nombre'])) ?>"
     data-compania="<?= e(mb_strtolower($r['compania'] ?? '')) ?>"
     style="border-left:4px solid <?= $borderColor ?>;">
    <div class="card-body" style="padding:16px 20px;">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;">
            <div style="flex:1;min-width:220px;">
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;">
                    <?php if ($vencida): ?><span class="badge badge-danger"><?= icono('exclamation-octagon') ?> Póliza vencida</span>
                    <?php elseif ($urgente): ?><span class="badge badge-warning"><?= icono('exclamation-triangle-fill') ?> Urgente —<?= $dias ?>d restantes</span>
                    <?php elseif ($dias !== null): ?><span class="badge badge-info"><?= $dias ?>d para vencer</span>
                    <?php endif; ?>
                    <?php if (!empty($r['poliza_estado'])): ?>
                    <span class="badge <?= $polEstBadge ?>" style="font-size:10px;"><?= $polEstLabel ?></span>
                    <?php endif; ?>
                </div>
                <div style="font-size:15px;font-weight:700;margin-bottom:4px;"><?= htmlspecialchars((string) ($r['cliente_nombre'] ?? '')) ?></div>
                <div style="font-size:12px;color:var(--text-muted);display:flex;gap:12px;flex-wrap:wrap;margin-bottom:6px;">
                    <?php if ($r['cliente_correo']): ?><span><?= icono('envelope') ?> <?= htmlspecialchars((string) ($r['cliente_correo'] ?? '')) ?></span><?php endif; ?>
                    <?php if ($r['cliente_tel']): ?><span><?= icono('telephone') ?> <?= htmlspecialchars((string) ($r['cliente_tel'] ?? '')) ?></span><?php endif; ?>
                    <span><?= icono('person') ?> Asesor:<strong><?= htmlspecialchars((string) ($r['asesor_nombre'] ?? '')) ?></strong></span>
                </div>
                <?php if (!empty($r['numero_poliza']) || !empty($r['compania'])): ?>
                <div style="font-size:12px;color:var(--text-secondary);display:flex;gap:10px;flex-wrap:wrap;">
                    <?php if ($r['compania']): ?><span><?= icono('building') ?> <?= htmlspecialchars((string) ($r['compania'] ?? '')) ?></span><?php endif; ?>
                    <?php if ($r['numero_poliza']): ?><span># <code style="font-size:11px;"><?= htmlspecialchars((string) ($r['numero_poliza'] ?? '')) ?></code></span><?php endif; ?>
                    <?php if ($r['frecuencia_renovacion']): ?><span><?= icono('arrow-repeat') ?> <?= ucfirst($r['frecuencia_renovacion']) ?></span><?php endif; ?>
                    <?php if ($fechaFin): ?><span><?= icono('hourglass-split') ?> Vence:<strong><?= $fechaFin ?></strong></span><?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($r['descripcion'])): ?>
                <div style="margin-top:8px;padding:6px 10px;background:var(--bg-secondary);border-radius:6px;font-size:11px;color:var(--text-muted);">
                    <?= icono('chat-dots') ?> <?= htmlspecialchars((string) ($r['descripcion'] ?? '')) ?>
                </div>
                <?php endif; ?>
                <div style="margin-top:8px;font-size:11px;color:var(--text-muted);"><?= icono('calendar-event') ?> Solicitado: <?= $fechaSol ?></div>
            </div>
            <div style="display:flex;flex-direction:column;gap:8px;min-width:190px;align-items:flex-end;">
                <?php if ($r['cliente_id']): ?>
                <a href="/cliente/<?= (int)$r['cliente_id'] ?>" class="btn btn-outline btn-sm" style="width:100%;text-align:center;"><?= icono('eye') ?> Ver cliente</a>
                <?php endif; ?>
                <?php if ($r['poliza_id']): ?>
                <button class="btn btn-primary btn-sm" style="width:100%;"
                        data-action="adm-renovGestionarPoliza"
                        data-poliza-id="<?= (int)$r['poliza_id'] ?>"
                        data-cliente-id="<?= (int)$r['cliente_id'] ?>"
                        data-numero="<?= htmlspecialchars($r['numero_poliza'] ?? '', ENT_QUOTES) ?>"
                        data-compania="<?= htmlspecialchars($r['compania'] ?? '', ENT_QUOTES) ?>"
                        data-fecha-fin="<?= htmlspecialchars($r['fecha_fin'] ?? '', ENT_QUOTES) ?>"
                        data-frecuencia="<?= htmlspecialchars($r['frecuencia_renovacion'] ?? 'anual', ENT_QUOTES) ?>">
                    <?= icono('arrow-repeat') ?> Gestionar renovación
                </button>
                <?php endif; ?>
                <button class="btn btn-ghost btn-sm" style="width:100%;color:var(--success-color);"
                        data-action="adm-renovMarcarGestionada"
                        data-cliente-id="<?= (int)$r['cliente_id'] ?>"
                        data-fecha="<?= htmlspecialchars($r['fecha'] ?? '', ENT_QUOTES) ?>">
                    <?= icono('check-circle-fill') ?> Marcar gestionada
                </button>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Modal: Gestionar Renovación -->
<div class="modal-overlay" id="modalGestionarRenovacion">
    <div class="modal" style="max-width:560px;">
        <div class="modal-header"><h3 class="modal-title"><?= icono('arrow-repeat') ?> Gestionar Renovación</h3><button class="modal-close" data-close="modalGestionarRenovacion">&times;</button></div>
        <div class="modal-body">
            <input type="hidden" id="grPolizaId"><input type="hidden" id="grClienteId">
            <div style="background:var(--info-light);border:1px solid var(--info-color,#3b82f6);border-radius:8px;padding:12px 14px;margin-bottom:18px;font-size:13px;">
                <div><strong>Póliza:</strong> <span id="grNumero" style="font-family:monospace;color:var(--accent-color);"></span></div>
                <div style="margin-top:4px;"><strong>Compañía:</strong> <span id="grCompania"></span></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label class="form-label">Nueva fecha de inicio</label><input type="date" class="form-input" id="grFechaInicio"></div>
                <div class="form-group"><label class="form-label">Nueva fecha de vencimiento</label><input type="date" class="form-input" id="grFechaFin"></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?= icono('credit-card') ?> Comprobante de pago (PDF/imagen) <span style="font-size:11px;color:var(--text-muted);">— opcional</span></label>
                <input type="file" class="form-input" id="grArchivoPoliza" accept=".pdf,.jpg,.jpeg,.png,.webp" style="padding:6px;">
                <p style="font-size:11px;color:var(--text-muted);margin-top:4px;">El archivo respaldará el pago y marcará la renovación como confirmada automáticamente.</p>
            </div>
            <div class="form-group"><label class="form-label">Nuevo número de póliza (si cambió)</label><input type="text" class="form-input" id="grNuevoNumero" placeholder="Dejar vacío para mantener el actual"></div>
            <div class="form-group"><label class="form-label">Notas del coordinador</label><textarea class="form-input" id="grNotas" rows="2" style="resize:vertical;"></textarea></div>
            <div class="form-group">
                <label class="form-label"><?= icono('paperclip') ?> Nueva póliza (PDF/imagen) <span style="font-size:11px;color:var(--text-muted);">— opcional</span></label>
                <input type="file" class="form-input" id="grArchivoPoliza" accept=".pdf,.jpg,.jpeg,.png,.webp" style="padding:6px;">
                <p style="font-size:11px;color:var(--text-muted);margin-top:4px;">El archivo se adjuntará a la póliza y se marcará como renovación.</p>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-outline" data-close="modalGestionarRenovacion">Cancelar</button>
            <button class="btn btn-primary" data-action="adm-confirmarRenovacion"><?= icono('floppy') ?> Guardar renovación</button>
        </div>
    </div>
</div>

<script nonce="<?= $cspNonce ?>">
(function () {
    document.getElementById('srchRenov')?.addEventListener('input', function () {
        const q = this.value.toLowerCase().trim();
        document.querySelectorAll('#renovLista .renov-card').forEach(card => {
            const txt = (card.dataset.cliente + ' ' + card.dataset.asesor + ' ' + card.dataset.compania);
            card.closest('.card').style.display = (!q || txt.includes(q)) ? '' : 'none';
        });
    });

    document.addEventListener('click', function (e) {
        const el = e.target.closest('[data-action]');
        if (!el) return;
        switch (el.dataset.action) {
            case 'adm-renovGestionarPoliza': {
                document.getElementById('grPolizaId').value  = el.dataset.polizaId;
                document.getElementById('grClienteId').value = el.dataset.clienteId;
                document.getElementById('grNumero').textContent   = el.dataset.numero || '—';
                document.getElementById('grCompania').textContent = el.dataset.compania || '—';
                document.getElementById('grFrecuencia').value     = el.dataset.frecuencia || 'anual';
                document.getElementById('grNuevoNumero').value    = '';
                document.getElementById('grNotas').value          = '';
                const hoy = new Date(); const fin = new Date(hoy); fin.setFullYear(fin.getFullYear() + 1);
                document.getElementById('grFechaInicio').value = hoy.toISOString().split('T')[0];
                document.getElementById('grFechaFin').value    = fin.toISOString().split('T')[0];
                if (typeof openModal === 'function') openModal('modalGestionarRenovacion');
                break;
            }
            case 'adm-confirmarRenovacion': {
                const btn = el; const polizaId = document.getElementById('grPolizaId').value; const clienteId = document.getElementById('grClienteId').value;
                const fd = new FormData(); fd.append('accion','renov_actualizar_poliza'); fd.append('poliza_id',polizaId); fd.append('cliente_id',clienteId);
                fd.append('fecha_inicio',document.getElementById('grFechaInicio').value); fd.append('fecha_fin',document.getElementById('grFechaFin').value);
                fd.append('frecuencia',document.getElementById('grFrecuencia').value); fd.append('nuevo_numero',document.getElementById('grNuevoNumero').value.trim());
                fd.append('notas',document.getElementById('grNotas').value.trim());
                const grFile = document.getElementById('grArchivoPoliza');
                if (grFile && grFile.files[0]) fd.append('nueva_poliza_archivo', grFile.files[0]);
                btn.disabled = true; btn.textContent = 'Guardando…';
                fetch('/admin', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
                    btn.disabled = false; btn.innerHTML = iconoSvg('floppy') + ' Guardar renovación';
                    if (d.ok) { if (typeof showToast === 'function') showToast('Póliza renovada y marcada como vigente' + (d.archivo_guardado ? ' · ' + iconoSvg('paperclip') + ' archivo adjunto' : ''), 'success'); if (typeof closeModal === 'function') closeModal('modalGestionarRenovacion'); setTimeout(() => location.reload(), 1200); }
                    else { if (typeof showToast === 'function') showToast(d.msg || 'Error al guardar', 'error'); }
                }).catch(() => { btn.disabled = false; btn.innerHTML = iconoSvg('floppy') + ' Guardar renovación'; if (typeof showToast === 'function') showToast('Error de conexión', 'error'); });
                break;
            }
            case 'adm-renovMarcarGestionada': {
                const clienteId = el.dataset.clienteId; const fecha = el.dataset.fecha;
                if (!confirm('¿Marcar esta solicitud como gestionada?')) break;
                const fd = new FormData(); fd.append('accion','renov_marcar_gestionada'); fd.append('cliente_id',clienteId); fd.append('fecha',fecha);
                fetch('/admin', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
                    if (d.ok) { el.closest('.card').remove(); if (typeof showToast === 'function') showToast('Marcada como gestionada', 'success'); }
                    else { if (typeof showToast === 'function') showToast(d.msg || 'Error', 'error'); }
                }).catch(() => { if (typeof showToast === 'function') showToast('Error de conexión', 'error'); });
                break;
            }
        }
    });
}());
</script>

<?php elseif ($tab === 'polizas'): ?>
<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
    <h2 style="font-size:17px;font-weight:600;margin:0;"><?= icono('clipboard') ?> Historial de Pólizas</h2>
    <select id="polFiltroAsesor" class="form-select" style="width:auto;font-size:13px;">
        <option value="">Todos los asesores</option>
        <?php foreach ($agLista as $ag): ?>
        <option value="<?= $ag['id'] ?>"><?= htmlspecialchars($ag['nombre'].' '.$ag['apellido']) ?></option>
        <?php endforeach; ?>
    </select>
    <select id="polFiltroEstado" class="form-select" style="width:auto;font-size:13px;">
        <option value="">Todos los estados</option>
        <option value="pagada">Pagadas</option>
        <option value="pendiente">Pendientes de pago</option>
        <option value="por_vencer">Por vencer (≤30 días)</option>
        <option value="vencida">Vencidas</option>
    </select>
    
    <?php if ($isSuperadmin): ?>
    <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;">
        <input type="checkbox" id="polVerEliminadas" value="1" style="width:14px;height:14px;">
        Ver papelera (eliminadas)
    </label>
    <?php endif; ?>
    
    <button class="btn btn-outline btn-sm" id="btnCargarPolizas"><?= icono('arrow-repeat') ?> Cargar / Actualizar</button>
</div>
<div id="polKpis" style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px;"></div>
<div class="card">
    <div class="card-body" style="padding:0;">
        <div id="polTablaWrap" style="overflow-x:auto;">
            <p style="padding:20px;color:var(--text-muted);font-size:13px;">Haz clic en "Cargar / Actualizar" para ver las pólizas.</p>
        </div>
    </div>
</div>
<script nonce="<?= $cspNonce ?>">
(function(){
    function cargarPolizas(){
        var fd = new FormData();
        fd.append('accion','get_polizas_resumen');
        var as = document.getElementById('polFiltroAsesor');
        if(as && as.value) fd.append('asesor_id', as.value);

        var chkElim = document.getElementById('polVerEliminadas');
        var viendoPapelera = chkElim && chkElim.checked;
        if(viendoPapelera) fd.append('ver_eliminadas', '1');

        fetch('/admin', {method:'POST', body:fd})
            .then(r=>r.text())
            .then(text=>{
                try {
                    var d = JSON.parse(text);
                    if(!d.ok){document.getElementById('polTablaWrap').innerHTML='<p style="padding:20px;color:red;">'+d.msg+'</p>';return;}
                    
                    var kd=[['Total',d.total,''],[iconoSvg('check-circle-fill')+' Pagadas',d.pagadas,'success'],[iconoSvg('hourglass-split')+' Pendientes',d.pendientes,'warning'],[iconoSvg('exclamation-triangle-fill')+' Por vencer',d.por_vencer,'danger']];
                    document.getElementById('polKpis').innerHTML=kd.map(([l,v,c])=>`<div class="stat-card ${c}" style="padding:12px 16px;"><div class="stat-card-value">${v}</div><div class="stat-card-label">${l}</div></div>`).join('');
                    
                    var filtE = document.getElementById('polFiltroEstado').value;
                    var polizas = d.polizas;
                    if(filtE==='pagada') polizas = polizas.filter(p=>p.pago_confirmado==1||p.pago_confirmado===true);
                    else if(filtE==='pendiente') polizas = polizas.filter(p=>!p.pago_confirmado && p.estado!=='vencida');
                    else if(filtE==='por_vencer') polizas = polizas.filter(p=>p.dias_restantes!==null && parseInt(p.dias_restantes)>=0 && parseInt(p.dias_restantes)<=30);
                    else if(filtE==='vencida') polizas = polizas.filter(p=>p.estado==='vencida');
                    
                    if(!polizas.length){document.getElementById('polTablaWrap').innerHTML='<p style="padding:20px;color:var(--text-muted);">Sin pólizas para el filtro seleccionado.</p>';return;}
                    
                    var estadoBadge={vigente:'<span class="badge badge-success">Vigente</span>',por_vencer:'<span class="badge badge-warning">Por vencer</span>',vencida:'<span class="badge badge-danger">Vencida</span>',cancelada:'<span class="badge badge-neutral">Cancelada</span>'};
                    
                    var rows = polizas.map(p=>{
                        var isEliminada = p.eliminado_en !== null && p.eliminado_en !== undefined;
                        var dias = parseInt(p.dias_restantes);
                        var diasTxt = isEliminada ? '—' : (isNaN(dias) ? '—' : (dias<0 ? `<span style="color:var(--danger-color);">Vencida hace ${Math.abs(dias)}d</span>` : `<span style="color:${dias<=5?'var(--danger-color)':dias<=15?'var(--warning-color)':'inherit'}">${dias} días</span>`));
                        var pagoBadge = (p.pago_confirmado==1||p.pago_confirmado===true) ? `<span class="badge badge-success">${iconoSvg('check-circle-fill')} Pagada</span>` : `<span class="badge badge-warning">${iconoSvg('hourglass-split')} Pendiente</span>`;
                        var estadoHtml = isEliminada ? '<span class="badge badge-danger">' + iconoSvg('trash') + ' Eliminada</span>' : (estadoBadge[p.estado]??p.estado);
                        
                        var colAccion = viendoPapelera ? (isEliminada ? `<td><button class="btn btn-sm btn-outline btn-restaurar-poliza" style="color:#16a34a;border-color:#16a34a;" data-id="${p.id}">${iconoSvg('recycle')} Restaurar</button></td>` : `<td>—</td>`) : '';

                        return `<tr style="${isEliminada ? 'opacity:0.6; background:#fef2f2;' : ''}">
                            <td><a href="/cliente/${p.cliente_id_ref}" style="font-weight:600;color:var(--accent-color);">${p.cliente_nombre??'—'}</a><br><span style="font-size:11px;color:var(--text-muted);">${p.asesor_nombre??''}</span></td>
                            <td>${p.compania??'—'}</td>
                            <td style="font-size:12px;">${p.numero_poliza??'—'}</td>
                            <td>${estadoHtml}</td>
                            <td>${pagoBadge}${p.metodo_pago?`<br><span style="font-size:11px;color:var(--text-muted);">${p.metodo_pago}</span>`:''}</td>
                            <td>${p.fecha_fin?new Date(p.fecha_fin).toLocaleDateString('es-MX',{day:'2-digit',month:'2-digit',year:'numeric'}):'—'}</td>
                            <td>${diasTxt}</td>
                            ${colAccion}
                        </tr>`;
                    }).join('');
                    
                    document.getElementById('polTablaWrap').innerHTML=`<table class="data-table"><thead><tr><th>Cliente / Asesor</th><th>Compañía</th><th>No. Póliza</th><th>Estado</th><th>Pago</th><th>Vence</th><th>Días restantes</th>${viendoPapelera ? '<th>Acciones</th>' : ''}</tr></thead><tbody>${rows}</tbody></table>`;
                } catch(e) {
                    document.getElementById('polTablaWrap').innerHTML='<div style="padding:20px;color:red;"><b>Error oculto detectado:</b><br><pre style="background:#fee2e2;padding:10px;border-radius:6px;overflow-x:auto;">' + text + '</pre></div>';
                }
            })
            .catch(err => {
                document.getElementById('polTablaWrap').innerHTML='<p style="padding:20px;color:red;">Error de conexión crítico: ' + err.message + '</p>';
            });
    }

    // Delegación de eventos para el botón de restaurar
    document.getElementById('polTablaWrap').addEventListener('click', function(e) {
        var btn = e.target.closest('.btn-restaurar-poliza');
        if (btn) {
            restaurarPolizaAdmin(btn.dataset.id);
        }
    });

    // Listener general para restaurar
    window.restaurarPolizaAdmin = function(id) {
        if (!confirm('¿Restaurar esta póliza eliminada?')) return;
        var fd = new FormData();
        fd.append('accion', 'restaurar_poliza');
        fd.append('poliza_id', id);
        fetch('/admin', {method: 'POST', body: fd})
        .then(r=>r.json())
        .then(d=>{
            if(d.ok) {
                if(typeof toast === 'function') toast('Póliza restaurada con éxito', 'success');
                cargarPolizas();
            } else {
                if(typeof toast === 'function') toast(d.msg || 'Error', 'error');
            }
        });
    };

    document.getElementById('btnCargarPolizas').addEventListener('click', cargarPolizas);
    document.getElementById('polFiltroEstado').addEventListener('change', cargarPolizas);
    document.getElementById('polFiltroAsesor').addEventListener('change', cargarPolizas);
    var chkElim = document.getElementById('polVerEliminadas');
    if (chkElim) chkElim.addEventListener('change', cargarPolizas);
    
    cargarPolizas();
})();
</script>

<?php elseif ($tab === 'cotizaciones' && $isSuperadmin): ?>
<div class="toolbar">
    <div class="search-bar">
        <span class="search-bar-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></span>
        <input type="text" id="srchC" class="search-bar-input" placeholder="Folio, cliente, compañía...">
    </div>
    <select class="filter-select" id="flAg"><option value="todos">Todos los asesores</option><?php foreach ($agNombres as $an): ?><option value="<?php echo htmlspecialchars($an); ?>"><?php echo htmlspecialchars($an); ?></option><?php endforeach; ?></select>
    <select class="filter-select" id="flEst"><option value="todos">Todos los estados</option><option value="pendiente">Pendiente</option><option value="enviada">Enviada</option><option value="aceptada">Aceptada</option><option value="rechazada">Rechazada</option></select>
    <button id="btnAdminSortVence" class="btn btn-outline" style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;"><i class="bi bi-clock-history" style="font-size:14px;"></i> Próximos a vencer</button>
</div>
<div class="card">
    <div class="card-header"><h3 class="card-title">Todas las Cotizaciones <span class="badge badge-neutral" id="cntC"><?php echo count($cotsGlobal); ?></span></h3><span style="font-size:11px;color:var(--text-muted);">Doble clic en una fila para ver documentos</span></div>
    <div class="card-body" style="padding:0;">
        <table class="adt"><thead><tr><th>Folio</th><th>Cliente</th><th>Asesor</th><th>Compañía</th><th>Prima</th><th>Estado</th><th>Fecha</th><th>Vence</th><th></th></tr></thead>
        <tbody id="tbC">
        <?php $eb=['pendiente'=>'badge-warning','enviada'=>'badge-info','aceptada'=>'badge-success','rechazada'=>'badge-danger'];
        foreach ($cotsGlobal as $cot): $bd=$eb[$cot['estado']]??'badge-neutral'; ?>
        <tr style="cursor:pointer;"
            data-id="<?php echo $cot['id']; ?>"
            data-f="<?= e(mb_strtolower($cot['folio']??'')) ?>"
            data-cl="<?= e(mb_strtolower($cot['cliente_nombre'])) ?>"
            data-co="<?= e(mb_strtolower($cot['compania'])) ?>"
            data-ag="<?php echo htmlspecialchars((string) ($cot['agente_nombre'] ?? '')); ?>"
            data-st="<?php echo $cot['estado']; ?>"
            data-vence="<?php echo htmlspecialchars($cot['fecha_fin_vigencia'] ?? ''); ?>"
            data-cot='<?php echo htmlspecialchars(json_encode(['id'=>$cot['id'],'folio'=>$cot['folio']??'','cliente_nombre'=>$cot['cliente_nombre'],'agente_nombre'=>$cot['agente_nombre'],'compania'=>$cot['compania'],'tipo_cobertura'=>$cot['tipo_cobertura']??'','precio'=>$cot['precio'],'estado'=>$cot['estado'],'fecha'=>$cot['fecha'],'fecha_fin_vigencia'=>$cot['fecha_fin_vigencia']??'']),ENT_QUOTES); ?>'>
            <td><?php if(!empty($cot['folio'])): ?><span class="fmono"><?php echo htmlspecialchars((string) ($cot['folio'] ?? '')); ?></span><?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?></td>
            <td style="font-weight:600;"><?php echo htmlspecialchars((string) ($cot['cliente_nombre'] ?? '')); ?></td>
            <td><span style="font-size:12px;background:var(--bg-secondary);padding:2px 8px;border-radius:4px;"><?php echo htmlspecialchars((string) ($cot['agente_nombre'] ?? '')); ?></span></td>
            <td><?php echo htmlspecialchars((string) ($cot['compania'] ?? '')); ?></td>
            <td><strong style="color:var(--success-color);">$<?php echo number_format((float)$cot['precio'],0); ?></strong></td>
            <td><span class="badge <?php echo $bd; ?>"><?php echo ucfirst($cot['estado']); ?></span></td>
            <td style="font-size:12px;color:var(--text-muted);"><?php echo date('d/m/Y',strtotime($cot['fecha'])); ?></td>
            <td><?php
                if (!empty($cot['fecha_fin_vigencia'])):
                    $dR=(int)ceil((strtotime($cot['fecha_fin_vigencia'])-time())/86400);
                    $vC=$dR<=7?'color:#dc2626;font-weight:700;':($dR<=30?'color:#a16207;font-weight:600;':'color:var(--text-muted);');
                ?>
                <span style="font-size:12px;<?php echo $vC; ?>"><?php echo date('d/m/Y',strtotime($cot['fecha_fin_vigencia'])); ?></span>
                <?php if($dR<=30&&$dR>0): ?><div style="font-size:10px;color:<?php echo $dR<=7?'#dc2626':'#a16207'; ?>;"><?php echo $dR; ?>d</div>
                <?php elseif($dR<=0): ?><div style="font-size:10px;color:#dc2626;font-weight:700;">VENCIDA</div><?php endif; ?>
                <?php else: ?><span style="font-size:11px;color:var(--text-muted);">—</span><?php endif; ?>
            </td>
            <td style="display:flex;gap:4px;align-items:center;">
                <?php if ($isSuperadmin): ?>
                <button class="btn btn-sm btn-ghost"
                        title="Forzar estado (solo SA)"
                        data-action="adm-forzarEstado"
                        data-id="<?php echo $cot['id']; ?>"
                        data-folio="<?php echo htmlspecialchars($cot['folio']??'#'.$cot['id'],ENT_QUOTES); ?>"><?= icono('wrench') ?></button>
                <?php endif; ?>
                <button class="btn btn-sm btn-ghost" style="color:var(--danger-color);"
                        title="Eliminar cotización" aria-label="Eliminar cotización"
                        data-action="adm-eliminarCot"
                        data-id="<?php echo $cot['id']; ?>"
                        data-folio="<?php echo htmlspecialchars($cot['folio']??'#'.$cot['id'],ENT_QUOTES); ?>"><?= icono('trash') ?></button>
            </td>
        <?php endforeach; ?>
        </tbody></table>
        <div class="pagination" id="pgC"></div>
    </div>
</div>

<?php elseif ($tab === 'configuracion' && $isSuperadmin): ?>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;">
    <div class="card">
        <div class="card-header"><h3 class="card-title"><?= icono('telephone') ?> Números de Empresa para ATC</h3></div>
        <div class="card-body">
            <p style="font-size:13px;color:var(--text-secondary);margin-bottom:16px;">Visibles para todos los asesores en su panel.</p>
            <?php for ($i=1;$i<=3;$i++): $num=$atcMap["atc_numero_{$i}"]['valor']??''; $nom=$atcMap["atc_nombre_{$i}"]['valor']??''; ?>
            <div style="background:var(--bg-secondary);border-radius:var(--border-radius-sm);padding:14px;margin-bottom:12px;">
                <div style="font-size:12px;font-weight:700;color:var(--text-secondary);margin-bottom:8px;">Línea <?php echo $i; ?></div>
                <div class="form-row" style="margin-bottom:0;">
                    <div class="form-group"><label class="form-label">Nombre / Tipo</label><input type="text" class="form-input" id="atc_nombre_<?php echo $i; ?>" value="<?php echo htmlspecialchars($nom); ?>" placeholder="Ej. Atención al Cliente"></div>
                    <div class="form-group"><label class="form-label">Número</label><input type="text" class="form-input" id="atc_numero_<?php echo $i; ?>" value="<?php echo htmlspecialchars($num); ?>" placeholder="55 1234 5678"></div>
                </div>
            </div>
            <?php endfor; ?>
            <button id="btnGuardarATC" class="btn btn-primary" style="width:100%;margin-top:8px;">Guardar números ATC</button>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3 class="card-title"><?= icono('eye') ?> Vista previa — Asesores</h3></div>
        <div class="card-body">
            <?php foreach ($atcData as $row):
                if (strpos($row['clave'],'atc_numero')!==0||empty($row['valor'])) continue;
                $idx=$row['clave'][-1]; $nombre=$atcMap["atc_nombre_{$idx}"]['valor']??'Línea '.$idx;
            ?>
            <div style="display:flex;align-items:center;gap:14px;padding:14px;background:var(--bg-secondary);border-radius:var(--border-radius-sm);margin-bottom:10px;border-left:3px solid var(--accent-color);">
                <span style="font-size:24px;"><?= icono('telephone') ?></span>
                <div><div style="font-weight:700;font-size:14px;"><?php echo htmlspecialchars((string) ($row['valor'] ?? '')); ?></div><div style="font-size:12px;color:var(--text-secondary);"><?php echo htmlspecialchars($nombre); ?></div></div>
                <a href="tel:<?php echo preg_replace('/\D/','',$row['valor']); ?>" style="margin-left:auto;background:var(--accent-color);color:#fff;border-radius:99px;padding:6px 14px;font-size:12px;font-weight:600;text-decoration:none;">Llamar</a>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php
// ── Catálogos de la empresa ───────────────────────────────────────────────────
// Los edita quien tiene CONFIG_EMPRESA, el mismo permiso que exige
// /api/catalogos. El propietario de la plataforma ve esta pestaña cuando entra
// a una empresa, pero sus listas son decisión de la propia empresa.
//
// El catálogo llega pintado desde el servidor (sin una petición extra al
// cargar) y cada cambio va a la API; la lista se repinta con lo que esta
// devuelve, no con lo que se escribió.
$puedeCatalogos = SessionManager::puede(\App\Security\Roles::CONFIG_EMPRESA);
$catalogo       = null;
if ($puedeCatalogos) {
    try {
        $catalogo = (new \App\Models\CatalogoModel())->agrupado();
    } catch (\Throwable $e) {
        // Sin la migración 007 aplicada no hay tabla: el resto de la pestaña
        // tiene que seguir funcionando.
        error_log('[admin catálogos] ' . $e->getMessage());
    }
}
?>
<style>
    .cat-intro{font-size:13px;color:var(--text-secondary);margin-bottom:18px;}
    .cat-nota{font-size:12px;color:var(--text-muted);font-weight:400;}
    .cat-bloque{background:var(--bg-secondary);border-radius:var(--border-radius-sm);padding:14px;}
    .cat-bloque-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;margin-bottom:10px;}
    .cat-bloque h4{font-size:13px;font-weight:700;margin:0;display:flex;align-items:center;gap:6px;}
    .cat-bloque > .cat-nota{margin:0 0 10px;}
    .cat-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;}
    @media(max-width:1100px){.cat-grid{grid-template-columns:1fr;}}
    .cat-lista{display:flex;flex-direction:column;gap:4px;}
    .cat-lista.cat-ramos{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:6px;}
    .cat-item{display:flex;align-items:center;gap:8px;padding:5px 8px;background:var(--bg-card);border:1px solid var(--border-color);border-radius:6px;min-height:38px;}
    .cat-item.apagado .cat-texto{color:var(--text-muted);}
    .cat-texto{flex:1;font-size:13px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
    .cat-acciones{display:flex;gap:2px;flex-shrink:0;}
    .cat-btn{background:none;border:none;cursor:pointer;padding:5px 6px;border-radius:5px;color:var(--text-secondary);font-size:13px;line-height:1;}
    .cat-btn:hover{background:var(--bg-secondary);color:var(--accent-color);}
    .cat-btn.peligro:hover{color:var(--danger-color);}
    .cat-btn:disabled{opacity:.5;cursor:wait;}
    .cat-switch{display:inline-flex;align-items:center;gap:6px;font-size:11px;color:var(--text-muted);cursor:pointer;flex-shrink:0;user-select:none;}
    .cat-switch input{appearance:none;-webkit-appearance:none;width:30px;height:17px;border-radius:99px;background:var(--border-color);position:relative;cursor:pointer;transition:background .15s;margin:0;flex-shrink:0;}
    .cat-switch input::after{content:'';position:absolute;top:2px;left:2px;width:13px;height:13px;border-radius:50%;background:#fff;transition:transform .15s;}
    .cat-switch input:checked{background:var(--success-color);}
    .cat-switch input:checked::after{transform:translateX(13px);}
    .cat-switch input:disabled{opacity:.5;cursor:wait;}
    .cat-chip{font-size:10px;padding:2px 8px;border-radius:99px;background:var(--info-light);color:var(--accent-color);font-weight:600;white-space:nowrap;flex-shrink:0;}
    .cat-selector{display:flex;gap:6px;flex-wrap:wrap;margin:22px 0 14px;align-items:center;}
    .cat-ramo-btn{border:1px solid var(--border-color);background:var(--bg-card);border-radius:99px;padding:6px 14px;font-size:13px;font-weight:600;cursor:pointer;color:var(--text-secondary);display:inline-flex;align-items:center;gap:6px;}
    .cat-ramo-btn:hover{border-color:var(--accent-color);}
    .cat-ramo-btn.sel{border-color:var(--accent-color);background:var(--info-light);color:var(--accent-color);}
    .cat-ramo-btn.apagado{opacity:.6;}
    .cat-agregar{display:flex;gap:6px;margin-top:10px;}
    .cat-agregar .form-input{flex:1;min-width:0;}
    .cat-editar{flex:1;min-width:0;padding:4px 8px !important;font-size:13px !important;}
    .cat-vacio{font-size:12px;color:var(--text-muted);padding:8px;}
</style>
<div class="card" id="catalogos" style="margin-top:24px;">
    <div class="card-header"><h3 class="card-title"><?= icono('clipboard-check') ?> Catálogos de la empresa</h3></div>
    <div class="card-body">
    <?php if (!$puedeCatalogos): ?>
        <p class="cat-intro" style="margin:0;">Los ramos, aseguradoras, coberturas y documentos requeridos los administra el administrador de la empresa.</p>
    <?php elseif ($catalogo === null): ?>
        <p class="cat-intro" style="margin:0;"><?= icono('exclamation-triangle-fill') ?> Los catálogos no están disponibles todavía. Si acabas de actualizar el sistema, falta aplicar las migraciones (<code>php bin/migrate.php up</code>).</p>
    <?php else: ?>
        <p class="cat-intro">
            Las listas que se ofrecen al cotizar en tu empresa. Los cambios valen para los registros nuevos:
            lo ya guardado conserva el nombre con el que se guardó.
        </p>

        <section class="cat-bloque">
            <div class="cat-bloque-head">
                <h4><?= icono('umbrella') ?> Ramos</h4>
                <span class="cat-nota">Son fijos: puedes desactivarlos o cambiarles el nombre. Siempre queda al menos uno activo.</span>
            </div>
            <div class="cat-lista cat-ramos" id="catRamos"></div>
        </section>

        <div class="cat-selector" id="catSelectorRamo" role="tablist" aria-label="Ramo a configurar"></div>

        <div class="cat-grid">
            <section class="cat-bloque">
                <div class="cat-bloque-head"><h4><?= icono('shield-check') ?> Aseguradoras</h4></div>
                <div class="cat-lista" id="catAseguradoras"></div>
                <form class="cat-agregar" data-tipo="aseguradora" autocomplete="off">
                    <input type="text" class="form-input" maxlength="120" placeholder="Nueva aseguradora" aria-label="Nueva aseguradora">
                    <button type="submit" class="btn btn-primary btn-sm"><?= icono('plus-circle') ?> Añadir</button>
                </form>
            </section>

            <section class="cat-bloque">
                <div class="cat-bloque-head"><h4><?= icono('clipboard') ?> Coberturas</h4></div>
                <div class="cat-lista" id="catCoberturas"></div>
                <form class="cat-agregar" data-tipo="cobertura" autocomplete="off">
                    <input type="text" class="form-input" maxlength="120" placeholder="Nueva cobertura" aria-label="Nueva cobertura">
                    <button type="submit" class="btn btn-primary btn-sm"><?= icono('plus-circle') ?> Añadir</button>
                </form>
            </section>

            <section class="cat-bloque">
                <div class="cat-bloque-head"><h4><?= icono('files') ?> Documentos requeridos</h4></div>
                <p class="cat-nota">
                    Marca los que se exigen para emitir una póliza nueva de este ramo. Cada documento
                    corresponde a un espacio de carga del expediente, así que no se pueden añadir tipos
                    nuevos; sí cambiarles el nombre. Las renovaciones siguen pidiendo solo la póliza
                    renovada y el comprobante de pago.
                </p>
                <div class="cat-lista" id="catDocumentos"></div>
            </section>
        </div>
    <?php endif; ?>
    </div>
</div>

<?php if ($catalogo !== null): ?>
<script nonce="<?= $cspNonce ?>">
(function () {
    'use strict';

    const CSRF   = <?= json_encode(SessionManager::getCsrfToken()) ?>;
    const ICONOS = <?= json_encode(\App\Models\CatalogoModel::ICONOS_RAMO) ?>;
    const estado = <?= json_encode($catalogo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    const raiz = document.getElementById('catalogos');
    const el = {
        ramos:      document.getElementById('catRamos'),
        selector:   document.getElementById('catSelectorRamo'),
        aseg:       document.getElementById('catAseguradoras'),
        cob:        document.getElementById('catCoberturas'),
        docs:       document.getElementById('catDocumentos'),
    };
    if (!raiz || !el.ramos) { return; }

    const PLURAL = { aseguradora: 'aseguradoras', cobertura: 'coberturas', documento: 'documentos' };

    let ramoSel  = ((estado.ramos.find(r => r.activo) || estado.ramos[0]) || {}).clave || '';
    let editando = null;   // id del elemento que se está renombrando

    // Las etiquetas las escriben personas: todo lo que va a innerHTML se escapa.
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // toast() pinta con innerHTML y los mensajes del servidor pueden citar un
    // nombre escrito por alguien: se escapan antes.
    function avisar(msg, tipo) {
        if (typeof toast === 'function') { toast(esc(msg), tipo); } else { alert(msg); }
    }

    async function llamar(cuerpo) {
        try {
            const r = await fetch('/api/catalogos', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({ csrf: CSRF }, cuerpo))
            });
            const data = await r.json().catch(() => ({}));
            return { ok: r.ok && data.ok !== false, data: data };
        } catch (e) {
            return { ok: false, data: { msg: 'Error de conexión. Inténtalo de nuevo.' } };
        }
    }

    const mensaje = (data, porDefecto) => data.msg || data.error || porDefecto;

    // ── Estado ────────────────────────────────────────────────────────────────
    function listaDe(tipo, ramo) {
        if (tipo === 'ramo') { return estado.ramos; }
        const grupo = estado.por_ramo[ramo];
        return grupo ? grupo[PLURAL[tipo]] : [];
    }

    function buscar(id) {
        const listas = [estado.ramos];
        Object.values(estado.por_ramo).forEach(g => listas.push(g.aseguradoras, g.coberturas, g.documentos));
        for (const lista of listas) {
            const i = lista.findIndex(x => x.id === id);
            if (i >= 0) { return { lista: lista, i: i, item: lista[i] }; }
        }
        return null;
    }

    function guardarEnEstado(item) {
        const lista = listaDe(item.tipo, item.ramo);
        const i = lista.findIndex(x => x.id === item.id);
        if (i >= 0) { lista[i] = item; } else { lista.push(item); }
    }

    // ── Pintado ───────────────────────────────────────────────────────────────
    function filaHtml(it) {
        const esDoc = it.tipo === 'documento';

        if (editando === it.id) {
            return '<div class="cat-item" data-id="' + it.id + '">'
                + '<input type="text" class="form-input cat-editar" maxlength="120" value="' + esc(it.etiqueta) + '" aria-label="Nuevo nombre">'
                + '<div class="cat-acciones">'
                + '<button type="button" class="cat-btn" data-cat="guardar" title="Guardar">' + iconoSvg('floppy') + '</button>'
                + '<button type="button" class="cat-btn" data-cat="cancelar" title="Cancelar">' + iconoSvg('x-circle-fill') + '</button>'
                + '</div></div>';
        }

        const interruptor = it.conmutable
            ? '<label class="cat-switch" title="' + (esDoc ? 'Se exige para emitir una póliza nueva' : 'Se ofrece en los registros nuevos') + '">'
                + '<input type="checkbox" data-cat="activo"' + (it.activo ? ' checked' : '') + '>'
                + '<span>' + (esDoc ? 'Requerido' : 'Activo') + '</span></label>'
            : '<span class="cat-chip" title="Lo pide el propio flujo en su etapa (pago o emisión)">Lo pide el flujo</span>';

        return '<div class="cat-item' + (!esDoc && !it.activo ? ' apagado' : '') + '" data-id="' + it.id + '">'
            + '<span class="cat-texto" title="' + esc(it.etiqueta) + '">' + esc(it.etiqueta) + '</span>'
            + interruptor
            + '<div class="cat-acciones">'
            + '<button type="button" class="cat-btn" data-cat="renombrar" title="Cambiar nombre">' + iconoSvg('pencil') + '</button>'
            + (it.eliminable ? '<button type="button" class="cat-btn peligro" data-cat="eliminar" title="Eliminar">' + iconoSvg('trash') + '</button>' : '')
            + '</div></div>';
    }

    function pintarLista(contenedor, items, vacio) {
        contenedor.innerHTML = items.length
            ? items.map(filaHtml).join('')
            : '<div class="cat-vacio">' + esc(vacio) + '</div>';
    }

    function pintar() {
        pintarLista(el.ramos, estado.ramos, 'Sin ramos.');

        el.selector.innerHTML = '<span class="cat-nota">Configurar ramo:</span>' + estado.ramos.map(r =>
            '<button type="button" role="tab" class="cat-ramo-btn' + (r.clave === ramoSel ? ' sel' : '') + (r.activo ? '' : ' apagado') + '"'
            + ' aria-selected="' + (r.clave === ramoSel) + '" data-cat-ramo="' + esc(r.clave) + '">'
            + iconoSvg(ICONOS[r.clave] || 'circle-fill') + ' ' + esc(r.etiqueta)
            + (r.activo ? '' : ' <span class="cat-nota">(inactivo)</span>')
            + '</button>'
        ).join('');

        const grupo = estado.por_ramo[ramoSel] || { aseguradoras: [], coberturas: [], documentos: [] };
        pintarLista(el.aseg, grupo.aseguradoras, 'Sin aseguradoras en este ramo.');
        pintarLista(el.cob,  grupo.coberturas,   'Sin coberturas en este ramo.');
        pintarLista(el.docs, grupo.documentos,   'Sin documentos en este ramo.');

        const campo = raiz.querySelector('.cat-editar');
        if (campo) { campo.focus(); campo.select(); }
    }

    // ── Acciones ──────────────────────────────────────────────────────────────
    async function cambiarActivo(id, casilla) {
        casilla.disabled = true;
        const { ok, data } = await llamar({ accion: 'actualizar', id: id, activo: casilla.checked });

        if (!ok) {
            casilla.checked  = !casilla.checked;
            casilla.disabled = false;
            avisar(mensaje(data, 'No se pudo guardar el cambio.'), 'error');
            return;
        }

        guardarEnEstado(data.item);
        pintar();
    }

    async function renombrar(id, boton) {
        const fila  = boton.closest('.cat-item');
        const campo = fila ? fila.querySelector('.cat-editar') : null;
        const hit   = buscar(id);
        if (!campo || !hit) { return; }

        const nombre = campo.value.trim();
        if (nombre === hit.item.etiqueta) { editando = null; pintar(); return; }

        fila.querySelectorAll('button,input').forEach(x => { x.disabled = true; });
        const { ok, data } = await llamar({ accion: 'actualizar', id: id, etiqueta: nombre });

        if (!ok) {
            fila.querySelectorAll('button,input').forEach(x => { x.disabled = false; });
            campo.focus();
            avisar(mensaje(data, 'No se pudo cambiar el nombre.'), 'error');
            return;
        }

        editando = null;
        guardarEnEstado(data.item);
        pintar();
        avisar(mensaje(data, 'Nombre actualizado.'), 'success');
    }

    async function eliminar(id, boton) {
        const hit = buscar(id);
        if (!hit) { return; }
        if (!confirm('¿Eliminar «' + hit.item.etiqueta + '» de la lista? Las cotizaciones que ya lo usan conservan el nombre.')) { return; }

        boton.disabled = true;
        const { ok, data } = await llamar({ accion: 'eliminar', id: id });

        if (!ok) {
            boton.disabled = false;
            avisar(mensaje(data, 'No se pudo eliminar.'), 'error');
            return;
        }

        const actual = buscar(id);
        if (actual) { actual.lista.splice(actual.i, 1); }
        pintar();
        avisar(mensaje(data, 'Eliminado.'), 'success');
    }

    async function agregar(form) {
        const campo  = form.querySelector('input');
        const boton  = form.querySelector('button');
        const nombre = campo.value.trim();
        if (nombre === '') { campo.focus(); return; }

        boton.disabled = true;
        const { ok, data } = await llamar({ accion: 'agregar', tipo: form.dataset.tipo, ramo: ramoSel, etiqueta: nombre });
        boton.disabled = false;

        if (!ok) {
            avisar(mensaje(data, 'No se pudo añadir.'), 'error');
            campo.focus();
            return;
        }

        campo.value = '';
        guardarEnEstado(data.item);
        pintar();
        avisar(mensaje(data, 'Añadido.'), 'success');
        form.querySelector('input').focus();
    }

    // ── Eventos ───────────────────────────────────────────────────────────────
    raiz.addEventListener('click', function (e) {
        const botonRamo = e.target.closest('[data-cat-ramo]');
        if (botonRamo) {
            ramoSel  = botonRamo.dataset.catRamo;
            editando = null;
            pintar();
            return;
        }

        const boton = e.target.closest('button[data-cat]');
        if (!boton) { return; }

        const id = Number(boton.closest('.cat-item')?.dataset.id || 0);
        switch (boton.dataset.cat) {
            case 'renombrar': editando = id; pintar(); break;
            case 'cancelar':  editando = null; pintar(); break;
            case 'guardar':   renombrar(id, boton); break;
            case 'eliminar':  eliminar(id, boton); break;
        }
    });

    raiz.addEventListener('change', function (e) {
        const casilla = e.target.closest('input[data-cat="activo"]');
        if (!casilla) { return; }
        cambiarActivo(Number(casilla.closest('.cat-item').dataset.id), casilla);
    });

    raiz.addEventListener('keydown', function (e) {
        if (!e.target.classList.contains('cat-editar')) { return; }
        if (e.key === 'Enter')  { e.preventDefault(); e.target.closest('.cat-item').querySelector('[data-cat="guardar"]').click(); }
        if (e.key === 'Escape') { e.preventDefault(); editando = null; pintar(); }
    });

    raiz.addEventListener('submit', function (e) {
        const form = e.target.closest('form.cat-agregar');
        if (!form) { return; }
        e.preventDefault();
        agregar(form);
    });

    pintar();
})();
</script>
<?php endif; ?>
<?php endif; ?>
</main>
</div>

<!-- ═══ MODALES ════════════════════════════════════════════════════════════════ -->

<!-- Modal Crear Agente -->
<div class="modal-overlay" id="modalCrearAgente">
    <div class="modal">
        <div class="modal-header"><h3 class="modal-title">Nuevo Asesor</h3><button class="modal-close" data-close="modalCrearAgente">&times;</button></div>
        <div class="modal-body">
            <div class="form-row">
                <div class="form-group"><label class="form-label required">Nombre</label><input type="text" class="form-input" id="nN"></div>
                <div class="form-group"><label class="form-label required">Apellido</label><input type="text" class="form-input" id="nA"></div>
            </div>
            <div class="form-group"><label class="form-label required">Correo</label><input type="email" class="form-input" id="nC"></div>
            <div class="form-group"><label class="form-label">Teléfono</label><input type="text" class="form-input" id="nT"></div>
            <div class="form-group"><label class="form-label required">Contraseña</label><input type="password" class="form-input" id="nP" placeholder="Mínimo 10 caracteres"></div>
            <div class="form-group"><label class="form-label">Puesto</label>
                <select class="form-select" id="nR">
                    <?php foreach ($puestosAsignables as $key => $info): ?>
                    <option value="<?php echo $key; ?>"><?php echo htmlspecialchars((string) ($info['label'] ?? '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-outline" data-close="modalCrearAgente">Cancelar</button>
            <button class="btn btn-primary" data-action="adm-crearAgente">Crear</button>
        </div>
    </div>
</div>

<!-- Modal Ver Cotización -->
<div class="modal-overlay" id="modalAdminVerCot">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title"><?= icono('clipboard') ?> Detalle — <span id="adminCotFolio" style="font-family:'Courier New',monospace;color:var(--accent-color);"></span></h3>
            <button class="modal-close" data-close="modalAdminVerCot">&times;</button>
        </div>
        <div class="modal-body" id="adminCotContent" style="min-height:120px;"></div>
        <div class="modal-footer">
            <button class="btn btn-outline" data-close="modalAdminVerCot">Cerrar</button>
            <button class="btn btn-ghost" data-action="adm-verDocs"><?= icono('paperclip') ?> Ver documentos</button>
        </div>
    </div>
</div>

<!-- Modal Documentos -->
<div class="modal-overlay" id="modalAdminDocs">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title"><?= icono('paperclip') ?> Documentos — <span id="adminDocsFolio" style="font-family:'Courier New',monospace;color:var(--accent-color);"></span></h3>
            <button class="modal-close" data-close="modalAdminDocs">&times;</button>
        </div>
        <div class="modal-body" id="adminDocsContent" style="min-height:160px;"><div style="text-align:center;padding:32px;color:var(--text-muted);">Cargando...</div></div>
        <div class="modal-footer"><button class="btn btn-outline" data-close="modalAdminDocs">Cerrar</button></div>
    </div>
</div>

<!-- PARCHE: Modal Editar Agente (nombre + contraseña) -->
<div class="modal-overlay" id="modalEditarAgente">
    <div class="modal" style="max-width:480px;">
        <div class="modal-header">
            <h3 class="modal-title"><?= icono('pencil') ?> Editar agente</h3>
            <button class="modal-close" data-close="modalEditarAgente">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="editAgenteId">
            <div style="background:var(--bg-secondary);border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:13px;">
                <strong id="editAgenteRolBadge"></strong>
            </div>
            <p style="font-size:13px;color:var(--text-secondary);margin-bottom:16px;">Puedes cambiar el nombre y/o la contraseña. El correo no es editable aquí.</p>
            <div class="form-row">
                <div class="form-group"><label class="form-label required">Nombre</label><input type="text" class="form-input" id="editNombre"></div>
                <div class="form-group"><label class="form-label required">Apellido</label><input type="text" class="form-input" id="editApellido"></div>
            </div>
            <div class="form-group">
                <label class="form-label">Nueva contraseña <span style="font-size:11px;color:var(--text-muted);">(dejar en blanco para no cambiar)</span></label>
                <input type="password" class="form-input" id="editPassword" placeholder="Mínimo 8 caracteres">
            </div>
            <div class="form-group">
                <label class="form-label">Confirmar contraseña</label>
                <input type="password" class="form-input" id="editPasswordConfirm" placeholder="Repite la contraseña">
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-outline" data-close="modalEditarAgente">Cancelar</button>
            <button class="btn btn-primary" data-action="adm-guardarEdicionAgente"><?= icono('floppy') ?> Guardar</button>
        </div>
    </div>
</div>

<!-- PARCHE: Modal Historial Coordinador (solo superadmin) -->
<div class="modal-overlay" id="modalHistorialCoord">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title"><?= icono('clock-history') ?> <span>Historial del coordinador</span></h3>
            <button class="modal-close" data-close="modalHistorialCoord">&times;</button>
        </div>
        <div class="modal-body" id="historialCoordBody" style="min-height:200px;">
            <div style="text-align:center;padding:40px;color:var(--text-muted);">Cargando…</div>
        </div>
        <div class="modal-footer"><button class="btn btn-outline" data-close="modalHistorialCoord">Cerrar</button></div>
    </div>
</div>

<div class="modal-overlay" id="modalDetalleClientes">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title" id="detalleClientesTitulo">Detalle</h3>
            <button class="modal-close" data-close="modalDetalleClientes">&times;</button>
        </div>
        <div class="modal-body" id="detalleClientesBody" style="min-height:200px;max-height:60vh;overflow-y:auto;">
            <div style="text-align:center;padding:40px;color:var(--text-muted);">Cargando…</div>
        </div>
        <div class="modal-footer"><button class="btn btn-outline" data-close="modalDetalleClientes">Cerrar</button></div>
    </div>
</div>

<div class="toast-container" id="toastContainer"></div>

<?php if ($tab === 'rendimiento'): ?>
<script src="<?= asset_url('js/reportes.js') ?>" nonce="<?= $cspNonce ?>"></script>
<script nonce="<?= $cspNonce ?>">
const datosEvolucion  = <?php echo json_encode($evolucion); ?>;
const datosVehiculos  = <?php echo json_encode($vehiculos); ?>;
const datosCoberturas = <?php echo json_encode($coberturas); ?>;
document.addEventListener('DOMContentLoaded', () => { if(typeof initReportesCharts==='function') initReportesCharts(); });
</script>
<?php endif; ?>

<script nonce="<?= $cspNonce ?>">
// ── Delegación global ─────────────────────────────────────────────────────────
document.addEventListener('click', function(e) {
    const el = e.target.closest('[data-action],[data-close]');
    if (!el) return;
    if (el.dataset.close) { closeModal(el.dataset.close); return; }
    switch(el.dataset.action) {
        case 'adm-abrirCrearAgente':   openModal('modalCrearAgente'); break;
        case 'adm-crearAgente':        crearAgente(); break;
        case 'adm-toggleAgente':       delAg(+el.dataset.id, el.dataset.nombre, +el.dataset.activo); break;
        case 'adm-eliminarCot':        delCot(+el.dataset.id, el.dataset.folio); break;
        case 'adm-forzarEstado':       abrirForzarEstado(+el.dataset.id, el.dataset.folio); break;
        case 'adm-ejecutarReasignacion': ejecutarReasignacion(); break;
        case 'adm-deseleccionarTodos': deseleccionarTodos(); break;
        case 'adm-toggleCliente': {
            const id  = +el.dataset.id;
            const cb  = document.getElementById('cb_'+id);
            const row = document.getElementById('cbrow_'+id);
            if (!cb) break;
            if (e.target !== cb) cb.checked = !cb.checked;
            if (cb.checked) { seleccionados.add(id); row.style.background='var(--info-light)'; }
            else            { seleccionados.delete(id); row.style.background=''; }
            actualizarBarraReasignar();
            break;
        }
        case 'adm-verDocs':  abrirDocumentosAdmin(window._adminCotId); break;
        case 'adm-page':     window['_p_'+el.dataset.tb]?.go(+el.dataset.p); break;
        case 'adm-detalle-origen': abrirDetalleClientes('detalle_origen_clientes', {bucket: el.dataset.bucket}, tituloOrigen(el.dataset.bucket)); break;
        case 'adm-detalle-leads':  abrirDetalleClientes('detalle_leads_periodo', {periodo: el.dataset.periodo}, tituloPeriodo(el.dataset.periodo)); break;
        case 'toast-close':  el.closest('.toast')?.remove(); break;
        // PARCHE: editar agente e historial coordinador
        case 'adm-editarAgente': {
            document.getElementById('editAgenteId').value       = el.dataset.id;
            document.getElementById('editNombre').value         = el.dataset.nombre;
            document.getElementById('editApellido').value       = el.dataset.apellido;
            document.getElementById('editPassword').value       = '';
            document.getElementById('editPasswordConfirm').value= '';
            document.getElementById('editAgenteRolBadge').textContent = 'Rol: ' + el.dataset.rol;
            openModal('modalEditarAgente');
            break;
        }
        case 'adm-guardarEdicionAgente': guardarEdicionAgente(); break;
        case 'adm-verHistorialCoord': verHistorialCoord(el.dataset.id, el.dataset.nombre); break;
    }
});

// Cerrar modal al clic en overlay
document.addEventListener('click', e => {
    if (e.target.classList.contains('modal-overlay')) { e.target.classList.remove('active'); document.body.style.overflow=''; }
});

// Stop propagation en celdas de acción: solo si el click NO fue en un botón/link/select interno
// Esto permite que los data-action buttons funcionen, pero evita navegar la fila al clickear la celda
document.addEventListener('click', function(e) {
    const td = e.target.closest('td.adm-stop-prop');
    if (!td) return;
    // Si el click fue en un botón, link, select o su contenido, dejar que el delegador lo maneje
    if (e.target.closest('button,a,select,input')) return;
    // Solo si el click fue en la celda vacía, cancelar propagación al tr
    e.stopPropagation();
});

document.addEventListener('change', function(e) {
    if (e.target.id === 'selFiltroAgente')
        return void (location.href = '?tab=rendimiento' + (e.target.value ? '&agente_id='+e.target.value : ''));
    if (e.target.id === 'selFiltroActividad')
        return void (location.href = '?tab=actividad' + (e.target.value ? '&act_agente='+e.target.value : ''));
    if (e.target.classList.contains('adm-rol-select'))
        return void chgRol(+e.target.dataset.agenteId, e.target.value);
    if (e.target.id === 'flAg' || e.target.id === 'flEst') return void filtC();
    if (e.target.id === 'selectAll') return void toggleTodos(e.target.checked);
});
document.addEventListener('input', function(e) {
    if (e.target.id === 'srchA')  return void filtA();
    if (e.target.id === 'srchC')  return void filtC();
    if (e.target.id === 'srchCl') return void filtCl();
});

// ── Paginación ────────────────────────────────────────────────────────────────
function setupPag(tbId, pgId, pp=15) {
    const tb=document.getElementById(tbId); if (!tb) return;
    const pg=document.getElementById(pgId); let cp=1;
    const rows=()=>[...tb.querySelectorAll('tr')];
    const vis=()=>rows().filter(r=>r.getAttribute('data-filtered')!=='hide');
    function render(){
        const vr=vis(),total=vr.length,pages=Math.max(1,Math.ceil(total/pp));
        if(cp>pages) cp=pages;
        rows().forEach(r=>{
            if(r.getAttribute('data-filtered')==='hide'){r.style.display='none';return;}
            const i=vr.indexOf(r); r.style.display=(i>=(cp-1)*pp&&i<cp*pp)?'':'none';
        });
        if(!pg||pages<=1){if(pg)pg.innerHTML='';return;}
        let h=pagBtn('‹',cp-1,tbId,cp===1);
        for(let i=1;i<=pages;i++){
            if(i===1||i===pages||Math.abs(i-cp)<=1) h+=pagBtn(i,i,tbId,false,i===cp);
            else if(Math.abs(i-cp)===2) h+='<span class="page-btn" style="border:none;cursor:default;">…</span>';
        }
        h+=pagBtn('›',cp+1,tbId,cp===pages);
        pg.innerHTML=h;
    }
    window['_p_'+tbId]={render,go:p=>{cp=p;render();}};
    render();
}
function pagBtn(lbl,p,tb,disabled,active=false){
    return `<button class="page-btn${active?' active':''}" data-action="adm-page" data-p="${p}" data-tb="${tb}" ${disabled?'disabled':''}>${lbl}</button>`;
}
function filtA(){const tx=(document.getElementById('srchA')?.value||'').toLowerCase();let v=0;[...document.querySelectorAll('#tbA tr')].forEach(r=>{const ok=!tx||(r.dataset.n||'').includes(tx)||(r.dataset.c||'').includes(tx);r.setAttribute('data-filtered',ok?'show':'hide');if(ok)v++;});const cnt=document.getElementById('cntA');if(cnt)cnt.textContent=v;window['_p_tbA']?.go(1);}
function filtC(){const tx=(document.getElementById('srchC')?.value||'').toLowerCase();const ag=document.getElementById('flAg')?.value||'todos';const es=document.getElementById('flEst')?.value||'todos';let v=0;[...document.querySelectorAll('#tbC tr')].forEach(r=>{const ok=(!tx||(r.dataset.f||'').includes(tx)||(r.dataset.cl||'').includes(tx)||(r.dataset.co||'').includes(tx))&&(ag==='todos'||r.dataset.ag===ag)&&(es==='todos'||r.dataset.st===es);r.setAttribute('data-filtered',ok?'show':'hide');if(ok)v++;});const cnt=document.getElementById('cntC');if(cnt)cnt.textContent=v;window['_p_tbC']?.go(1);}
function filtCl(){const tx=(document.getElementById('srchCl')?.value||'').toLowerCase();document.querySelectorAll('#clientesList .cb-row').forEach(r=>r.classList.toggle('cl-hidden',!(!tx||(r.dataset.n||'').includes(tx))));if(typeof window._renderCl==='function')window._renderCl();}

// ── CRUD ──────────────────────────────────────────────────────────────────────
function chgRol(id,puesto){if(!confirm(`¿Cambiar puesto a "${puesto}"?`))return;post({accion:'cambiar_rol',agente_id:id,puesto}).then(d=>d.ok?toast('Puesto actualizado','success'):toast(d.msg,'error'));}
function delAg(id,n,activo){const accion=activo?'eliminar_agente':'reactivar_agente';if(!confirm(activo?`¿Desactivar al asesor ${n}?`:`¿Reactivar al asesor ${n}?`))return;post({accion,agente_id:id}).then(d=>{if(d.ok){toast(d.msg||'OK','success');setTimeout(()=>location.reload(),900);}else toast(d.msg,'error');});}
function crearAgente(){const n=document.getElementById('nN').value.trim(),a=document.getElementById('nA').value.trim(),c=document.getElementById('nC').value.trim(),t=document.getElementById('nT').value.trim(),p=document.getElementById('nP').value.trim(),r=document.getElementById('nR').value;if(!n||!a||!c||!p){toast('Completa los campos requeridos','error');return;}if(p.length<10){toast('Contraseña mínimo 10 caracteres','error');return;}post({accion:'crear_agente',nombre:n,apellido:a,correo:c,telefono:t,password:p,rol:r}).then(d=>{if(d.ok){toast('Asesor creado','success');closeModal('modalCrearAgente');setTimeout(()=>location.reload(),900);}else toast(d.msg,'error');});}
function delCot(id,f){if(!confirm(`¿Eliminar cotización ${f}? Esta acción no se puede deshacer.`))return;post({accion:'eliminar_cotizacion',cotizacion_id:id}).then(d=>{if(d.ok){toast('Eliminada','success');setTimeout(()=>location.reload(),900);}else toast(d.msg,'error');});}
function abrirForzarEstado(id, folio) {
    const estados = ['pendiente','en_proceso','enviada','rechazada','aceptada','pagado'];
    const emision = ['pendiente','en_proceso','emitida','rechazado'];
    const est    = prompt(`Forzar estado de cotización ${folio}\n\nEstados válidos:\n${estados.join(', ')}\n\nNuevo estado:`);
    if (!est || !estados.includes(est)) { toast('Estado inválido o cancelado','error'); return; }
    const emi = prompt(`Estado de emisión válidos:\n${emision.join(', ')}\n\nNuevo emision_estado:`);
    if (!emi || !emision.includes(emi)) { toast('Estado de emisión inválido o cancelado','error'); return; }
    post({ accion:'forzar_estado_cotizacion', cotizacion_id:id, estado:est, emision_estado:emi })
        .then(d => d.ok ? (toast('Estado forzado correctamente','success'), setTimeout(()=>location.reload(),900))
                        : toast(d.msg||'Error','error'));
}
// PARCHE: Guardar edición de agente (nombre + contraseña)
async function guardarEdicionAgente() {
    const id    = document.getElementById('editAgenteId').value;
    const nombre= document.getElementById('editNombre').value.trim();
    const apell = document.getElementById('editApellido').value.trim();
    const pw    = document.getElementById('editPassword').value;
    const pw2   = document.getElementById('editPasswordConfirm').value;
    if (!nombre || !apell) { toast('Nombre y apellido son requeridos', 'error'); return; }
    if (pw && pw !== pw2)  { toast('Las contraseñas no coinciden', 'error'); return; }
    if (pw && pw.length < 8) { toast('Contraseña mínimo 8 caracteres', 'error'); return; }
    const fd1 = new FormData(); fd1.append('accion','editar_agente_nombre'); fd1.append('agente_id',id); fd1.append('nombre',nombre); fd1.append('apellido',apell);
    const r1 = await fetch('/admin',{method:'POST',body:fd1}).then(r=>r.json());
    if (!r1.ok) { toast(r1.msg||'Error al guardar nombre','error'); return; }
    if (pw) {
        const fd2 = new FormData(); fd2.append('accion','cambiar_password_agente'); fd2.append('agente_id',id); fd2.append('password',pw);
        const r2 = await fetch('/admin',{method:'POST',body:fd2}).then(r=>r.json());
        if (!r2.ok) { toast(r2.msg||'Error al cambiar contraseña','error'); return; }
    }
    toast('Agente actualizado correctamente','success');
    closeModal('modalEditarAgente');
    setTimeout(()=>location.reload(),1000);
}

// PARCHE: Ver historial coordinador
function verHistorialCoord(id, nombre) {
    document.querySelector('#modalHistorialCoord .modal-title span').textContent = `Historial de ${nombre||'coordinador'}`;
    document.getElementById('historialCoordBody').innerHTML = '<div style="text-align:center;padding:40px;color:var(--text-muted);">Cargando…</div>';
    openModal('modalHistorialCoord');
    const fd=new FormData(); fd.append('accion','get_historial_coordinador'); fd.append('agente_id',id);
    fetch('/admin',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
        if(!d.ok){document.getElementById('historialCoordBody').innerHTML='<p style="color:var(--danger-color);text-align:center;padding:24px;">Error al cargar.</p>';return;}
        if(!d.historial.length){document.getElementById('historialCoordBody').innerHTML='<p style="color:var(--text-muted);text-align:center;padding:40px;">Sin acciones registradas.</p>';return;}
        const typeIcon={cobro:iconoSvg('credit-card'),comprobante:iconoSvg('file-earmark-text'),renovacion:iconoSvg('arrow-repeat'),nota:iconoSvg('pencil-square')};
        let html='<div style="display:flex;flex-direction:column;">';
        d.historial.forEach(h=>{
            html+=`<div style="display:flex;gap:12px;padding:10px 16px;border-bottom:1px solid var(--border-color);">
                <div style="font-size:20px;flex-shrink:0;">${typeIcon[h.tipo]||'•'}</div>
                <div style="flex:1;">
                    <div style="font-size:13px;font-weight:600;">${h.titulo}</div>
                    <div style="font-size:11px;color:var(--text-muted);margin-top:2px;">${h.cliente_nombre?h.cliente_nombre+' · ':''}${h.fecha_fmt}</div>
                    ${h.descripcion?`<div style="font-size:12px;color:var(--text-secondary);margin-top:4px;">${h.descripcion}</div>`:''}
                </div></div>`;
        });
        html+='</div>';
        document.getElementById('historialCoordBody').innerHTML=html;
    }).catch(()=>{document.getElementById('historialCoordBody').innerHTML='<p style="color:var(--danger-color);text-align:center;padding:24px;">Error de conexión.</p>';});
}

// ── Reasignación ──────────────────────────────────────────────────────────────
const seleccionados=new Set();
function toggleTodos(checked){document.querySelectorAll('#clientesList .cb-row').forEach(row=>{if(row.classList.contains('cl-hidden')||row.style.display==='none')return;const cb=row.querySelector('input[type=checkbox]');if(!cb)return;const id=+cb.value;cb.checked=checked;if(checked){seleccionados.add(id);row.style.background='var(--info-light)';}else{seleccionados.delete(id);row.style.background='';}});actualizarBarraReasignar();}
function deseleccionarTodos(){document.getElementById('selectAll').checked=false;toggleTodos(false);}
function actualizarBarraReasignar(){const bar=document.getElementById('reasignarBar');const cnt=document.getElementById('selCount');if(bar)bar.style.display=seleccionados.size>0?'flex':'none';if(cnt)cnt.textContent=seleccionados.size+' cliente'+(seleccionados.size!==1?'s':'')+' seleccionado'+(seleccionados.size!==1?'s':'');}
function ejecutarReasignacion(){const nuevoId=document.getElementById('nuevoAsesor')?.value;if(!nuevoId){toast('Selecciona el asesor destino','error');return;}if(!seleccionados.size){toast('Selecciona al menos un cliente','error');return;}const nom=document.getElementById('nuevoAsesor').options[document.getElementById('nuevoAsesor').selectedIndex].text;if(!confirm(`¿Reasignar ${seleccionados.size} cliente(s) a ${nom}?`))return;post({accion:'reasignar_clientes',cliente_ids:[...seleccionados].join(','),nuevo_asesor_id:nuevoId}).then(d=>{if(d.ok){toast(`${d.reasignados} cliente(s) reasignados`,'success');setTimeout(()=>location.reload(),1200);}else toast(d.msg,'error');});}

// ── ATC ───────────────────────────────────────────────────────────────────────
document.getElementById('btnGuardarATC')?.addEventListener('click',function(){const items=[];for(let i=1;i<=3;i++){items.push({clave:'atc_numero_'+i,valor:document.getElementById('atc_numero_'+i)?.value.trim()||'',descripcion:'Número ATC '+i});items.push({clave:'atc_nombre_'+i,valor:document.getElementById('atc_nombre_'+i)?.value.trim()||'',descripcion:'Nombre ATC '+i});}fetch('/api/config',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({items})}).then(r=>r.json()).then(d=>{if(d.ok){toast('Números ATC guardados','success');setTimeout(()=>location.reload(),900);}else toast(d.msg||'Error','error');});});

// ── Exportar ──────────────────────────────────────────────────────────────────
document.getElementById('btnExportarExcel')?.addEventListener('click',()=>exportar('excel'));
document.getElementById('btnExportarPdf')  ?.addEventListener('click',()=>exportar('pdf'));
function exportar(fmt){const mes=document.getElementById('expMes')?.value||'';const estado=document.getElementById('expEstado')?.value||'';const ag=<?php echo json_encode($filtroAgente); ?>;let url=`/exportar?formato=${fmt}&tipo=cotizaciones`;if(ag)url+=`&agente_id=${ag}`;if(estado)url+=`&estado=${estado}`;if(mes){const[y,m]=mes.split('-');const ult=new Date(+y,+m,0).getDate();url+=`&desde=${y}-${m}-01&hasta=${y}-${m}-${String(ult).padStart(2,'0')}`;}if(fmt==='pdf')window.open(url,'_blank');else location.href=url;}

// ── Sort por vencimiento ──────────────────────────────────────────────────────
document.getElementById('btnAdminSortVence')?.addEventListener('click',toggleAdminSortVence);
var _admSortActivo=false,_admOrdenOrig=null;
function toggleAdminSortVence(){const tbody=document.getElementById('tbC'),btn=document.getElementById('btnAdminSortVence');if(!tbody||!btn)return;if(!_admSortActivo){_admOrdenOrig=[...tbody.querySelectorAll('tr')].map(tr=>tr.dataset.id);const rows=[...tbody.querySelectorAll('tr')];const hoy=new Date();hoy.setHours(0,0,0,0);const conV=rows.filter(tr=>tr.dataset.vence),sinV=rows.filter(tr=>!tr.dataset.vence);conV.sort((a,b)=>new Date(a.dataset.vence)-new Date(b.dataset.vence));[...conV,...sinV].forEach(tr=>tbody.appendChild(tr));rows.forEach(tr=>{if(!tr.dataset.vence)return;const d=Math.ceil((new Date(tr.dataset.vence+'T00:00:00')-hoy)/86400000);if(d<=0){tr.style.outline='2px solid #ef4444';tr.style.outlineOffset='-2px';}else if(d<=7){tr.style.outline='2px solid #f97316';tr.style.outlineOffset='-2px';}else if(d<=30){tr.style.outline='2px solid #f59e0b';tr.style.outlineOffset='-2px';}});btn.style.cssText='background:#fef3c7;border-color:#f59e0b;color:#92400e;';btn.innerHTML='<i class="bi bi-clock-history"></i> Ordenado <span style="font-size:10px;font-weight:700;background:#f59e0b;color:#fff;padding:1px 5px;border-radius:4px;margin-left:4px;">ACTIVO</span>';_admSortActivo=true;}else{if(_admOrdenOrig)_admOrdenOrig.forEach(id=>{const tr=tbody.querySelector(`tr[data-id="${id}"]`);if(tr)tbody.appendChild(tr);});tbody.querySelectorAll('tr').forEach(tr=>{tr.style.outline='';tr.style.outlineOffset='';});btn.style.cssText='';btn.innerHTML='<i class="bi bi-clock-history" style="font-size:14px;"></i> Próximos a vencer';_admSortActivo=false;}}

// ── Post helper ───────────────────────────────────────────────────────────────
function post(data){const fd=new FormData();Object.entries(data).forEach(([k,v])=>fd.append(k,v));return fetch('/admin',{method:'POST',body:fd}).then(r=>r.json());}

// ── Doble clic en tabla cotizaciones ─────────────────────────────────────────
document.addEventListener('dblclick',e=>{
    const tr=e.target.closest('#tbC tr');if(!tr)return;
    try{const cot=JSON.parse(tr.dataset.cot||'{}');if(!cot.id)return;window._adminCotId=cot.id;
    const eBadge={pendiente:'badge-warning',enviada:'badge-info',aceptada:'badge-success',rechazada:'badge-danger',pagado:'badge-success'};
    const eLabel={pendiente:'Pendiente',enviada:'Enviada',aceptada:'Aceptada',rechazada:'Rechazada',pagado:'Pagado'};
    document.getElementById('adminCotFolio').textContent=cot.folio||'#'+cot.id;
    document.getElementById('adminCotContent').innerHTML=`<div style="display:flex;flex-direction:column;gap:12px;"><div style="background:linear-gradient(135deg,#0f2940,#1a3a5c);border-radius:10px;padding:18px 22px;color:#fff;"><div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;"><div><div style="font-size:10px;opacity:.65;text-transform:uppercase;">Folio</div><div style="font-family:'Courier New',monospace;font-size:17px;font-weight:800;">${cot.folio||'Sin folio'}</div></div><span class="badge ${eBadge[cot.estado]||'badge-neutral'}" style="font-size:12px;padding:5px 12px;">${eLabel[cot.estado]||cot.estado}</span></div><div style="margin-top:10px;font-size:13px;opacity:.85;">${iconoSvg('clipboard')} ${cot.compania} — ${cot.tipo_cobertura||''}</div></div><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;"><div style="background:var(--bg-secondary);border-radius:8px;padding:12px;"><div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;margin-bottom:3px;">Cliente</div><div style="font-weight:600;">${cot.cliente_nombre}</div></div><div style="background:var(--bg-secondary);border-radius:8px;padding:12px;"><div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;margin-bottom:3px;">Asesor</div><div style="font-weight:600;">${cot.agente_nombre}</div></div></div><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;"><div style="background:var(--bg-secondary);border-radius:8px;padding:12px;"><div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;margin-bottom:3px;">Prima</div><div style="font-size:20px;font-weight:800;color:var(--success-color);">$${parseFloat(cot.precio||0).toLocaleString('es-MX',{minimumFractionDigits:2})}</div></div><div style="background:var(--bg-secondary);border-radius:8px;padding:12px;"><div style="font-size:10px;font-weight:700;color:var(--text-muted);text-transform:uppercase;margin-bottom:3px;">Fecha</div><div style="font-weight:600;">${cot.fecha?new Date(cot.fecha+'T12:00').toLocaleDateString('es-MX',{day:'2-digit',month:'short',year:'numeric'}):'—'}</div></div></div></div>`;
    openModal('modalAdminVerCot');}catch(_){}
});
window._adminCotId=null;

function tituloOrigen(bucket){
    const mes = '<?php echo date("F Y"); ?>';
    const labels = {
        campana: 'Campaña (landing de anuncios) — ' + mes,
        formulario:   'Formularios propios (vida, autos, GMM, empresas) — ' + mes,
        manual:       'Alta manual (asesor) — ' + mes,
    };
    return labels[bucket] || ('Detalle — ' + mes);
}
function tituloPeriodo(periodo){const labels={hoy:'Hoy',ayer:'Ayer',semana:'Esta semana',semana_pasada:'Semana pasada',quincena:'Quincena actual',mes:'Este mes',mes_pasado:'Mes pasado'};return 'Leads / Clientes nuevos — ' + (labels[periodo]||periodo);}
function abrirDetalleClientes(accion, params, titulo){
    document.getElementById('detalleClientesTitulo').textContent = titulo;
    document.getElementById('detalleClientesBody').innerHTML = '<div style="text-align:center;padding:40px;color:var(--text-muted);">Cargando…</div>';
    openModal('modalDetalleClientes');
    const fd = new FormData();
    fd.append('accion', accion);
    Object.entries(params).forEach(([k,v]) => fd.append(k, v));
    fetch('/admin', {method:'POST', body:fd}).then(r=>r.json()).then(d=>{
        const body = document.getElementById('detalleClientesBody');
        if (!d.ok) { body.innerHTML = '<p style="color:var(--danger-color);text-align:center;padding:24px;">Error al cargar.</p>'; return; }
        if (!d.detalle.length) { body.innerHTML = '<p style="color:var(--text-muted);text-align:center;padding:40px;">Sin clientes en este periodo.</p>'; return; }
        // Ícono y nombre de cada ramo, del catálogo de la empresa (HTML ya escapado).
        const ramoLabels = <?php echo json_encode(array_map(
            static fn(array $r): string => icono($r['icono']) . ' ' . htmlspecialchars((string) ($r['label'] ?? '')),
            CotizacionModel::infoRamos()
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const rows = d.detalle.map(c => {
            const nombreCliente = [c.nombre, c.apellido_paterno, c.apellido_materno].filter(Boolean).join(' ');
            const agente = (c.agente_nombre || c.agente_apellido) ? `${c.agente_nombre||''} ${c.agente_apellido||''}`.trim() : '<span style="color:var(--text-muted);">Sin asesor</span>';
            const fecha = c.fecha_registro ? new Date(c.fecha_registro.replace(' ','T')).toLocaleString('es-MX',{day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'}) : '—';
            const ramo = ramoLabels[c.ramo] || (c.ramo || '—');
            return `<tr>
                <td><strong>${nombreCliente || 'Sin nombre'}</strong><div style="font-size:11px;color:var(--text-muted);">${c.correo||''} ${c.telefono?' · '+c.telefono:''}</div></td>
                <td>${agente}</td>
                <td>${ramo}</td>
                <td style="font-size:12px;">${fecha}</td>
            </tr>`;
        }).join('');
        body.innerHTML = `<p style="font-size:12px;color:var(--text-muted);margin-bottom:10px;">${d.detalle.length} cliente${d.detalle.length!==1?'s':''}</p>
            <div style="overflow-x:auto;"><table class="adt">
                <thead><tr><th>Cliente</th><th>Asesor que lo registró</th><th>Ramo</th><th>Fecha de alta</th></tr></thead>
                <tbody>${rows}</tbody>
            </table></div>`;
    }).catch(()=>{document.getElementById('detalleClientesBody').innerHTML = '<p style="color:var(--danger-color);text-align:center;padding:24px;">Error de conexión.</p>';});
}
function abrirDocumentosAdmin(cotId){if(!cotId)return;document.getElementById('adminDocsFolio').textContent='...';document.getElementById('adminDocsContent').innerHTML='<div style="text-align:center;padding:40px;color:var(--text-muted);">'+iconoSvg('hourglass-split')+' Cargando...</div>';openModal('modalAdminDocs');const fd=new FormData();fd.append('accion','get_documentos_admin');fd.append('cotizacion_id',cotId);fetch('/admin',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{if(!d.ok){document.getElementById('adminDocsContent').innerHTML='<div style="text-align:center;padding:40px;color:var(--danger-color);">Error al cargar documentos.</div>';return;}document.getElementById('adminDocsFolio').textContent=d.folio||'#'+cotId;if(!d.docs?.length){document.getElementById('adminDocsContent').innerHTML='<div style="text-align:center;padding:48px;color:var(--text-muted);"><div style="font-size:48px;margin-bottom:12px;">'+iconoSvg('inbox')+'</div><div style="font-size:15px;font-weight:600;">Sin documentos adjuntos</div></div>';return;}const cards=d.docs.map(doc=>{const bi=doc.en_idrive?'<span style="font-size:10px;background:#dcfce7;color:#16a34a;padding:2px 8px;border-radius:99px;font-weight:600;">'+iconoSvg('cloud')+' iDrive</span>':'<span style="font-size:10px;background:var(--bg-secondary);color:var(--text-muted);padding:2px 8px;border-radius:99px;">Local</span>';const th=doc.es_imagen&&doc.url_local?`<div style="height:110px;border-radius:7px;overflow:hidden;margin-bottom:10px;cursor:pointer;" data-href="${doc.url_local}"><img src="${doc.url_local}" style="width:100%;height:100%;object-fit:cover;" loading="lazy"></div>`:`<div style="height:110px;background:var(--bg-secondary);border-radius:7px;display:flex;align-items:center;justify-content:center;font-size:40px;margin-bottom:10px;">${doc.es_pdf||doc.url_local?iconoSvg('file-earmark-text'):iconoSvg('paperclip')}</div>`;const bd=doc.url_local?`<a href="${doc.url_local}" download="${doc.nombre_orig}" class="btn btn-sm btn-outline" style="flex:1;text-align:center;font-size:11px;">⬇ Descargar</a>`:`<span style="font-size:11px;color:var(--text-muted);flex:1;text-align:center;">${doc.en_idrive?'Solo en '+iconoSvg('cloud')+' iDrive':'No disponible'}</span>`;return `<div style="background:var(--bg-secondary);border-radius:10px;padding:14px;display:flex;flex-direction:column;">${th}<div style="font-size:11px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.4px;margin-bottom:3px;">${doc.tipo_label}</div><div style="font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:8px;" title="${doc.nombre_orig}">${doc.nombre_orig}</div><div style="display:flex;align-items:center;gap:8px;">${bi}${bd}</div></div>`;}).join('');document.getElementById('adminDocsContent').innerHTML=`<p style="font-size:13px;color:var(--text-secondary);margin-bottom:14px;">${d.docs.length} documento${d.docs.length!==1?'s':''}</p><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(155px,1fr));gap:14px;">${cards}</div>`;document.querySelectorAll('#adminDocsContent [data-href]').forEach(el=>el.addEventListener('click',()=>window.open(el.dataset.href,'_blank')));}).catch(()=>{document.getElementById('adminDocsContent').innerHTML='<div style="text-align:center;padding:40px;color:var(--danger-color);">Error de conexión.</div>';});}

// ── Paginación clientes del asesor (CORREGIDA) ──────────────────────────────
(function(){
    const list = document.getElementById('clientesList');
    const pg = document.getElementById('pgClientes');
    if(!list || !pg) return;
    
    const PP = 10; // Límite exacto de 10 por página
    let cp = 1;
    
    // Obtener los clientes que coinciden con el buscador
    function vis(){
        return [...list.querySelectorAll('.cb-row')].filter(r => !r.classList.contains('cl-hidden'));
    }
    
    function renderCl(){
        const v = vis();
        const tp = Math.max(1, Math.ceil(v.length / PP));
        if(cp > tp) cp = Math.max(1, tp);
        
        // Iterar sobre las filas y mostrar solo las de la página actual
        [...list.querySelectorAll('.cb-row')].forEach(r => {
            if(r.classList.contains('cl-hidden')){
                r.style.display = 'none';
                return;
            }
            const i = v.indexOf(r);
            // Usamos 'flex' porque las filas con clase .cb-row se rompen si usamos ''
            r.style.display = (i >= (cp - 1) * PP && i < cp * PP) ? 'flex' : 'none';
        });
        
        // Renderizar los botones usando la función nativa del CRM (pagBtn)
        if(tp <= 1){
            pg.innerHTML = '';
            return;
        }
        
        let h = pagBtn('‹', cp - 1, '_cl', cp === 1);
        for(let i = 1; i <= tp; i++){
            if(i === 1 || i === tp || Math.abs(i - cp) <= 1) {
                h += pagBtn(i, i, '_cl', false, i === cp);
            } else if(Math.abs(i - cp) === 2) {
                h += '<span class="page-btn" style="border:none;cursor:default;">…</span>';
            }
        }
        h += pagBtn('›', cp + 1, '_cl', cp === tp);
        pg.innerHTML = h;
    }
    
    // Conectar ESTRICTAMENTE con el sistema global 'adm-page' de tu código original
    window['_p__cl'] = {
        go: function(p) {
            cp = p;
            renderCl();
        }
    };
    
    // Conectar con el buscador para que se recalcule al teclear
    window._renderCl = renderCl;
    
    renderCl();
})();

// ── Paginación actividad ──────────────────────────────────────────────────────
(function(){const feed=document.getElementById('actFeed'),pag=document.getElementById('actPag');if(!feed||!pag)return;const items=[...feed.querySelectorAll('.act-item')],pp=10;let cp=1;const pages=()=>Math.max(1,Math.ceil(items.length/pp));function renderFeed(){const p=pages();items.forEach((el,i)=>{el.style.display=(i>=(cp-1)*pp&&i<cp*pp)?'':'none';});if(p<=1){pag.innerHTML='';return;}let h=pagBtn('‹',cp-1,'_act',cp===1);for(let i=1;i<=p;i++)h+=pagBtn(i,i,'_act',false,i===cp);h+=pagBtn('›',cp+1,'_act',cp===p);pag.innerHTML=h;}
    // Conectar ESTRICTAMENTE con el sistema global 'adm-page' (data-tb="_act" → window['_p__act'])
    window['_p__act'] = {
        go: function(p) {
            cp = Math.max(1, Math.min(p, pages()));
            renderFeed();
        }
    };
    renderFeed();
})();

// ── Inicializar paginación tablas principales ─────────────────────────────────
document.addEventListener('DOMContentLoaded',()=>{setupPag('tbA','pgA',10);setupPag('tbC','pgC',20);});

// ── Toast ─────────────────────────────────────────────────────────────────────
function toast(msg,type='success'){const c=document.getElementById('toastContainer');if(!c)return;const t=document.createElement('div');t.className=`toast ${type}`;t.innerHTML=`<div class="toast-icon">${type==='error'?'✗':'✓'}</div><div class="toast-message">${msg}</div><button class="toast-close" data-action="toast-close">&times;</button>`;c.appendChild(t);setTimeout(()=>{t.classList.add('hiding');setTimeout(()=>t.remove(),300);},5000);}
// Alias para compatibilidad con código externo que use showToast
function showToast(msg,type='success'){toast(msg,type);}
</script>
<?php if ($tab === 'emision'): ?>
<script src="<?= asset_url('js/emision.js') ?>" nonce="<?= $cspNonce ?>"></script>
<?php endif; ?>

</body>
</html>