<?php
/**
 * Partial: _navbar.php — Sidebar del CRM
 * Requiere que $cspNonce esté definido (lo define _head.php).
 */

use App\Security\SessionManager;
use App\Models\NotificacionModel;
use App\Models\AgentModel;

$_agente      = SessionManager::getAgentData();
$_agenteNombre= trim(($_agente['nombre'] ?? '') . ' ' . ($_agente['apellido'] ?? ''));
$_agenteRol   = $_agente['rol'] ?? 'asesor';
$_iniciales   = strtoupper(
    substr($_agente['nombre'] ?? 'U', 0, 1) .
    substr($_agente['apellido'] ?? '', 0, 1)
);

$_uri = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
$_queryString = $_SERVER['QUERY_STRING'] ?? '';
parse_str($_queryString, $_queryParams);
$_currentTab = $_queryParams['tab'] ?? '';

function _navActive(string $path, string $uri): string {
    return $uri === $path ? 'active' : '';
}
function _navTabActive(string $tab, string $currentTab): string {
    return $currentTab === $tab ? 'active' : '';
}

$_sidebarNotifCount = 0;
// Notificaciones para quienes atienden leads (y superadmin en modo asesor)
if (in_array($_agenteRol, ['asesor', 'agente', 'superadmin'], true)) {   // 'agente' también recibe leads
    try {
        $_sidebarNotifCount = (new NotificacionModel())->contarNoLeidas((int) SessionManager::getAgentId());
    } catch (\Throwable $e) {
        $_sidebarNotifCount = 0;
    }
}

$_isCoord     = in_array($_agenteRol, ['coordinador', 'administrador'], true);
$_isAsesor    = $_agenteRol === 'asesor';

// El propietario no pertenece a ninguna empresa. Dentro de una que eligió
// en Empresas ve el mismo menú que su administrador; fuera, solo el de
// plataforma.
$_propietarioEnEmpresa = $_agenteRol === 'propietario' && \App\Security\Tenant::hayContexto();
$_isSuperadmin = $_agenteRol === 'superadmin' || $_propietarioEnEmpresa;

$_empresaVista = null;
if ($_propietarioEnEmpresa) {
    try {
        $_empresaVista = (new \App\Models\EmpresaModel())->find((int) \App\Security\Tenant::id());
    } catch (\Throwable $e) {
        $_empresaVista = null;
    }
}

$_inicio = match (true) {
    $_agenteRol === 'propietario' && !$_propietarioEnEmpresa => '/plataforma',
    $_isCoord || $_isSuperadmin                               => '/admin?tab=resumen',
    default                                                    => '/dashboard',
};

// Tabs de admin disponibles por rol
$_adminTabs = [
    'resumen'       => ['bi-grid-1x2-fill',  'Resumen'],
    'rendimiento'   => ['bi-bar-chart-fill',  'Rendimiento'],
    'pipeline'      => ['bi-arrow-repeat',    'Pipeline'],
    'actividad'     => ['bi-lightning-fill',  'Actividad'],
    'asesores'      => ['bi-people-fill',     'Asesores'],
    'polizas'       => ['bi bi-archive','Pólizas'],
    'emision'       => ['bi-file-earmark-check-fill', 'Emisión'],
    'renovaciones'  => ['bi-arrow-clockwise', 'Renovaciones'],
];
// Estado del plan de la agencia (prueba, pagado, vencido) para el aviso del menú.
$_plan = null;
$_planEmpresa = \App\Security\Tenant::hayContexto() ? \App\Security\Tenant::id() : SessionManager::getEmpresaId();
if ($_planEmpresa) {
    try {
        $_plan = \App\Services\Suscripcion::deEmpresa((int) $_planEmpresa)['suscripcion'] ?? null;
    } catch (\Throwable $e) {
        $_plan = null;   // migración 011 pendiente: sin aviso
    }
}
$_planPagar = \App\Support\Landing::url('acceso/seguros/?ir=pagar');

// Nombre de la agencia para el pie del menú ("Asesor · Agencia Histórica").
$_agenciaNombre = '';
if ($_empresaVista !== null) {
    $_agenciaNombre = (string) ($_empresaVista['nombre'] ?? '');
} elseif ($_planEmpresa) {
    try {
        $_agenciaNombre = (string) ((new \App\Models\EmpresaModel())->find((int) $_planEmpresa, ['nombre'])['nombre'] ?? '');
    } catch (\Throwable $e) {
        $_agenciaNombre = '';
    }
}

