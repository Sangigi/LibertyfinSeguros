<?php
declare(strict_types=1);

/**
 * 012 — "¿Olvidaste tu contraseña?" y "Recordar sesión" en el login.
 *
 * recuperaciones        enlaces para crear una contraseña nueva. Van por
 *                       correo, sirven una sola vez y vencen en una hora.
 *                       Solo se guarda el hash del token.
 * sesiones_recordadas   "Recordar sesión en este dispositivo": una cookie
 *                       con selector:validador que vuelve a abrir la sesión
 *                       hasta 30 días. Solo se guarda el hash del validador;
 *                       cada uso lo cambia por uno nuevo.
 *
 * Idempotente: se puede correr de nuevo sin romper nada.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {
        $mysql  = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $motor  = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $autoId = $mysql ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

        if (!$s->tablaExiste('recuperaciones')) {
            $db->exec("CREATE TABLE recuperaciones (
                id {$autoId},
                correo VARCHAR(254) NOT NULL,
                token_hash CHAR(64) NOT NULL,
                ip VARCHAR(45) NULL DEFAULT NULL,
                creado_en DATETIME NOT NULL,
                expira_en DATETIME NOT NULL,
                usado_en DATETIME NULL DEFAULT NULL
            ){$motor}");
            $s->crearIndice('recuperaciones', 'uq_recuperacion_token', ['token_hash'], true);
            $s->crearIndice('recuperaciones', 'idx_recuperacion_correo', ['correo']);
        }

        if (!$s->tablaExiste('sesiones_recordadas')) {
            $db->exec("CREATE TABLE sesiones_recordadas (
                id {$autoId},
                selector CHAR(24) NOT NULL,
                validador_hash CHAR(64) NOT NULL,
                agente_id INT NOT NULL,
                ua_hash CHAR(64) NOT NULL,
                creado_en DATETIME NOT NULL,
                expira_en DATETIME NOT NULL
            ){$motor}");
            $s->crearIndice('sesiones_recordadas', 'uq_recordada_selector', ['selector'], true);
            $s->crearIndice('sesiones_recordadas', 'idx_recordada_agente', ['agente_id']);
        }

        $s->agregarFk('sesiones_recordadas', 'fk_recordada_agente', 'agente_id', 'agentes');
    },

    'down' => function (PDO $db, SchemaHelper $s): void {
        foreach (['sesiones_recordadas', 'recuperaciones'] as $t) {
            if ($s->tablaExiste($t)) {
                $db->exec('DROP TABLE ' . $s->quoteIdent($t));
            }
        }
    },

];
