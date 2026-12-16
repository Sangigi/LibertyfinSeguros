<?php
declare(strict_types=1);

use App\Security\SessionManager;
use App\Models\{CatalogoModel, ClientModel, CotizacionModel, CitaModel, HistorialModel};
use Database\Connection;

SessionManager::requireAuth('/login');

// Admins van al panel de administración
if (SessionManager::isAdmin()) {
    header('Location: /admin?tab=estadisticas');
    exit;
}

$agenteId  = SessionManager::getAgentId();
$agente    = SessionManager::getAgentData();
$empresaId = \App\Security\Tenant::requireId();

// ── Ramos (catálogo de la empresa) y filtro ───────────────────────────────
// El ramo es el filtro único del CRM, elegido en el menú lateral; null = todos.
$ramosActivos = (new CatalogoModel())->ramos();
$ramo         = \App\Security\FiltroRamo::desdePeticion();

$clienteModel    = new ClientModel();
$cotizacionModel = new CotizacionModel();
$citaModel       = new CitaModel();
$historialModel  = new HistorialModel();

// ── KPIs filtrados por ramo ───────────────────────────────────────────────
$estadisticas = [
    'clientes_hoy'          => $clienteModel->countHoy($agenteId),
    'clientes_semana'       => $clienteModel->countEstaSemana($agenteId),
    'cotizaciones_enviadas' => $cotizacionModel->countEnviadas($agenteId, $ramo),
    'ventas_cerradas'       => $cotizacionModel->countAceptadas($agenteId, $ramo),
    'citas_programadas'     => $citaModel->countPendientes($agenteId, $ramo),
];

$clientes_por_dia       = $clienteModel->getClientesPorDia($agenteId);
$cotizaciones_vs_ventas = $cotizacionModel->getCotizacionesVsVentasPorMes($agenteId, $ramo);
$vehiculos_cotizados    = $clienteModel->getTopVehiculos($agenteId);
$estado_clientes        = $clienteModel->getEstadoAsegurado($agenteId);
$actividad_reciente     = $historialModel->getRecentByAgenteId($agenteId);
try {
    $proximas_citas     = $citaModel->getProximasYRamo($agenteId, $ramo, 4);
} catch (\Throwable $e) {
    error_log('[dashboard] próximas citas: ' . $e->getMessage());
    $proximas_citas     = [];
}

// ── Números ATC ───────────────────────────────────────────────────────────
$atc_numeros = [];
$db          = Connection::getConnection();
$stmtAtc     = $db->prepare("SELECT clave, valor FROM configuracion WHERE clave LIKE 'atc_%' AND empresa_id = ? ORDER BY clave");
if ($stmtAtc && $stmtAtc->execute([$empresaId])) {
    $atc_raw = array_column($stmtAtc->fetchAll(), 'valor', 'clave');
    for ($i = 1; $i <= 3; $i++) {
        $num = $atc_raw["atc_numero_{$i}"] ?? '';
        $nom = $atc_raw["atc_nombre_{$i}"] ?? '';
        if ($num) $atc_numeros[] = ['numero' => $num, 'nombre' => $nom];
    }
}

// ── Config ramos ──────────────────────────────────────────────────────────
// Qué ramos se muestran y su nombre salen del catálogo; aquí solo queda la
// presentación de cada clave fija (descripción y colores).
$estiloRamo = [
    'autos'          => ['desc' => 'Seguro vehicular',     'color' => '#0ea5e9', 'color_light' => '#e0f2fe'],
    'vida'           => ['desc' => 'Seguro de vida',       'color' => '#10b981', 'color_light' => '#d1fae5'],
    'gastos_medicos' => ['desc' => 'Cobertura médica',     'color' => '#8b5cf6', 'color_light' => '#ede9fe'],
    'empresas'       => ['desc' => 'Seguros corporativos', 'color' => '#f59e0b', 'color_light' => '#fef3c7'],
];
$ramos_info = [];
foreach ($ramosActivos as $clave => $etiqueta) {
    $ramos_info[$clave] = ['icon' => CatalogoModel::ICONOS_RAMO[$clave] ?? 'clipboard', 'nombre' => $etiqueta]
        + ($estiloRamo[$clave] ?? ['desc' => '', 'color' => '#64748b', 'color_light' => '#f1f5f9']);
}
// Sin filtro, el banner habla de todos los ramos (los KPIs no están filtrados).
$ramo_actual = $ramo !== null
    ? $ramos_info[$ramo]
    : ['icon' => 'bar-chart', 'nombre' => 'Todos los ramos', 'desc' => '', 'color' => '#0284c7', 'color_light' => '#e0f2fe'];

