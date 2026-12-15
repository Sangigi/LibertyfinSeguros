<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Security\SecurityLogger;
use App\Security\SessionManager;
use App\Services\CuentaLanding;
use App\Support\Landing;

/**
 * Ida y vuelta con la landing de Libertyfin (el mismo contrato que Escuelas).
 *
 * GET /sso?cliente=…&v=…&state=…[&silencioso=1]
 *   La landing pregunta "¿quién está aquí?". Si hay sesión, vuelve con un
 *   código de un solo uso (?codigo=…&state=…) que la landing canjea de
 *   servidor a servidor. Si no la hay: en modo silencioso vuelve con
 *   ?error=login_required; si no, pide el login y al terminar continúa solo.
 *   A dónde volver lo decide la lista LANDING_VOLVER, nunca la petición: v
 *   es la posición en esa lista.
 *
 * GET  /entrar#c=…   página mínima que lee el código del #fragmento (no llega
 *                    al servidor en la URL) y lo manda por POST.
 * POST /entrar       canjea el código de entrada y abre la sesión del CRM.
 */
final class SsoController
{
    /** Minutos que se guarda un SSO pendiente mientras la persona escribe su contraseña. */
    private const PENDIENTE_SEG = 600;

    public static function handle(): void
    {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        $ruta = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

        if ($ruta === '/sso') {
            self::sso();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            self::entrar();
        }
        self::paginaEntrar();
    }

    // ── /sso ──────────────────────────────────────────────────────────────────

    private static function sso(): never
    {
        SessionManager::start();

        if (!Landing::activa()) {
            self::error('La entrada desde Libertyfin todavía no está habilitada.');
        }

        if (isset($_GET['continuar'])) {
            // Vuelta del login: los datos se guardaron aquí, no vienen de la URL.
            $p = $_SESSION['sso_pendiente'] ?? null;
            unset($_SESSION['sso_pendiente']);
            if (!is_array($p) || time() - (int) ($p['creado'] ?? 0) > self::PENDIENTE_SEG) {
                header('Location: /', true, 303);
                exit;
            }
        } else {
            $p = [
                'cliente'    => (string) ($_GET['cliente'] ?? ''),
                'v'          => (int) ($_GET['v'] ?? -1),
                'state'      => (string) ($_GET['state'] ?? ''),
                'silencioso' => ($_GET['silencioso'] ?? '') === '1',
            ];
        }

        if (!hash_equals(Landing::cliente(), $p['cliente'])) {
            self::error('Esta entrada no viene de un sitio conocido.');
        }
        $volver = Landing::volverEn((int) $p['v']);
        if ($volver === null) {
            self::error('La dirección de regreso no está autorizada.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/', $p['state'])) {
            self::error('La entrada no trae un identificador válido.');
        }

        if (SessionManager::sesionVigente()) {
            $agente = CuentaLanding::agente(SessionManager::getAgentId());

            if ($agente === null || !CuentaLanding::puedeEntrar($agente)) {
                // El propietario (o alguien sin agencia) no tiene cuenta que llevar.
                self::volver($volver, ['error' => 'sin_agencia', 'state' => $p['state']]);
            }

            $codigo = CuentaLanding::emitirCodigo((int) $agente['id'], CuentaLanding::SSO, $p['cliente']);
            SecurityLogger::log('sso_codigo', ['agente_id' => (int) $agente['id']]);
            self::volver($volver, ['codigo' => $codigo, 'state' => $p['state']]);
        }

        if ($p['silencioso']) {
            self::volver($volver, ['error' => 'login_required', 'state' => $p['state']]);
        }

        $p['creado'] = time();
        $_SESSION['sso_pendiente'] = $p;
        header('Location: /login?desde=libertyfin', true, 303);
        exit;
    }

    /** Para LoginController: a dónde ir después del login si había un SSO a medias. */
    public static function destinoPendiente(): ?string
    {
        $p = $_SESSION['sso_pendiente'] ?? null;
        if (!is_array($p) || time() - (int) ($p['creado'] ?? 0) > self::PENDIENTE_SEG) {
            unset($_SESSION['sso_pendiente']);
            return null;
        }
        return '/sso?continuar=1';
    }

