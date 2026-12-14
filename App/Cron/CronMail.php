<?php
declare(strict_types=1);

/**
 * App/Cron/CronMail.php
 * Procesa la cola de emails pendientes en la tabla mail_queue.
 *
 * ESTRATEGIA DE EMPRESA: GLOBAL (Tenant::sinRestriccion()).
 *   Es un proceso de infraestructura: vacía la cola de toda la plataforma y
 *   no crea datos de negocio. Cada correo ya trae su destinatario y su
 *   empresa_id desde que se encoló; aquí solo se envía y se marca el
 *   resultado sobre la fila que ya existe. Recorrer empresa por empresa
 *   abriría una conexión SMTP por empresa sin ganar aislamiento alguno.
 *
 * HOSTGATOR CRON (cada minuto):
 *   * * * * * /usr/local/bin/php /ruta/al/proyecto/App/Cron/CronMail.php >> /ruta/al/proyecto/storage/logs/cron_mail.log 2>&1
 *
 * DESARROLLO LOCAL (ejecutar manualmente o con Task Scheduler):
 *   php App/Cron/CronMail.php
 *
 * El script procesa hasta 20 emails por ejecución con backoff exponencial
 *   en los reintentos (intento 2 → 5 min, intento 3 → 30 min).
 *
 * Envía un máximo de 20 correos por minuto — suficiente para el volumen
 * actual sin saturar el límite de Hostgator (500/hora).
 */

define('ROOT', dirname(__DIR__, 2));
require ROOT . '/Core/bootstrap.php';
solo_cli();

// PHPMailer viene de Composer.
if (!is_file(ROOT . '/vendor/autoload.php')) {
    file_put_contents(STORAGE . '/logs/cron_mail.log', date('[Y-m-d H:i:s] ') . "[CronMail] vendor/autoload.php no encontrado. Ejecuta composer install.\n", FILE_APPEND);
    exit(1);
}

use App\Security\Tenant;
use App\Services\MailQueue;

// ── Log ───────────────────────────────────────────────────────────────────────
$logsDir = STORAGE . '/logs';
if (!is_dir($logsDir)) mkdir($logsDir, 0755, true);
$logFile = $logsDir . '/cron_mail.log';

function log_cron_mail(string $msg, string $file): void
{
    $line = date('[Y-m-d H:i:s] ') . $msg . "\n";
    file_put_contents($file, $line, FILE_APPEND);
}

// Rotar si supera 5 MB
if (file_exists($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
    rename($logFile, $logFile . '.' . date('Y-m-d') . '.bak');
}

$start = microtime(true);

try {
    // La cola es de toda la plataforma: se declara explícitamente en vez de
    // depender de que no haya empresa en contexto.
    Tenant::sinRestriccion(static fn() => MailQueue::flush(batchSize: 20));
} catch (\Throwable $e) {
    log_cron_mail('[CronMail] ERROR: ' . $e->getMessage(), $logFile);
    exit(1);
}

$elapsed = round((microtime(true) - $start) * 1000);
log_cron_mail('[CronMail] OK en ' . $elapsed . ' ms', $logFile);