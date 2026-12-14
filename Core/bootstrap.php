<?php
declare(strict_types=1);

/**
 * Arranque común de la aplicación.
 *
 * Lo cargan TODOS los puntos de entrada: public/index.php, los webhooks, los
 * crons de App/Cron y los scripts de bin/. Antes cada uno cargaba .env.php,
 * vendor/ y el autoloader a su manera (17 variantes), y algunos se olvidaban
 * de alguna pieza. Aquí se hace una sola vez y siempre en el mismo orden.
 *
 * Define:
 *   ROOT          Raíz del proyecto (donde viven App/, Core/, public/…).
 *   PROJECT_ROOT  Alias de ROOT que usaban los crons.
 *   STORAGE       Carpeta escribible fuera de public/ (logs, sesiones de bots,
 *                 rate limiting, locks). Nada de esto debe quedar en public/.
 */

if (defined('CRM_BOOTSTRAP')) {
    return;
}
define('CRM_BOOTSTRAP', true);

if (!defined('ROOT')) {
    define('ROOT', dirname(__DIR__));
}
if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', ROOT);
}
if (!defined('STORAGE')) {
    define('STORAGE', ROOT . '/storage');
}

// ── Configuración ─────────────────────────────────────────────────────────────
if (is_file(ROOT . '/.env.php')) {
    require_once ROOT . '/.env.php';
}

// Hora de México por defecto: citas, vencimientos y recordatorios se calculan
// con date() en PHP, y no deben depender de la zona del servidor de hosting.
date_default_timezone_set((string) (getenv('APP_TIMEZONE') ?: 'America/Mexico_City'));

// ── Errores ───────────────────────────────────────────────────────────────────
// Los errores van a storage/logs, nunca a un error_log dentro de public/ (que
// era donde PHP los dejaba por omisión en el hosting y quedaban descargables).
if (!is_dir(STORAGE . '/logs')) {
    @mkdir(STORAGE . '/logs', 0750, true);
}
ini_set('log_errors', '1');
ini_set('error_log', STORAGE . '/logs/php-errores.log');
error_reporting(E_ALL);

$crmDesarrollo = (getenv('APP_ENV') ?: 'production') === 'development';
// En la web solo se muestran en desarrollo. En CLI (crons, bin/) se ven en la
// terminal o en el log que redirige el cron.
ini_set('display_errors', (PHP_SAPI === 'cli' || $crmDesarrollo) ? '1' : '0');
ini_set('display_startup_errors', $crmDesarrollo ? '1' : '0');
unset($crmDesarrollo);

// ── Dependencias y autoload ───────────────────────────────────────────────────
if (is_file(ROOT . '/vendor/autoload.php')) {
    require_once ROOT . '/vendor/autoload.php';
}

require_once ROOT . '/Core/Autoloader.php';
require_once ROOT . '/Core/helpers.php';
