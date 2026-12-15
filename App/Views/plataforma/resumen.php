<?php
declare(strict_types=1);

use App\Models\PlataformaModel;
use App\Security\Roles;
use App\Security\SessionManager;
use App\Services\Suscripcion;

/**
 * Panel de ventas del propietario: lo que vende la plataforma y lo que venden
 * las agencias. Solo lectura. Detrás de Roles::EMPRESAS_VER, como Empresas.
 */

SessionManager::requireAuth('/login');
SessionManager::requirePermiso(Roles::EMPRESAS_VER, '/dashboard');

$dias = (int) ($_GET['dias'] ?? 30);
if (!in_array($dias, [7, 30, 90, 365], true)) {
    $dias = 30;
}

$modelo = new PlataformaModel();
try {
    $pl = $modelo->plataforma();
    $ag = $modelo->agencias($dias);
    $falta = '';
} catch (\Throwable $e) {
    error_log('[plataforma/resumen] ' . $e->getMessage());
    $falta = 'No se pudieron leer los números. ¿Ya corriste `php bin/migrate.php up`?';
}

$pageTitle = 'Ventas';
$h   = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$mx  = static fn(float $v, int $dec = 0): string => '$' . number_format($v, $dec);
$pct = static fn(?float $v): string => $v === null ? '—' : number_format($v, 1) . '%';
$fecha = static fn(?string $v): string => $v ? date('d/m/Y', strtotime($v)) : '—';
$ramos = ['autos' => 'Autos', 'vida' => 'Vida', 'gastos_medicos' => 'Gastos médicos', 'empresas' => 'Empresas', 'sin_ramo' => 'Sin ramo'];
$badge = [
    Suscripcion::PRUEBA          => 'v-prueba',
    Suscripcion::ACTIVA          => 'v-activa',
    Suscripcion::VENCIDA         => 'v-vencida',
    Suscripcion::SIN_VENCIMIENTO => 'v-sin',
];

