<?php
declare(strict_types=1);

/**
 * Inicio común de las pantallas de acceso (login, recuperar, restablecer,
 * activación). Abre la página, pone la marca y abre la tarjeta; la cierra
 * _acceso_abajo.php. Antes de incluirlo: $tituloAcceso.
 */

if (!function_exists('acc_icono')) {
    /** Íconos de trazo, del mismo juego que el login del POS. */
    function acc_icono(string $nombre, string $clase = ''): string
    {
        $trazos = [
            'correo'   => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="m3 7 9 6 9-6"/>',
            'candado'  => '<rect x="4" y="10.5" width="16" height="10" rx="2.5"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
            'ojo'      => '<path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="2.8"/>',
            'flecha'   => '<path d="M5 12h13M13 6l6 6-6 6"/>',
            'persona'  => '<circle cx="12" cy="8" r="3.6"/><path d="M4.5 20c.9-3.6 4-5.6 7.5-5.6s6.6 2 7.5 5.6"/>',
            'telefono' => '<path d="M5 4h3.2l1.6 4.2-2 1.3a11 11 0 0 0 6.7 6.7l1.3-2L20 15.8V19a1.6 1.6 0 0 1-1.7 1.6A16.4 16.4 0 0 1 3.4 5.7 1.6 1.6 0 0 1 5 4Z"/>',
        ];
        $grosor = $nombre === 'flecha' ? '2.2' : '1.9';
        return '<svg' . ($clase !== '' ? ' class="' . $clase . '"' : '') . ' viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-width="' . $grosor . '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($trazos[$nombre] ?? '') . '</svg>';
    }
}

$tituloAcceso = (string) ($tituloAcceso ?? 'Iniciar sesión');
$inicioLanding = \App\Support\Landing::url();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars($tituloAcceso, ENT_QUOTES, 'UTF-8') ?> | Libertyfin Seguros</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Google+Sans:wght@400;500;700&amp;family=Inter:wght@400;500;700&amp;display=swap">
    <link rel="stylesheet" href="<?= asset_url('css/acceso.css') ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= asset_url('images/logo.png') ?>">
</head>
<body class="acc">
<main class="acc-main">
    <div class="acc-col">
        <a class="acc-marca" href="<?= htmlspecialchars($inicioLanding, ENT_QUOTES, 'UTF-8') ?>" aria-label="Libertyfin Seguros · Volver al inicio">
            <span class="acc-marca-a">Libertyfin</span>
            <span class="acc-marca-b">SEGUROS</span>
        </a>
        <div class="acc-tarjeta">
