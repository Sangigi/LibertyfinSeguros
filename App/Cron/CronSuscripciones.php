<?php
declare(strict_types=1);

/**
 * App/Cron/CronSuscripciones.php
 * Avisos de vencimiento de la prueba y del plan, y limpieza de códigos y
 * tokens de la landing que ya no sirven.
 *
 * ESTRATEGIA DE EMPRESA: GLOBAL (Tenant::sinRestriccion()).
 *   Recorre `empresas` (tabla de plataforma) y encola un correo por agencia.
 *   Cada correo se sella con su empresa_id; no lee datos de negocio.
 *
 * Avisos (uno de cada tipo por fecha de vencimiento, nunca repetidos):
 *   prueba_pronto   3 días antes de que termine la prueba
 *   prueba_vencida  el día siguiente a que termina
 *   plan_pronto     5 días antes de que venza lo pagado
 *   plan_vencido    el día siguiente a que vence
 *
 * HOSTGATOR CRON (diario, 9:05):
 *   5 9 * * * /usr/local/bin/php /ruta/al/proyecto/App/Cron/CronSuscripciones.php >> /ruta/al/proyecto/storage/logs/cron_suscripciones.log 2>&1
 */

define('ROOT', dirname(__DIR__, 2));
require ROOT . '/Core/bootstrap.php';
solo_cli();

use App\Security\Roles;
use App\Security\Tenant;
use App\Services\BienvenidaCorreo;
use App\Services\CuentaLanding;
use App\Services\Suscripcion;
use App\Support\Landing;
use Database\Connection;

$log = static function (string $m): void {
    echo date('[Y-m-d H:i:s] ') . '[CronSuscripciones] ' . $m . PHP_EOL;
};

Tenant::sinRestriccion(static function () use ($log): void {
    $db  = Connection::getConnection();
    $hoy = new DateTimeImmutable('today');

    $empresas = $db->query(
        "SELECT id, nombre, correo_contacto, contacto_nombre, prueba_hasta, pagado_hasta, aviso_suscripcion
           FROM empresas
          WHERE activo = 1 AND eliminado_en IS NULL
            AND (prueba_hasta IS NOT NULL OR pagado_hasta IS NOT NULL)"
    )->fetchAll(PDO::FETCH_ASSOC);

    $admin = $db->prepare(
        'SELECT correo, nombre FROM agentes WHERE empresa_id = ? AND rol = ? AND COALESCE(activo,1) = 1 ORDER BY id LIMIT 1'
    );
    $marcar = $db->prepare('UPDATE empresas SET aviso_suscripcion = ? WHERE id = ?');

    $enviados = 0;
    foreach ($empresas as $e) {
        $s    = Suscripcion::estadoDe($e, $hoy);
        $dias = $s['dias'];
        $tipo = null;

        if ($s['estado'] === Suscripcion::PRUEBA && $dias !== null && $dias <= 3) {
            $tipo = 'prueba_pronto';
        } elseif ($s['estado'] === Suscripcion::ACTIVA && $dias !== null && $dias <= 5) {
            $tipo = 'plan_pronto';
        } elseif ($s['estado'] === Suscripcion::VENCIDA) {
            // Venció lo último que tuvo: si nunca pagó fue la prueba.
            $tipo = $e['pagado_hasta'] === null ? 'prueba_vencida' : 'plan_vencido';
        }

        if ($tipo === null) {
            continue;
        }

        // Un aviso por tipo y por fecha de vencimiento: si paga y vuelve a
        // vencer, la fecha cambia y vuelve a avisarse.
        $marca = $tipo . ':' . $s['vence'];
        if ($e['aviso_suscripcion'] === $marca) {
            continue;
        }

        $admin->execute([(int) $e['id'], Roles::SUPERADMIN]);
        $a      = $admin->fetch(PDO::FETCH_ASSOC) ?: [];
        $correo = (string) ($a['correo'] ?? $e['correo_contacto'] ?? '');
        if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            continue;
        }

        BienvenidaCorreo::aviso(
            (int) $e['id'],
            $correo,
            (string) ($a['nombre'] ?? $e['contacto_nombre'] ?? ''),
            (string) $e['nombre'],
            $tipo,
            (string) $s['vence'],
            Landing::url('acceso/seguros/?ir=pagar')
        );
        $marcar->execute([$marca, (int) $e['id']]);
        $enviados++;
    }

    $purgados = CuentaLanding::purgar();
    $log("avisos: {$enviados} · códigos/tokens purgados: {$purgados}");
});
