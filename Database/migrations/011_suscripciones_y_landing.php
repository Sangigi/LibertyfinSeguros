<?php
declare(strict_types=1);

/**
 * 011_suscripciones_y_landing
 *
 * Las agencias ya no las crea a mano el propietario: se registran solas desde
 * la landing de Libertyfin, con 14 días de prueba, y pagan su plan por el
 * POS. Esta migración guarda lo que eso necesita.
 *
 * empresas (columnas nuevas)
 *   prueba_hasta       último día de la prueba gratis (inclusive).
 *   pagado_hasta       último día cubierto por pagos (inclusive).
 *                      Las dos en NULL = sin vencimiento: así quedan las
 *                      empresas que ya existían, hasta que el propietario
 *                      les ponga fechas desde su panel.
 *   origen             'landing' o 'panel'.
 *   ref_distribuidor   código del distribuidor que la trajo (cookie lf_ref).
 *   contacto_nombre    quien se registró.
 *   aviso_suscripcion  último aviso de vencimiento enviado, para no repetirlo.
 *
 * suscripcion_cobros   órdenes de cobro que el CRM le pasa al POS. El monto
 *                      sale de aquí, nunca del navegador.
 * suscripcion_pagos    pagos aplicados (del POS o registrados a mano).
 * sso_codigos          códigos de un solo uso: SSO hacia la landing y
 *                      entrada desde la landing. Solo se guarda su hash.
 * cuenta_tokens        tokens de cuenta que tiene la landing. Solo abren el
 *                      resumen, el cobro y el cierre; solo se guarda su hash.
 * registros_landing    altas pedidas desde la landing: tope por IP y rastro.
 *
 * Idempotente. down() quita las tablas y columnas nuevas.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $motor = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $autoId = $mysql ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';

        foreach ([
            'prueba_hasta'      => 'DATE NULL DEFAULT NULL',
            'pagado_hasta'      => 'DATE NULL DEFAULT NULL',
            'origen'            => "VARCHAR(20) NOT NULL DEFAULT 'panel'",
            'ref_distribuidor'  => 'VARCHAR(40) NULL DEFAULT NULL',
            'contacto_nombre'   => 'VARCHAR(150) NULL DEFAULT NULL',
            'aviso_suscripcion' => 'VARCHAR(40) NULL DEFAULT NULL',
        ] as $col => $def) {
            $s->agregarColumna('empresas', $col, $def);
        }

        if (!$s->tablaExiste('suscripcion_cobros')) {
            $db->exec("CREATE TABLE suscripcion_cobros (
                id {$autoId},
                empresa_id INT NOT NULL,
                token CHAR(32) NOT NULL,
                periodo VARCHAR(10) NOT NULL,
                meses INT NOT NULL,
                monto DECIMAL(12,2) NOT NULL,
                estado VARCHAR(12) NOT NULL DEFAULT 'por_pagar',
                solicitado_por INT NULL DEFAULT NULL,
                referencia VARCHAR(40) NULL DEFAULT NULL,
                metodo VARCHAR(16) NULL DEFAULT NULL,
                creado_en DATETIME NOT NULL,
                pagado_en DATETIME NULL DEFAULT NULL
            ){$motor}");
            $s->crearIndice('suscripcion_cobros', 'uq_cobro_token', ['token'], true);
            $s->crearIndice('suscripcion_cobros', 'idx_cobro_empresa', ['empresa_id', 'estado']);
        }

        if (!$s->tablaExiste('suscripcion_pagos')) {
            $db->exec("CREATE TABLE suscripcion_pagos (
                id {$autoId},
                empresa_id INT NOT NULL,
                cobro_id INT NULL DEFAULT NULL,
                origen VARCHAR(10) NOT NULL,
                metodo VARCHAR(16) NULL DEFAULT NULL,
                periodo VARCHAR(10) NULL DEFAULT NULL,
                meses INT NOT NULL,
                monto DECIMAL(12,2) NULL DEFAULT NULL,
                referencia VARCHAR(60) NULL DEFAULT NULL,
                cubre_desde DATE NOT NULL,
                cubre_hasta DATE NOT NULL,
                pagado_en DATETIME NOT NULL,
                registrado_por INT NULL DEFAULT NULL,
                nota VARCHAR(255) NULL DEFAULT NULL
            ){$motor}");
            // Un cobro del POS se aplica una sola vez, por más que el aviso se repita.
            $s->crearIndice('suscripcion_pagos', 'uq_pago_cobro', ['cobro_id'], true);
            $s->crearIndice('suscripcion_pagos', 'idx_pago_empresa', ['empresa_id', 'pagado_en']);
        }

        if (!$s->tablaExiste('sso_codigos')) {
            $db->exec("CREATE TABLE sso_codigos (
                codigo_hash CHAR(64) NOT NULL PRIMARY KEY,
                agente_id INT NOT NULL,
                tipo VARCHAR(10) NOT NULL,
                cliente VARCHAR(40) NOT NULL,
                recordar TINYINT NOT NULL DEFAULT 0,
                creado_en DATETIME NOT NULL,
                expira_en DATETIME NOT NULL,
                usado_en DATETIME NULL DEFAULT NULL
            ){$motor}");
            $s->crearIndice('sso_codigos', 'idx_sso_expira', ['expira_en']);
        }

        if (!$s->tablaExiste('cuenta_tokens')) {
            $db->exec("CREATE TABLE cuenta_tokens (
                id {$autoId},
                token_hash CHAR(64) NOT NULL,
                agente_id INT NOT NULL,
                cliente VARCHAR(40) NOT NULL,
                recordar TINYINT NOT NULL DEFAULT 0,
                creado_en DATETIME NOT NULL,
                expira_en DATETIME NOT NULL,
                tope_en DATETIME NOT NULL,
                usado_en DATETIME NULL DEFAULT NULL,
                revocado_en DATETIME NULL DEFAULT NULL
            ){$motor}");
            $s->crearIndice('cuenta_tokens', 'uq_cuenta_token', ['token_hash'], true);
            $s->crearIndice('cuenta_tokens', 'idx_cuenta_agente', ['agente_id']);
        }

        if (!$s->tablaExiste('registros_landing')) {
            $db->exec("CREATE TABLE registros_landing (
                id {$autoId},
                correo VARCHAR(160) NOT NULL,
                ip VARCHAR(45) NOT NULL,
                empresa_id INT NULL DEFAULT NULL,
                resultado VARCHAR(20) NOT NULL,
                creado_en DATETIME NOT NULL
            ){$motor}");
            $s->crearIndice('registros_landing', 'idx_reg_ip', ['ip', 'creado_en']);
            $s->crearIndice('registros_landing', 'idx_reg_fecha', ['creado_en']);
        }

        // Llaves foráneas (solo MySQL; SchemaHelper no hace nada en SQLite).
        $s->agregarFk('suscripcion_cobros', 'fk_cobros_empresa', 'empresa_id', 'empresas');
        $s->agregarFk('suscripcion_pagos',  'fk_pagos_empresa',  'empresa_id', 'empresas');
        $s->agregarFk('sso_codigos',        'fk_sso_agente',     'agente_id',  'agentes');
        $s->agregarFk('cuenta_tokens',      'fk_token_agente',   'agente_id',  'agentes');
    },

    'down' => function (PDO $db, SchemaHelper $s): void {
        foreach (['registros_landing', 'cuenta_tokens', 'sso_codigos', 'suscripcion_pagos', 'suscripcion_cobros'] as $t) {
            if ($s->tablaExiste($t)) {
                $db->exec('DROP TABLE ' . $s->quoteIdent($t));
            }
        }
        foreach (['aviso_suscripcion', 'contacto_nombre', 'ref_distribuidor', 'origen', 'pagado_hasta', 'prueba_hasta'] as $col) {
            $s->quitarColumna('empresas', $col);
        }
    },

];
