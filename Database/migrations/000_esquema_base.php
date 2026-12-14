<?php
declare(strict_types=1);

/**
 * 000_esquema_base — estructura completa del CRM para una base de datos vacía.
 *
 * Por qué existe:
 *
 * Las migraciones 001–007 nunca crearon las tablas principales (agentes,
 * clientes, cotizaciones, citas, pólizas…): esas se hicieron a mano antes de
 * que hubiera migraciones. Sin esta, una instalación nueva no puede arrancar.
 *
 * Cómo se armó:
 *
 * Es la estructura de producción (respaldo del 14-dic-2026) tal como
 * la exportó phpMyAdmin, SIN datos. Se dejaron fuera las tablas que el código
 * ya no usa (agente_cambios_log, conversaciones, mensajes, emision_checklist,
 * telegram_users, vehiculos) y la tabla `migraciones`, que crea el Migrator.
 * Las correcciones de esquema van aparte, en 008, para que producción y una
 * base nueva terminen exactamente igual por el mismo camino.
 *
 * Seguridad en producción:
 *
 * Solo actúa si la base está vacía (no existe `agentes`). En una base que ya
 * tiene el CRM no toca nada: se registra como aplicada y listo.
 *
 * Empresa inicial:
 *
 * En una base vacía siembra la empresa 1 con los datos de .env.php
 * (EMPRESA_NOMBRE, EMPRESA_SLUG, …). Así la migración 005 ya no crea
 * una empresa genérica por defecto, y los formularios públicos tienen a qué empresa
 * asignar sus leads desde el primer minuto.
 */

use Database\SchemaHelper;

