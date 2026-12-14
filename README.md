# CRM Seguros

CRM multiempresa para agencias de seguros: leads desde el sitio, Meta Lead Ads, WhatsApp y Telegram; citas, cotizaciones, emisión, pólizas y renovaciones.

PHP 8.1+ sin framework, MySQL 5.7+ / 8 (o MariaDB 10.4+), pensado para hosting compartido con cPanel.

## Estructura

```
crm-seguros/
├── App/            Código de la aplicación (controladores, modelos, servicios, vistas, crons)
├── Core/           Arranque (bootstrap.php), autoloader, router y funciones de apoyo
├── Database/       Conexión, runner de migraciones y migraciones (000 → 009)
├── bin/            migrate.php y crear-usuario.php (línea de comandos)
├── public/         ÚNICA carpeta expuesta a internet (raíz del subdominio)
├── storage/        Logs, sesiones de bots, rate limiting y locks (no público)
├── uploads/        Expedientes subidos (no público; se sirven con /archivo)
├── composer.json
└── .env.example.php
```

## Instalación

1. **Subdominio.** En cPanel → Dominios, crea `seguros.libertyfin.com.mx` con la raíz de documentos apuntando a `crm-seguros/public`. Activa SSL (AutoSSL).
2. **Base de datos.** Crea una base y un usuario en cPanel → Bases de datos MySQL.
3. **Archivos.** Sube el proyecto completo fuera de `public_html`, por ejemplo a `/home/usuario/crm-seguros`.
4. **Configuración.** Copia `.env.example.php` como `.env.php` y llénalo. Como mínimo: `APP_URL`, `DB_*`, `EMPRESA_NOMBRE`, `CONTACT_EMAIL`, `CONTACT_PHONE`, `WHATSAPP_PUBLIC_NUMBER` y `SMTP_*`.
5. **Dependencias.** Desde la Terminal de cPanel, en la carpeta del proyecto: `composer install --no-dev`.
6. **Esquema.** `php bin/migrate.php up`. En una base vacía crea todas las tablas y la empresa inicial con los datos de `EMPRESA_*`.
   En una base existente aplica las correcciones pendientes (008 y 009). **Corre `up` antes de usar el código nuevo**: el alta de clientes ya guarda NULL en fechas y listas que no se capturaron, y eso requiere la 009.
7. **Primer usuario.** `php bin/crear-usuario.php` (propietario de la plataforma) o `php bin/crear-usuario.php --rol=superadmin` (administrador de la empresa 1).
8. **Permisos.** `storage/` y `uploads/` deben ser escribibles por PHP (750).
9. **Crons** (cPanel → Trabajos de cron), con la ruta real del proyecto:

| Cuándo | Comando |
|---|---|
| Cada minuto | `php /ruta/crm-seguros/App/Cron/CronMail.php` |
| Cada 5 minutos | `php /ruta/crm-seguros/App/Cron/TelegramRecordatorio.php` |
| Cada hora | `php /ruta/crm-seguros/App/Cron/VencerCitas.php` |
| Cada hora (min 23) | `php /ruta/crm-seguros/App/Cron/WebhookKeepAlive.php` |
| Diario 02:00 | `php /ruta/crm-seguros/App/Cron/SubirIdriveYBorrar.php` |
| Diario 03:00 | `php /ruta/crm-seguros/App/Cron/BorrarArchivosBorrados.php` |
| Diario 03:00 | `php /ruta/crm-seguros/App/Cron/LimpiarSesiones.php` |
| Diario 08:00 | `php /ruta/crm-seguros/App/Cron/CronRenovaciones.php` |

10. **Webhooks.**
    - WhatsApp y Meta: registra `https://<dominio>/whatsapp/webhook` y `https://<dominio>/meta/webhook` en Meta Developers, y da de alta el `phone_number_id` en la tabla `empresa_canales`.
    - Telegram: con `DIAGNOSTICO_HABILITADO=1` y sesión de propietario abre `/register_webhook.php` una vez; después vuelve a poner `0`.

## Rutas principales

- `/` — login (con sesión, lleva a la pantalla de cada rol)
- `/inicio` — sitio público; `/seguros/autos|vida|gmm|empresas`, `/formulario`, `/campana-vehicular`
- `/aviso-privacidad`, `/terminos`, `/condiciones`

## Operación

- `php bin/migrate.php status` — estado de las migraciones. Respalda la base antes de `up` en producción.
- Logs en `storage/logs/` (`php-errores.log`, `security.log`, y los de crons y webhooks).
- `WEBHOOK_DEBUG_LOG=1` solo para diagnosticar y por poco tiempo.

## Reglas para quien desarrolle

- Toda consulta a tablas de negocio se filtra por `empresa_id` (BaseModel lo hace solo; el SQL a mano lo lleva explícito).
- Todo POST con sesión lleva token CSRF. `public/js/csrf.js` lo agrega solo y `public/index.php` lo exige.
- Las vistas no emiten su propia Content-Security-Policy. Los `<script>` en línea llevan `nonce`, y no se usan `onclick=` ni similares.
- Los archivos se reciben con `App\Services\Subidas::guardar()` y se sirven con `/archivo`.
- Los datos de contacto, el dominio y los IDs externos salen de `.env.php` (`url()`, `contacto()`), nunca escritos en el código.
- Los correos salen por `App\Services\MailQueue`.
- Los leads se reparten con `App\Services\AsignadorAsesor`.
