<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Gestión de sesión, cabeceras de seguridad, CSRF y autorización.
 *
 * Política de contenido (CSP): una sola, emitida aquí para todas las rutas.
 * Antes cada página pública reemplazaba esta cabecera con la suya, con nonces
 * fijos escritos a mano (un nonce fijo no protege nada) y solo con
 * script-src, de modo que en esas páginas se perdían frame-ancestors,
 * img-src, connect-src, etc. Ahora los scripts en línea llevan el nonce de la
 * petición y los dominios de Google Ads y del blog salen de .env.php.
 */
class SessionManager
{
    private const TIMEOUT = 10800; // 3 horas

    // ── Inicio de sesión ──────────────────────────────────────────────────────

    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_NONE) return;

        $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                 || (getenv('APP_ENV') === 'production');

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        session_start();
    }

    // ── Nonce por request ─────────────────────────────────────────────────────

    public static function nonce(): string
    {
        static $nonce = null;
        if ($nonce === null) {
            $nonce = base64_encode(random_bytes(16));
        }
        return $nonce;
    }

    // ── Cabeceras HTTP de seguridad ───────────────────────────────────────────

    /**
     * Emite todas las cabeceras HTTP de seguridad.
     * Se llama UNA VEZ en public/index.php antes de cualquier salida. Las
     * vistas no deben emitir su propia Content-Security-Policy.
     *
     * Todo <script> en línea debe llevar nonce="<?= $nonce ?>". No se permiten
     * manejadores en atributos (onclick="…"): van en los archivos JS.
     */
    public static function sendSecurityHeaders(): void
    {
        $nonce = self::nonce();

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
        if (getenv('APP_ENV') === 'production') {
            header('Strict-Transport-Security: max-age=31536000');
        }

        // Solo el CRM: sus propios archivos, las fuentes de Google y las
        // librerías del CDN de jsDelivr que usan algunas vistas.
        header(
            'Content-Security-Policy: '
            . "default-src 'self'; "
            . "script-src 'self' 'nonce-{$nonce}' https://cdn.jsdelivr.net; "
            . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com https://cdn.jsdelivr.net; "
            . "img-src 'self' data: blob:; "
            . "connect-src 'self' https://cdn.jsdelivr.net; "
            . "frame-src 'self'; "
            // Salir y crear contraseña son formularios que terminan en /acceso/
            // de la landing, y Chrome revisa también a dónde redirigen.
            . "form-action 'self' " . \App\Support\Landing::origen() . '; '
            . "base-uri 'self'; "
            . "object-src 'none'; "
            . "frame-ancestors 'none'"
        );
    }

    // ── HTTPS forzado ─────────────────────────────────────────────────────────

    public static function enforceHttps(): void
    {
        if (
            getenv('APP_ENV') === 'production' &&
            (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
        ) {
            $url = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/');
            header('Location: ' . $url, true, 301);
            exit;
        }
    }

    // ── CSRF ──────────────────────────────────────────────────────────────────

    /**
     * Devuelve (y crea si no existe) el token CSRF de la sesión.
     *
     * FIX: llama self::start() internamente para que el token siempre se lea/
     * escriba en la misma sesión, independientemente del orden en que el
     * front-controller arranque las cosas. Sin esto, si el controlador de la
     * página de login no llama start() antes de getCsrfToken(), el token se
     * genera en una sesión distinta a la que recibe el POST → 403 permanente.
     */
    public static function getCsrfToken(): string
    {
        self::start(); // garantiza sesión activa antes de leer/escribir $_SESSION
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Valida el token CSRF recibido contra el almacenado en sesión.
     *
     * FIX: igual que getCsrfToken(), arranca la sesión si no está activa para
     * que $_SESSION['csrf_token'] sea el mismo que se entregó en el GET.
     */
    public static function validateCsrf(string $token): bool
    {
        self::start(); // misma sesión que generó el token
        $stored = $_SESSION['csrf_token'] ?? '';
        if (!$stored || !$token) return false;
        return hash_equals($stored, $token);
    }

    /**
     * Token CSRF que trae la petición actual, venga como venga:
     * cabecera X-CSRF-Token (fetch/XHR vía csrf.js), campo csrf_token o csrf
     * de un formulario, o campo "csrf" de un cuerpo JSON.
     */
    public static function tokenDePeticion(): string
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? $_POST['csrf'] ?? '';

        if ($token === '' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) {
            $json  = json_decode((string) file_get_contents('php://input'), true);
            $token = is_array($json) ? (string) ($json['csrf'] ?? $json['csrf_token'] ?? '') : '';
        }

        return is_string($token) ? $token : '';
    }

    /**
     * Exige un token CSRF válido en la petición actual o la corta con 403.
     *
     * Lo llama public/index.php para TODO POST que no esté en su lista de
     * rutas públicas. Así ninguna pantalla depende de acordarse de validarlo:
     * antes solo 7 de las ~70 acciones POST lo hacían.
     */
    public static function exigirCsrf(): void
    {
        if (self::validateCsrf(self::tokenDePeticion())) {
            return;
        }

        SecurityLogger::log('csrf_rejected', [
            'ruta'      => (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
            'agente_id' => self::getAgentId(),
        ]);

        http_response_code(403);

        $esJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json')
            || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')
            || isset($_POST['accion']);

        $msg = 'Tu sesión o el formulario caducaron. Recarga la página e intenta de nuevo.';

        if ($esJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'success' => false, 'msg' => $msg, 'error' => $msg]);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><meta charset="utf-8"><title>Sesión caducada</title>'
               . '<p style="font-family:sans-serif;padding:2rem">' . htmlspecialchars($msg) . ' '
               . '<a href="/">Ir al inicio</a></p>';
        }
        exit;
    }

    // ── Autenticación ─────────────────────────────────────────────────────────

    public static function isAuthenticated(): bool
    {
        return isset($_SESSION['agente_id'], $_SESSION['agente']);
    }

    // ── "Recordar sesión en este dispositivo" ────────────────────────────────

    /**
     * Si no hay sesión y este navegador quedó recordado, la vuelve a abrir.
     * Una vez por petición. Sin la tabla (migración 012 sin correr) o con la
     * cookie vencida, simplemente no hace nada.
     */
    public static function restaurarRecordada(): bool
    {
        static $intentada = false;

        if (self::isAuthenticated()) {
            return true;
        }
        if ($intentada || empty($_COOKIE[\App\Services\SesionRecordada::COOKIE])) {
            return false;
        }
        $intentada = true;

        try {
            $agente = \App\Services\SesionRecordada::canjear();
        } catch (\Throwable $e) {
            error_log('[SessionManager] Recordar sesión: ' . $e->getMessage());
            return false;
        }
        if ($agente === null) {
            return false;
        }

        self::login($agente);
        SecurityLogger::log('login_recordado', ['agente_id' => (int) $agente['id']]);
        return true;
    }

    /**
     * Antes de pedir el login: sin sesión, o con la sesión vencida por
     * inactividad, se intenta con el dispositivo recordado. Si es la misma
     * cuenta se conserva el token CSRF, para que las pantallas abiertas
     * sigan funcionando.
     */
    private static function renovarConRecordada(): void
    {
        if (empty($_COOKIE[\App\Services\SesionRecordada::COOKIE])) {
            return;
        }

        $vencida = self::isAuthenticated() && (
            (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > self::TIMEOUT)
            || self::sesionSinEmpresa()
        );
        if (self::isAuthenticated() && !$vencida) {
            return;
        }

        $previo = self::isAuthenticated() ? self::getAgentId() : 0;
        $csrf   = $_SESSION['csrf_token'] ?? null;

        if ($vencida) {
            self::destroy(false);
        }
        if (self::restaurarRecordada() && $previo !== 0 && $previo === self::getAgentId() && is_string($csrf)) {
            $_SESSION['csrf_token'] = $csrf;
        }
    }

    /**
     * ¿Hay una sesión abierta que requireAuth() aceptaría? Lo mismo, pero sin
     * redirigir ni cerrar nada: lo usa /sso para decidir si pide el login.
     */
    public static function sesionVigente(): bool
    {
        self::start();
        self::renovarConRecordada();

        return self::isAuthenticated()
            && !(isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > self::TIMEOUT)
            && !self::sesionSinEmpresa()
            && self::validateFingerprint()
            && self::empresaOperativa();
    }

    public static function requireAuth(string $loginPath = '/login'): void
    {
        self::start();
        self::renovarConRecordada();

        if (!self::isAuthenticated()) {
            header('Location: ' . $loginPath);
            exit;
        }

        if (
            (isset($_SESSION['LAST_ACTIVITY']) &&
            (time() - $_SESSION['LAST_ACTIVITY']) > self::TIMEOUT) ||
            self::sesionSinEmpresa()
        ) {
            SecurityLogger::log('session_expired', ['agente_id' => self::getAgentId()]);
            self::destroy();
            header('Location: ' . $loginPath . '?expired=1');
            exit;
        }

        if (!self::validateFingerprint()) {
            SecurityLogger::log('session_hijack', ['agente_id' => self::getAgentId()]);
            self::destroy();
            header('Location: ' . $loginPath . '?error=1');
            exit;
        }

        $_SESSION['LAST_ACTIVITY'] = time();

        // Contexto de empresa para toda la request. Va aquí para que ninguna
        // ruta autenticada pueda ejecutarse sin él.
        Tenant::desdeSesion();

        if (self::debeElegirEmpresa((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) {
            header('Location: /plataforma/empresas');
            exit;
        }

        // Un usuario de una empresa suspendida no sigue operando con la
        // sesión que abrió antes de la suspensión.
        if (!self::empresaOperativa()) {
            SecurityLogger::log('empresa_inactiva', [
                'agente_id'  => self::getAgentId(),
                'empresa_id' => self::getEmpresaId(),
            ]);
            self::destroy();
            header('Location: ' . $loginPath . '?empresa_inactiva=1');
            exit;
        }
    }

    /**
     * True si la sesión es de un usuario de empresa pero no trae empresa.
     *
     * Es una sesión abierta antes de multiempresa: el login es lo único que
     * fija la empresa, y sin ella toda consulta de negocio falla. Se trata
     * como expirada para que el usuario vuelva a entrar.
     */
    public static function sesionSinEmpresa(): bool
    {
        return !self::isPropietario() && self::getEmpresaId() === null;
    }

    /**
     * True si el propietario pide una pantalla de negocio sin haber entrado
     * a una empresa.
     *
     * El propietario no pertenece a ninguna: hasta que elige una, esas
     * pantallas no tienen nada que mostrar y la primera consulta fallaría.
     * Las de /plataforma/ son las suyas, y /equipo sabe mostrarse sin
     * empresa (pide entrar a una antes de invitar).
     */
    public static function debeElegirEmpresa(string $ruta): bool
    {
        return self::isPropietario()
            && !Tenant::hayContexto()
            && $ruta !== '/plataforma'
            && !str_starts_with($ruta, '/plataforma/')
            && $ruta !== '/equipo';
    }

    /**
     * Comprueba que la empresa de la sesión siga activa.
     *
     * Se consulta una vez por sesión y se recuerda por unos minutos: es una
     * consulta por request en el peor caso, y el coste de no hacerla es que
     * una empresa dada de baja siga trabajando.
     */
    private static function empresaOperativa(): bool
    {
        $empresaId = self::getEmpresaId();

        // El propietario no pertenece a una empresa.
        if ($empresaId === null) {
            return true;
        }

        $ahora    = time();
        $ultima   = (int) ($_SESSION['empresa_chk_ts'] ?? 0);
        $recuerdo = $_SESSION['empresa_chk_ok'] ?? null;

        if ($recuerdo !== null && ($ahora - $ultima) < 300) {
            return (bool) $recuerdo;
        }

        try {
            $stmt = \Database\Connection::getConnection()->prepare(
                'SELECT activo FROM empresas WHERE id = ? AND eliminado_en IS NULL LIMIT 1'
            );
            $stmt->execute([$empresaId]);
            $fila = $stmt->fetch();
            $ok   = $fila !== false && (int) $fila['activo'] === 1;
        } catch (\Throwable $e) {
            // Si la tabla aún no existe (migración sin aplicar) no se bloquea
            // el acceso: el CRM sigue funcionando como antes.
            return true;
        }

        $_SESSION['empresa_chk_ts'] = $ahora;
        $_SESSION['empresa_chk_ok'] = $ok;

        return $ok;
    }

    public static function requireAuthApi(): void
    {
        self::start();
        self::renovarConRecordada();

        $expired = (isset($_SESSION['LAST_ACTIVITY']) &&
                   (time() - $_SESSION['LAST_ACTIVITY']) > self::TIMEOUT) ||
                   (self::isAuthenticated() && self::sesionSinEmpresa());

        if (!self::isAuthenticated() || $expired || !self::validateFingerprint()) {
            if ($expired) {
                SecurityLogger::log('session_expired', ['agente_id' => self::getAgentId()]);
                self::destroy();
            }
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error'   => $expired ? 'Sesión expirada' : 'No autorizado',
            ]);
            exit;
        }

        $_SESSION['LAST_ACTIVITY'] = time();

        Tenant::desdeSesion();

        if (!self::empresaOperativa()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Empresa inactiva']);
            exit;
        }
    }

    public static function login(array $agente): void
    {
        self::start();
        session_regenerate_id(true);

        $rol = $agente['rol'] ?? Roles::ASESOR;

        $_SESSION['agente']          = $agente['correo'];
        $_SESSION['agente_nombre']   = $agente['nombre'];
        $_SESSION['agente_apellido'] = $agente['apellido'];
        $_SESSION['agente_id']       = (int)$agente['id'];
        $_SESSION['agente_rol']      = $rol;
        $_SESSION['agente_puesto']   = $agente['puesto'] ?? $rol;
        $_SESSION['LAST_ACTIVITY']   = time();

        // La empresa se fija en el login desde la fila del agente y no vuelve
        // a tocarse: nada que venga del navegador puede cambiarla.
        $_SESSION[Tenant::SESSION_KEY] = isset($agente['empresa_id']) ? (int)$agente['empresa_id'] : null;
        unset($_SESSION['empresa_activa']);

        self::storeFingerprint();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        Tenant::desdeSesion();

        // Aviso para la landing (salto silencioso): "aquí hay sesión".
        if ($_SESSION[Tenant::SESSION_KEY] !== null) {
            \App\Support\Landing::avisoSesion(true);
        }

        SecurityLogger::log('login_ok', [
            'agente_id'  => (int)$agente['id'],
            'correo'     => $agente['correo'],
            'rol'        => $rol,
            'empresa_id' => $_SESSION[Tenant::SESSION_KEY] ?? null,
        ]);
    }

    /**
     * Empresa a la que pertenece la sesión actual.
     * El propietario no tiene empresa propia y devuelve null.
     */
    public static function getEmpresaId(): ?int
    {
        $id = $_SESSION[Tenant::SESSION_KEY] ?? null;

        return ($id !== null && (int)$id > 0) ? (int)$id : null;
    }

    /**
     * Entra a administrar una empresa concreta (solo propietario).
     * Acota lo que ve; no le añade permisos de operación.
     */
    public static function entrarAEmpresa(?int $empresaId): void
    {
        self::start();

        if (!self::isPropietario()) {
            SecurityLogger::log('empresa_switch_denegado', [
                'agente_id' => self::getAgentId(),
                'rol'       => self::getRole(),
            ]);
            return;
        }

        if ($empresaId === null || $empresaId <= 0) {
            unset($_SESSION['empresa_activa']);
        } else {
            $_SESSION['empresa_activa'] = $empresaId;
            SecurityLogger::log('empresa_switch', [
                'agente_id'  => self::getAgentId(),
                'empresa_id' => $empresaId,
            ]);
        }

        Tenant::desdeSesion();
    }

    /**
     * Cierra la sesión. $olvidarDispositivo = false solo cuando se va a
     * reabrir enseguida con "Recordar sesión" (sesión vencida por inactividad).
     */
    public static function destroy(bool $olvidarDispositivo = true): void
    {
        if (self::isAuthenticated()) {
            SecurityLogger::log('logout', ['agente_id' => self::getAgentId()]);
        }

        self::start();
        session_unset();
        session_destroy();
        \App\Support\Landing::avisoSesion(false);

        if ($olvidarDispositivo) {
            try {
                \App\Services\SesionRecordada::olvidarEste();
            } catch (\Throwable $e) {
                error_log('[SessionManager] Olvidar dispositivo: ' . $e->getMessage());
            }
        }

        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
    }

    // ── Fingerprint ──────────────────────────────────────────────────────────

    private static function storeFingerprint(): void
    {
        $_SESSION['fp_ua'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
        $_SESSION['fp_ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
    }

    /**
     * La sesión sigue siendo válida si el navegador es el mismo.
     *
     * Antes también se exigía la misma IP, y eso sacaba al asesor cada vez
     * que su celular pasaba de wifi a datos (o detrás de un proxy que rota
     * IPs). La IP ya no invalida la sesión: si cambia, solo se registra.
     */
    private static function validateFingerprint(): bool
    {
        if (empty($_SESSION['fp_ua'])) {
            return false;
        }

        if (!hash_equals($_SESSION['fp_ua'], hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''))) {
            return false;
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (($_SESSION['fp_ip'] ?? '') !== $ip) {
            SecurityLogger::log('session_ip_cambio', ['agente_id' => self::getAgentId()]);
            $_SESSION['fp_ip'] = $ip;
        }

        return true;
    }

    // ── Datos del agente ──────────────────────────────────────────────────────

    public static function getAgentId(): int
    {
        return (int)($_SESSION['agente_id'] ?? 0);
    }

    public static function getAgentData(): array
    {
        return [
            'id'         => self::getAgentId(),
            'correo'     => $_SESSION['agente']          ?? '',
            'nombre'     => $_SESSION['agente_nombre']   ?? '',
            'apellido'   => $_SESSION['agente_apellido'] ?? '',
            'rol'        => $_SESSION['agente_rol']      ?? Roles::ASESOR,
            'puesto'     => $_SESSION['agente_puesto']   ?? ($_SESSION['agente_rol'] ?? Roles::ASESOR),
            'empresa_id' => self::getEmpresaId(),
        ];
    }

    public static function getRole(): string
    {
        return $_SESSION['agente_rol'] ?? Roles::ASESOR;
    }

    public static function isAdmin(): bool
    {
        return Roles::esAdministrativo(self::getRole());
    }

    public static function isSuperadmin(): bool
    {
        // El propietario también pasa esta comprobación: está por encima del
        // administrador de empresa en la jerarquía, y hay mucho código que
        // usa isSuperadmin() como "puede administrar".
        return Roles::alMenos(self::getRole(), Roles::SUPERADMIN);
    }

    public static function isPropietario(): bool
    {
        return Roles::esPropietario(self::getRole());
    }

    /** True si el rol de la sesión tiene el permiso indicado. */
    public static function puede(string $permiso): bool
    {
        return Roles::tienePermiso(self::getRole(), $permiso);
    }

    public static function requireRole(string $rol, string $loginPath = '/login'): void
    {
        self::requireAuth($loginPath);

        if (!Roles::alMenos(self::getRole(), $rol)) {
            SecurityLogger::log('forbidden_role', [
                'agente_id'  => self::getAgentId(),
                'rol_actual' => self::getRole(),
                'rol_req'    => $rol,
            ]);
            header('Location: ' . $loginPath . '?forbidden=1');
            exit;
        }
    }

    /**
     * Exige un permiso con nombre en vez de un nivel jerárquico.
     *
     * Preferir esto sobre requireRole: "quien puede dar de alta empresas" es
     * una intención estable, mientras que "quien es al menos superadmin" se
     * rompe en silencio en cuanto cambia la jerarquía.
     */
    public static function requirePermiso(string $permiso, string $loginPath = '/login'): void
    {
        self::requireAuth($loginPath);

        if (!self::puede($permiso)) {
            SecurityLogger::log('forbidden_permiso', [
                'agente_id'  => self::getAgentId(),
                'rol_actual' => self::getRole(),
                'permiso'    => $permiso,
            ]);
            header('Location: ' . $loginPath . '?forbidden=1');
            exit;
        }
    }

    /** Igual que requirePermiso pero para endpoints JSON. */
    public static function requirePermisoApi(string $permiso): void
    {
        self::requireAuthApi();

        if (!self::puede($permiso)) {
            SecurityLogger::log('forbidden_permiso_api', [
                'agente_id'  => self::getAgentId(),
                'rol_actual' => self::getRole(),
                'permiso'    => $permiso,
            ]);
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Sin permiso']);
            exit;
        }
    }

    // ── Keepalive AJAX ────────────────────────────────────────────────────────

    public static function ping(): void
    {
        self::start();
        self::renovarConRecordada();
        header('Content-Type: application/json');

        $expired = isset($_SESSION['LAST_ACTIVITY']) &&
                   (time() - $_SESSION['LAST_ACTIVITY']) > self::TIMEOUT;

        if (!self::isAuthenticated() || $expired || !self::validateFingerprint()) {
            if ($expired) self::destroy();
            http_response_code(401);
            echo json_encode(['ok' => false]);
            exit;
        }

        $_SESSION['LAST_ACTIVITY'] = time();
        session_write_close();
        echo json_encode(['ok' => true]);
        exit;
    }

    // El ramo ya no vive en la sesión: cada pantalla lee su propio
    // ?ramo=<clave> y lo valida contra CatalogoModel::ramos().
}
