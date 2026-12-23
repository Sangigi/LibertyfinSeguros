# CRM Seguros

CRM multiempresa para agencias de seguros: clientes (captura manual y Meta Lead Ads), citas, cotizaciones, emisión, pólizas y renovaciones. No hay sitio público: el subdominio abre directo en el login.

Es **Libertyfin Seguros**: las agencias se registran solas en la landing de Libertyfin (libertyfin.com.mx) con 14 días de prueba, pagan un solo plan (cobrado por el POS con Paga de Todo) y, si vence sin pago, quedan en solo lectura. Una cuenta **propietario** es dueña de todo y ve el panel de Ventas de toda la plataforma.

PHP 8.1+ sin framework, MySQL 5.7+ / 8 (o MariaDB 10.4+), pensado para hosting compartido con cPanel.

## Estructura

```
crm-seguros/
├── App/            Código de la aplicación (controladores, modelos, servicios, vistas, crons)
├── Core/           Arranque (bootstrap.php), autoloader, router y funciones de apoyo
├── Database/       Conexión, runner de migraciones y migraciones (000 → 010)
├── bin/            migrate.php y crear-usuario.php (línea de comandos)
├── public/         ÚNICA carpeta expuesta a internet (raíz del subdominio)
├── storage/        Logs, rate limiting y locks (no público)
├── uploads/        Expedientes subidos (no público; se sirven con /archivo)
├── composer.json
└── .env.example.php
```

## Instalación

1. **Subdominio.** En cPanel → Dominios, crea `seguros.libertyfin.com.mx` con la raíz de documentos apuntando a `crm-seguros/public`. Activa SSL (AutoSSL).
2. **Base de datos.** Crea una base y un usuario en cPanel → Bases de datos MySQL.
3. **Archivos.** Sube el proyecto completo fuera de `public_html`, por ejemplo a `/home/usuario/crm-seguros`.
4. **Configuración.** Copia `.env.example.php` como `.env.php` y llénalo. Como mínimo: `APP_URL`, `DB_*`, `EMPRESA_RAZON_SOCIAL`, `CONTACT_EMAIL`, `SMTP_*`, y para la landing `LANDING_SECRETO`, `LANDING_VOLVER` y `COBRO_SECRETO` (ver abajo). `EMPRESA_NOMBRE` es opcional.
5. **Dependencias.** Desde la Terminal de cPanel, en la carpeta del proyecto: `composer install --no-dev`.
6. **Esquema.** `php bin/migrate.php up`. En una base vacía crea todas las tablas (y la empresa 1 solo si definiste `EMPRESA_NOMBRE`).
   En una base existente aplica las correcciones pendientes (008 a 010). **Corre `up` antes de usar el código nuevo**: el alta de clientes ya guarda NULL en fechas y listas que no se capturaron (009), y el código ya no conoce las columnas de los bots (010).
7. **La cuenta dueña de todo.** `php bin/crear-usuario.php --rol=propietario`. Entra directo al panel de Ventas (`/plataforma`) y a Empresas; no pertenece a ninguna agencia. (`--rol=superadmin --empresa=N` crea al administrador de una agencia existente.)
8. **Permisos.** `storage/` y `uploads/` deben ser escribibles por PHP (750).
9. **Crons** (cPanel → Trabajos de cron), con la ruta real del proyecto:

| Cuándo | Comando |
|---|---|
| Cada minuto | `php /ruta/crm-seguros/App/Cron/CronMail.php` |
| Cada hora | `php /ruta/crm-seguros/App/Cron/VencerCitas.php` |
| Diario 02:00 | `php /ruta/crm-seguros/App/Cron/SubirIdriveYBorrar.php` |
| Diario 03:00 | `php /ruta/crm-seguros/App/Cron/BorrarArchivosBorrados.php` |
| Diario 08:00 | `php /ruta/crm-seguros/App/Cron/CronRenovaciones.php` |
| Diario 09:05 | `php /ruta/crm-seguros/App/Cron/CronSuscripciones.php` (avisos de prueba y plan por vencer) |

10. **Meta Lead Ads.** Registra `https://<dominio>/meta/webhook` en Meta Developers. Para mandar los leads de un formulario o página a una empresa distinta de la 1, agrega en `configuracion` (empresa_id 0) la clave `meta_form_empresa_<form_id>` o `meta_page_empresa_<page_id>` con el id o el slug de la empresa. En los formularios de Meta usa `https://<dominio>/aviso-privacidad` como enlace de la política de privacidad.