// Los atajos del banner llevan el ramo filtrado a la pantalla de destino.
$qRamo = $ramo !== null ? '?' . http_build_query(['ramo' => $ramo]) : '';

// JSON para charts
$clientesPorDiaJSON       = json_encode($clientes_por_dia);
// MySQL da los meses en inglés (%b): se pasan a español para la gráfica.
$mesesCortos = ['Jan' => 'Ene', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Abr', 'May' => 'May', 'Jun' => 'Jun',
                'Jul' => 'Jul', 'Aug' => 'Ago', 'Sep' => 'Sep', 'Oct' => 'Oct', 'Nov' => 'Nov', 'Dec' => 'Dic'];
$cotizaciones_vs_ventas = array_map(static function ($f) use ($mesesCortos) {
    if (is_array($f) && isset($f['mes'])) $f['mes'] = $mesesCortos[$f['mes']] ?? $f['mes'];
    return $f;
}, (array) $cotizaciones_vs_ventas);
$cotizacionesVsVentasJSON = json_encode($cotizaciones_vs_ventas);
$vehiculosJSON            = json_encode($vehiculos_cotizados);
$estadoClientesJSON       = json_encode($estado_clientes);

// Saludo y fecha en español (date() da los nombres en inglés).
$hora    = (int) date('G');
$saludo  = $hora < 12 ? 'Buenos días' : ($hora < 19 ? 'Buenas tardes' : 'Buenas noches');
$diasEs  = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
$mesesEs = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$hoyTexto = ucfirst($diasEs[(int) date('w')]) . ' ' . date('j') . ' de ' . $mesesEs[(int) date('n') - 1];
$fechaCorta = static function (string $fecha) use ($mesesEs): string {
    $t = strtotime($fecha);
    if ($t === false) return $fecha;
    if (date('Y-m-d', $t) === date('Y-m-d')) return 'Hoy';
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('+1 day'))) return 'Mañana';
    return date('j', $t) . ' ' . mb_substr($mesesEs[(int) date('n', $t) - 1], 0, 3);
};
$tiposCita = ['llamada' => 'Llamada', 'visita' => 'Visita', 'reunion' => 'Reunión', 'videollamada' => 'Videollamada', 'seguimiento' => 'Seguimiento'];

