<?php
declare(strict_types=1);

/**
 * Front controller: toda petición web que no sea un archivo estático pasa por
 * aquí. El sitio es solo el CRM: no hay páginas públicas de venta.
 */

use App\Security\SessionManager;

define('ROOT', dirname(__DIR__));
require ROOT . '/Core/bootstrap.php';
require ROOT . '/Core/Router.php';

SessionManager::enforceHttps();         // redirige HTTP → HTTPS en producción
SessionManager::sendSecurityHeaders();  // CSP, X-Frame-Options, etc.

// ── Helper de vistas ──────────────────────────────────────────────────────────
function view(string $relative): string {
    return Router::normalizePath(ROOT . '/App/Views/' . $relative);
}

// ── Router ────────────────────────────────────────────────────────────────────
$router = new Router();

use App\Controllers\{
    LoginController,
    LogoutController,
    CitaController,
    ConfigController,
    ExportController,
    ActivityController,
    HealthController,
    EmpresaController,
    InvitacionController,
    CatalogoController,
    SsoController,
    LandingApiController
};
use App\Controllers\FileController;

$router->add('GET',  '/archivo',            FileController::class);

// ── Rutas públicas ────────────────────────────────────────────────────────────
// El subdominio abre directo en el login. Con sesión iniciada, login.php
// manda a cada quien a su pantalla de inicio.
$router->add('GET',  '/',           fn() => require view('public/login.php'));
$router->add('GET',  '/login',      fn() => require view('public/login.php'));
$router->add('POST', '/login',      LoginController::class);
$router->add('GET',  '/logout',     LogoutController::class);
$router->add('POST', '/logout',     LogoutController::class);

// Activación de cuenta por invitación. Es pública porque quien la usa todavía
// no tiene cuenta: el token del enlace es lo que autoriza, y sin uno válido la
// página no hace nada.
$router->add('GET',  '/registro',   fn() => require view('public/registro.php'));
$router->add('POST', '/registro',   fn() => require view('public/registro.php'));
// "¿Olvidaste tu contraseña?": pedir el enlace y crear la contraseña nueva.
$router->add('GET',  '/recuperar',   fn() => require view('public/recuperar.php'));
$router->add('POST', '/recuperar',   fn() => require view('public/recuperar.php'));
$router->add('GET',  '/restablecer', fn() => require view('public/restablecer.php'));
$router->add('POST', '/restablecer', fn() => require view('public/restablecer.php'));

// ── Entrada desde la landing de Libertyfin ────────────────────────────────────
// /sso     la landing pide "¿quién está aquí?": vuelve con un código de un solo uso.
// /entrar  la landing manda a alguien ya identificado (código en el #fragmento).
// /api/landing  API firmada: registro, login único, resumen, cobro, aviso de pago.
$router->add('GET',  '/sso',         SsoController::class);
$router->add('GET',  '/entrar',      SsoController::class);
$router->add('POST', '/entrar',      SsoController::class);
$router->add('POST', '/api/landing', LandingApiController::class);

// Aviso de privacidad: lo exige la ley (LFPDPPP) para los datos que guarda el
// CRM, y Meta lo pide como enlace obligatorio en los formularios de Lead Ads.
$router->add('GET', '/aviso-privacidad', fn() => require view('public/aviso-privacidad.php'));

// ── Webhooks externos (no requieren sesión) ───────────────────────────────────
$router->add('GET',  '/meta/webhook',     fn() => require ROOT . '/public/meta/meta_webhook.php');
$router->add('POST', '/meta/webhook',     fn() => require ROOT . '/public/meta/meta_webhook.php');

// ── App — asesor ──────────────────────────────────────────────────────────────
$router->add('GET',  '/dashboard',        fn() => require view('dashboard/index.php'));
$router->add('GET',  '/set-ramo',         fn() => require view('dashboard/set_ramo.php'));
$router->add('POST', '/set-ramo',         fn() => require view('dashboard/set_ramo.php'));

$router->add('GET',  '/clientes',         fn() => require view('clientes/index.php'));
$router->add('POST', '/clientes',         fn() => require view('clientes/index.php'));
$router->add('GET',  '/cliente/:id',      fn() => require view('clientes/detalle.php'));
$router->add('POST', '/cliente/:id',      fn() => require view('clientes/detalle.php'));


