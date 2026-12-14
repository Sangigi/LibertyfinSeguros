<?php
declare(strict_types=1);

namespace Database;

use PDO;
use PDOException;
use RuntimeException;

class Connection
{
    private static ?PDO $conn = null;

    private function __construct() {}

    /**
     * Conexión única por request.
     *
     * Cambios respecto a la versión anterior:
     *   - Sin credenciales por defecto. Antes, si faltaba .env.php, intentaba
     *     entrar como `root` sin contraseña a una base fija. Ahora falla
     *     con un mensaje claro: una instalación mal configurada no debe
     *     "funcionar" contra la base equivocada.
     *   - Conexión persistente opcional (DB_PERSISTENT=1). En hosting
     *     compartido las persistentes agotan el límite de conexiones de MySQL
     *     y arrastran estado (transacciones, variables) de un request a otro.
     *   - El detalle del error de PDO (host, usuario) va al log del servidor,
     *     no al mensaje de la excepción.
     *   - Zona horaria de MySQL opcional (DB_TIMEZONE, p. ej. -06:00) para que
     *     NOW() en SQL y date() en PHP marquen la misma hora.
     */
    public static function getConnection(): PDO
    {
        if (self::$conn === null) {
            $host   = getenv('DB_HOST') ?: 'localhost';
            $port   = getenv('DB_PORT') ?: '3306';
            $dbname = getenv('DB_NAME');
            $user   = getenv('DB_USER');
            $pass   = getenv('DB_PASS');

            if (!$dbname || !$user || $pass === false) {
                throw new RuntimeException(
                    'Faltan DB_NAME, DB_USER o DB_PASS en .env.php.'
                );
            }

            $persistente = filter_var(getenv('DB_PERSISTENT') ?: '0', FILTER_VALIDATE_BOOLEAN);

            try {
                self::$conn = new PDO(
                    "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
                    $user,
                    $pass,
                    [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                        PDO::ATTR_PERSISTENT         => $persistente,
                    ]
                );
            } catch (PDOException $e) {
                error_log('[Database\Connection] ' . $e->getMessage());
                throw new RuntimeException('No se pudo conectar a la base de datos.', 0, $e);
            }

            $zona = getenv('DB_TIMEZONE');
            if ($zona) {
                self::$conn->prepare('SET time_zone = ?')->execute([$zona]);
            }
        }

        return self::$conn;
    }

    /**
     * Inyecta una conexión PDO externa (útil para tests con SQLite en memoria).
     *
     * Solo se puede llamar si APP_ENV=testing para evitar que código
     * de producción sobreescriba accidentalmente la conexión real.
     *
     * @internal Usar únicamente desde tests/bootstrap.php.
     */
    public static function setTestConnection(PDO $pdo): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new RuntimeException(
                'setTestConnection() solo puede llamarse en entorno de testing.'
            );
        }
        self::$conn = $pdo;
    }

    /**
     * Resetea la conexión. Útil entre tests para forzar reconexión.
     *
     * @internal Usar únicamente desde tests.
     */
    public static function reset(): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new RuntimeException('reset() solo puede llamarse en entorno de testing.');
        }
        self::$conn = null;
    }
}