// Celular: barra de abajo con las secciones de cada rol (la última abre el menú).
$_navAbajo = match (true) {
    $_isAsesor => [
        ['/dashboard',  'bi-grid-1x2',          'Inicio'],
        ['/clientes',   'bi-people',            'Clientes'],
        ['/crear-cotizacion', 'bi-plus-lg',     'Nueva cotización', true],
        ['/citas',      'bi-calendar2-check',   'Citas'],
    ],
    $_agenteRol === 'propietario' && !$_propietarioEnEmpresa => [
        ['/plataforma',          'bi-graph-up-arrow', 'Ventas'],
        ['/plataforma/empresas', 'bi-building',       'Empresas'],
    ],
    default => [
        ['/admin?tab=resumen',      'bi-grid-1x2',        'Resumen'],
        ['/clientes',               'bi-people',          'Clientes'],
        ['/admin?tab=polizas',      'bi-archive',         'Pólizas'],
        ['/admin?tab=renovaciones', 'bi-arrow-clockwise', 'Renovar'],
    ],
};
$_navAbajoActivo = static function (string $href) use ($_uri, $_currentTab): bool {
    $ruta = strtok($href, '?');
    parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
    return $ruta === $_uri && (!isset($q['tab']) || $q['tab'] === $_currentTab);
};

$_adminTabsSA = array_merge($_adminTabs, [
    'cotizaciones'  => ['bi-file-earmark-text-fill', 'Cotizaciones'],
    'configuracion' => ['bi-gear-fill',              'Configuración'],
]);
?>
<style nonce="<?= $cspNonce ?? '' ?>">
/* ── Menú lateral (diseño B: negro, la página activa en crema) ─────────── */
.crm-sidebar {
    width: 248px;
    height: 100vh;
    background: #111110;
    display: flex;
    flex-direction: column;
    position: fixed;
    top: 0;
    left: 0;
    z-index: 100;
    transition: transform .25s ease;
    overflow: hidden;
}
.crm-sidebar + .main-content,
.crm-sidebar ~ .main-content {
    margin-left: 248px;
}