$router->add('GET',  '/cotizaciones',     fn() => require view('cotizaciones/index.php'));
$router->add('POST', '/cotizaciones',     fn() => require view('cotizaciones/index.php'));
$router->add('GET',  '/crear-cotizacion', fn() => require view('cotizaciones/crear.php'));
$router->add('POST', '/crear-cotizacion', fn() => require view('cotizaciones/crear.php'));

$router->add('GET',  '/citas',            fn() => require view('citas/index.php'));
$router->add('POST', '/citas',            fn() => require view('citas/index.php'));

$router->add('GET',  '/reportes',         fn() => require view('reportes/index.php'));

// ── App — admin ───────────────────────────────────────────────────────────────
$router->add('GET',  '/admin',            fn() => require view('admin/index.php'));
$router->add('POST', '/admin',            fn() => require view('admin/index.php'));

// ── Equipo de la empresa (alta de usuarios por invitación) ────────────────────
$router->add('GET',  '/equipo',           fn() => require view('equipo/index.php'));

// ── Plataforma — solo el propietario ──────────────────────────────────────────
// Las vistas y la API comprueban Roles::EMPRESAS_* por su cuenta; el router
// solo enruta. La autorización nunca depende de que una ruta esté "escondida".
$router->add('GET',  '/plataforma',          fn() => require view('plataforma/resumen.php'));
$router->add('GET',  '/plataforma/empresas', fn() => require view('plataforma/empresas.php'));

// ── API / AJAX ────────────────────────────────────────────────────────────────
$router->add('GET',  '/api/config',         ConfigController::class);
$router->add('POST', '/api/config',         ConfigController::class);
$router->add('GET',  '/api/empresas',       EmpresaController::class);
$router->add('POST', '/api/empresas',       EmpresaController::class);
$router->add('GET',  '/api/invitaciones',   InvitacionController::class);
$router->add('POST', '/api/invitaciones',   InvitacionController::class);
$router->add('GET',  '/api/catalogos',      CatalogoController::class);
$router->add('POST', '/api/catalogos',      CatalogoController::class);
$router->add('GET',  '/api/ping',           ActivityController::class);
$router->add('GET',  '/api/health',         HealthController::class);
$router->add('GET',  '/exportar',           ExportController::class);
$router->add('GET',  '/api/notificaciones', fn() => require view('api/notificaciones.php'));
$router->add('POST', '/api/notificaciones', fn() => require view('api/notificaciones.php'));

// ── CSRF ──────────────────────────────────────────────────────────────────────
// Todo POST lleva token, salvo lo que llega sin sesión y trae su propia
// prueba: el webhook de Meta y la API de la landing (firma HMAC o token de
// cuenta), /entrar (código de un solo uso), y las entradas que validan el
// token con un mensaje adaptado (login, activación de cuenta, recuperar y
// restablecer la contraseña).
$uri  = (string) preg_replace('#/+#', '/', '/' . ltrim((string) ($_SERVER['REQUEST_URI'] ?? '/'), '/'));
$ruta = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';

const RUTAS_POST_SIN_CSRF = [
    '/login',
    '/registro',
    '/recuperar',
    '/restablecer',
    '/meta/webhook',
    '/api/landing',
    '/entrar',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !in_array($ruta, RUTAS_POST_SIN_CSRF, true)) {
    SessionManager::exigirCsrf();
}

// ── Solo lectura ──────────────────────────────────────────────────────────────
// Una agencia con la prueba o el plan vencidos entra y ve todo, pero no
// captura: aquí se corta todo POST de su sesión. Lo de esta lista sigue
// funcionando (entrar, salir, marcar avisos como leídos, y lo que no tiene sesión).
const RUTAS_POST_SIN_PLAN = [
    '/login',
    '/logout',
    '/registro',
    '/recuperar',
    '/restablecer',
    '/meta/webhook',
    '/api/landing',
    '/entrar',
    '/api/notificaciones',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !in_array($ruta, RUTAS_POST_SIN_PLAN, true)) {
    SessionManager::start();
    if (\App\Services\Suscripcion::bloqueaEscritura()) {
        \App\Services\Suscripcion::rechazarEscritura();
    }
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
$router->dispatch($_SERVER['REQUEST_METHOD'], $uri);
