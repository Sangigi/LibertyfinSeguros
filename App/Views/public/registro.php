<?php
declare(strict_types=1);

use App\Models\InvitacionModel;
use App\Security\SessionManager;

/**
 * Activación de cuenta por invitación.
 *
 * Página pública, pero no abierta: solo hace algo con un token válido. Es el
 * único sitio donde se crea un usuario, y la contraseña la fija la propia
 * persona, de modo que ni quien invita ni el propietario de la plataforma
 * llegan a conocerla.
 *
 * Sobre los mensajes de error: un token inexistente, uno ya usado, uno
 * cancelado y uno caducado dan exactamente la misma respuesta. Si se
 * distinguieran, cualquiera podría probar tokens y averiguar cuáles
 * existieron; y como el correo invitado se muestra en la pantalla siguiente,
 * eso además revelaría quién trabaja en qué empresa.
 */

SessionManager::enforceHttps();
SessionManager::sendSecurityHeaders();
SessionManager::start();

$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');

$modelo     = new InvitacionModel();
$invitacion = $modelo->porToken($token);

$error      = null;
$completado = false;

if ($invitacion !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!SessionManager::validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'El formulario caducó. Vuelve a intentarlo.';
    } elseif (($_POST['contrasena'] ?? '') !== ($_POST['contrasena2'] ?? '')) {
        $error = 'Las dos contraseñas no coinciden.';
    } else {
        $resultado = $modelo->aceptar(
            $token,
            (string) ($_POST['contrasena'] ?? ''),
            [
                'nombre'   => (string) ($_POST['nombre']   ?? ''),
                'apellido' => (string) ($_POST['apellido'] ?? ''),
                'telefono' => (string) ($_POST['telefono'] ?? ''),
            ]
        );

        if ($resultado['ok'] ?? false) {
            $completado = true;
        } else {
            $error = $resultado['error'] ?? 'No se pudo activar la cuenta.';
        }
    }
}

$csrfToken = SessionManager::getCsrfToken();
$h = static fn(?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$tituloAcceso = 'Activar cuenta';
require __DIR__ . '/_acceso_arriba.php';
?>
<?php if ($invitacion === null): ?>
            <h1>Esta invitación ya no sirve</h1>
            <p class="acc-sub">Activar cuenta</p>
            <p class="acc-texto">El enlace no es válido, ya se usó o caducó. Pide a quien te invitó que te mande uno nuevo.</p>
            <a class="acc-boton" href="/login">
                <span class="txt">Ir a iniciar sesión</span>
                <?= acc_icono('flecha', 'fl') ?>
            </a>
<?php elseif ($completado): ?>
            <h1>Tu cuenta está activa</h1>
            <p class="acc-sub"><?= $h($invitacion['empresa_nombre']) ?></p>
            <div class="acc-msg ok" role="status">
                Ya puedes entrar con <strong><?= $h($invitacion['correo']) ?></strong>.
            </div>
            <a class="acc-boton" href="/login">
                <span class="txt">Iniciar sesión</span>
                <?= acc_icono('flecha', 'fl') ?>
            </a>
<?php else: ?>
            <h1>Activa tu cuenta</h1>
            <p class="acc-sub">Invitación de <?= $h($invitacion['empresa_nombre']) ?></p>
            <p class="acc-texto">Se creará el acceso de <strong><?= $h($invitacion['correo']) ?></strong>
                con el perfil de <strong><?= $h(\App\Security\Roles::etiqueta((string) $invitacion['rol'])) ?></strong>.</p>

            <?php if ($error !== null): ?>
            <div class="acc-msg err" role="alert"><?= $h($error) ?></div>
            <?php endif; ?>

            <form class="acc-form" method="POST" action="/registro" novalidate autocomplete="off" data-cargando>
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
                <input type="hidden" name="token" value="<?= $h($token) ?>">

                <label for="reg-nombre">Nombre</label>
                <div class="acc-campo">
                    <?= acc_icono('persona') ?>
                    <input type="text" id="reg-nombre" name="nombre" required maxlength="80" autocomplete="given-name"
                           value="<?= $h((string) ($_POST['nombre'] ?? $invitacion['nombre'])) ?>">
                </div>

                <label for="reg-apellido">Apellido</label>
                <div class="acc-campo">
                    <?= acc_icono('persona') ?>
                    <input type="text" id="reg-apellido" name="apellido" maxlength="80" autocomplete="family-name"
                           value="<?= $h((string) ($_POST['apellido'] ?? $invitacion['apellido'])) ?>">
                </div>

                <label for="reg-telefono">Teléfono</label>
                <div class="acc-campo">
                    <?= acc_icono('telefono') ?>
                    <input type="tel" id="reg-telefono" name="telefono" maxlength="30" autocomplete="tel"
                           value="<?= $h((string) ($_POST['telefono'] ?? $invitacion['telefono'])) ?>">
                </div>

                <input type="email" name="usuario" value="<?= $h($invitacion['correo']) ?>" autocomplete="username" hidden>

                <label for="reg-clave">Contraseña</label>
                <div class="acc-campo">
                    <?= acc_icono('candado') ?>
                    <input type="password" id="reg-clave" name="contrasena" required maxlength="128" autocomplete="new-password">
                    <button type="button" class="acc-ojo" data-ojo aria-controls="reg-clave"
                            aria-label="Mostrar contraseña" aria-pressed="false"><?= acc_icono('ojo') ?></button>
                </div>

                <label for="reg-clave2">Repite la contraseña</label>
                <div class="acc-campo">
                    <?= acc_icono('candado') ?>
                    <input type="password" id="reg-clave2" name="contrasena2" required maxlength="128" autocomplete="new-password">
                </div>

                <p class="acc-nota" style="margin-top: 0"><?= $h(InvitacionModel::REQUISITOS_PASSWORD) ?></p>

                <button type="submit" class="acc-boton">
                    <span class="txt">Activar mi cuenta</span>
                    <?= acc_icono('flecha', 'fl') ?>
                    <span class="giro" aria-hidden="true"></span>
                </button>
            </form>
<?php endif; ?>
<?php require __DIR__ . '/_acceso_abajo.php'; ?>
