<?php
declare(strict_types=1);

/**
 * Autoloader PSR-4 para App\ y Database\.
 */
spl_autoload_register(function (string $class): void {
    $map = [
        'App\\'      => __DIR__ . '/../App/',
        'Database\\' => __DIR__ . '/../Database/',
    ];

    foreach ($map as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $relative = substr($class, strlen($prefix));
            $file     = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (file_exists($file)) {
                require_once $file;
                return;
            }
        }
    }
});

/**
 * Manejador global de errores.
 *
 * Convierte los warnings en excepciones para que un fallo de E/S (archivo que
 * no abre, mkdir que falla) no corrompa una respuesta JSON y el código pueda
 * atraparlo. Dos ajustes respecto a la versión anterior:
 *
 *   1. Respeta el operador @: si el código silenció la llamada a propósito,
 *      no se lanza nada.
 *   2. Los "Undefined array key / variable / property" ya no tumban la
 *      petición entera: en PHP 8 son E_WARNING, y antes un índice faltante en
 *      un POST terminaba en error 500. Se registran en el log para corregirlos
 *      y la ejecución sigue con null, como en el resto de PHP.
 */
set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!(error_reporting() & $errno)) {
        return false; // silenciado con @
    }

    if ($errno === E_WARNING && str_starts_with($errstr, 'Undefined ')) {
        error_log("[aviso] {$errstr} en {$errfile}:{$errline}");
        return true;
    }

    if ($errno === E_WARNING) {
        throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
    }

    return false; // notices y deprecations: los registra PHP
});
