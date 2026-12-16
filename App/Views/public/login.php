<?php
declare(strict_types=1);

use App\Controllers\LoginController;
use App\Security\SessionManager;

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

// ── 4. Token CSRF para el formulario ─────────────────────────────────────────
$csrfToken = SessionManager::getCsrfToken();

// ── 5. La contraseña abrió varias cuentas: ¿a cuál entra? ────────────────────
$opcionesCuenta = isset($_GET['elegir']) ? LoginController::opcionesPendientes() : [];

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

// ── 6. Avisos que llegan por la dirección ────────────────────────────────────
$aviso = match (true) {
    isset($_GET['restablecida'])     => ['ok',  'Listo, ya tienes contraseña nueva. Entra con ella.'],
    isset($_GET['expired'])          => ['amb', 'Tu sesión expiró por inactividad. Vuelve a entrar.'],
    isset($_GET['locked'])           => ['err', 'Demasiados intentos. Espera unos minutos antes de volver a intentarlo.'],
    isset($_GET['empresa_inactiva']) => ['err', 'Tu agencia está desactivada. Si crees que es un error, escríbenos.'],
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
            <a class="acc-enlace" href="/login">Usar otra cuenta</a>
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