    // ── /entrar ───────────────────────────────────────────────────────────────

    private static function entrar(): never
    {
        header('Content-Type: application/json; charset=utf-8');

        // Solo JSON: otro sitio no puede mandarlo sin pasar por CORS (un
        // formulario solo manda urlencoded, multipart o text/plain), así que
        // nadie puede "meter" a una persona en una cuenta ajena desde fuera.
        if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            http_response_code(415);
            echo json_encode(['ok' => false, 'msg' => 'Petición no válida.']);
            exit;
        }

        $datos  = json_decode((string) file_get_contents('php://input'), true);
        $codigo = is_array($datos) ? (string) ($datos['codigo'] ?? '') : '';

        $canje = Landing::activa()
            ? CuentaLanding::canjearCodigo($codigo, CuentaLanding::ENTRADA, Landing::cliente())
            : null;
        $agente = $canje ? CuentaLanding::agente($canje['agente_id']) : null;

        if ($agente === null || !CuentaLanding::puedeEntrar($agente)) {
            SecurityLogger::log('entrada_landing_rechazada', ['valido' => $canje !== null]);
            http_response_code(401);
            echo json_encode(['ok' => false, 'msg' => 'La entrada ya no es válida. Vuelve a intentarlo o inicia sesión.']);
            exit;
        }

        SessionManager::login($agente);

        $rol = (string) ($agente['rol'] ?? '');
        echo json_encode([
            'ok'       => true,
            'redirect' => in_array($rol, ['coordinador', 'administrador', 'superadmin'], true) ? '/admin?tab=resumen' : '/dashboard',
        ]);
        exit;
    }

    private static function paginaEntrar(): never
    {
        $nonce = SessionManager::nonce();
        header('Content-Type: text/html; charset=utf-8');
        ?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Entrando… | <?= e(CRM_MARCA) ?></title>
<style nonce="<?= e($nonce) ?>">
body{font-family:system-ui,-apple-system,sans-serif;background:#f5f4f1;color:#111110;display:grid;place-items:center;min-height:100vh;margin:0}
.caja{max-width:420px;padding:24px;text-align:center;line-height:1.6}
a{color:#111110}
</style>
</head>
<body>
<div class="caja" id="caja">
  <p>Entrando a tu cuenta…</p>
</div>
<script nonce="<?= e($nonce) ?>">
(function () {
  var m = /(?:^|[#&])c=([a-f0-9]{64})/.exec(location.hash || '');
  // El código sale de la barra de direcciones antes de cualquier otra cosa.
  history.replaceState(null, '', location.pathname);
  function fallo(msg) {
    var c = document.getElementById('caja');
    c.textContent = '';
    var p = document.createElement('p'); p.textContent = msg; c.appendChild(p);
    var a = document.createElement('a'); a.href = '/login'; a.textContent = 'Iniciar sesión'; c.appendChild(a);
  }
  if (!m) { fallo('Este enlace de entrada no es válido.'); return; }
  fetch('/entrar', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ codigo: m[1] })
  }).then(function (r) { return r.json(); }).then(function (d) {
    if (d && d.ok && d.redirect) { location.replace(d.redirect); } else { fallo((d && d.msg) || 'No se pudo entrar.'); }
  }).catch(function () { fallo('No se pudo entrar. Revisa tu conexión.'); });
})();
</script>
</body>
</html>
        <?php
        exit;
    }

    // ── Respuestas ────────────────────────────────────────────────────────────

    /** @param array<string,string> $query */
    private static function volver(string $base, array $query): never
    {
        header('Location: ' . $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($query), true, 303);
        exit;
    }

    private static function error(string $msg): never
    {
        http_response_code(400);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>No se pudo continuar</title>'
           . '<div style="font-family:system-ui,sans-serif;max-width:480px;margin:12vh auto;padding:0 20px;line-height:1.6">'
           . '<h1 style="font-size:20px">No se pudo continuar</h1><p>' . e($msg) . '</p>'
           . '<p><a href="/login">Iniciar sesión</a></p></div>';
        exit;
    }
}