$pageTitle = 'Dashboard';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <?php require __DIR__ . '/../partials/_head.php'; ?>
    <style>
        .dash-head{display:flex;flex-wrap:wrap;align-items:flex-end;gap:16px;margin-bottom:22px;}
        .dash-head-txt{flex:1 1 260px;}
        .dash-fecha{margin:0 0 4px;font-size:12.5px;color:var(--text-muted);}
        .dash-saludo{margin:0;font-size:26px;font-weight:700;letter-spacing:-.3px;line-height:1.2;}
        .dash-head .btn{height:42px;display:inline-flex;align-items:center;gap:8px;padding:0 18px;}
        .stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px;margin-bottom:22px;}
        .stat-card-label{margin:0 0 6px;}
        .dash-fila{display:grid;grid-template-columns:2fr 1fr;gap:14px;margin-bottom:22px;}
        .dash-fila.mitades{grid-template-columns:1fr 1fr;}
        .dash-fila > .card{margin:0;min-width:0;}
        .chart-container{height:280px;position:relative;}
        .card-header{display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .card-enlace{font-size:12.5px;color:var(--text-secondary);text-decoration:underline;text-underline-offset:2px;}
        .card-enlace:hover{color:var(--text-primary);}
        .agenda-item{display:flex;align-items:center;gap:14px;padding:12px 0;border-bottom:1px solid rgba(17,17,16,.07);}
        .agenda-item:last-child{border-bottom:0;padding-bottom:2px;}
        .agenda-hora{width:64px;flex-shrink:0;text-align:center;padding:6px 0;border-radius:8px;background:var(--bg-body);line-height:1.2;}
        .agenda-hora b{display:block;font-size:13px;}
        .agenda-hora span{display:block;font-size:11px;color:var(--text-muted);}
        .agenda-txt{flex:1;min-width:0;}
        .agenda-nombre{display:block;font-size:14px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .agenda-sub{display:block;font-size:12.5px;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .agenda-ramo{font-size:11.5px;padding:4px 9px;border-radius:999px;border:1px solid rgba(17,17,16,.16);color:#3d3c39;white-space:nowrap;}
        .vacio{text-align:center;padding:24px 0;color:var(--text-muted);font-size:13px;}
        .timeline{display:flex;flex-direction:column;}
        .timeline-item{display:flex;gap:12px;padding:11px 0;border-bottom:1px solid rgba(17,17,16,.07);}
        .timeline-item:last-child{border-bottom:none;padding-bottom:2px;}
        .timeline-marker{width:30px;height:30px;border-radius:50%;background:var(--bg-body);display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;color:#3d3c39;}
        .timeline-content{flex:1;min-width:0;}
        .timeline-title{font-size:13.5px;}
        .timeline-meta{font-size:12px;color:var(--text-muted);margin-top:2px;display:flex;flex-wrap:wrap;gap:6px;}
        .atc-lista{display:flex;gap:12px;flex-wrap:wrap;}
        .atc{display:flex;align-items:center;gap:10px;padding:12px 16px;background:var(--bg-body);border-radius:10px;text-decoration:none;color:var(--text-primary);flex:1;min-width:180px;}
        .atc-num{font-weight:700;font-size:14px;}
        .atc-nom{font-size:12px;color:var(--text-muted);}
        @media(max-width:1024px){.dash-fila,.dash-fila.mitades{grid-template-columns:1fr;}}
        @media(max-width:600px){.stats-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;}.dash-saludo{font-size:23px;}.dash-head .btn{display:none;}}
    </style>
</head>
<body>
<div class="crm-wrapper">
    <?php require __DIR__ . '/../partials/_navbar.php'; ?>
    <main class="main-content">
        <header class="dash-head">
            <div class="dash-head-txt">
                <p class="dash-fecha"><?= e($hoyTexto) ?> · <?= e($ramo_actual['nombre']) ?></p>
                <h1 class="dash-saludo"><?= e($saludo . ', ' . ($agente['nombre'] ?? '')) ?></h1>
            </div>
            <a href="/crear-cotizacion<?= e($qRamo) ?>" class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i>Nueva cotización</a>
        </header>

        <!-- Indicadores -->
        <section class="stats-grid" aria-label="Indicadores">
            <?php $kpis = [
                ['val' => $estadisticas['clientes_hoy'],          'lbl' => 'Clientes hoy'],
                ['val' => $estadisticas['clientes_semana'],       'lbl' => 'Clientes esta semana'],
                ['val' => $estadisticas['cotizaciones_enviadas'], 'lbl' => 'Cotizaciones enviadas'],
                ['val' => $estadisticas['ventas_cerradas'],       'lbl' => 'Ventas cerradas', 'cls' => 'destacada'],
                ['val' => $estadisticas['citas_programadas'],     'lbl' => 'Citas programadas'],
            ];
            foreach ($kpis as $kpi): ?>
            <div class="stat-card <?= $kpi['cls'] ?? '' ?>">
                <p class="stat-card-label"><?= e($kpi['lbl']) ?></p>
                <p class="stat-card-value" style="margin:0;"><?= (int) $kpi['val'] ?></p>
            </div>
            <?php endforeach; ?>
        </section>

        <!-- Gráficas -->
        <div class="dash-fila">
            <section class="card">
                <div class="card-header"><h2 class="card-title">Cotizaciones vs ventas</h2></div>
                <div class="card-body"><div class="chart-container"><canvas id="chartCotizacionesVentas" role="img" aria-label="Cotizaciones y ventas por mes"></canvas></div></div>
            </section>
            <section class="card">
                <div class="card-header"><h2 class="card-title">Estado de clientes</h2></div>
                <div class="card-body"><div class="chart-container"><canvas id="chartEstadoClientes" role="img" aria-label="Clientes asegurados y sin seguro"></canvas></div></div>
            </section>
        </div>

        <!-- Próximas citas y actividad -->
        <div class="dash-fila mitades">
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Próximas citas</h2>
                    <a href="/citas" class="card-enlace">Ver citas</a>
                </div>
                <div class="card-body" style="padding-top:8px !important;">
                    <?php if ($proximas_citas === []): ?>
                    <div class="vacio">No tienes citas programadas.</div>
                    <?php else: foreach ($proximas_citas as $c): ?>
                    <a class="agenda-item" href="/cliente/<?= (int) $c['cliente_id'] ?>" style="color:inherit;text-decoration:none;">
                        <span class="agenda-hora"><b><?= e(substr((string) $c['hora'], 0, 5)) ?></b><span><?= e($fechaCorta((string) $c['fecha'])) ?></span></span>
                        <span class="agenda-txt">
                            <span class="agenda-nombre"><?= e(trim((string) ($c['cliente_nombre'] ?? ''))) ?></span>
                            <span class="agenda-sub"><?= e($tiposCita[$c['tipo'] ?? ''] ?? ucfirst((string) ($c['tipo'] ?? 'Cita'))) ?><?= !empty($c['comentarios']) ? ' · ' . e(mb_strimwidth((string) $c['comentarios'], 0, 60, '…')) : '' ?></span>
                        </span>
                        <?php if (!empty($c['ramo']) && isset($ramos_info[$c['ramo']])): ?>
                        <span class="agenda-ramo"><?= e($ramos_info[$c['ramo']]['nombre']) ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; endif; ?>
                </div>
            </section>

            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Actividad reciente</h2>
                    <a href="/reportes" class="card-enlace">Ver reportes</a>
                </div>
                <div class="card-body" style="padding-top:8px !important;">
                    <?php if (empty($actividad_reciente)): ?>
                    <div class="vacio">Sin actividad registrada aún.</div>
                    <?php else:
                    $iconos = ['registro'=>'person','cotizacion'=>'clipboard','venta'=>'check-circle-fill','cita'=>'calendar-event','llamada'=>'telephone','nota'=>'pencil-square','cambio_estado'=>'arrow-repeat'];
                    ?>
                    <div class="timeline">
                        <?php foreach (array_slice($actividad_reciente, 0, 6) as $act): ?>
                        <div class="timeline-item">
                            <div class="timeline-marker"><?php echo isset($iconos[$act['tipo']]) ? icono($iconos[$act['tipo']]) : '•'; ?></div>
                            <div class="timeline-content">
                                <div class="timeline-title"><?php echo htmlspecialchars((string) $act['actividad_desc']); ?></div>
                                <div class="timeline-meta">
                                    <span><?php echo date('d/m/Y H:i', strtotime((string) $act['fecha'])); ?></span>
                                    <?php if (!empty($act['cliente_nombre'])): ?>
                                    <span>· <?php echo htmlspecialchars((string) $act['cliente_nombre']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <!-- Más gráficas -->
        <div class="dash-fila mitades">
            <section class="card">
                <div class="card-header"><h2 class="card-title">Clientes por día</h2></div>
                <div class="card-body"><div class="chart-container"><canvas id="chartClientesDia" role="img" aria-label="Clientes registrados por día"></canvas></div></div>
            </section>
            <section class="card">
                <div class="card-header"><h2 class="card-title">Vehículos más cotizados</h2></div>
                <div class="card-body"><div class="chart-container"><canvas id="chartVehiculos" role="img" aria-label="Vehículos más cotizados"></canvas></div></div>
            </section>
        </div>

        <!-- Números de atención de la agencia -->
        <?php if (!empty($atc_numeros)): ?>
        <section class="card">
            <div class="card-header">
                <h2 class="card-title">Números de la agencia</h2>
                <span style="font-size:12px;color:var(--text-muted);">Atención al cliente</span>
            </div>
            <div class="card-body">
                <div class="atc-lista">
                    <?php foreach ($atc_numeros as $atc): ?>
                    <a class="atc" href="tel:<?php echo preg_replace('/\D/','',$atc['numero']); ?>">
                        <span style="font-size:20px;"><?= icono('telephone') ?></span>
                        <span>
                            <span class="atc-num" style="display:block;"><?php echo htmlspecialchars((string) ($atc['numero'] ?? '')); ?></span>
                            <span class="atc-nom" style="display:block;"><?php echo htmlspecialchars((string) ($atc['nombre'] ?? '')); ?></span>
                        </span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </main>
</div>

<script src="<?= asset_url('js/dashboard.js') ?>"></script>
<script nonce="<?= SessionManager::nonce() ?>">
const datosClientesPorDia     = <?php echo $clientesPorDiaJSON; ?>;
const datosCotizacionesVentas = <?php echo $cotizacionesVsVentasJSON; ?>;
const datosVehiculosCotizados = <?php echo $vehiculosJSON; ?>;
const datosEstadoClientes     = <?php echo $estadoClientesJSON; ?>;
const ramoActivo              = <?php echo json_encode((string) $ramo); ?>;
const ramoColor               = <?php echo json_encode($ramo_actual['color']); ?>;
document.addEventListener('DOMContentLoaded', function() {
    if (typeof initDashboardCharts === 'function') initDashboardCharts();
});
</script>

<script src="<?= asset_url('js/crm-events.js') ?>" nonce="<?= SessionManager::nonce() ?>"></script>
<script src="<?= asset_url('js/modales.js') ?>"    nonce="<?= SessionManager::nonce() ?>"></script>
</body>
</html>