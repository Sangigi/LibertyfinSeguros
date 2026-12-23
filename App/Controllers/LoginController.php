<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Security\SessionManager;
use App\Security\RateLimiter;
use App\Security\SecurityLogger;
use App\Services\LoginService;
use App\Models\AgentModel;

/**
 * Controlador del login de respaldo (/?local=1). El de todos los días es el
 * único de la landing (libertyfin.com.mx/acceso): ver App/Views/public/login.php.
 *
 * Mejoras de seguridad aplicadas:
 *  - Validación de token CSRF antes de procesar credenciales
 *  - Rate limiting por correo + IP (máx. 5 intentos / 15 min)
 *  - Logging de todos los eventos (ok, fallido, bloqueado, excepción)
 *  - Redirección post-login con lista blanca de destinos
 *  - Manejo de excepciones de BD para no filtrar stack traces
 *  - Respuesta JSON para peticiones AJAX (X-Requested-With)
 */
class LoginController
{
    /** Intentos fallidos permitidos por IP (todas las cuentas) en 15 minutos. */
    private const MAX_FALLOS_POR_IP = 30;

    /** Destinos válidos post-login. Nunca redirigir a URLs arbitrarias. */
    private const ALLOWED_REDIRECTS = [
        '/dashboard',
        '/admin',
        '/admin?tab=resumen',
        '/plataforma/empresas',
        '/plataforma',
    ];

    public static function handle(): void
    {
        $esAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
        $ip     = \App\Security\SecurityLogger::clientIp();   // respeta TRUSTED_PROXIES (CDN/proxy)

        // ── 1. CSRF ───────────────────────────────────────────────────────────
        // La sesión debe estar activa para comparar el token almacenado
        SessionManager::start();

        $csrfToken = filter_input(INPUT_POST, 'csrf_token') ?? '';

        if (!SessionManager::validateCsrf($csrfToken)) {
            SecurityLogger::log('csrf_rejected', ['ip' => $ip]);
            self::respond($esAjax, 403, '/login?local=1&error=1', 'Token CSRF inválido');
        }

        // ── 1b. Segundo paso: eligió a qué cuenta entrar ──────────────────────
        if (isset($_POST['cuenta'])) {
            self::entrarEnCuentaElegida($esAjax, (int) $_POST['cuenta']);
        }

        // ── 2. Inputs ─────────────────────────────────────────────────────────
        $correo     = trim((string)(filter_input(INPUT_POST, 'correo',     FILTER_SANITIZE_EMAIL) ?? ''));
        $contrasena = filter_input(INPUT_POST, 'contrasena') ?? '';
        $recordar   = !empty($_POST['recordar']);

        if (!$correo || !$contrasena) {
            self::respond($esAjax, 400, '/login?local=1&error=1', 'Campos requeridos');
        }

        // ── 3. Rate limiting ──────────────────────────────────────────────────
        // Dos frenos: por correo+IP (adivinar la contraseña de una cuenta) y
        // por IP sola (probar muchas cuentas distintas desde el mismo lugar,
        // que el primero no detecta porque cada correo cuenta por separado).
        if (RateLimiter::tooManyAttempts('*ip*', $ip, self::MAX_FALLOS_POR_IP, 900)) {
            SecurityLogger::log('login_locked_ip', ['secs_left' => RateLimiter::secondsLeft('*ip*', $ip)]);
            self::respond($esAjax, 429, '/login?local=1&locked=1', 'Demasiados intentos desde tu conexión. Espera unos minutos.');
        }

        if (RateLimiter::tooManyAttempts($correo, $ip)) {
            $segsLeft = RateLimiter::secondsLeft($correo, $ip);
            SecurityLogger::log('login_locked', [
                'correo'    => $correo,
                'secs_left' => $segsLeft,
            ]);
            self::respond($esAjax, 429, '/login?local=1&locked=1', 'Demasiados intentos. Espera ' . ceil($segsLeft / 60) . ' min.');
        }

        // ── 4. Autenticación ──────────────────────────────────────────────────
        try {
            $service   = new LoginService(new AgentModel());
            $resultado = $service->intentar($correo, $contrasena);
            $agente    = $resultado['estado'] === 'ok' ? $resultado['agente'] : null;
        } catch (\Throwable $e) {
    SecurityLogger::log('login_exception', [
        'msg'   => $e->getMessage(),
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
        'trace' => $e->getTraceAsString(),   // ← agrega esto
    ]);
    self::respond($esAjax, 500, '/login?local=1&error=1', 'Error interno');
}

        if ($agente) {
            // Login correcto → limpiar contador y abrir sesión
            RateLimiter::clear($correo, $ip);
            self::abrirSesion($esAjax, $agente, $recordar);
        }

        // ── 4b. La contraseña abre varias cuentas: que elija ──────────────────
        // Pasa cuando el mismo correo y contraseña son del propietario y de su
        // propia agencia, o de alguien que trabaja en dos agencias. Antes esto
        // se contestaba como "contraseña incorrecta" y sumaba al bloqueo.
        if ($resultado['estado'] === 'elegir_empresa') {
            RateLimiter::clear($correo, $ip);
            $_SESSION[self::ELEGIR] = [
                'correo'   => $correo,
                'recordar' => $recordar,
                'hasta'    => time() + self::ELEGIR_SEGUNDOS,
                'opciones' => array_map(static fn(array $c): array => [
                    'id'     => (int) $c['id'],
                    'nombre' => self::etiquetaCuenta($c),
                ], $resultado['cuentas']),
            ];
            SecurityLogger::log('login_elegir_cuenta', ['correo' => $correo, 'cuentas' => count($resultado['cuentas'])]);

            if ($esAjax) {
                header('Content-Type: application/json');
                echo json_encode(['elegir' => true, 'redirect' => '/login?elegir=1']);
                exit;
            }
            header('Location: /login?elegir=1');
            exit;
        }

        // ── 5. Credenciales incorrectas ───────────────────────────────────────
        RateLimiter::hit($correo, $ip);
        RateLimiter::hit('*ip*', $ip, 900);
        self::respond($esAjax, 401, '/login?local=1&error=1', 'Correo o contraseña incorrectos');
    }

