<?php
declare(strict_types=1);

/**
 * 010_quita_whatsapp_telegram
 *
 * El CRM deja de tener bots de WhatsApp y Telegram y sitio público. Esta
 * migración quita de la base lo que solo servía a esos canales:
 *
 *   - Columnas de los bots: agentes.telegram_chat_id,
 *     clientes.telegram_chat_id, clientes.whatsapp_chat_id,
 *     citas.telegram_token y citas.telegram_enviado (con sus índices).
 *   - Las tablas telegram_users y empresa_canales. Esta última solo la
 *     consultaban los bots para saber de qué empresa era un mensaje; los
 *     leads de Meta se reparten con las claves meta_form_empresa_* y
 *     meta_page_empresa_* de `configuracion`.
 *   - Las claves wa_* de `configuracion` (token y phone id de WhatsApp: son
 *     secretos que ya no hace falta guardar).
 *   - La tabla vida_solicitudes, que solo llenaban los formularios públicos,
 *     pero SOLO si está vacía. Con datos se conserva y se avisa: cada
 *     solicitud ya está también en `clientes`, así que puedes revisarla y
 *     borrarla a mano cuando quieras.
 *
 * Idempotente. down() vuelve a crear las columnas vacías; las tablas y los
 * datos no se recuperan: para eso está el respaldo previo a `migrate up`.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {

        $aviso = static function (string $msg): void {
            if (PHP_SAPI === 'cli') {
                echo "    ! {$msg}\n";
            }
            error_log('[010] ' . $msg);
        };

        // Índices primero: así no depende de que el motor los quite solo.
        $s->quitarIndice('citas', 'telegram_token');
        $s->quitarIndice('citas', 'idx_telegram_token');
        $s->quitarIndice('clientes', 'idx_whatsapp_chat_id');

        foreach ([
            ['agentes',  'telegram_chat_id'],
            ['clientes', 'telegram_chat_id'],
            ['clientes', 'whatsapp_chat_id'],
            ['citas',    'telegram_token'],
            ['citas',    'telegram_enviado'],
        ] as [$tabla, $col]) {
            $s->quitarColumna($tabla, $col);
        }

        foreach (['telegram_users', 'empresa_canales'] as $tabla) {
            if ($s->tablaExiste($tabla)) {
                $db->exec('DROP TABLE ' . $s->quoteIdent($tabla));
            }
        }

        if ($s->tablaExiste('configuracion')) {
            $db->exec("DELETE FROM configuracion WHERE clave LIKE 'wa!_%' ESCAPE '!'");
        }

        if ($s->tablaExiste('vida_solicitudes')) {
            $filas = (int) $db->query('SELECT COUNT(*) FROM ' . $s->quoteIdent('vida_solicitudes'))->fetchColumn();
            if ($filas === 0) {
                $db->exec('DROP TABLE ' . $s->quoteIdent('vida_solicitudes'));
            } else {
                $aviso("vida_solicitudes tiene {$filas} filas: se conserva. Ya no se usa; bórrala a mano cuando la revises.");
            }
        }
    },

    'down' => function (PDO $db, SchemaHelper $s): void {
        $s->agregarColumna('agentes',  'telegram_chat_id', 'VARCHAR(50) NULL DEFAULT NULL');
        $s->agregarColumna('clientes', 'telegram_chat_id', 'VARCHAR(50) NULL DEFAULT NULL');
        $s->agregarColumna('clientes', 'whatsapp_chat_id', 'VARCHAR(20) NULL DEFAULT NULL');
        $s->agregarColumna('citas',    'telegram_enviado', 'DATETIME NULL DEFAULT NULL');
        $s->agregarColumna('citas',    'telegram_token',   'VARCHAR(64) NULL DEFAULT NULL');
        $s->crearIndice('citas', 'telegram_token', ['telegram_token'], true);
        $s->crearIndice('clientes', 'idx_whatsapp_chat_id', ['whatsapp_chat_id']);
    },

];
