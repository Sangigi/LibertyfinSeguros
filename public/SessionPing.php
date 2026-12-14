<?php
declare(strict_types=1);

// Comprueba si la sesión sigue viva (lo consultan las pantallas del CRM).
define('ROOT', dirname(__DIR__));
require ROOT . '/Core/bootstrap.php';

use App\Security\SessionManager;

SessionManager::start();
$ok = SessionManager::isAuthenticated();
// Solo lectura: se libera la sesión para no bloquear otras peticiones del usuario.
session_write_close();

http_response_code($ok ? 200 : 401);
header('Content-Type: application/json');
echo json_encode(['ok' => $ok]);
