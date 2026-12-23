<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Security\SecurityLogger;
use App\Security\SessionManager;
use App\Services\CuentaLanding;
use App\Services\SesionRecordada;
use App\Support\Landing;

/**
 * Ida y vuelta con la landing de Libertyfin (el mismo contrato que Escuelas).
 *
 * GET /sso?cliente=…&v=…&state=…[&silencioso=1]
 *   La landing pregunta "¿quién está aquí?". Si hay sesión, vuelve con un
 *   código de un solo uso (?codigo=…&state=…) que la landing canjea de
 *   servidor a servidor. Si no la hay, vuelve con ?error=login_required y la
 *   landing pide la contraseña si hace falta: el login único vive allá.
 *   A dónde volver lo decide la lista LANDING_VOLVER, nunca la petición: v
 *   es la posición en esa lista.
 *
 * GET  /entrar#c=…   página mínima que lee el código del #fragmento (no llega
 *                    al servidor en la URL) y lo manda por POST.
 * POST /entrar       canjea el código de entrada y abre la sesión del CRM.
 */
final class SsoController
{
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

        $p = [
            'cliente' => (string) ($_GET['cliente'] ?? ''),
            'v'       => (int) ($_GET['v'] ?? -1),
            'state'   => (string) ($_GET['state'] ?? ''),
        ];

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

        self::volver($volver, ['error' => 'login_required', 'state' => $p['state']]);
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
            // /login manda al inicio de sesión único con el motivo; de ahí no
            // se vuelve a entrar solo, así que no puede dar vueltas.
            echo json_encode([
                'ok'       => false,
                'msg'      => 'La entrada ya no es válida. Vuelve a iniciar sesión.',
                'redirect' => $agente !== null ? '/login?empresa_inactiva=1' : '/login?entrada=1',
            ]);
            exit;
        }

        SessionManager::login($agente);

        // "Recordar sesión" se marcó en la landing: aquí vale igual.
        try {
            if ($canje['recordar']) {
                SesionRecordada::emitir((int) $agente['id']);
            } else {
                SesionRecordada::olvidarEste();
            }
        } catch (\Throwable $e) {
            error_log('[SsoController] Recordar sesión: ' . $e->getMessage());
        }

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
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;700&amp;display=swap">
<style nonce="<?= e($nonce) ?>">
body{font-family:system-ui,-apple-system,sans-serif;background:#F4F3EF;color:#121212;display:grid;place-items:center;min-height:100vh;margin:0}
.caja{max-width:420px;padding:24px;text-align:center;line-height:1.6}
a{color:#111110}
</style>
<script src="<?= e(asset_url('js/telon.js')) ?>" nonce="<?= e($nonce) ?>" data-puente></script>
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
    if (window.LfTelon) LfTelon.quitar();
    var c = document.getElementById('caja');
    c.textContent = '';
    var p = document.createElement('p'); p.textContent = msg; c.appendChild(p);
    var a = document.createElement('a'); a.href = '/login'; a.textContent = 'Iniciar sesión'; c.appendChild(a);
  }
  if (!m) { location.replace('/'); return; }   // recargó o volvió atrás: el código ya se usó
  fetch('/entrar', {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ codigo: m[1] })
  }).then(function (r) { return r.json(); }).then(function (d) {
    if (d && d.redirect) { if (window.LfTelon) LfTelon.sigue(); location.replace(d.redirect); } else { fallo((d && d.msg) || 'No se pudo entrar.'); }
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
