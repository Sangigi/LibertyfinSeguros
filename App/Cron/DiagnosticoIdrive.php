<?php

declare(strict_types=1);

/**
 * App/Cron/DiagnosticoIdrive.php
 * Diagnóstico de la integración con iDrive E2: credenciales, conexión,
 * carpetas y un archivo pendiente de ejemplo.
 *
 * ESTRATEGIA DE EMPRESA: GLOBAL, y de solo lectura.
 *   No escribe nada ni genera datos: comprueba infraestructura compartida
 *   (bucket, credenciales, carpeta uploads/). La única consulta lee un
 *   archivo pendiente cualquiera para verificar que el registro de la base
 *   se corresponde con un archivo en disco, sin importar de qué empresa sea.
 */

use Aws\S3\S3Client;
use Database\Connection;

define('ROOT', dirname(__DIR__, 2));
require ROOT . '/Core/bootstrap.php';
solo_cli();
define('UPLOADS_ROOT', ROOT . '/uploads');

echo "\n";
echo 'PROJECT_ROOT: ' . PROJECT_ROOT . "\n";
echo 'UPLOADS_ROOT: ' . UPLOADS_ROOT . "\n\n";

$archivos = [
    PROJECT_ROOT . '/.env.php',
    PROJECT_ROOT . '/Core/Autoloader.php',
    PROJECT_ROOT . '/vendor/autoload.php',
];
foreach ($archivos as $f) {
    echo (file_exists($f) ? 'OK ' : 'NO ') . $f . "\n";
}

if (!class_exists(S3Client::class)) {
    echo "ERROR: falta el AWS SDK. Ejecuta composer install.\n";
    exit(1);
}

echo "\n--- Credenciales iDrive ---\n";
$endpoint  = getenv('IDRIVE_ENDPOINT') ?: 's3.us-west-2.idrivee2.com';
$bucket    = getenv('IDRIVE_BUCKET') ?: 'crmseguros';
$region    = getenv('IDRIVE_REGION') ?: 'us-west-2';
$keyId     = getenv('IDRIVE_KEY_ID') ?: '';
$keySecret = getenv('IDRIVE_KEY_SECRET') ?: '';

if ($keyId === '' || $keySecret === '') {
    echo "ERROR: Definir IDRIVE_KEY_ID e IDRIVE_KEY_SECRET en el entorno (.env.php).\n";
    exit;
}

echo "Endpoint : {$endpoint}\n";
echo "Bucket   : {$bucket}\n";
echo 'Key ID   : ' . substr($keyId, 0, 4) . "…\n";
echo 'Secret   : ' . substr($keySecret, 0, 4) . "…\n";

echo "\n--- Conexión a iDrive E2 ---\n";
try {
    $s3 = new S3Client([
        'version'                 => 'latest',
        'region'                  => $region,
        'endpoint'                => "https://{$endpoint}",
        'use_path_style_endpoint' => true,
        'credentials'             => ['key' => $keyId, 'secret' => $keySecret],
    ]);
    $result = $s3->listBuckets();
    echo 'OK Conexión. Buckets: ' . count($result['Buckets']) . "\n";
    foreach ($result['Buckets'] as $b) {
        echo '   - ' . $b['Name'] . "\n";
    }
} catch (Throwable $e) {
    echo 'Error S3: ' . $e->getMessage() . "\n";
}

echo "\n--- Carpeta uploads ---\n";
echo (is_dir(UPLOADS_ROOT) ? 'OK ' : 'NO ') . "uploads/ existe\n";
echo (is_dir(UPLOADS_ROOT . '/cotizaciones') ? 'OK ' : 'NO ') . "uploads/cotizaciones/ existe\n";

echo "\n--- Primer archivo pendiente ---\n";
$db = Connection::getConnection();
// Toma un archivo pendiente cualquiera, solo para comprobar que el registro
// de la base se corresponde con un archivo en disco.
$row = $db->query(
    // tenant-ok: diagnóstico de plataforma, de solo lectura; no muestra datos del cliente ni escribe nada.
    "SELECT ca.id, ca.cotizacion_id, ca.nombre_archivo, co.folio
     FROM cotizacion_archivos ca
     JOIN cotizaciones co ON co.id = ca.cotizacion_id
     WHERE ca.idrive_subido IS NULL LIMIT 1"
)->fetch();

if ($row) {
    $ruta = UPLOADS_ROOT . '/cotizaciones/' . $row['cotizacion_id'] . '/' . $row['nombre_archivo'];
    echo 'Archivo BD : ' . $row['nombre_archivo'] . "\n";
    echo "Ruta local : {$ruta}\n";
    echo (file_exists($ruta) ? "OK Existe en disco\n" : "NO existe en disco\n");
} else {
    echo "Sin archivos pendientes en BD\n";
}

echo "\n";