/** Barras horizontales: [[etiqueta, valor, texto]], escaladas al mayor. */
$barras = static function (array $filas) use ($h): string {
    $max = max(array_map(static fn($f) => (float) $f[1], $filas) ?: [0]) ?: 1;
    $out = '<div class="barras">';
    foreach ($filas as [$etq, $val, $txt]) {
        $w = max(1, (int) round(100 * (float) $val / $max));
        $out .= '<div class="barra"><span class="etq">' . $h($etq) . '</span>'
              . '<span class="pista"><span class="relleno" style="width:' . $w . '%"></span></span>'
              . '<span class="val">' . $h($txt) . '</span></div>';
    }
    return $out . '</div>';
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <?php require __DIR__ . '/../partials/_head.php'; ?>
    <style nonce="<?= $h($cspNonce) ?>">
        .ven-wrap        { padding: 24px; max-width: 1240px; }
        .ven-wrap h1     { font-size: 22px; margin: 0 0 4px; }
        .ven-wrap h2     { font-size: 17px; margin: 0 0 14px; }
        .ven-sub         { color: #64748b; font-size: 13px; margin: 0 0 20px; }
        .ven-sec         { margin-bottom: 34px; }
        .ven-kpis        { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .ven-kpi         { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; }
        .ven-kpi b       { display: block; font-size: 24px; line-height: 1.15; }
        .ven-kpi span    { color: #64748b; font-size: 12.5px; }
        .ven-kpi small   { display: block; color: #94a3b8; font-size: 11.5px; margin-top: 2px; }
        .ven-grid        { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; }
        .ven-card        { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px; min-width: 0; }
        .ven-card h3     { font-size: 14px; margin: 0 0 12px; }
        .ven-tabla       { width: 100%; border-collapse: collapse; font-size: 13px; }
        .ven-tabla th    { text-align: left; color: #64748b; font-weight: 600; font-size: 12px; padding: 8px 10px; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
        .ven-tabla td    { padding: 9px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
        .ven-tabla td.n, .ven-tabla th.n { text-align: right; font-variant-numeric: tabular-nums; }
        .ven-scroll      { overflow-x: auto; }
        .ven-vacio       { color: #94a3b8; font-size: 13px; padding: 6px 0; }
        .ven-tag         { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
        .v-prueba        { background: #dbeafe; color: #1e40af; }
        .v-activa        { background: #dcfce7; color: #166534; }
        .v-vencida       { background: #fee2e2; color: #991b1b; }
        .v-sin           { background: #f1f5f9; color: #475569; }
        .ven-dias        { display: flex; gap: 6px; margin: 0 0 16px; flex-wrap: wrap; }
        .ven-dias a      { padding: 5px 12px; border: 1px solid #cbd5e1; border-radius: 999px; font-size: 13px; color: #0f172a; text-decoration: none; background: #fff; }
        .ven-dias a.on   { background: #0f172a; color: #fff; border-color: #0f172a; }
        .barras          { display: flex; flex-direction: column; gap: 7px; }
        .barra           { display: grid; grid-template-columns: minmax(90px, 32%) 1fr auto; gap: 10px; align-items: center; font-size: 13px; }
        .barra .etq      { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .barra .pista    { background: #f1f5f9; border-radius: 4px; height: 10px; overflow: hidden; }
        .barra .relleno  { display: block; height: 100%; background: #0f172a; border-radius: 4px; }
        .barra .val      { font-variant-numeric: tabular-nums; color: #334155; white-space: nowrap; }
        .meses           { display: flex; align-items: flex-end; gap: 6px; height: 150px; padding-top: 8px; }
        .mes             { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; min-width: 0; }
        .mes .col        { width: 100%; max-width: 34px; display: flex; flex-direction: column-reverse; }
        .mes .seg        { display: block; width: 100%; }
        .mes .seg.a      { background: #0f172a; }
        .mes .seg.b      { background: #94a3b8; }
        .mes .seg.c      { background: #16a34a; }
        .mes small       { font-size: 10.5px; color: #64748b; margin-top: 5px; }
        .mes b           { font-size: 10.5px; color: #334155; font-weight: 600; margin-bottom: 3px; }
        .leyenda         { display: flex; gap: 14px; font-size: 12px; color: #475569; margin-top: 10px; }
        .leyenda i       { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 5px; vertical-align: -1px; }
        .ven-aviso       { background: #fef3c7; color: #92400e; padding: 12px 14px; border-radius: 9px; font-size: 14px; }
    </style>
</head>
<body>

<?php require __DIR__ . '/../partials/_navbar.php'; ?>

<main class="main-content ven-wrap">

    <h1>Ventas</h1>
    <p class="ven-sub">Lo que vende la plataforma y lo que venden las agencias. Las cifras incluyen a todas las agencias activas.</p>

<?php if ($falta !== ''): ?>
    <p class="ven-aviso"><?= $h($falta) ?></p>
<?php else: ?>

    <!-- ── Plataforma ───────────────────────────────────────────────────── -->
    <section class="ven-sec">
        <h2>Ventas de la plataforma</h2>

        <div class="ven-kpis">
            <div class="ven-kpi"><b><?= $mx($pl['mrr']) ?></b><span>Ingreso mensual recurrente</span><small>Agencias pagando, prorrateado por mes, con IVA</small></div>
            <div class="ven-kpi"><b><?= $mx((float) $pl['ingreso_mes']) ?></b><span>Cobrado este mes</span><small>Con IVA</small></div>
            <div class="ven-kpi"><b><?= $mx((float) $pl['ingreso_12m']) ?></b><span>Cobrado en 12 meses</span></div>
            <div class="ven-kpi"><b><?= (int) $pl['estados'][Suscripcion::ACTIVA] ?></b><span>Agencias pagando</span></div>
            <div class="ven-kpi"><b><?= (int) $pl['estados'][Suscripcion::PRUEBA] ?></b><span>En prueba</span></div>
            <div class="ven-kpi"><b><?= (int) $pl['estados'][Suscripcion::VENCIDA] ?></b><span>Vencidas (solo lectura)</span></div>
            <div class="ven-kpi"><b><?= $pct($pl['conversion']) ?></b><span>De prueba a pago</span>
                <small><?= (int) $pl['pruebas_pagaron'] ?> de <?= (int) $pl['pruebas_terminadas'] ?> pruebas terminadas (180 días)</small></div>
            <?php if ((int) $pl['estados'][Suscripcion::SIN_VENCIMIENTO] > 0): ?>
            <div class="ven-kpi"><b><?= (int) $pl['estados'][Suscripcion::SIN_VENCIMIENTO] ?></b><span>Sin vencimiento</span><small>Sin fechas de plan: no pagan ni vencen</small></div>
            <?php endif; ?>
        </div>

        <div class="ven-grid">
            <div class="ven-card">
                <h3>Altas por mes</h3>
                <?php $maxAltas = max(1, ...array_values(array_map(static fn($m) => $m['landing'] + $m['panel'], $pl['meses']))); ?>
                <div class="meses">
                <?php foreach ($pl['meses'] as $mes => $m): $t = $m['landing'] + $m['panel']; ?>
                    <div class="mes" title="<?= $h($mes) ?>: <?= (int) $m['landing'] ?> desde la landing, <?= (int) $m['panel'] ?> desde el panel">
                        <?php if ($t > 0): ?><b><?= $t ?></b><?php endif; ?>
                        <div class="col">
                            <span class="seg a" style="height:<?= round(110 * $m['landing'] / $maxAltas) ?>px"></span>
                            <span class="seg b" style="height:<?= round(110 * $m['panel'] / $maxAltas) ?>px"></span>
                        </div>
                        <small><?= $h(substr($mes, 5)) ?></small>
                    </div>
                <?php endforeach; ?>
                </div>
                <div class="leyenda"><span><i style="background:#0f172a"></i>Desde la landing</span><span><i style="background:#94a3b8"></i>Desde el panel</span></div>
            </div>

            <div class="ven-card">
                <h3>Cobrado por mes</h3>
                <?php $maxIng = max(1, ...array_values(array_map(static fn($m) => $m['ingreso'], $pl['meses']))); ?>
                <div class="meses">
                <?php foreach ($pl['meses'] as $mes => $m): ?>
                    <div class="mes" title="<?= $h($mes) ?>: <?= $mx((float) $m['ingreso'], 2) ?>">
                        <?php if ($m['ingreso'] > 0): ?><b><?= $h(number_format($m['ingreso'] / 1000, 1)) ?>k</b><?php endif; ?>
                        <div class="col"><span class="seg c" style="height:<?= round(110 * $m['ingreso'] / $maxIng) ?>px"></span></div>
                        <small><?= $h(substr($mes, 5)) ?></small>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>

            <div class="ven-card">
                <h3>Vencen en los próximos 7 días</h3>
                <?php if (!$pl['por_vencer']): ?>
                    <p class="ven-vacio">Ninguna.</p>
                <?php else: ?>
                <div class="ven-scroll"><table class="ven-tabla">
                    <thead><tr><th>Agencia</th><th>Estado</th><th>Vence</th><th>Contacto</th></tr></thead>
                    <tbody>
                    <?php foreach ($pl['por_vencer'] as $e): ?>
                        <tr>
                            <td><?= $h($e['nombre']) ?></td>
                            <td><span class="ven-tag <?= $badge[$e['suscripcion']['estado']] ?>"><?= $h($e['suscripcion']['etiqueta']) ?></span></td>
                            <td><?= $fecha($e['suscripcion']['vence']) ?></td>
                            <td><?= $h($e['contacto_nombre'] ?: '') ?><br><small><?= $h($e['correo_contacto']) ?> · <?= $h($e['telefono']) ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>

            <div class="ven-card">
                <h3>Distribuidores</h3>
                <?php if (!$pl['distribuidores']): ?>
                    <p class="ven-vacio">Ninguna agencia ha llegado con código de distribuidor.</p>
                <?php else: ?>
                <table class="ven-tabla">
                    <thead><tr><th>Código</th><th class="n">Altas</th><th class="n">Pagando</th></tr></thead>
                    <tbody>
                    <?php foreach ($pl['distribuidores'] as $d): ?>
                        <tr><td><?= $h($d['ref']) ?></td><td class="n"><?= (int) $d['altas'] ?></td><td class="n"><?= (int) $d['pagando'] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>

            <div class="ven-card">
                <h3>Últimos pagos</h3>
                <?php if (!$pl['ultimos_pagos']): ?>
                    <p class="ven-vacio">Todavía no hay pagos.</p>
                <?php else: ?>
                <div class="ven-scroll"><table class="ven-tabla">
                    <thead><tr><th>Fecha</th><th>Agencia</th><th class="n">Monto</th><th>Cubre hasta</th></tr></thead>
                    <tbody>
                    <?php foreach ($pl['ultimos_pagos'] as $p): ?>
                        <tr>
                            <td><?= $fecha($p['pagado_en']) ?></td>
                            <td><?= $h($p['agencia']) ?><br><small><?= $h($p['origen'] === 'pos' ? 'En línea' : 'Registrado a mano') ?><?= $p['metodo'] ? ' · ' . $h($p['metodo']) : '' ?></small></td>
                            <td class="n"><?= $p['monto'] !== null ? $mx((float) $p['monto'], 2) : 'Cortesía' ?></td>
                            <td><?= $fecha($p['cubre_hasta']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ── Agencias ─────────────────────────────────────────────────────── -->
    <section class="ven-sec">
        <h2>Ventas de las agencias</h2>
        <nav class="ven-dias" aria-label="Periodo">
            <?php foreach ([7 => '7 días', 30 => '30 días', 90 => '90 días', 365 => '12 meses'] as $d => $etq): ?>
                <a href="/plataforma?dias=<?= $d ?>" class="<?= $d === $dias ? 'on' : '' ?>"><?= $etq ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="ven-kpis">
            <div class="ven-kpi"><b><?= number_format($ag['totales']['leads']) ?></b><span>Clientes nuevos</span></div>
            <div class="ven-kpi"><b><?= number_format($ag['totales']['cotizaciones']) ?></b><span>Cotizaciones</span></div>
            <div class="ven-kpi"><b><?= number_format($ag['totales']['polizas']) ?></b><span>Pólizas emitidas</span></div>
            <div class="ven-kpi"><b><?= $mx($ag['totales']['prima']) ?></b><span>Prima emitida</span></div>
            <div class="ven-kpi"><b><?= $pct($ag['totales']['conversion']) ?></b><span>Pólizas por cliente nuevo</span></div>
        </div>

        <div class="ven-card" style="margin-bottom:16px">
            <h3>Por agencia</h3>
            <div class="ven-scroll"><table class="ven-tabla">
                <thead><tr>
                    <th>Agencia</th><th>Plan</th><th class="n">Usuarios</th><th class="n">Clientes nuevos</th>
                    <th class="n">Cotizaciones</th><th class="n">Pólizas</th><th class="n">Prima</th><th class="n">Conversión</th><th>Último acceso</th>
                </tr></thead>
                <tbody>
                <?php foreach ($ag['por_agencia'] as $a): ?>
                    <tr>
                        <td><?= $h($a['nombre']) ?></td>
                        <td><span class="ven-tag <?= $badge[$a['suscripcion']['estado']] ?>"><?= $h($a['suscripcion']['etiqueta']) ?></span></td>
                        <td class="n"><?= (int) $a['usuarios'] ?></td>
                        <td class="n"><?= number_format($a['leads']) ?></td>
                        <td class="n"><?= number_format($a['cotizaciones']) ?></td>
                        <td class="n"><?= number_format($a['polizas']) ?></td>
                        <td class="n"><?= $mx((float) $a['prima']) ?></td>
                        <td class="n"><?= $pct($a['conversion']) ?></td>
                        <td><?= $fecha($a['ultimo_acceso']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$ag['por_agencia']): ?>
                    <tr><td colspan="9" class="ven-vacio">Todavía no hay agencias.</td></tr>
                <?php endif; ?>
                </tbody>
            </table></div>
        </div>

        <div class="ven-grid">
            <div class="ven-card">
                <h3>Prima por ramo</h3>
                <?= $ag['ramos']
                    ? $barras(array_map(static fn($r) => [$ramos[$r['clave']] ?? ucfirst(str_replace('_', ' ', (string) $r['clave'])), $r['prima'], $mx((float) $r['prima']) . ' · ' . (int) $r['n']], $ag['ramos']))
                    : '<p class="ven-vacio">Sin pólizas en el periodo.</p>' ?>
            </div>
            <div class="ven-card">
                <h3>Prima por aseguradora</h3>
                <?= $ag['aseguradoras']
                    ? $barras(array_map(static fn($r) => [(string) $r['clave'], $r['prima'], $mx((float) $r['prima']) . ' · ' . (int) $r['n']], $ag['aseguradoras']))
                    : '<p class="ven-vacio">Sin pólizas en el periodo.</p>' ?>
            </div>
            <div class="ven-card">
                <h3>Asesores que más vendieron</h3>
                <?php if (!$ag['asesores']): ?>
                    <p class="ven-vacio">Sin pólizas en el periodo.</p>
                <?php else: ?>
                <table class="ven-tabla">
                    <thead><tr><th>Asesor</th><th>Agencia</th><th class="n">Pólizas</th><th class="n">Prima</th></tr></thead>
                    <tbody>
                    <?php foreach ($ag['asesores'] as $s): ?>
                        <tr>
                            <td><?= $h(trim($s['nombre'] . ' ' . $s['apellido'])) ?></td>
                            <td><?= $h($s['agencia']) ?></td>
                            <td class="n"><?= (int) $s['n'] ?></td>
                            <td class="n"><?= $mx((float) $s['prima']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </section>

<?php endif; ?>

</main>
</body>
</html>
