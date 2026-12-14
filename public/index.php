<?php
declare(strict_types=1);

/**
 * Front controller: toda petición web que no sea un archivo estático o un
 * webhook pasa por aquí.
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
    ClientController,
    CitaController,
    ConfigController,
    ExportController,
    HorasOcupadasController,
    ActivityController,
    HealthController,
    EmpresaController,
    InvitacionController,
    CatalogoController
};
use App\Controllers\FileController;
use App\Controllers\VidaSolicitudController;

$router->add('POST', '/api/vida-solicitud', VidaSolicitudController::class);
$router->add('GET',  '/archivo',            FileController::class);

// ── Rutas públicas ────────────────────────────────────────────────────────────
// El subdominio abre directo en el login. Con sesión iniciada, login.php
// manda a cada quien a su pantalla de inicio. El sitio público queda en /inicio.
$router->add('GET',  '/',           fn() => require view('public/login.php'));
$router->add('GET',  '/inicio',     fn() => require view('public/landing.php'));
$router->add('GET',  '/login',      fn() => require view('public/login.php'));
$router->add('POST', '/login',      LoginController::class);
$router->add('GET',  '/logout',     LogoutController::class);
$router->add('POST', '/logout',     LogoutController::class);
$router->add('GET',  '/formulario', fn() => require view('public/form_client.php'));

// Activación de cuenta por invitación. Es pública porque quien la usa todavía
// no tiene cuenta: el token del enlace es lo que autoriza, y sin uno válido la
// página no hace nada.
$router->add('GET',  '/registro',   fn() => require view('public/registro.php'));
$router->add('POST', '/registro',   fn() => require view('public/registro.php'));

// El blog vive fuera del CRM; si BLOG_URL no está configurada, /blog no existe.
$router->add('GET', '/blog', function () {
    $blog = (string) (getenv('BLOG_URL') ?: '');
    if ($blog === '') {
        http_response_code(404);
        require view('errors/404.php');
        return;
    }
    header('Location: ' . $blog, true, 302);
    exit;
});

$router->add('GET', '/campana-vehicular', fn() => require view('public/campana_vehicular.php'));

// ── Landings de seguros ───────────────────────────────────────────────────────
$router->add('GET', '/seguros/autos',                   fn() => require view('public/seguros/autos.php'));
$router->add('GET', '/seguros/vida',                    fn() => require view('public/seguros/vida.php'));
$router->add('GET', '/seguros/gmm',                     fn() => require view('public/seguros/gmm.php'));
$router->add('GET', '/seguros/gastos-medicos-mayores',  fn() => require view('public/seguros/gmm.php'));
$router->add('GET', '/seguros/empresas',                fn() => require view('public/seguros/empresas.php'));
$router->add('GET', '/seguros/corporativo',             fn() => require view('public/seguros/empresas.php'));
$router->add('GET', '/autos',           fn() => require view('public/seguros/autos.php'));
$router->add('GET', '/vida',            fn() => require view('public/seguros/vida.php'));
$router->add('GET', '/gmm',             fn() => require view('public/seguros/gmm.php'));
$router->add('GET', '/gastos-medicos',  fn() => require view('public/seguros/gmm.php'));
$router->add('GET', '/empresas',        fn() => require view('public/seguros/empresas.php'));
$router->add('GET', '/corporativo',     fn() => require view('public/seguros/empresas.php'));
$router->add('GET', '/terminos',  fn() => require view('public/legales/terminos.php'));
$router->add('GET', '/condiciones',  fn() => require view('public/legales/condiciones.php'));
$router->add('GET', '/aviso-privacidad',  fn() => require view('public/legales/aviso-privacidad.php'));

// ── Partials ──────────────────────────────────────────────────────────────────
$router->add('GET', '/chat', fn() => require view('partials/_chat.php'));

// ── Webhooks externos (no requieren sesión) ───────────────────────────────────
// Telegram entra directo a public/telegram/telegram_webhook.php (ver .htaccess).
$router->add('GET',  '/whatsapp/webhook', fn() => require ROOT . '/public/whatsapp/whatsapp_webhook.php');
$router->add('POST', '/whatsapp/webhook', fn() => require ROOT . '/public/whatsapp/whatsapp_webhook.php');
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

$router->add('GET',  '/api/clientes',     ClientController::class);
$router->add('POST', '/api/clientes',     ClientController::class);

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
$router->add('GET',  '/plataforma/empresas', fn() => require view('plataforma/empresas.php'));

// ── API / AJAX ────────────────────────────────────────────────────────────────
$router->add('GET',  '/horas-ocupadas',     HorasOcupadasController::class);
$router->add('GET',  '/api/horas-ocupadas', HorasOcupadasController::class);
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
// Todo POST lleva token, salvo las entradas que no tienen sesión que proteger
// (formularios públicos de leads, webhooks) o que validan el suyo propio con
// un mensaje adaptado (login, activación de cuenta).
$uri  = (string) preg_replace('#/+#', '/', '/' . ltrim((string) ($_SERVER['REQUEST_URI'] ?? '/'), '/'));
$ruta = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';

const RUTAS_POST_SIN_CSRF = [
    '/login',
    '/registro',
    '/api/clientes',          // formulario público de cotización
    '/api/vida-solicitud',    // formularios públicos de vida, GMM, empresas y campaña
    '/whatsapp/webhook',
    '/meta/webhook',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !in_array($ruta, RUTAS_POST_SIN_CSRF, true)) {
    SessionManager::exigirCsrf();
}

// ── Dispatch ──────────────────────────────────────────────────────────────────
$router->dispatch($_SERVER['REQUEST_METHOD'], $uri);
