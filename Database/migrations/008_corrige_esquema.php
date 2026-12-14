<?php
declare(strict_types=1);

/**
 * 008_corrige_esquema — alinea la base con lo que el código espera.
 *
 * Al cotejar la estructura de producción (14-dic-2026) con el código salieron
 * diferencias que hacen fallar funciones reales. Esta migración las corrige
 * por igual en producción y en una instalación nueva (que llega aquí con la
 * estructura de producción vía 000).
 *
 *   1. renovacion_notificaciones_programadas tiene `asesor_id`, pero
 *      CronRenovaciones inserta `agente_id`. El INSERT falla, el cron se
 *      interrumpe a mitad de la empresa y, como nunca queda registro, la misma
 *      notificación se repite en cada corrida de ese día. (La 002 decía
 *      `agente_id`; en producción la tabla ya existía con otro nombre y el
 *      Migrator la adoptó sin ejecutarla.)
 *
 *   2. `ramo` es ENUM('autos','vida','gastos_medicos') en citas y cotizaciones,
 *      pero los catálogos (007) incluyen 'empresas' y permiten ramos nuevos.
 *      Una cita o cotización del ramo empresas se guarda vacía o falla según
 *      el modo SQL del servidor. Pasa a VARCHAR(30), como ya es en clientes;
 *      los valores existentes se conservan tal cual.
 *
 *   3. La 004 (.sql) trae su "Down" en el mismo archivo y el Migrator ejecuta
 *      ambas sentencias: en una base nueva, 'vencida' se agrega y se quita al
 *      instante. Aquí se garantiza que `citas.estado` la incluya.
 *
 *   4. La 001 creaba mail_queue con `to_email` y sin `last_error`, mientras
 *      MailQueue usa `to_address` y `last_error`. Producción ya está bien;
 *      esto solo corrige una base creada en su día con la 001 original.
 *
 * No se tocan 001–007: sus hashes coinciden con los registrados en
 * `migraciones` de producción y así deben seguir.
 *
 * Idempotente: cada paso comprueba el estado antes de actuar.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {

        if ($s->esSqlite()) {
            return; // Solo aplica a MySQL/MariaDB.
        }

        // ── 1. Renovaciones: asesor_id → agente_id ───────────────────────────
        $t = 'renovacion_notificaciones_programadas';

        if ($s->columnaExiste($t, 'asesor_id') && !$s->columnaExiste($t, 'agente_id')) {
            $db->exec("ALTER TABLE `{$t}` CHANGE COLUMN `asesor_id` `agente_id` INT(10) UNSIGNED NOT NULL");
        }

        // Índice único duplicado (uq_ y ux_ cubren lo mismo).
        if ($s->indiceExiste($t, 'uq_poliza_dias') && $s->indiceExiste($t, 'ux_poliza_dias')) {
            $s->quitarIndice($t, 'ux_poliza_dias');
        }

        $s->crearIndice($t, 'idx_agente', ['agente_id']);

        // ── 2. ramo: ENUM → VARCHAR(30) ──────────────────────────────────────
        foreach (['citas', 'cotizaciones'] as $tabla) {
            $tipo = (string) $s->tipoColumna($tabla, 'ramo');

            if (str_starts_with($tipo, 'enum')) {
                $db->exec(
                    "ALTER TABLE `{$tabla}` MODIFY COLUMN `ramo`
                     VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'autos'"
                );
            }
        }

        // ── 3. citas.estado incluye 'vencida' ────────────────────────────────
        $estado = (string) $s->tipoColumna('citas', 'estado');

        if ($estado !== '' && !str_contains($estado, "'vencida'")) {
            $db->exec(
                "ALTER TABLE `citas` MODIFY COLUMN `estado`
                 ENUM('programada','completada','cancelada','vencida')
                 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'programada'"
            );
        }

        // ── 4. mail_queue creada con la 001 original ─────────────────────────
        if ($s->columnaExiste('mail_queue', 'to_email') && !$s->columnaExiste('mail_queue', 'to_address')) {
            $db->exec(
                'ALTER TABLE `mail_queue` CHANGE COLUMN `to_email` `to_address`
                 VARCHAR(254) COLLATE utf8mb4_unicode_ci NOT NULL'
            );
        }

        $s->agregarColumna(
            'mail_queue',
            'last_error',
            'VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL'
        );
    },

    'down' => function (PDO $db, SchemaHelper $s): void {

        if ($s->esSqlite()) {
            return;
        }

        // Solo se revierte el nombre de la columna. `ramo` se queda en
        // VARCHAR a propósito: volver al ENUM truncaría las filas de ramos
        // que no están en la lista vieja (por ejemplo 'empresas').
        $t = 'renovacion_notificaciones_programadas';

        $s->quitarIndice($t, 'idx_agente');

        if ($s->columnaExiste($t, 'agente_id') && !$s->columnaExiste($t, 'asesor_id')) {
            $db->exec("ALTER TABLE `{$t}` CHANGE COLUMN `agente_id` `asesor_id` INT(10) UNSIGNED NOT NULL");
        }
    },
];