## Agencias, prueba y pagos (landing de Libertyfin)

El CRM habla con la landing con el mismo contrato que Escuelas (SACI): SSO con código de un solo uso y una API firmada.

1. **Secretos.** Genera dos con `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`:
   - `LANDING_SECRETO` → el mismo en `includes/seguros-config.php` de la landing (`'secreto'`).
   - `COBRO_SECRETO` → el mismo en `app/config/integraciones.php` del POS (bloque `'seguros'`, con `'activo' => true`).
2. **`LANDING_VOLVER`** = `https://libertyfin.com.mx/acceso/seguros/` (idéntica, con diagonal final).
3. **Plan.** `PLAN_PRECIO` (al mes, más IVA), `PLAN_IVA`, `PLAN_MESES_GRATIS_ANUAL`, `PRUEBA_DIAS`. El POS cobra lo que diga el CRM.
4. **Estados de una agencia** (`empresas.prueba_hasta` / `pagado_hasta`): en prueba, pagada, vencida (solo lectura: ve todo, no captura) o sin vencimiento (las que existían antes; el propietario les pone fechas en Empresas → Prueba / Registrar pago).

Flujo del pago: la landing pide la orden al CRM (`cuenta_cobro`), el POS genera la liga/CLABE/código con su cuenta de Paga de Todo (el proveedor solo avisa al POS), y al confirmarse el POS llama a `cobro_confirmar` firmado. Si ese aviso falla, el POS lo reintenta; y siempre se puede registrar el pago a mano en Empresas.

## Rutas principales

- `/` — con sesión, lleva a la pantalla de cada rol; sin sesión, manda al login único de la landing (`libertyfin.com.mx/acceso/?s=seguros`). Salir y la sesión vencida también terminan ahí
- `/?local=1` — login propio, de respaldo por si la landing falla. Es la única entrada de la cuenta **propietario** (no pertenece a ninguna agencia y la landing no la acepta). También es el que se usa si `LANDING_SECRETO` está vacío. "Recordar sesión" deja el navegador recordado 30 días (cookie que cambia en cada uso; se borra al salir o al cambiar la contraseña). Si un correo tiene varias cuentas con la misma contraseña, pregunta a cuál entrar
- `/registro?token=…` — activación de cuenta por invitación
- `/recuperar`, `/restablecer?token=…` — "¿Olvidaste tu contraseña?": enlace por correo que sirve una vez y vence en 1 hora (la contraseña nueva aplica a todas las cuentas de ese correo)
- `/aviso-privacidad` — única página pública además del login (la pide la ley y Meta)
- `/meta/webhook` — entrada de leads de Meta (sin sesión, firmada con HMAC)
- `/sso`, `/entrar` — ida y vuelta con la landing (código de un solo uso)
- `/api/landing?action=…` — API de la landing y del POS (firmada o con token de cuenta)
- `/plataforma` — Ventas (propietario): plataforma y agencias · `/plataforma/empresas` — agencias, pagos y pruebas

## Operación

- `php bin/migrate.php status` — estado de las migraciones. Respalda la base antes de `up` en producción.
- Logs en `storage/logs/` (`php-errores.log`, `security.log`, `meta.log` y los de los crons).
- `WEBHOOK_DEBUG_LOG=1` solo para diagnosticar y por poco tiempo.

## Reglas para quien desarrolle

- Toda consulta a tablas de negocio se filtra por `empresa_id` (BaseModel lo hace solo; el SQL a mano lo lleva explícito).
- Todo POST con sesión lleva token CSRF. `public/js/csrf.js` lo agrega solo y `public/index.php` lo exige.
- Las vistas no emiten su propia Content-Security-Policy. Los `<script>` en línea llevan `nonce`, y no se usan `onclick=` ni similares.
- Los archivos se reciben con `App\Services\Subidas::guardar()` y se sirven con `/archivo`.
- Los datos de contacto, el dominio y los IDs externos salen de `.env.php` (`url()`, `contacto()`), nunca escritos en el código.
- Los correos salen por `App\Services\MailQueue`.
- Los leads se reparten con `App\Services\AsignadorAsesor`.
