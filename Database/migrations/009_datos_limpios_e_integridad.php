<?php
declare(strict_types=1);

/**
 * 009_datos_limpios_e_integridad
 *
 * 1. CLIENTES SIN DATOS INVENTADOS
 *    `clientes` tenía 17 columnas obligatorias sin valor por defecto que
 *    mezclan persona, domicilio, vehículo y cita. Los formularios públicos no
 *    piden la mayoría, así que el código rellenaba con 'masculino',
 *    '2000-01-01', '0@pendiente.com', 'Pendiente', 'cdmx'… Eso contaminaba
 *    los reportes (sexo, edad para vida/GMM, top de vehículos). Peor: Meta
 *    Lead Ads mandaba NULL en ciudad, código postal y correo, que MySQL
 *    rechaza en cualquier modo SQL, así que esos leads no se guardaban.
 *
 *      - Texto opcional  → NOT NULL DEFAULT ''  (vacío = no se sabe)
 *      - Fechas y listas → NULL DEFAULT NULL    (NULL = no se sabe)
 *      - Los valores de relleno que ya existen se limpian: los textos
 *        'Pendiente' y el correo inventado siempre; sexo, fecha de nacimiento,
 *        estado, etc. solo en leads de formularios públicos y Meta, que
 *        nunca preguntaron esos datos.
 *
 * 2. LLAVES FORÁNEAS QUE FALTABAN
 *    Varias columnas eran INT UNSIGNED apuntando a ids INT con signo, y MySQL
 *    no permite la llave foránea entre tipos distintos. Se igualan los tipos
 *    y se agregan: pólizas→clientes, comprobantes→cotizaciones,
 *    notificaciones→agentes, renovaciones→pólizas. Si hay filas huérfanas la
 *    llave no se crea y se avisa en la salida (la migración no se detiene).
 *
 * 3. ÍNDICES DUPLICADOS (mismo contenido con otro nombre): se quitan.
 *
 * 4. TABLAS SIN USO: se eliminan solo si están vacías (agente_cambios_log,
 *    conversaciones, mensajes, emision_checklist, telegram_users, vehiculos).
 *
 * 5. COTEJAMIENTO ÚNICO utf8mb4_unicode_ci en todas las tablas. Había tablas
 *    con utf8mb4_general_ci; comparar texto entre ellas da "Illegal mix of
 *    collations".
 *
 * Idempotente: cada paso revisa el estado antes de actuar.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {

        if ($s->esSqlite()) {
            return;
        }

        $aviso = static function (string $msg): void {
            if (PHP_SAPI === 'cli') {
                echo "    ! {$msg}\n";
            }
            error_log('[009] ' . $msg);
        };

        /** @return array{tipo:string, nulo:bool, defecto:?string}|null */
        $columna = static function (string $tabla, string $col) use ($db): ?array {
            $st = $db->prepare(
                'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $st->execute([$tabla, $col]);
            $f = $st->fetch(PDO::FETCH_ASSOC);

            return $f ? [
                'tipo'    => (string) $f['COLUMN_TYPE'],
                'nulo'    => $f['IS_NULLABLE'] === 'YES',
                'defecto' => $f['COLUMN_DEFAULT'] === null ? null : (string) $f['COLUMN_DEFAULT'],
            ] : null;
        };

        // ── 1. clientes ──────────────────────────────────────────────────────
        if ($s->tablaExiste('clientes')) {
            $textos = ['apellido_paterno', 'apellido_materno', 'correo', 'estado_civil', 'calle',
                       'colonia', 'ciudad', 'codigo_postal', 'marca', 'modelo'];

            foreach ($textos as $c) {
                $info = $columna('clientes', $c);
                if ($info === null) {
                    continue;
                }
                // Los NULL que pudieran existir pasan a '' antes de exigir NOT NULL.
                $db->exec("UPDATE `clientes` SET `{$c}` = '' WHERE `{$c}` IS NULL OR `{$c}` = 'Pendiente'");
                if ($info['nulo'] || $info['defecto'] !== '') {
                    $db->exec("ALTER TABLE `clientes` MODIFY COLUMN `{$c}` {$info['tipo']} NOT NULL DEFAULT ''");
                }
            }

            $opcionales = ['fecha_nacimiento', 'sexo', 'estado', 'anio_vehiculo', 'recien_comprado',
                           'asegurado', 'tiempo_compra', 'fecha_cita', 'hora_cita'];

            foreach ($opcionales as $c) {
                $info = $columna('clientes', $c);
                if ($info !== null && (!$info['nulo'] || $info['defecto'] !== null)) {
                    $db->exec("ALTER TABLE `clientes` MODIFY COLUMN `{$c}` {$info['tipo']} NULL DEFAULT NULL");
                }
            }

            // Rellenos que ya existen.
            $db->exec("UPDATE `clientes` SET `correo` = '' WHERE `correo` = '0@pendiente.com'");
            $db->exec("UPDATE `clientes` SET `codigo_postal` = '' WHERE `codigo_postal` = '00000'");
            $db->exec("UPDATE `clientes` SET `fecha_nacimiento` = NULL WHERE `fecha_nacimiento` < '1900-01-01'");

            // Solo leads de formularios públicos y Meta: esos formularios no
            // preguntan sexo, estado, si el auto es nuevo, si ya tiene seguro
            // ni cuándo piensa comprar, así que lo que haya es relleno (del
            // código o el primer valor que MySQL puso por omisión). La fecha
            // de nacimiento sí la piden algunos: solo se limpia el relleno.
            $publicos = "`origen` IN ('formulario_producto', 'campana', 'meta_lead_ads')";
            $db->exec("UPDATE `clientes`
                       SET `sexo` = NULL, `estado` = NULL, `recien_comprado` = NULL,
                           `asegurado` = NULL, `tiempo_compra` = NULL,
                           `fecha_cita` = NULL, `hora_cita` = NULL
                       WHERE {$publicos}");
            $db->exec("UPDATE `clientes` SET `fecha_nacimiento` = NULL WHERE {$publicos} AND `fecha_nacimiento` = '2000-01-01'");
        }

        // ── 2. Tipos y llaves foráneas ───────────────────────────────────────
        // [tabla, columna, nulo]: pasan de INT UNSIGNED a INT para igualar a su padre.
        $aEntero = [
            ['polizas', 'cliente_id', false],
            ['polizas', 'agente_id', false],
            ['polizas', 'cotizacion_id', true],
            ['notificaciones', 'agente_id', false],
            ['cotizacion_comprobantes_pago', 'cotizacion_id', false],
            ['cotizacion_comprobantes_pago', 'coordinador_id', false],
            ['historial_coordinador', 'coordinador_id', false],
            ['historial_coordinador', 'cotizacion_id', true],
            ['historial_coordinador', 'cliente_id', true],
            ['renovacion_notificaciones_programadas', 'agente_id', false],
        ];

        foreach ($aEntero as [$tabla, $col, $nulo]) {
            $info = $columna($tabla, $col);
            if ($info !== null && str_contains($info['tipo'], 'unsigned')) {
                $db->exec(
                    "ALTER TABLE `{$tabla}` MODIFY COLUMN `{$col}` INT(11) "
                    . ($nulo ? 'NULL DEFAULT NULL' : 'NOT NULL')
                );
            }
        }

        $llaves = [
            ['polizas', 'fk_polizas_cliente', 'cliente_id', 'clientes', 'CASCADE'],
            ['cotizacion_comprobantes_pago', 'fk_comprobantes_cotizacion', 'cotizacion_id', 'cotizaciones', 'CASCADE'],
            ['notificaciones', 'fk_notificaciones_agente', 'agente_id', 'agentes', 'CASCADE'],
            ['renovacion_notificaciones_programadas', 'fk_renovaciones_poliza', 'poliza_id', 'polizas', 'CASCADE'],
        ];

        foreach ($llaves as [$tabla, $nombre, $col, $padre, $alBorrar]) {
            if (!$s->tablaExiste($tabla) || $s->fkExiste($tabla, $nombre)) {
                continue;
            }
            if (!$s->agregarFk($tabla, $nombre, $col, $padre, 'id', $alBorrar)) {
                $aviso("No se creó {$nombre}: revisa filas de {$tabla}.{$col} que apunten a {$padre} inexistentes.");
            }
        }

        // ── 3. Índices duplicados ────────────────────────────────────────────
        // [tabla, índice que sobra, índice equivalente que se queda]
        $duplicados = [
            ['citas', 'idx_telegram_token', 'telegram_token'],
            ['cotizaciones', 'idx_cliente_conteo', 'idx_cot_cliente'],
            ['notificaciones', 'idx_agente_leida', 'idx_notif_agente_leida'],
            ['cotizacion_comprobantes_pago', 'idx_cot_id', 'idx_cotizacion'],
        ];

        foreach ($duplicados as [$tabla, $sobra, $queda]) {
            if ($s->indiceExiste($tabla, $sobra) && $s->indiceExiste($tabla, $queda)) {
                $s->quitarIndice($tabla, $sobra);
            }
        }

        // ── 4. Tablas sin uso, solo si están vacías (antes del cotejamiento) ──
        // Orden: primero las que tienen llaves hacia otras de la lista.
        foreach (['mensajes', 'conversaciones', 'emision_checklist', 'agente_cambios_log', 'telegram_users', 'vehiculos'] as $tabla) {
            if (!$s->tablaExiste($tabla)) {
                continue;
            }
            $filas = (int) $db->query('SELECT COUNT(*) FROM ' . $s->quoteIdent($tabla))->fetchColumn();
            if ($filas === 0) {
                $db->exec('DROP TABLE ' . $s->quoteIdent($tabla));
            } else {
                $aviso("{$tabla} no se eliminó: tiene {$filas} fila(s). Revísala a mano.");
            }
        }

        // ── 5. Cotejamiento único ────────────────────────────────────────────
        $st = $db->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
               AND TABLE_COLLATION <> 'utf8mb4_unicode_ci'"
        );
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tabla) {
            $db->exec('ALTER TABLE ' . $s->quoteIdent((string) $tabla)
                . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }
    },

    'down' => function (PDO $db, SchemaHelper $s): void {
        // Solo se quitan las llaves foráneas. Volver a hacer obligatorias las
        // columnas exigiría inventar otra vez datos de relleno, que es
        // justamente lo que esta migración elimina.
        foreach ([
            ['polizas', 'fk_polizas_cliente'],
            ['cotizacion_comprobantes_pago', 'fk_comprobantes_cotizacion'],
            ['notificaciones', 'fk_notificaciones_agente'],
            ['renovacion_notificaciones_programadas', 'fk_renovaciones_poliza'],
        ] as [$tabla, $nombre]) {
            $s->quitarFk($tabla, $nombre);
        }
    },
];
