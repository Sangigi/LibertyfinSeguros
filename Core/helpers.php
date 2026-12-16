<?php

declare(strict_types=1);

/**
 * Funciones globales de apoyo para vistas, controladores y crons.
 *
 * Todo lo que depende de la instalación (dominio, correos, teléfonos, IDs de
 * anuncios) se lee aquí desde .env.php. Antes estaba escrito en el código en
 * decenas de lugares y por eso el CRM no se podía desplegar en otro dominio
 * sin buscar y reemplazar a mano.
 */

/** Nombre del producto que se muestra en pantallas, correos y bots. */
const CRM_MARCA = 'CRM Seguros';

/**
 * Razón social del responsable (avisos legales y de privacidad).
 * EMPRESA_RAZON_SOCIAL en .env.php; si falta, el nombre del producto.
 */
function razon_social(): string
{
    return (string) (getenv('EMPRESA_RAZON_SOCIAL') ?: CRM_MARCA);
}

/**
 * Escapa texto para HTML (contenido y atributos).
 * Acepta null y números para poder usarse directamente con columnas de BD.
 */
function e(mixed $valor): string
{
    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Fecha de la BD con formato para mostrar ('d/m/Y' por defecto).
 * Si viene vacía, nula o no se puede leer, devuelve $vacio en lugar de
 * romper la vista (con strict_types, strtotime(null) es un TypeError).
 */
function fecha_mx(mixed $valor, string $formato = 'd/m/Y', string $vacio = '—'): string
{
    if ($valor === null || $valor === '' || str_starts_with((string) $valor, '0000-00-00')) return $vacio;
    $ts = strtotime((string) $valor);
    return $ts === false ? $vacio : date($formato, $ts);
}

/**
 * URL absoluta del sitio.
 *
 * Usa APP_URL de .env.php. Si no está definida y hay una petición web, se
 * deduce del host actual; en CLI (crons, bots) APP_URL es obligatoria para
 * que los enlaces de correos y mensajes apunten al dominio correcto.
 */
function url(string $ruta = ''): string
{
    $base = rtrim((string) (getenv('APP_URL') ?: ''), '/');

    if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
        $esquema = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base    = $esquema . '://' . $_SERVER['HTTP_HOST'];
    }

    return $base . ($ruta === '' ? '' : '/' . ltrim($ruta, '/'));
}

/**
 * Datos de contacto públicos de la instalación.
 *
 *   correo     CONTACT_EMAIL (o SMTP_FROM)      — avisos de leads y contacto
 *   privacidad PRIVACY_EMAIL (o el de contacto) — derechos ARCO
 *   telefono   CONTACT_PHONE                    — texto visible, p. ej. 55 1234 5678
 *   tel        CONTACT_PHONE solo dígitos con +52, para enlaces tel:
 */
function contacto(string $dato): string
{
    $correo = (string) (getenv('CONTACT_EMAIL') ?: getenv('SMTP_FROM') ?: '');

    return match ($dato) {
        'correo'     => $correo,
        'privacidad' => (string) (getenv('PRIVACY_EMAIL') ?: $correo),
        'telefono'   => (string) (getenv('CONTACT_PHONE') ?: ''),
        'tel'        => telefono_enlace((string) (getenv('CONTACT_PHONE') ?: '')),
        default      => throw new InvalidArgumentException("Dato de contacto desconocido: {$dato}"),
    };
}

/** "55 1234 5678" → "+525512345678" (México por omisión si vienen 10 dígitos). */
function telefono_enlace(string $telefono): string
{
    $digitos = preg_replace('/\D+/', '', $telefono);

    if ($digitos === '') {
        return '';
    }

    return '+' . (strlen($digitos) === 10 ? '52' . $digitos : $digitos);
}

/**
 * Ruta pública de un archivo estático, con versión para invalidar la caché
 * del navegador cuando el archivo cambia.
 *
 * Prefijo opcional cuando el DocumentRoot no es public/: ASSET_PREFIX=/public
 */
function asset_url(string $path): string
{
    $prefix = rtrim((string) (getenv('ASSET_PREFIX') ?: ''), '/');
    $path   = '/' . ltrim($path, '/');

    $archivo = (defined('ROOT') ? ROOT : dirname(__DIR__)) . '/public' . $path;
    $version = is_file($archivo) ? '?v=' . filemtime($archivo) : '';

    return $prefix . $path . $version;
}

/**
 * Ícono SVG del sprite public/svg/iconos.svg (Bootstrap Icons).
 *
 * Toma el tamaño y el color del texto que lo rodea. $clase añade clases
 * propias, por ejemplo para colorearlo. En JS, iconoSvg() de
 * public/js/iconos.js genera el mismo marcado.
 */
function icono(string $nombre, string $clase = ''): string
{
    return '<svg class="' . e(trim('ico ' . $clase)) . '"'
        . ' width="1em" height="1em" fill="currentColor" aria-hidden="true"'
        . ' style="vertical-align:-.125em;flex-shrink:0">'
        . '<use href="' . asset_url('svg/iconos.svg') . '#' . e($nombre) . '"/></svg>';
}

/** Detiene el script si no se ejecuta desde la línea de comandos (crons, bin/). */
function solo_cli(): void
{
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        http_response_code(404);
        exit;
    }
}
