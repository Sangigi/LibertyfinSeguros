<?php
declare(strict_types=1);

use App\Security\SecurityLogger;
use App\Security\SessionManager;
use App\Services\RecuperarClave;

/**
 * "¿Olvidaste tu contraseña?": pide el correo y manda el enlace.
 *
 * La respuesta es la misma tenga o no cuenta ese correo (ver RecuperarClave),
 * y después de enviar se redirige (PRG) para que recargar no mande otro.
 */

SessionManager::enforceHttps();
SessionManager::sendSecurityHeaders();
SessionManager::start();

$enviado = isset($_GET['enviado']);
$error   = null;
$correo  = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $correo = mb_substr(trim((string) ($_POST['correo'] ?? '')), 0, 254);
    $ip     = SecurityLogger::clientIp();

    if (!SessionManager::validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'El formulario caducó. Vuelve a intentarlo.';
    } elseif (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $error = 'Escribe un correo válido.';
    } else {
        try {
            if (RecuperarClave::topeIp($ip)) {
                $error = 'Pediste varios enlaces seguidos. Espera un rato e intenta de nuevo.';
            } else {
                RecuperarClave::solicitar($correo, $ip);
                header('Location: /recuperar?enviado=1', true, 303);
                exit;
            }
        } catch (\Throwable $e) {
            error_log('[recuperar] ' . $e->getMessage());
            $error = 'No pudimos procesar tu solicitud. Intenta de nuevo en un momento.';
        }
    }
}

$csrfToken = SessionManager::getCsrfToken();
$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$tituloAcceso = 'Recuperar contraseña';
require __DIR__ . '/_acceso_arriba.php';
?>
<?php if ($enviado): ?>
            <h1>Revisa tu correo</h1>
            <p class="acc-sub">Recuperar contraseña</p>
            <p class="acc-texto">Si ese correo tiene una cuenta, te enviamos un enlace para crear una contraseña nueva.
                Sirve una sola vez y vence en <?= RecuperarClave::MINUTOS ?> minutos. Si no lo ves en unos minutos, revisa la carpeta de spam.</p>
            <a class="acc-boton" href="/login">
                <span class="txt">Volver a iniciar sesión</span>
                <?= acc_icono('flecha', 'fl') ?>
            </a>
<?php else: ?>
            <h1>¿Olvidaste tu contraseña?</h1>
            <p class="acc-sub">Escribe tu correo y te enviamos un enlace para crear una nueva.</p>

            <?php if ($error !== null): ?>
            <div class="acc-msg err" role="alert"><?= $h($error) ?></div>
            <?php endif; ?>

            <form class="acc-form" method="POST" action="/recuperar" novalidate data-cargando>
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">

                <label for="rec-correo">Correo</label>
                <div class="acc-campo">
                    <?= acc_icono('correo') ?>
                    <input type="email" id="rec-correo" name="correo" required maxlength="254"
                           autocomplete="username" autocapitalize="none" spellcheck="false"
                           placeholder="tu@correo.com" value="<?= $h($correo) ?>" autofocus>
                </div>

                <button type="submit" class="acc-boton" style="margin-top: 8px">
                    <span class="txt">Enviar enlace</span>
                    <?= acc_icono('flecha', 'fl') ?>
                    <span class="giro" aria-hidden="true"></span>
                </button>
            </form>
            <a class="acc-enlace" href="/login">Volver a iniciar sesión</a>
<?php endif; ?>
<?php require __DIR__ . '/_acceso_abajo.php'; ?>
