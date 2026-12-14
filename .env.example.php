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

// ── Empresa inicial (solo la usa la migración 000 en una base vacía) ──────────
putenv('EMPRESA_NOMBRE=');          // p. ej. LibertyFin
putenv('EMPRESA_SLUG=');            // vacío = se genera del nombre
putenv('EMPRESA_RAZON_SOCIAL=');    // también aparece como responsable en el aviso de privacidad
putenv('EMPRESA_RFC=');
putenv('EMPRESA_CORREO=');
putenv('EMPRESA_TELEFONO=');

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
