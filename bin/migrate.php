<?php
declare(strict_types=1);

/**
 * bin/migrate.php — aplica y consulta las migraciones de Database/migrations.
 *
 * Uso (desde la raíz del proyecto, por SSH o la Terminal de cPanel):
 *
 *   php bin/migrate.php status      Lista cada migración y si ya se aplicó.
 *   php bin/migrate.php up          Aplica las pendientes, en orden.
 *   php bin/migrate.php down --si   Revierte la última aplicada (pide --si).
 *
 * Antes de `up` en producción: respalda la base (phpMyAdmin → Exportar).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOT', dirname(__DIR__));

if (!is_file(ROOT . '/.env.php')) {
    fwrite(STDERR, "Falta .env.php en " . ROOT . ". Copia .env.example.php y complétalo.\n");
    exit(1);
}

require ROOT . '/Core/bootstrap.php';

$comando = $argv[1] ?? 'status';
$log     = static function (string $m): void { echo $m, PHP_EOL; };

try {
    $migrator = new \Database\Migrator();

    switch ($comando) {
        case 'status':
            $filas = $migrator->status();
            if ($filas === []) {
                $log('No hay migraciones en Database/migrations.');
                break;
            }
            foreach ($filas as $f) {
                $log(sprintf('  %-5s %-48s %s', $f['version'], $f['archivo'], $f['estado']));
            }
            break;

        case 'up':
            $corridas = $migrator->up($log);
            if ($corridas !== []) {
                $log('Listo: ' . count($corridas) . ' migración(es) aplicada(s).');
            }
            break;

        case 'down':
            if (!in_array('--si', $argv, true)) {
                fwrite(STDERR, "down revierte la última migración. Confirma con: php bin/migrate.php down --si\n");
                exit(1);
            }
            $migrator->down($log);
            break;

        default:
            fwrite(STDERR, "Comando desconocido: {$comando}\nUso: php bin/migrate.php [status|up|down --si]\n");
            exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    // En la terminal sí se muestra el motivo real (usuario sin permisos, base
    // que no existe…). MySQL no incluye la contraseña en estos mensajes.
    if ($e->getPrevious() !== null) {
        fwrite(STDERR, 'Motivo: ' . $e->getPrevious()->getMessage() . PHP_EOL);
    }
    exit(1);
}
