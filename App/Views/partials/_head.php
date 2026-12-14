<?php
/**
 * Partial: _head.php
 * Uso: require __DIR__ . '/../partials/_head.php';
 * Variables esperadas: $pageTitle (string)
 *
 * Define $cspNonce una sola vez para que todos los partials y la vista usen
 * el mismo valor en sus atributos nonce="". SessionManager::nonce() ya
 * devuelve siempre el mismo valor dentro de una petición.
 *
 * También publica el token CSRF y carga csrf.js, que lo adjunta a cada POST.
 * Toda pantalla con sesión pasa por aquí, así que ninguna queda sin token.
 */
$pageTitle ??= 'CRM';

if (!isset($cspNonce)) {
    $cspNonce = \App\Security\SessionManager::nonce();
}
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="<?= e(\App\Security\SessionManager::getCsrfToken()) ?>">
<title><?= e($pageTitle) ?> | <?= e(CRM_MARCA) ?></title>
<script src="<?= asset_url('js/csrf.js') ?>" nonce="<?= $cspNonce ?>"></script>
<link rel="stylesheet" href="<?= asset_url('css/styles.css') ?>">
<link rel="stylesheet" href="<?= asset_url('css/crm-theme.css') ?>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<link rel="icon" type="image/png" sizes="32x32" href="<?= asset_url('images/logo.png') ?>">
<script src="<?= asset_url('js/iconos.js') ?>" nonce="<?= $cspNonce ?>"></script>
<style nonce="<?= $cspNonce ?>">
/* ── Aliases de variables para compatibilidad con vistas del CRM ── */
:root {
    --accent-color:    var(--accent);
    --bg-secondary:    var(--bg-subtle);
    --bg-card:         #ffffff;
    --border-color:    var(--border);
    --border-radius:   var(--radius-md);
    --border-radius-sm:var(--radius-sm);
    --text-primary:    #0f172a;
    --text-secondary:  #475569;
    --text-muted:      #94a3b8;
    --success-color:   var(--success);
    --danger-color:    var(--danger);
    --warning-color:   var(--warning);
    --info-color:      var(--info);
    --success-light:   rgba(34,197,94,.12);
    --danger-light:    rgba(239,68,68,.12);
    --warning-light:   rgba(245,158,11,.12);
}
</style>