return [

    'up' => function (PDO $db, SchemaHelper $s): void {

        if ($s->tablaExiste('agentes')) {
            return; // Base existente: nada que hacer.
        }

        $nombre = trim((string) (getenv('EMPRESA_NOMBRE') ?: ''));
        if ($nombre === '') {
            throw new RuntimeException(
                'Base vacía: define EMPRESA_NOMBRE (y opcionalmente EMPRESA_SLUG, '
                . 'EMPRESA_RAZON_SOCIAL, EMPRESA_RFC, EMPRESA_CORREO, EMPRESA_TELEFONO) '
                . 'en .env.php antes de migrar. Es la empresa a la que caen los leads públicos.'
            );
        }

        // DDL de producción sin datos, en el orden de phpMyAdmin:
        // tablas → índices → AUTO_INCREMENT → llaves foráneas.
        $ddl = [
<<<'SQL'
CREATE TABLE `agentes` (
  `id` int(11) NOT NULL,
  `nombre` varchar(100) NOT NULL,
  `apellido` varchar(100) NOT NULL,
  `correo` varchar(150) DEFAULT NULL,
  `telefono` varchar(20) DEFAULT NULL,
  `contrasena` varchar(60) DEFAULT NULL,
  `rol` enum('asesor','agente','coordinador','administrador','superadmin','propietario') NOT NULL DEFAULT 'asesor',
  `puesto` varchar(60) DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `telegram_chat_id` varchar(50) DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL,
  `creado_en` datetime DEFAULT NULL,
  `ultimo_acceso` datetime DEFAULT NULL,
  `debe_cambiar_password` tinyint(4) NOT NULL DEFAULT '0',
  `creado_por` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
<<<'SQL'
CREATE TABLE `catalogos` (
  `id` int(11) NOT NULL,
  `empresa_id` int(11) NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ramo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `clave` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `etiqueta` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(4) NOT NULL DEFAULT '1',
  `orden` int(11) NOT NULL DEFAULT '0',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `citas` (
  `id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `tipo` enum('llamada','videollamada','presencial') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'llamada',
  `fecha` date NOT NULL,
  `hora` time NOT NULL,
  `comentarios` text COLLATE utf8mb4_unicode_ci,
  `meet_link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado` enum('programada','completada','cancelada','vencida') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'programada',
  `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ramo` enum('autos','vida','gastos_medicos') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'autos',
  `telegram_enviado` datetime DEFAULT NULL,
  `telegram_token` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `clientes` (
  `id` int(11) NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `apellido_paterno` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `apellido_materno` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_nacimiento` date NOT NULL,
  `correo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `telefono` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sexo` enum('masculino','femenino') COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado_civil` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `calle` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `colonia` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ciudad` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` enum('aguascalientes','baja_california','baja_california_sur','campeche','chiapas','chihuahua','cdmx','coahuila','colima','durango','guanajuato','guerrero','hidalgo','jalisco','mexico','michoacan','morelos','nayarit','nuevo_leon','oaxaca','puebla','queretaro','quintana_roo','san_luis_potosi','sinaloa','sonora','tabasco','tamaulipas','tlaxcala','veracruz','yucatan','zacatecas') COLLATE utf8mb4_unicode_ci NOT NULL,
  `codigo_postal` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `marca` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `modelo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `submarca` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `version` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tiene_adaptaciones` tinyint(1) NOT NULL DEFAULT '0',
  `detalle_adaptaciones` text COLLATE utf8mb4_unicode_ci,
  `anio_vehiculo` year(4) NOT NULL,
  `tipo_vehiculo` enum('auto','suv_camioneta','pickup','moto','deportivo','electrico','van','otro') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'auto',
  `recien_comprado` enum('si','no') COLLATE utf8mb4_unicode_ci NOT NULL,
  `asegurado` enum('si','no') COLLATE utf8mb4_unicode_ci NOT NULL,
  `tiempo_compra` enum('inmediato','esta_semana','este_mes','solo_cotizando') COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_cita` date NOT NULL,
  `hora_cita` time NOT NULL,
  `fecha_registro` datetime DEFAULT CURRENT_TIMESTAMP,
  `agente_id` int(11) DEFAULT NULL,
  `ramo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'autos',
  `giro_empresa` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `num_empleados` int(11) DEFAULT NULL,
  `facturacion_anual` decimal(14,2) DEFAULT NULL,
  `estado_cliente` enum('nuevo','sin_contactar','contactado','con_cotizacion','cerrado','perdido') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'nuevo',
  `origen` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telegram_chat_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `whatsapp_chat_id` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `placas` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vin` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `info_adicional_vehiculo` text COLLATE utf8mb4_unicode_ci,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `configuracion` (
  `id` int(11) NOT NULL,
  `clave` varchar(100) NOT NULL,
  `valor` text,
  `descripcion` varchar(255) DEFAULT NULL,
  `actualizado_en` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `empresa_id` int(11) NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
<<<'SQL'
CREATE TABLE `cotizaciones` (
  `id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `compania` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_cobertura` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `precio` decimal(10,2) NOT NULL,
  `deducible` decimal(5,2) NOT NULL DEFAULT '5.00' COMMENT 'Porcentaje del deducible',
  `vigencia` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '12 meses',
  `estado` enum('pendiente','enviada','aceptada','rechazada','pagado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente',
  `estado_pago` enum('pendiente','confirmado','rechazado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente' COMMENT 'Actualizado por el coordinador al subir comprobante',
  `comprobante_pago_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'FK al comprobante confirmado',
  `emision_estado` enum('pendiente','en_proceso','emitida','rechazada_docs') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente' COMMENT 'Estado de emisión de póliza por el coordinador',
  `emision_coordinador_id` int(11) DEFAULT NULL COMMENT 'Agente coordinador que tomó el caso',
  `emision_fecha` datetime DEFAULT NULL COMMENT 'Cuándo se marcó como emitida',
  `emision_nota` text COLLATE utf8mb4_unicode_ci COMMENT 'Nota del coordinador al rechazar o emitir',
  `metodo_pago` enum('spei','contado','meses_sin_intereses') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comentarios` text COLLATE utf8mb4_unicode_ci,
  `fecha` date NOT NULL,
  `fecha_inicio_vigencia` date DEFAULT NULL,
  `fecha_fin_vigencia` date DEFAULT NULL,
  `frecuencia_renovacion` enum('semanal','mensual','trimestral','anual') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `periodicidad` enum('mensual','trimestral','semestral','anual') COLLATE utf8mb4_unicode_ci DEFAULT 'anual' COMMENT 'Periodicidad de pago de la póliza',
  `renovacion_notificada` tinyint(1) NOT NULL DEFAULT '0',
  `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `folio` varchar(25) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ramo` enum('autos','vida','gastos_medicos') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'autos',
  `eliminado_en` datetime DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `cotizacion_archivos` (
  `id` int(11) NOT NULL,
  `cotizacion_id` int(11) NOT NULL,
  `agente_id` int(11) NOT NULL,
  `tipo_documento` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'otro',
  `nombre_original` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_archivo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruta` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subido_en` datetime DEFAULT CURRENT_TIMESTAMP,
  `idrive_subido` datetime DEFAULT NULL,
  `idrive_borrado` datetime DEFAULT NULL,
  `eliminado_en` datetime DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `cotizacion_comprobantes_pago` (
  `id` int(10) UNSIGNED NOT NULL,
  `cotizacion_id` int(10) UNSIGNED NOT NULL,
  `coordinador_id` int(10) UNSIGNED NOT NULL,
  `metodo_pago` enum('efectivo','tarjeta_credito','tarjeta_debito','transferencia','msi_3','msi_6','msi_12','msi_18','deposito_banco') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'efectivo',
  `banco` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Banco emisor, si aplica',
  `referencia` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Número de referencia / folio',
  `monto` decimal(12,2) DEFAULT NULL,
  `comentarios` text COLLATE utf8mb4_unicode_ci,
  `nombre_archivo` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Archivo del comprobante en iDrive/local',
  `nombre_original` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `idrive_subido` tinyint(1) NOT NULL DEFAULT '0',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `eliminado_en` datetime DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `cotizacion_detalles` (
  `id` int(11) NOT NULL,
  `cotizacion_id` int(11) NOT NULL,
  `ramo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `detalles` json NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `cotizacion_pagos` (
  `id` int(11) NOT NULL,
  `cotizacion_id` int(11) NOT NULL,
  `agente_id` int(11) NOT NULL,
  `metodo_pago` enum('spei','contado','meses_sin_intereses') NOT NULL,
  `nombre_archivo` varchar(255) DEFAULT NULL,
  `nombre_original` varchar(255) DEFAULT NULL,
  `ruta` varchar(500) DEFAULT NULL,
  `idrive_subido` datetime DEFAULT NULL,
  `fecha_pago` date DEFAULT NULL,
  `monto` decimal(10,2) DEFAULT NULL,
  `notas` text,
  `creado_en` datetime DEFAULT CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
<<<'SQL'
CREATE TABLE `emi_checklist` (
  `id` int(11) NOT NULL,
  `cotizacion_id` int(11) NOT NULL,
  `doc_tipo` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` enum('pendiente','ok','rechazado') COLLATE utf8mb4_unicode_ci DEFAULT 'pendiente',
  `nota` text COLLATE utf8mb4_unicode_ci,
  `actualizado_en` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `empresas` (
  `id` int(11) NOT NULL,
  `nombre` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `razon_social` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rfc` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `correo_contacto` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `direccion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `logo` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color_primario` varchar(9) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `plan` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'basico',
  `max_usuarios` int(11) NOT NULL DEFAULT '10',
  `activo` tinyint(4) NOT NULL DEFAULT '1',
  `notas` text COLLATE utf8mb4_unicode_ci,
  `creada_por` int(11) DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime DEFAULT NULL,
  `eliminado_en` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `empresa_canales` (
  `id` int(11) NOT NULL,
  `empresa_id` int(11) NOT NULL,
  `canal` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `identificador` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `etiqueta` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(4) NOT NULL DEFAULT '1',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `historial_cliente` (
  `id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `tipo` enum('registro','llamada','cotizacion','cita','nota','venta','cambio_estado') COLLATE utf8mb4_unicode_ci NOT NULL,
  `titulo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci,
  `fecha` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `historial_coordinador` (
  `id` int(10) UNSIGNED NOT NULL,
  `coordinador_id` int(10) UNSIGNED NOT NULL,
  `tipo` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'cobro, comprobante, renovacion, nota',
  `titulo` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci,
  `cotizacion_id` int(10) UNSIGNED DEFAULT NULL,
  `cliente_id` int(10) UNSIGNED DEFAULT NULL,
  `fecha` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `invitaciones` (
  `id` int(11) NOT NULL,
  `empresa_id` int(11) NOT NULL,
  `correo` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `apellido` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `rol` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'asesor',
  `puesto` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'asesor',
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pendiente',
  `invitado_por` int(11) DEFAULT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `expira_en` datetime NOT NULL,
  `aceptada_en` datetime DEFAULT NULL,
  `cancelada_en` datetime DEFAULT NULL,
  `intentos` int(11) NOT NULL DEFAULT '0',
  `creado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `mail_queue` (
  `id` int(10) UNSIGNED NOT NULL,
  `to_address` varchar(254) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Dirección de correo (RFC 5321 máx 254)',
  `to_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'Nombre del destinatario',
  `reply_to` varchar(254) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Reply-To opcional',
  `subject` varchar(998) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Asunto (RFC 2822 máx 998)',
  `body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Cuerpo HTML del correo',
  `status` enum('pending','sending','sent','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `tries` tinyint(3) UNSIGNED NOT NULL DEFAULT '0' COMMENT 'Intentos realizados',
  `max_tries` tinyint(3) UNSIGNED NOT NULL DEFAULT '3' COMMENT 'Máximo de intentos',
  `last_error` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Último error SMTP',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_tried_at` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Cola de emails pendientes de envío. Procesada por App/Cron/CronMail.php'
SQL,
<<<'SQL'
CREATE TABLE `meta_leads` (
  `id` int(11) NOT NULL,
  `leadgen_id` varchar(64) NOT NULL,
  `form_id` varchar(64) DEFAULT NULL,
  `page_id` varchar(64) DEFAULT NULL,
  `nombre` varchar(200) DEFAULT NULL,
  `correo` varchar(200) DEFAULT NULL,
  `telefono` varchar(30) DEFAULT NULL,
  `ramo` varchar(20) DEFAULT NULL,
  `cliente_id` int(11) DEFAULT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `procesado_en` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
<<<'SQL'
CREATE TABLE `notas` (
  `id` int(11) NOT NULL,
  `cliente_id` int(11) NOT NULL,
  `agente_id` int(11) DEFAULT NULL,
  `texto` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `notificaciones` (
  `id` int(10) UNSIGNED NOT NULL,
  `agente_id` int(10) UNSIGNED NOT NULL,
  `tipo` enum('renovacion','vencimiento','pago','sistema','emision','doc_rechazado') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sistema',
  `titulo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mensaje` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `referencia` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'ej: poliza:42 o cotizacion:7',
  `leida` tinyint(1) NOT NULL DEFAULT '0',
  `urgente` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = se muestra en rojo/destacada',
  `color` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'red | amber | blue | green — para el badge de color',
  `url_accion` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'URL opcional al hacer clic en la notificación',
  `creada_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cuerpo` text COLLATE utf8mb4_unicode_ci,
  `leido` tinyint(1) NOT NULL DEFAULT '0',
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `polizas` (
  `id` int(10) UNSIGNED NOT NULL,
  `cliente_id` int(10) UNSIGNED NOT NULL,
  `cotizacion_id` int(10) UNSIGNED DEFAULT NULL,
  `agente_id` int(10) UNSIGNED NOT NULL,
  `nombre_archivo` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_original` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruta` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `idrive_key` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `idrive_subido` tinyint(1) NOT NULL DEFAULT '0',
  `idrive_borrado` datetime DEFAULT NULL,
  `eliminado_en` datetime DEFAULT NULL,
  `compania` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_poliza` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_inicio` date DEFAULT NULL,
  `fecha_fin` date DEFAULT NULL,
  `frecuencia_renovacion` enum('semanal','mensual','trimestral','anual') COLLATE utf8mb4_unicode_ci DEFAULT 'anual',
  `renovacion_notificada` tinyint(1) NOT NULL DEFAULT '0',
  `estado` enum('vigente','por_vencer','vencida','cancelada') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'vigente',
  `notas` text COLLATE utf8mb4_unicode_ci,
  `subido_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actualizado_en` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `subido_por_rol` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT 'asesor',
  `emitido_en` datetime DEFAULT NULL,
  `estado_pago` enum('pendiente','confirmado','rechazado') COLLATE utf8mb4_unicode_ci DEFAULT 'pendiente',
  `pago_confirmado_en` datetime DEFAULT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `renovacion_notificaciones_programadas` (
  `id` int(10) UNSIGNED NOT NULL,
  `poliza_id` int(10) UNSIGNED NOT NULL,
  `asesor_id` int(10) UNSIGNED NOT NULL,
  `dias_antes` tinyint(3) UNSIGNED NOT NULL COMMENT '30,15,10,5,4,3,2,1',
  `enviada` tinyint(1) NOT NULL DEFAULT '0',
  `enviada_en` datetime DEFAULT NULL,
  `fecha_programada` date NOT NULL,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
<<<'SQL'
CREATE TABLE `vida_solicitudes` (
  `id` int(11) NOT NULL,
  `nombre` varchar(200) NOT NULL,
  `correo` varchar(200) NOT NULL,
  `telefono` varchar(30) NOT NULL,
  `fecha_preferida` date NOT NULL,
  `ramo` varchar(20) DEFAULT 'vida',
  `estado` enum('pendiente','contactado','cerrado') DEFAULT 'pendiente',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `edad` tinyint(4) DEFAULT NULL,
  `dependientes` tinyint(4) DEFAULT '0',
  `comentarios` text,
  `marca` varchar(100) DEFAULT NULL,
  `modelo` varchar(100) DEFAULT NULL,
  `anio` varchar(10) DEFAULT NULL,
  `tipo_vehiculo` varchar(50) DEFAULT NULL,
  `submarca` varchar(100) DEFAULT NULL,
  `version` varchar(100) DEFAULT NULL,
  `domicilio` varchar(255) DEFAULT NULL,
  `cp` varchar(10) DEFAULT NULL,
  `hospitales` text,
  `empresa_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
<<<'SQL'
ALTER TABLE `agentes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_agente_empresa_correo` (`empresa_id`,`correo`),
  ADD KEY `idx_agentes_activo` (`activo`),
  ADD KEY `idx_agente_empresa` (`empresa_id`),
  ADD KEY `idx_agente_empresa_rol` (`empresa_id`,`rol`)
SQL,
<<<'SQL'
ALTER TABLE `catalogos`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_catalogo_clave` (`empresa_id`,`tipo`,`ramo`,`clave`),
  ADD KEY `idx_catalogo_lista` (`empresa_id`,`tipo`,`ramo`,`activo`)
SQL,
<<<'SQL'
ALTER TABLE `citas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `telegram_token` (`telegram_token`),
  ADD KEY `idx_cita_cliente` (`cliente_id`),
  ADD KEY `idx_cita_agente` (`agente_id`),
  ADD KEY `idx_cita_fecha` (`fecha`),
  ADD KEY `idx_cita_estado` (`estado`),
  ADD KEY `idx_agente_estado` (`agente_id`,`estado`,`fecha`),
  ADD KEY `idx_agente_ramo` (`agente_id`,`ramo`,`estado`,`fecha`),
  ADD KEY `idx_telegram_token` (`telegram_token`),
  ADD KEY `idx_emp_fecha` (`empresa_id`,`fecha`),
  ADD KEY `idx_emp_agente` (`empresa_id`,`agente_id`),
  ADD KEY `idx_citas_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `clientes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `correo` (`correo`),
  ADD KEY `fecha_cita` (`fecha_cita`),
  ADD KEY `sexo` (`sexo`),
  ADD KEY `tipo_vehiculo` (`tipo_vehiculo`),
  ADD KEY `idx_agente_fecha` (`agente_id`,`fecha_registro`),
  ADD KEY `idx_estado_cliente` (`agente_id`,`estado_cliente`),
  ADD KEY `idx_whatsapp_chat_id` (`whatsapp_chat_id`),
  ADD KEY `idx_telefono` (`telefono`),
  ADD KEY `idx_cli_agente_estado_ramo` (`agente_id`,`estado_cliente`,`ramo`),
  ADD KEY `idx_cli_nombre` (`nombre`,`apellido_paterno`),
  ADD KEY `idx_emp_agente` (`empresa_id`,`agente_id`),
  ADD KEY `idx_emp_estado` (`empresa_id`,`estado_cliente`),
  ADD KEY `idx_clientes_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `configuracion`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_config_empresa_clave` (`empresa_id`,`clave`)
SQL,
<<<'SQL'
ALTER TABLE `cotizaciones`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `folio` (`folio`),
  ADD KEY `idx_cot_cliente` (`cliente_id`),
  ADD KEY `idx_cot_agente` (`agente_id`),
  ADD KEY `idx_cot_estado` (`estado`),
  ADD KEY `idx_cot_fecha` (`fecha`),
  ADD KEY `idx_agente_estado` (`agente_id`,`estado`),
  ADD KEY `idx_agente_fecha` (`agente_id`,`fecha_creacion`),
  ADD KEY `idx_cliente_conteo` (`cliente_id`),
  ADD KEY `idx_agente_anio` (`agente_id`,`folio`),
  ADD KEY `idx_ramo` (`agente_id`,`ramo`,`estado`),
  ADD KEY `idx_emision_estado` (`emision_estado`,`estado`),
  ADD KEY `idx_emision_coord` (`emision_coordinador_id`),
  ADD KEY `idx_cot_emision_coord_estado` (`emision_coordinador_id`,`emision_estado`),
  ADD KEY `idx_cot_fecha_fin_vigencia` (`agente_id`,`fecha_fin_vigencia`,`estado`),
  ADD KEY `idx_agente_emision` (`agente_id`,`emision_estado`),
  ADD KEY `idx_emp_agente` (`empresa_id`,`agente_id`),
  ADD KEY `idx_emp_estado` (`empresa_id`,`estado`),
  ADD KEY `idx_cotizaciones_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_archivos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `cotizacion_id` (`cotizacion_id`),
  ADD KEY `agente_id` (`agente_id`),
  ADD KEY `idx_emp_cot` (`empresa_id`,`cotizacion_id`),
  ADD KEY `idx_cotizacion_archivos_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_comprobantes_pago`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_cotizacion` (`cotizacion_id`),
  ADD KEY `idx_coordinador` (`coordinador_id`),
  ADD KEY `idx_cot_id` (`cotizacion_id`),
  ADD KEY `idx_emp_cot` (`empresa_id`,`cotizacion_id`),
  ADD KEY `idx_cotizacion_comproban_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_detalles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_cotizacion` (`cotizacion_id`),
  ADD KEY `idx_emp_cot` (`empresa_id`,`cotizacion_id`),
  ADD KEY `idx_cotizacion_detalles_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_pagos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `cotizacion_id` (`cotizacion_id`),
  ADD KEY `idx_emp_cot` (`empresa_id`,`cotizacion_id`),
  ADD KEY `idx_cotizacion_pagos_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `emi_checklist`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_cot_tipo` (`cotizacion_id`,`doc_tipo`),
  ADD KEY `idx_cotizacion` (`cotizacion_id`),
  ADD KEY `idx_emp_cot` (`empresa_id`,`cotizacion_id`),
  ADD KEY `idx_emi_checklist_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `empresas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_empresa_slug` (`slug`),
  ADD KEY `idx_empresa_activo` (`activo`)
SQL,
<<<'SQL'
ALTER TABLE `empresa_canales`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_canal_identificador` (`canal`,`identificador`),
  ADD KEY `idx_canal_empresa` (`empresa_id`,`canal`)
SQL,
<<<'SQL'
ALTER TABLE `historial_cliente`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_hist_cliente` (`cliente_id`),
  ADD KEY `idx_hist_fecha` (`fecha`),
  ADD KEY `idx_agente_fecha` (`agente_id`,`fecha`),
  ADD KEY `idx_hist_cliente_fecha` (`cliente_id`,`fecha`),
  ADD KEY `idx_emp_cliente` (`empresa_id`,`cliente_id`),
  ADD KEY `idx_historial_cliente_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `historial_coordinador`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_coordi` (`coordinador_id`),
  ADD KEY `idx_fecha` (`fecha`),
  ADD KEY `idx_emp_coord` (`empresa_id`,`coordinador_id`),
  ADD KEY `idx_historial_coordinado_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `invitaciones`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_invitacion_token` (`token_hash`),
  ADD KEY `idx_invitacion_empresa` (`empresa_id`,`estado`),
  ADD KEY `idx_invitacion_correo` (`correo`)
SQL,
<<<'SQL'
ALTER TABLE `mail_queue`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_mq_pending` (`status`,`tries`,`last_tried_at`),
  ADD KEY `idx_mq_sent_at` (`sent_at`),
  ADD KEY `idx_emp_status` (`empresa_id`,`status`),
  ADD KEY `idx_mail_queue_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `meta_leads`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_leadgen_id` (`leadgen_id`),
  ADD KEY `idx_emp_form` (`empresa_id`,`form_id`),
  ADD KEY `idx_meta_leads_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `notas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_nota_cliente` (`cliente_id`),
  ADD KEY `fk_nota_agente` (`agente_id`),
  ADD KEY `idx_emp_cliente` (`empresa_id`,`cliente_id`),
  ADD KEY `idx_notas_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `notificaciones`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_notif_agente_leida` (`agente_id`,`leida`),
  ADD KEY `idx_notif_agente_fecha` (`agente_id`,`leida`,`creada_en`),
  ADD KEY `idx_agente_leida` (`agente_id`,`leida`),
  ADD KEY `idx_emp_agente_leida` (`empresa_id`,`agente_id`,`leida`),
  ADD KEY `idx_notificaciones_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `polizas`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_polizas_cliente` (`cliente_id`),
  ADD KEY `idx_polizas_agente` (`agente_id`),
  ADD KEY `idx_polizas_estado` (`estado`),
  ADD KEY `idx_polizas_fecha_fin` (`fecha_fin`),
  ADD KEY `idx_pol_renovacion` (`fecha_fin`,`renovacion_notificada`,`eliminado_en`),
  ADD KEY `idx_emp_estado` (`empresa_id`,`estado`),
  ADD KEY `idx_emp_agente` (`empresa_id`,`agente_id`),
  ADD KEY `idx_polizas_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `renovacion_notificaciones_programadas`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_poliza_dias` (`poliza_id`,`dias_antes`),
  ADD UNIQUE KEY `ux_poliza_dias` (`poliza_id`,`dias_antes`),
  ADD KEY `idx_fecha_prog` (`fecha_programada`,`enviada`),
  ADD KEY `idx_emp_enviada` (`empresa_id`,`enviada`),
  ADD KEY `idx_renovacion_notificac_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `vida_solicitudes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_vida_sol_creado` (`created_at`),
  ADD KEY `idx_emp_estado` (`empresa_id`,`estado`),
  ADD KEY `idx_vida_solicitudes_empresa` (`empresa_id`)
SQL,
<<<'SQL'
ALTER TABLE `agentes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `catalogos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `citas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `clientes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `configuracion`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `cotizaciones`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_archivos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_comprobantes_pago`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_detalles`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_pagos`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `emi_checklist`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `empresas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `empresa_canales`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `historial_cliente`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `historial_coordinador`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `invitaciones`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `mail_queue`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `meta_leads`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `notas`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `notificaciones`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `polizas`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `renovacion_notificaciones_programadas`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `vida_solicitudes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT
SQL,
<<<'SQL'
ALTER TABLE `agentes`
  ADD CONSTRAINT `fk_agentes_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `catalogos`
  ADD CONSTRAINT `fk_catalogos_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `citas`
  ADD CONSTRAINT `fk_cita_agente` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_cita_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_citas_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `clientes`
  ADD CONSTRAINT `fk_cliente_agente` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_clientes_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `cotizaciones`
  ADD CONSTRAINT `fk_cot_agente` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_cot_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_cotizaciones_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_archivos`
  ADD CONSTRAINT `cotizacion_archivos_ibfk_1` FOREIGN KEY (`cotizacion_id`) REFERENCES `cotizaciones` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `cotizacion_archivos_ibfk_2` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`),
  ADD CONSTRAINT `fk_cotizacion_archivos_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_comprobantes_pago`
  ADD CONSTRAINT `fk_cotizacion_comprobantes_pago_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_detalles`
  ADD CONSTRAINT `fk_cotdet_cot` FOREIGN KEY (`cotizacion_id`) REFERENCES `cotizaciones` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_cotizacion_detalles_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `cotizacion_pagos`
  ADD CONSTRAINT `cotizacion_pagos_ibfk_1` FOREIGN KEY (`cotizacion_id`) REFERENCES `cotizaciones` (`id`),
  ADD CONSTRAINT `fk_cotizacion_pagos_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `emi_checklist`
  ADD CONSTRAINT `fk_emi_checklist_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `empresa_canales`
  ADD CONSTRAINT `fk_canales_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `historial_cliente`
  ADD CONSTRAINT `fk_hist_agente` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_hist_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_historial_cliente_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `historial_coordinador`
  ADD CONSTRAINT `fk_historial_coordinador_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `invitaciones`
  ADD CONSTRAINT `fk_invitaciones_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `mail_queue`
  ADD CONSTRAINT `fk_mail_queue_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `meta_leads`
  ADD CONSTRAINT `fk_meta_leads_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `notas`
  ADD CONSTRAINT `fk_nota_agente` FOREIGN KEY (`agente_id`) REFERENCES `agentes` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_nota_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_notas_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `notificaciones`
  ADD CONSTRAINT `fk_notificaciones_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `polizas`
  ADD CONSTRAINT `fk_polizas_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `renovacion_notificaciones_programadas`
  ADD CONSTRAINT `fk_renovacion_notificaciones_programadas_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
<<<'SQL'
ALTER TABLE `vida_solicitudes`
  ADD CONSTRAINT `fk_vida_solicitudes_empresa` FOREIGN KEY (`empresa_id`) REFERENCES `empresas` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
SQL,
        ];

        foreach ($ddl as $sql) {
            $db->exec($sql);
        }

        $slug = trim((string) (getenv('EMPRESA_SLUG') ?: ''));
        if ($slug === '') {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT', $nombre) ?: $nombre;
            $slug  = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $ascii), '-'));
        }

        $db->prepare(
            'INSERT INTO empresas
                (id, nombre, slug, razon_social, rfc, correo_contacto, telefono, plan, max_usuarios, activo, creado_en)
             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())'
        )->execute([
            $nombre,
            $slug,
            getenv('EMPRESA_RAZON_SOCIAL') ?: $nombre,
            getenv('EMPRESA_RFC') ?: null,
            getenv('EMPRESA_CORREO') ?: null,
            getenv('EMPRESA_TELEFONO') ?: null,
            'ilimitado',
            999,
        ]);
    },

    'down' => function (PDO $db, SchemaHelper $s): void {
        throw new RuntimeException(
            '000_esquema_base no se revierte: borraría todas las tablas del CRM. '
            . 'Para empezar de cero, crea una base de datos nueva.'
        );
    },
];