/* Marca: LIBERTYFIN SEGUROS, como en el login */
.sidebar-logo-wrap {
    padding: 24px 22px 18px;
    display: flex;
    align-items: baseline;
    gap: 7px;
    text-decoration: none;
    flex-shrink: 0;
    line-height: 1;
}
.sidebar-marca-a { font-size: 13px; letter-spacing: .14em; color: rgba(255,255,255,.62); }
.sidebar-marca-b { font-size: 14px; font-weight: 700; letter-spacing: .14em; color: #fff; }

/* Enlaces */
.sidebar-nav {
    flex: 1;
    min-height: 0;
    padding: 4px 14px 14px;
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-color: rgba(255,255,255,.15) transparent;
}
.sidebar-nav::-webkit-scrollbar { width: 4px; }
.sidebar-nav::-webkit-scrollbar-thumb { background: rgba(255,255,255,.15); border-radius: 4px; }

.sidebar-ramos { display: flex; flex-wrap: wrap; gap: 6px; padding: 0 8px 10px; }
.sidebar-ramo {
    font-size: 12px; padding: 5px 10px; border-radius: 999px; text-decoration: none;
    color: rgba(255,255,255,.8); background: rgba(255,255,255,.08);
    transition: background .15s, color .15s;
}
.sidebar-ramo:hover { color: #fff; background: rgba(255,255,255,.14); }
.sidebar-ramo.active { background: #f5f4f1; color: #111110; font-weight: 700; }

.sidebar-section-label {
    padding: 14px 8px 6px;
}
.sidebar-link {
    display: flex;
    align-items: center;
    gap: 11px;
    min-height: 40px;
    padding: 0 10px;
    border-radius: 9px;
    font-size: 13.5px;
    text-decoration: none;
    margin-bottom: 2px;
    position: relative;
}
.sidebar-link i {
    font-size: 17px;
    width: 20px;
    text-align: center;
    flex-shrink: 0;
}
.sidebar-link .nav-badge {
    margin-left: auto;
    min-width: 20px;
    height: 20px;
    padding: 0 6px;
    box-sizing: border-box;
    border-radius: 999px;
    background: #f5f4f1;
    color: #111110;
    font-size: 11px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.sidebar-link.active .nav-badge { background: #111110; color: #f5f4f1; }
button.sidebar-link {
    width: 100%;
    border: none;
    background: transparent;
    font: inherit;
    cursor: pointer;
    text-align: left;
}

/* Aviso del plan */
.sidebar-plan {
    margin: 0 14px 12px;
    padding: 12px;
    border-radius: 11px;
    font-size: 12px;
    line-height: 1.45;
    color: rgba(255,255,255,.72);
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.12);
    flex-shrink: 0;
}
.sidebar-plan strong { display: block; color: #fff; font-size: 12.5px; margin-bottom: 2px; }
.sidebar-plan a {
    display: flex; align-items: center; justify-content: center;
    height: 34px; margin-top: 10px; border-radius: 8px;
    background: #f5f4f1; color: #111110; font-size: 12.5px; font-weight: 700; text-decoration: none;
}
.sidebar-plan a:hover { background: #fff; }
.sidebar-plan.vencida { background: rgba(192,69,59,.22); border-color: rgba(192,69,59,.45); }
.sidebar-plan.pronto  { background: rgba(201,138,18,.18); border-color: rgba(201,138,18,.42); }

/* Usuario y salir */
.sidebar-footer {
    padding: 6px 14px 16px;
    flex-shrink: 0;
}
.sidebar-user,
.sidebar-user:hover {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 4px 0 0 6px;
    background: none;
    border-radius: 0;
    cursor: default;
}
.sidebar-user-avatar {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12.5px;
    flex-shrink: 0;
}
.sidebar-user-info { min-width: 0; flex: 1; }
.sidebar-user-name {
    font-size: 13px;
    font-weight: 700;
    color: #fff;
    line-height: 1.25;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.sidebar-user-role {
    font-size: 11.5px;
    color: rgba(255,255,255,.66);
    line-height: 1.3;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}
.sidebar-logout {
    width: 36px;
    height: 36px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 0;
    border-radius: 8px;
    background: none;
    color: rgba(255,255,255,.72);
    font-size: 17px;
    cursor: pointer;
    transition: background .15s, color .15s;
}
.sidebar-logout:hover { background: rgba(255,255,255,.08); color: #fff; }

/* Avisos (notificaciones) */
.crm-notif-panel {
    margin: 0 0 10px;
    border-radius: 10px;
    background: rgba(255,255,255,.05);
    border: 1px solid rgba(255,255,255,.12);
    max-height: 340px;
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-color: rgba(255,255,255,.2) transparent;
}
.crm-notif-panel::-webkit-scrollbar { width: 4px; }
.crm-notif-panel::-webkit-scrollbar-thumb { background: rgba(255,255,255,.2); border-radius: 4px; }
.crm-notif-panel .notif-item { font-size: 12px; color: rgba(255,255,255,.88); padding: 8px 6px; border-bottom: 1px solid rgba(255,255,255,.06); cursor: pointer; text-align: left; width: 100%; background: none; border-left: none; border-right: none; border-top: none; }
.crm-notif-panel .notif-item:last-child { border-bottom: none !important; }
.crm-notif-panel .notif-item:hover { background: rgba(255,255,255,.06) !important; }
.crm-notif-panel .notif-item.is-unread { font-weight: 700; }
.crm-notif-panel .notif-item.is-unread:hover { background: rgba(255,255,255,.09) !important; }
.crm-notif-panel .notif-meta { font-size: 10.5px; color: rgba(255,255,255,.58); margin-top: 4px; }
.crm-notif-actions { display: flex; gap: 6px; padding: 10px 10px 6px; flex-wrap: wrap; border-bottom: 1px solid rgba(255,255,255,.06); }
.crm-notif-actions button { font-size: 11px; padding: 4px 9px; border-radius: 6px; border: 1px solid rgba(255,255,255,.15); background: rgba(255,255,255,.07); color: rgba(255,255,255,.8); cursor: pointer; font-weight: 600; transition: background .15s, color .15s; }
.crm-notif-actions button:hover { background: rgba(255,255,255,.13); color: #fff; }

/* Etiqueta de rol junto a la sección */
.sidebar-rol-badge {
    display: inline-block;
    font-size: 9.5px;
    font-weight: 700;
    letter-spacing: .5px;
    padding: 2px 7px;
    border-radius: 99px;
    margin-left: 6px;
    vertical-align: middle;
    background: rgba(255,255,255,.12);
    color: #fff;
}

/* Contenido */
.crm-wrapper {
    display: flex;
    min-height: 100vh;
}
.crm-wrapper .main-content {
    flex: 1;
    margin-left: 248px;
    min-width: 0;
    padding: 28px 32px 40px;
    background: var(--bg-body, #f5f4f1);
}

/* ── Celular: barra de arriba y barra de abajo ─────────────────────────── */
.crm-topbar,
.crm-bottomnav,
.sidebar-overlay { display: none; }

.crm-topbar {
    position: fixed;
    top: 0; left: 0; right: 0;
    z-index: 90;
    height: 56px;
    padding: 0 6px;
    align-items: center;
    gap: 4px;
    background: #111110;
}
.crm-topbar .sidebar-toggle,
.crm-topbar-btn {
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: 10px;
    background: none;
    color: #fff;
    font-size: 22px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    text-decoration: none;
}
.crm-topbar-marca {
    flex: 1;
    display: flex;
    align-items: baseline;
    justify-content: center;
    gap: 6px;
    line-height: 1;
    text-decoration: none;
}
.crm-bottomnav {
    position: fixed;
    left: 0; right: 0; bottom: 0;
    z-index: 90;
    padding: 6px 8px calc(8px + env(safe-area-inset-bottom));
    background: #fff;
    border-top: 1px solid rgba(17,17,16,.08);
    grid-template-columns: repeat(5, minmax(0, 1fr));
    align-items: center;
}
.crm-bottomnav a,
.crm-bottomnav button {
    min-height: 52px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 3px;
    border: 0;
    background: none;
    font: inherit;
    font-size: 11.5px;
    color: #6b6a65;
    text-decoration: none;
    cursor: pointer;
}
.crm-bottomnav i { font-size: 20px; }
.crm-bottomnav .activo { color: #111110; font-weight: 700; }
.crm-bottomnav .crm-bottomnav-mas {
    justify-self: center;
    width: 52px;
    min-height: 52px;
    height: 52px;
    border-radius: 16px;
    background: #111110;
    color: #f5f4f1;
}
.crm-bottomnav .crm-bottomnav-mas i { font-size: 22px; }

@media (max-width: 1024px) {
    .crm-sidebar { transform: translateX(-100%); z-index: 120; }
    .crm-sidebar.open { transform: translateX(0); }
    .crm-topbar { display: flex; }
    .crm-bottomnav { display: grid; }
    .sidebar-overlay { position: fixed; inset: 0; background: rgba(17,17,16,.45); z-index: 110; }
    .sidebar-overlay.open { display: block; }
    .crm-wrapper .main-content { margin-left: 0; padding: 76px 16px 104px; }
}
</style>

<!-- Overlay mobile -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Celular: barra de arriba con el menú y la marca -->
<header class="crm-topbar">
    <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Abrir menú" aria-controls="crmSidebar" aria-expanded="false">
        <i class="bi bi-list"></i>
    </button>
    <a href="<?= $_inicio ?>" class="crm-topbar-marca" aria-label="Libertyfin Seguros · Inicio">
        <span class="sidebar-marca-a">LIBERTYFIN</span><span class="sidebar-marca-b">SEGUROS</span>
    </a>
    <span class="crm-topbar-btn" aria-hidden="true"></span>
</header>

<aside class="crm-sidebar" id="crmSidebar" role="navigation" aria-label="Menú del CRM">

    <!-- Marca, como en el login -->
    <a href="<?= $_inicio ?>" class="sidebar-logo-wrap" aria-label="Libertyfin Seguros · Inicio">
        <span class="sidebar-marca-a">LIBERTYFIN</span>
        <span class="sidebar-marca-b">SEGUROS</span>
    </a>

    <nav class="sidebar-nav">

        <?php
        // Filtro de ramo único: se elige aquí y lo aplican Clientes,
        // Cotizaciones, Citas, Dashboard y Reportes. Solo aparece en esas
        // páginas: en el panel de administración o en Equipo no filtraría nada.
        $_paginasConRamo = ['/dashboard', '/clientes', '/cotizaciones', '/citas', '/reportes', '/crear-cotizacion'];
        $_ramosFiltro = in_array($_uri, $_paginasConRamo, true) ? \App\Security\FiltroRamo::activos() : [];
        $_ramoFiltro  = \App\Security\FiltroRamo::actual();
        $_volverA     = $_SERVER['REQUEST_URI'] ?? '/dashboard';
        $_urlRamo     = static fn(string $r): string =>
            '/set-ramo?' . http_build_query(['ramo' => $r, 'redirect' => $_volverA]);
        ?>
        <?php if (count($_ramosFiltro) > 1): ?>
        <div class="sidebar-section-label">Ramo</div>
        <div class="sidebar-ramos">
            <a href="<?= htmlspecialchars($_urlRamo('todos')) ?>"
               class="sidebar-ramo <?= $_ramoFiltro === null ? 'active' : '' ?>">Todos</a>
            <?php foreach ($_ramosFiltro as $_rk => $_rl): ?>
            <a href="<?= htmlspecialchars($_urlRamo($_rk)) ?>"
               class="sidebar-ramo <?= $_ramoFiltro === $_rk ? 'active' : '' ?>"><?= htmlspecialchars($_rl) ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($_isAsesor): ?>
        <!-- ══════════════════════════════════════════════
             MENÚ ASESOR
        ══════════════════════════════════════════════ -->
        <div class="sidebar-section-label">Principal</div>

        <a href="/dashboard" class="sidebar-link <?php echo _navActive('/dashboard', $_uri); ?>">
            <i class="bi bi-grid-1x2-fill"></i>
            Dashboard
        </a>
        <a href="/clientes" class="sidebar-link <?php echo _navActive('/clientes', $_uri); ?>">
            <i class="bi bi-people-fill"></i>
            Clientes
        </a>
        <a href="/cotizaciones" class="sidebar-link <?php echo _navActive('/cotizaciones', $_uri); ?>">
            <i class="bi bi-file-earmark-text-fill"></i>
            Cotizaciones
        </a>
        <a href="/citas" class="sidebar-link <?php echo _navActive('/citas', $_uri); ?>">
            <i class="bi bi-calendar2-check-fill"></i>
            Citas
        </a>
        <a href="/reportes" class="sidebar-link <?php echo _navActive('/reportes', $_uri); ?>">
            <i class="bi bi-bar-chart-fill"></i>
            Reportes
        </a>

        <!-- Notificaciones (solo asesores) -->
        <button type="button"
                class="sidebar-link <?php echo $_sidebarNotifCount > 0 ? 'has-alert' : ''; ?>"
                id="sidebarNotifToggle"
                aria-expanded="false"
                aria-controls="sidebarNotifPanel">
            <i class="bi bi-bell-fill"></i>
            Avisos
            <?php if ($_sidebarNotifCount > 0): ?>
                <span class="nav-badge" id="sidebarNotifBadge"><?php echo $_sidebarNotifCount > 99 ? '99+' : $_sidebarNotifCount; ?></span>
            <?php endif; ?>
        </button>
        <div id="sidebarNotifPanel" class="crm-notif-panel" hidden data-initial-count="<?php echo (int) $_sidebarNotifCount; ?>">
            <div class="crm-notif-actions">
                <button type="button" id="sidebarNotifMarkAll">✓ Marcar leídas</button>
                <button type="button" id="sidebarNotifReload">↺ Actualizar</button>
                <button type="button" id="sidebarNotifClearAll" style="color:#fca5a5;border-color:rgba(239,68,68,.3);"><?= icono('trash') ?> Limpiar todo</button>
            </div>
            <div id="sidebarNotifList" style="font-size:12px;color:rgba(255,255,255,.5);padding:10px;text-align:center;">Cargando…</div>
        </div>

        <div class="sidebar-section-label" style="margin-top:8px;">Acciones</div>
        <a href="/crear-cotizacion" class="sidebar-link <?php echo _navActive('/crear-cotizacion', $_uri); ?>">
            <i class="bi bi-plus-circle-fill"></i>
            Nueva Cotización
        </a>

        <?php elseif ($_isCoord): ?>
        <!-- ══════════════════════════════════════════════
             MENÚ COORDINADOR
        ══════════════════════════════════════════════ -->
        <div class="sidebar-section-label">Panel de Coordinación</div>

        <?php foreach ($_adminTabs as $tabKey => [$icon, $label]): ?>
        <a href="/admin?tab=<?= $tabKey ?>"
           class="sidebar-link <?= ($_uri === '/admin' && $_currentTab === $tabKey) ? 'active' : '' ?>">
            <i class="bi <?= $icon ?>"></i>
            <?= $label ?>
        </a>
        <?php endforeach; ?>

        <div class="sidebar-section-label" style="margin-top:8px;">Clientes</div>
        <a href="/clientes" class="sidebar-link <?php echo _navActive('/clientes', $_uri); ?>">
            <i class="bi bi-people-fill"></i>
            Todos los Clientes
        </a>

        <?php elseif ($_isSuperadmin): ?>
        <!-- ══════════════════════════════════════════════
             MENÚ SUPERADMIN
             (Panel admin completo + flujo de asesor)
        ══════════════════════════════════════════════ -->
        <div class="sidebar-section-label">
            <?php if ($_propietarioEnEmpresa): ?>
                <?= htmlspecialchars((string) ($_empresaVista['nombre'] ?? 'Empresa')) ?>
                <span class="sidebar-rol-badge superadmin">PR</span>
            <?php else: ?>
                Panel Admin
                <span class="sidebar-rol-badge superadmin">SA</span>
            <?php endif; ?>
        </div>
        <?php if ($_propietarioEnEmpresa): ?>
        <a href="/plataforma/empresas" class="sidebar-link">
            <i class="bi bi-arrow-left-right"></i>
            Cambiar de empresa
        </a>
        <?php endif; ?>

        <?php foreach ($_adminTabsSA as $tabKey => [$icon, $label]): ?>
        <a href="/admin?tab=<?= $tabKey ?>"
           class="sidebar-link <?= ($_uri === '/admin' && $_currentTab === $tabKey) ? 'active' : '' ?>">
            <i class="bi <?= $icon ?>"></i>
            <?= $label ?>
        </a>
        <?php endforeach; ?>

        <div class="sidebar-section-label" style="margin-top:8px;">Clientes</div>
        <a href="/clientes" class="sidebar-link <?php echo _navActive('/clientes', $_uri); ?>">
            <i class="bi bi-people-fill"></i>
            Todos los Clientes
        </a>

        <?php endif; ?>

        <?php
        /*
         * Administración de personas y de la plataforma.
         *
         * Va fuera del if/elseif de arriba, que reparte el menú por rol: estos
         * dos enlaces no dependen del rol sino del permiso concreto, y así un
         * cambio en la matriz de Roles se refleja solo aquí.
         *
         * Ocultar el enlace es comodidad, no seguridad: la vista y la API
         * vuelven a comprobar el permiso por su cuenta.
         */
        $_puedeInvitar  = \App\Security\SessionManager::puede(\App\Security\Roles::USUARIOS_INVITAR);
        $_puedeEmpresas = \App\Security\SessionManager::puede(\App\Security\Roles::EMPRESAS_VER);
        ?>

        <?php if ($_puedeInvitar || $_puedeEmpresas): ?>
        <div class="sidebar-section-label" style="margin-top:8px;">Administración</div>

            <?php if ($_puedeInvitar): ?>
            <a href="/equipo" class="sidebar-link <?php echo _navActive('/equipo', $_uri); ?>">
                <i class="bi bi-person-plus-fill"></i>
                Equipo
            </a>
            <?php endif; ?>

            <?php if ($_puedeEmpresas): ?>
            <a href="/plataforma" class="sidebar-link <?php echo _navActive('/plataforma', $_uri); ?>">
                <i class="bi bi-graph-up-arrow"></i>
                Ventas
            </a>
            <a href="/plataforma/empresas" class="sidebar-link <?php echo _navActive('/plataforma/empresas', $_uri); ?>">
                <i class="bi bi-building"></i>
                Empresas
            </a>
            <?php endif; ?>
        <?php endif; ?>

    </nav>

    <?php
    // Aviso del plan: en prueba, por vencer o vencido. Con plan pagado y
    // lejos del vencimiento no se enseña nada.
    if ($_plan !== null):
        $_puedePagar = $_agenteRol === 'superadmin';
        $_dias = (int) ($_plan['dias'] ?? 0);
        $_vence = $_plan['vence'] ? date('d/m/Y', strtotime($_plan['vence'])) : '';
        if ($_plan['estado'] === 'vencida'): ?>
    <div class="sidebar-plan vencida">
        <strong>Plan vencido · solo lectura</strong>
        Puedes consultar todo, pero no capturar.
        <?php if ($_puedePagar): ?><br><a href="<?= e($_planPagar) ?>">Renovar plan</a><?php endif; ?>
    </div>
        <?php elseif ($_plan['estado'] === 'prueba'): ?>
    <div class="sidebar-plan <?= $_dias <= 3 ? 'pronto' : '' ?>">
        <strong>Prueba gratis</strong>
        <?= $_dias === 1 ? 'Hoy es tu último día.' : 'Te quedan ' . $_dias . ' días (hasta el ' . e($_vence) . ').' ?>
        <?php if ($_puedePagar): ?><br><a href="<?= e($_planPagar) ?>">Contratar plan</a><?php endif; ?>
    </div>
        <?php elseif ($_plan['estado'] === 'activa' && $_dias <= 5): ?>
    <div class="sidebar-plan pronto">
        <strong>Tu plan vence pronto</strong>
        <?= $_dias === 1 ? 'Vence hoy.' : 'Vence el ' . e($_vence) . '.' ?>
        <?php if ($_puedePagar): ?><br><a href="<?= e($_planPagar) ?>">Renovar plan</a><?php endif; ?>
    </div>
        <?php endif;
    endif; ?>

    <!-- Usuario y cierre de sesión -->
    <div class="sidebar-footer">
        <div class="sidebar-user">
            <div class="sidebar-user-avatar"><?php echo htmlspecialchars($_iniciales); ?></div>
            <div class="sidebar-user-info">
                <div class="sidebar-user-name"><?php echo htmlspecialchars($_agenteNombre); ?></div>
                <div class="sidebar-user-role"><?php echo htmlspecialchars(\App\Models\AgentModel::labelPuesto($_agente['puesto'] ?? null, $_agenteRol) . ($_agenciaNombre !== '' ? ' · ' . $_agenciaNombre : '')); ?></div>
            </div>
            <form method="POST" action="/logout" id="formLogout" style="margin:0;">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(SessionManager::getCsrfToken(), ENT_QUOTES); ?>">
                <button type="submit" class="sidebar-logout" aria-label="Cerrar sesión" title="Cerrar sesión">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                </button>
            </form>
        </div>
    </div>
</aside>

<!-- Celular: barra de abajo -->
<nav class="crm-bottomnav" aria-label="Secciones">
    <?php foreach ($_navAbajo as $_it):
        $_esMas = !empty($_it[3]);
        $_act   = $_navAbajoActivo($_it[0]); ?>
    <a href="<?= e($_it[0]) ?>"
       class="<?= $_esMas ? 'crm-bottomnav-mas' : ($_act ? 'activo' : '') ?>"
       <?= $_act ? 'aria-current="page"' : '' ?>
       <?= $_esMas ? 'aria-label="' . e($_it[2]) . '"' : '' ?>>
        <i class="bi <?= $_it[1] ?>" aria-hidden="true"></i>
        <?php if (!$_esMas): ?><?= e($_it[2]) ?><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php for ($_i = count($_navAbajo); $_i < 4; $_i++): ?><span aria-hidden="true"></span><?php endfor; ?>
    <button type="button" data-abrir-menu aria-controls="crmSidebar">
        <i class="bi bi-three-dots" aria-hidden="true"></i>
        Menú
    </button>
</nav>

<script src="<?= asset_url('js/navbar.js') ?>" nonce="<?= $cspNonce ?? '' ?>"></script>
<?php // Precarga la sección al pasar el mouse por el menú para que abra al instante.
      // Solo enlaces del menú: nunca /set-ramo ni el logout, que cambian estado. ?>
<script type="speculationrules" nonce="<?= $cspNonce ?? '' ?>">
{"prefetch": [{"where": {"selector_matches": ".crm-sidebar a.sidebar-link"}, "eagerness": "moderate"}]}
</script>
<?php if ($_isAsesor || $_agenteRol === 'superadmin'): ?>
<script src="<?= asset_url('js/notificaciones-navbar.js') ?>" nonce="<?= $cspNonce ?? '' ?>"></script>
<?php endif; ?>