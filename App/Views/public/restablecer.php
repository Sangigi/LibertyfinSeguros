<?php
declare(strict_types=1);

use App\Models\InvitacionModel;
use App\Security\SecurityLogger;
use App\Security\SessionManager;
use App\Services\RecuperarClave;

/**
 * El enlace del correo de "¿Olvidaste tu contraseña?": crea la nueva.
 *
 * El token viaja en la dirección, así que esta página no deja Referer ni se
 * guarda en caché. Un enlace usado, vencido o inventado da la misma respuesta.
 */

SessionManager::enforceHttps();
SessionManager::sendSecurityHeaders();
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
SessionManager::start();

$token  = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
$error  = null;

try {
    $correo = $token !== '' ? RecuperarClave::correoDe($token) : null;
} catch (\Throwable $e) {
    error_log('[restablecer] ' . $e->getMessage());
    $correo = null;
}

if ($correo !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $clave  = (string) ($_POST['contrasena'] ?? '');

    if (!SessionManager::validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'El formulario caducó. Vuelve a intentarlo.';
    } elseif ($clave !== (string) ($_POST['contrasena2'] ?? '')) {
        $error = 'Las dos contraseñas no coinciden.';
    } else {
        try {
            $r = RecuperarClave::restablecer($token, $clave, SecurityLogger::clientIp());
        } catch (\Throwable $e) {
            error_log('[restablecer] ' . $e->getMessage());
            $r = ['ok' => false, 'error' => 'No pudimos guardar tu contraseña. Intenta de nuevo en un momento.'];
        }
        if ($r['ok']) {
            header('Location: /login?restablecida=1', true, 303);
            exit;
        }
        $error  = $r['error'] ?? 'No pudimos guardar tu contraseña.';
        $correo = RecuperarClave::correoDe($token);
    }
}

$csrfToken = SessionManager::getCsrfToken();
$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$tituloAcceso = 'Contraseña nueva';
require __DIR__ . '/_acceso_arriba.php';
?>
<?php if ($correo === null): ?>
            <h1>Este enlace ya no sirve</h1>
            <p class="acc-sub">Recuperar contraseña</p>
            <p class="acc-texto">Ya se usó o venció. Pide uno nuevo y úsalo dentro de los siguientes <?= RecuperarClave::MINUTOS ?> minutos.</p>
            <a class="acc-boton" href="/recuperar">
                <span class="txt">Pedir otro enlace</span>
                <?= acc_icono('flecha', 'fl') ?>
            </a>
            <a class="acc-enlace" href="/login">Volver a iniciar sesión</a>
<?php else: ?>
            <h1>Crea tu contraseña nueva</h1>
            <p class="acc-sub">Para <?= $h($correo) ?></p>

            <?php if ($error !== null): ?>
            <div class="acc-msg err" role="alert"><?= $h($error) ?></div>
            <?php endif; ?>

            <form class="acc-form" method="POST" action="/restablecer" novalidate data-cargando>
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="token" value="<?= $h($token) ?>">
                <input type="email" name="correo" value="<?= $h($correo) ?>" autocomplete="username" hidden>

                <label for="res-clave">Contraseña nueva</label>
                <div class="acc-campo">
                    <?= acc_icono('candado') ?>
                    <input type="password" id="res-clave" name="contrasena" required maxlength="128"
                           autocomplete="new-password" autofocus>
                    <button type="button" class="acc-ojo" data-ojo aria-controls="res-clave"
                            aria-label="Mostrar contraseña" aria-pressed="false"><?= acc_icono('ojo') ?></button>
                </div>

                <label for="res-clave2">Repite la contraseña</label>
                <div class="acc-campo">
                    <?= acc_icono('candado') ?>
                    <input type="password" id="res-clave2" name="contrasena2" required maxlength="128"
                           autocomplete="new-password">
                </div>

                <p class="acc-nota" style="margin-top: 0"><?= $h(InvitacionModel::REQUISITOS_PASSWORD) ?></p>

                <button type="submit" class="acc-boton">
                    <span class="txt">Guardar contraseña</span>
                    <?= acc_icono('flecha', 'fl') ?>
                    <span class="giro" aria-hidden="true"></span>
                </button>
            </form>
<?php endif; ?>
<?php require __DIR__ . '/_acceso_abajo.php'; ?>
