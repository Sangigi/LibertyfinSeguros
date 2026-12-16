<?php
declare(strict_types=1);

/**
 * bin/crear-usuario.php — crea la primera cuenta de una instalación nueva.
 *
 * En una base recién migrada no hay ningún usuario, y el alta normal es por
 * invitación desde el propio CRM: alguien tiene que poder entrar primero.
 *
 * Uso (desde la raíz del proyecto):
 *
 *   php bin/crear-usuario.php                       Propietario de la plataforma
 *   php bin/crear-usuario.php --rol=superadmin      Administrador de la empresa 1
 *   php bin/crear-usuario.php --rol=superadmin --empresa=2
 *
 * Pide nombre, apellido, correo y contraseña por la terminal. La contraseña
 * sigue las mismas reglas que el registro por invitación.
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

use App\Models\InvitacionModel;
use App\Security\Roles;
use Database\Connection;

// ── Argumentos ────────────────────────────────────────────────────────────────
$opciones = getopt('', ['rol::', 'empresa::']);
$rol      = (string) ($opciones['rol'] ?? Roles::PROPIETARIO);

if (!in_array($rol, [Roles::PROPIETARIO, Roles::SUPERADMIN], true)) {
    fwrite(STDERR, "--rol debe ser propietario o superadmin.\n");
    exit(1);
}

// El propietario no pertenece a ninguna empresa; el superadmin sí.
$empresaId = $rol === Roles::PROPIETARIO ? null : (int) ($opciones['empresa'] ?? 1);

// ── Entrada ───────────────────────────────────────────────────────────────────
$preguntar = static function (string $etiqueta): string {
    echo $etiqueta, ': ';
    return trim((string) fgets(STDIN));
};

$preguntarOculto = static function (string $etiqueta): string {
    echo $etiqueta, ': ';
    // En hosting compartido shell_exec suele estar deshabilitada: entonces la
    // contraseña se verá al escribirla, pero el alta funciona igual.
    $tty = function_exists('shell_exec') && stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $valor = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo');
        echo PHP_EOL;
    }
    return $valor;
};

try {
    $db = Connection::getConnection();

    if ($empresaId !== null) {
        $st = $db->prepare('SELECT nombre FROM empresas WHERE id = ? AND eliminado_en IS NULL');
        $st->execute([$empresaId]);
        $empresaNombre = $st->fetchColumn();
        if ($empresaNombre === false) {
            fwrite(STDERR, "No existe la empresa {$empresaId}. ¿Ya corriste php bin/migrate.php up?\n");
            exit(1);
        }
        echo "Cuenta superadmin para la empresa {$empresaId} ({$empresaNombre})", PHP_EOL;
    } else {
        echo 'Cuenta de propietario de la plataforma', PHP_EOL;
    }

    $nombre   = $preguntar('Nombre');
    $apellido = $preguntar('Apellido');
    $correo   = strtolower($preguntar('Correo'));

    if ($nombre === '' || $apellido === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        fwrite(STDERR, "Nombre, apellido y un correo válido son obligatorios.\n");
        exit(1);
    }

    $st = $db->prepare('SELECT COUNT(*) FROM agentes WHERE correo = ? AND empresa_id <=> ?');
    $st->execute([$correo, $empresaId]);
    if ((int) $st->fetchColumn() > 0) {
        fwrite(STDERR, "Ya existe una cuenta con ese correo en ese ámbito.\n");
        exit(1);
    }
    $st = $db->prepare('SELECT COUNT(*) FROM agentes WHERE correo = ?');
    $st->execute([$correo]);
    if ((int) $st->fetchColumn() > 0) {
        echo 'Aviso: ese correo ya tiene otra cuenta. Con la misma contraseña, al entrar',
             ' se te preguntará a cuál; con otra contraseña, cada una abre la suya.', PHP_EOL;
    }

    $password = $preguntarOculto('Contraseña (mín. 10 caracteres)');
    if (($error = InvitacionModel::validarPassword($password)) !== null) {
        fwrite(STDERR, $error . PHP_EOL);
        exit(1);
    }
    if ($preguntarOculto('Repite la contraseña') !== $password) {
        fwrite(STDERR, "Las contraseñas no coinciden.\n");
        exit(1);
    }

    $db->prepare(
        'INSERT INTO agentes
            (nombre, apellido, correo, contrasena, rol, puesto, activo, empresa_id, creado_en, debe_cambiar_password)
         VALUES (?, ?, ?, ?, ?, ?, 1, ?, NOW(), 0)'
    )->execute([
        $nombre,
        $apellido,
        $correo,
        password_hash($password, PASSWORD_BCRYPT),
        $rol,
        $rol,
        $empresaId,
    ]);

    echo "✓ Cuenta creada. Ya puedes entrar en /login con {$correo}.", PHP_EOL;
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
