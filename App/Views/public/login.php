<?php
declare(strict_types=1);

use App\Controllers\LoginController;
use App\Security\SessionManager;
use App\Support\Landing;

// ── 1. Forzar HTTPS en producción ────────────────────────────────────────────
SessionManager::enforceHttps();

// ── 2. Cabeceras HTTP de seguridad ────────────────────────────────────────────
SessionManager::sendSecurityHeaders();

// ── 3. Ya dentro, o este navegador quedó recordado: a su pantalla de inicio ──
SessionManager::start();

if (SessionManager::isAuthenticated() || SessionManager::restaurarRecordada()) {
    header('Location: ' . (SessionManager::isPropietario() ? '/plataforma' : (SessionManager::isAdmin() ? '/admin' : '/dashboard')));
    exit;
}

// ── 4. La contraseña abrió varias cuentas: ¿a cuál entra? ────────────────────
$opcionesCuenta = isset($_GET['elegir']) ? LoginController::opcionesPendientes() : [];

// ── 5. El inicio de sesión es el único de Libertyfin (libertyfin.com.mx/acceso) ──
// El formulario de aquí queda de respaldo en /?local=1: por si la landing
// falla, y para la cuenta propietaria, que no entra por la landing. A lo que no
// es abrir una página (peticiones de fondo con la sesión vencida) no se le
// manda a otro dominio.
$abrePagina = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'
    && (isset($_SERVER['HTTP_SEC_FETCH_MODE'])
        ? $_SERVER['HTTP_SEC_FETCH_MODE'] === 'navigate'
        : str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? 'text/html'), 'text/html'));

if (!isset($_GET['local']) && $opcionesCuenta === [] && $abrePagina) {
    $acceso = Landing::acceso(match (true) {
        isset($_GET['restablecida'])     => 'clave',
        isset($_GET['expired'])          => 'vencida',
        isset($_GET['empresa_inactiva']) => 'inactiva',
        isset($_GET['entrada'])          => 'entrada',
        isset($_GET['error'])            => 'error',
        default                          => '',
    });
    if ($acceso !== '') {
        header('Cache-Control: no-store');
        header('Location: ' . $acceso, true, 303);
        exit;
    }
}

// ── 6. Token CSRF para el formulario ─────────────────────────────────────────
$csrfToken = SessionManager::getCsrfToken();

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

// ── 7. Avisos que llegan por la dirección ────────────────────────────────────
$aviso = match (true) {
    isset($_GET['restablecida'])     => ['ok',  'Listo, ya tienes contraseña nueva. Entra con ella.'],
    isset($_GET['expired'])          => ['amb', 'Tu sesión expiró por inactividad. Vuelve a entrar.'],
    isset($_GET['locked'])           => ['err', 'Demasiados intentos. Espera unos minutos antes de volver a intentarlo.'],
    isset($_GET['empresa_inactiva']) => ['err', 'Tu agencia está desactivada. Si crees que es un error, escríbenos.'],
    isset($_GET['entrada'])          => ['err', 'Esa entrada ya venció. Escribe tu correo y tu contraseña.'],
    isset($_GET['error'])            => ['err', 'No pudimos iniciar tu sesión. Revisa tus datos e intenta de nuevo.'],
    default                          => null,
};

$tituloAcceso = $opcionesCuenta !== [] ? 'Elige tu cuenta' : 'Iniciar sesión';
require __DIR__ . '/_acceso_arriba.php';
?>
<?php if ($opcionesCuenta !== []): ?>
            <h1>¿A dónde quieres entrar?</h1>
            <p class="acc-sub">Tu correo tiene más de una cuenta.</p>
            <form class="acc-opciones" method="POST" action="/login">
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <?php foreach ($opcionesCuenta as $op): ?>
                <button type="submit" name="cuenta" value="<?= (int) $op['id'] ?>" class="acc-opcion">
                    <span><?= $h((string) $op['nombre']) ?></span>
                    <?= acc_icono('flecha') ?>
                </button>
                <?php endforeach; ?>
            </form>
            <a class="acc-enlace" href="/login?local=1">Usar otra cuenta</a>
<?php else: ?>
            <h1>Iniciar sesión</h1>
            <p class="acc-sub">CRM para agentes de seguros · Multiagencia</p>

            <?php if ($aviso !== null): ?>
            <div class="acc-msg <?= $aviso[0] ?>" role="status"><?= $h($aviso[1]) ?></div>
            <?php endif; ?>
            <div class="acc-msg err" id="alertBox" role="alert" hidden><span class="alert-msg">Correo o contraseña incorrectos.</span></div>

            <form class="acc-form" id="loginForm" method="POST" action="/login" novalidate>
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">

                <label for="inp-email">Correo</label>
                <div class="acc-campo">
                    <?= acc_icono('correo') ?>
                    <input type="email" id="inp-email" name="correo" required maxlength="254"
                           autocomplete="username" autocapitalize="none" spellcheck="false"
                           placeholder="tu@correo.com" autofocus>
                </div>

                <label for="inp-pwd">Contraseña</label>
                <div class="acc-campo">
                    <?= acc_icono('candado') ?>
                    <input type="password" id="inp-pwd" name="contrasena" required maxlength="128"
                           autocomplete="current-password" placeholder="••••••••">
                    <button type="button" class="acc-ojo" data-ojo aria-controls="inp-pwd"
                            aria-label="Mostrar contraseña" aria-pressed="false"><?= acc_icono('ojo') ?></button>
                </div>

                <a class="acc-olvide" href="/recuperar">¿Olvidaste tu contraseña?</a>

                <label class="acc-recordar">
                    <input type="checkbox" name="recordar" value="1">
                    <span>Recordar sesión en este dispositivo</span>
                </label>

                <button type="submit" class="acc-boton" id="btnS">
                    <span class="txt">Entrar al sistema</span>
                    <?= acc_icono('flecha', 'fl') ?>
                    <span class="giro" aria-hidden="true"></span>
                </button>
            </form>
<?php endif; ?>
<?php require __DIR__ . '/_acceso_abajo.php'; ?>