    // ── Varias cuentas con el mismo correo ────────────────────────────────────

    /** Clave de sesión con la elección pendiente (contraseña ya verificada). */
    private const ELEGIR = 'login_elegir';

    /** Cuánto dura la elección antes de pedir otra vez la contraseña. */
    private const ELEGIR_SEGUNDOS = 300;

    /**
     * Opciones para la pantalla "¿a dónde quieres entrar?", o [] si no hay
     * elección pendiente o ya caducó.
     *
     * @return list<array{id:int, nombre:string}>
     */
    public static function opcionesPendientes(): array
    {
        $p = $_SESSION[self::ELEGIR] ?? null;
        if (!is_array($p) || (int) ($p['hasta'] ?? 0) < time()) {
            unset($_SESSION[self::ELEGIR]);
            return [];
        }
        return $p['opciones'] ?? [];
    }

    /**
     * Abre la cuenta elegida. Solo vale una de las que abrió la contraseña en
     * esta misma sesión hace menos de ELEGIR_SEGUNDOS, y se vuelve a comprobar
     * que la cuenta y su agencia sigan activas.
     */
    private static function entrarEnCuentaElegida(bool $esAjax, int $agenteId): never
    {
        $p = $_SESSION[self::ELEGIR] ?? null;
        unset($_SESSION[self::ELEGIR]);

        $permitida = is_array($p)
            && (int) ($p['hasta'] ?? 0) >= time()
            && in_array($agenteId, array_column($p['opciones'] ?? [], 'id'), true);

        $agente = null;
        if ($permitida) {
            $model = new AgentModel();
            foreach ($model->cuentasPorCorreo((string) $p['correo']) as $c) {
                if ((int) $c['id'] === $agenteId
                    && (int) $c['activo'] === 1
                    && ($c['empresa_id'] === null || (int) $c['empresa_activa'] === 1)) {
                    unset($c['contrasena']);
                    $agente = $c;
                    $model->registrarAcceso($agenteId);
                    break;
                }
            }
        }

        if ($agente === null) {
            SecurityLogger::log('login_elegir_rechazado', ['agente_id' => $agenteId]);
            self::respond($esAjax, 401, '/login?local=1&error=1', 'Vuelve a escribir tu correo y contraseña.');
        }

        self::abrirSesion($esAjax, $agente, !empty($p['recordar']));
    }

    /** "Toda la plataforma (propietario)" o "Agencia X · Superadmin". */
    private static function etiquetaCuenta(array $c): string
    {
        $rol = (string) ($c['rol'] ?? '');
        if ($c['empresa_id'] === null || $rol === \App\Security\Roles::PROPIETARIO) {
            return 'Toda la plataforma (propietario)';
        }
        return (string) ($c['empresa_nombre'] ?? 'Agencia') . ' · ' . \App\Security\Roles::etiqueta($rol);
    }

    /**
     * Abre la sesión y manda a su destino (JSON o redirección). Con
     * "Recordar sesión" este navegador queda recordado 30 días; sin ella se
     * olvida cualquier cuenta que tuviera recordada.
     */
    private static function abrirSesion(bool $esAjax, array $agente, bool $recordar = false): never
    {
        SessionManager::login($agente);

        try {
            if ($recordar) {
                \App\Services\SesionRecordada::emitir((int) $agente['id']);
            } else {
                \App\Services\SesionRecordada::olvidarEste();
            }
        } catch (\Throwable $e) {
            error_log('[LoginController] Recordar sesión: ' . $e->getMessage());
        }

        $destino = self::safeRedirect($agente['rol'] ?? 'asesor');

        if ($esAjax) {
            header('Content-Type: application/json');
            echo json_encode(['redirect' => $destino]);
            exit;
        }
        header('Location: ' . $destino);
        exit;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Determina el destino post-login usando lista blanca.
     * Nunca redirigir a URLs proporcionadas por el usuario.
     */
    private static function safeRedirect(string $rol): string
    {
        // El propietario no pertenece a ninguna empresa: entra eligiendo una.
        $destino = match (true) {
            $rol === 'propietario'                                               => '/plataforma',
            in_array($rol, ['coordinador', 'administrador', 'superadmin'], true) => '/admin?tab=resumen',
            default                                                              => '/dashboard',
        };

        // Verificar que el destino está en la lista blanca (doble check)
        return in_array($destino, self::ALLOWED_REDIRECTS, true) ? $destino : '/dashboard';
    }

    /**
     * Envía la respuesta adecuada (JSON para AJAX, redirección para form normal)
     * y termina la ejecución.
     */
    private static function respond(bool $esAjax, int $code, string $redirect, string $msg): never
    {
        if ($esAjax) {
            http_response_code($code);
            header('Content-Type: application/json');
            echo json_encode(['error' => $msg]);
        } else {
            header('Location: ' . $redirect);
        }
        exit;
    }
}