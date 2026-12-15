<?php
/**
 * .env.example.php — plantilla de configuración.
 *
 * 1. Copia este archivo como .env.php en la raíz del proyecto (junto a App/,
 *    Core/ y Database/, NUNCA dentro de public/).
 * 2. Llena los valores. Lo que no uses puede quedarse vacío.
 * 3. No subas .env.php a Git ni lo incluyas en respaldos que compartas.
 *
 * Todas las variables aquí son las que el código lee con getenv().
 */

// ── Aplicación ────────────────────────────────────────────────────────────────
putenv('APP_ENV=production');                        // production | development
putenv('APP_URL=https://seguros.libertyfin.com.mx'); // sin diagonal final; lo usan correos y crons
putenv('APP_TIMEZONE=America/Mexico_City');
putenv('ASSET_PREFIX=');                             // vacío si el dominio apunta a public/

// ── Contacto (aviso de privacidad y correos) ─────────────────────────────────
putenv('CONTACT_EMAIL=');            // buzón general y destino de avisos de leads si la empresa no tiene uno
putenv('PRIVACY_EMAIL=');            // derechos ARCO; vacío = CONTACT_EMAIL
putenv('CONTACT_PHONE=');            // como se muestra, p. ej. 55 1234 5678; vacío = no se muestra

// ── Base de datos ─────────────────────────────────────────────────────────────
putenv('DB_HOST=localhost');
putenv('DB_PORT=3306');
putenv('DB_NAME=');
putenv('DB_USER=');
putenv('DB_PASS=');
putenv('DB_TIMEZONE=-06:00');   // hora de CDMX para NOW() en MySQL; vacío = la del servidor
putenv('DB_PERSISTENT=0');      // 1 solo si tu servidor lo recomienda

// ── Dueño de la plataforma ────────────────────────────────────────────────────
// La cuenta dueña de todo (rol propietario) NO va aquí: se crea una vez con
//   php bin/crear-usuario.php --rol=propietario
// Ve el panel de Ventas y todas las agencias. Las agencias se registran solas
// desde la landing de Libertyfin.
putenv('EMPRESA_RAZON_SOCIAL=');    // razón social de quien opera la plataforma: es el responsable en el aviso de privacidad

// Empresa inicial (OPCIONAL, solo la usa la migración 000 en una base vacía).
// Vacío = la base nace sin agencias. Si se llena, se crea la empresa 1, sin vencimiento.
putenv('EMPRESA_NOMBRE=');
putenv('EMPRESA_SLUG=');            // vacío = se genera del nombre
putenv('EMPRESA_RFC=');
putenv('EMPRESA_CORREO=');
putenv('EMPRESA_TELEFONO=');

// ── Plan y prueba gratis ──────────────────────────────────────────────────────
putenv('PLAN_NOMBRE=Libertyfin Seguros');
putenv('PLAN_PRECIO=799');          // pesos al mes MÁS IVA, como lo muestra la landing (el POS no decide el monto)
putenv('PLAN_IVA=16');              // % que se suma al cobrar; 0 = PLAN_PRECIO ya incluye IVA
putenv('PLAN_MESES_GRATIS_ANUAL=2');// pagando 12 meses se cobran 10 ("2 meses gratis", como dice la landing)
putenv('PLAN_MAX_USUARIOS=0');      // usuarios por agencia; 0 = sin tope
putenv('PRUEBA_DIAS=14');           // días de prueba gratis al registrarse
putenv('REGISTROS_DIA_MAX=100');    // altas por día en toda la plataforma (freno ante robots)

// ── Landing de Libertyfin (registro, inicio de sesión único y pagos) ───────────
// Genera cada secreto con:  php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
putenv('LANDING_URL=https://libertyfin.com.mx/');
putenv('LANDING_CLIENTE=libertyfin');
putenv('LANDING_SECRETO=');         // EL MISMO que 'secreto' en includes/seguros-config.php de la landing
putenv('LANDING_VOLVER=https://libertyfin.com.mx/acceso/seguros/');  // a dónde puede volver el SSO; varias separadas por coma
putenv('LANDING_COOKIE_DOMINIO=.libertyfin.com.mx');  // aviso lf_seguros para el salto silencioso; vacío = sin aviso
putenv('COBRO_SECRETO=');           // EL MISMO que 'seguros' => 'secreto' en app/config/integraciones.php del POS

// ── Correo (SMTP) ─────────────────────────────────────────────────────────────
putenv('SMTP_HOST=');
putenv('SMTP_PORT=465');
putenv('SMTP_USER=');
putenv('SMTP_PASS=');
putenv('SMTP_FROM=');
putenv('SMTP_FROM_NAME=CRM Seguros');

// ── Meta Lead Ads ─────────────────────────────────────────────────────────────
// También pueden guardarse en la tabla `configuracion` desde el panel.
putenv('META_VERIFY_TOKEN=');
putenv('META_APP_SECRET=');
putenv('META_PAGE_ACCESS_TOKEN=');
// Agencia que recibe los leads de un formulario que no está asignado a ninguna
// (meta_form_empresa_* / meta_page_empresa_*). Vacío = esos leads no se asignan
// a nadie y quedan en el log; con varias agencias, nunca caen en una al azar.
putenv('META_EMPRESA_POR_DEFECTO=');

// ── iDrive e2 (almacenamiento S3 de expedientes) ──────────────────────────────
putenv('IDRIVE_ENDPOINT=');            // sin https://, p. ej. s3.us-west-2.idrivee2.com
putenv('IDRIVE_REGION=us-west-2');
putenv('IDRIVE_BUCKET=');
putenv('IDRIVE_KEY_ID=');
putenv('IDRIVE_KEY_SECRET=');

// ── Redis (opcional; sin él, el rate limiting usa archivos) ───────────────────
putenv('REDIS_HOST=');
putenv('REDIS_PORT=6379');
putenv('REDIS_PASSWORD=');

// ── Red y seguridad ───────────────────────────────────────────────────────────
putenv('TRUSTED_PROXIES=');            // IPs de proxy/CDN separadas por coma, si usas uno
putenv('HEALTH_CHECK_TOKEN=');         // para /api/health?deep=1&token=…

// ── Diagnóstico: dejar en 0 en producción ─────────────────────────────────────
putenv('DIAGNOSTICO_HABILITADO=0');
putenv('WEBHOOK_DEBUG_LOG=0');
