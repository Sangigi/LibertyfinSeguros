<?php
declare(strict_types=1);

/**
 * Aviso de privacidad (pública, sin sesión).
 *
 * Es la única página pública además del login: la LFPDPPP la exige para los
 * datos que guarda el CRM, y Meta pide su enlace en cada formulario de Lead
 * Ads. El texto es una base: revísalo con quien lleve el tema legal.
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Aviso de privacidad | <?= e(CRM_MARCA) ?></title>
<meta name="description" content="Aviso de privacidad de <?= e(CRM_MARCA) ?> conforme a la LFPDPPP.">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Google+Sans:ital,opsz,wght@0,17..18,400..700;1,17..18,400..700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset_url('css/legal.css') ?>">
<link rel="icon" type="image/png" sizes="32x32" href="<?= asset_url('images/logo.png') ?>">
</head>
<body>

<header class="barra">
  <div class="marca"><span class="marca-cuadro"></span><?= e(CRM_MARCA) ?></div>
  <a class="volver" href="/login">Iniciar sesión</a>
</header>

<main class="hoja">
  <p class="etiqueta">Legal · Actualizado en diciembre de 2026</p>
  <h1>Aviso de privacidad</h1>

  <p class="resumen"><strong>En corto:</strong> usamos tus datos para asesorarte en seguros y darte seguimiento. No los vendemos. Puedes ejercer tus derechos ARCO en cualquier momento escribiendo a <a href="mailto:<?= e(contacto('privacidad')) ?>"><?= e(contacto('privacidad')) ?></a>.</p>

  <nav class="indice" aria-label="Contenido">
    <ol>
      <li><a href="#responsable">Responsable del tratamiento</a></li>
      <li><a href="#datos">Datos que recabamos</a></li>
      <li><a href="#finalidades">Finalidades</a></li>
      <li><a href="#transferencias">Transferencias</a></li>
      <li><a href="#derechos">Derechos ARCO</a></li>
      <li><a href="#cookies">Cookies</a></li>
      <li><a href="#cambios">Cambios al aviso</a></li>
    </ol>
  </nav>

  <h2 id="responsable">1. Responsable del tratamiento</h2>
  <p><strong><?= e(razon_social()) ?></strong> (en adelante "<?= e(CRM_MARCA) ?>"), con domicilio en Ciudad de México, México, es responsable del tratamiento de los datos personales que nos proporciones.</p>
  <p>Para cualquier consulta sobre este aviso puedes contactarnos en:</p>
  <ul>
    <li>Correo electrónico: <a href="mailto:<?= e(contacto('privacidad')) ?>"><?= e(contacto('privacidad')) ?></a></li>
<?php if (contacto('telefono') !== ''): ?>
    <li>Teléfono: <a href="tel:<?= e(contacto('tel')) ?>"><?= e(contacto('telefono')) ?></a></li>
<?php endif; ?>
  </ul>

  <h2 id="datos">2. Datos que recabamos</h2>
  <p>Para las finalidades de este aviso podemos recabar estas categorías de datos personales:</p>
  <h3>Identificación y contacto</h3>
  <ul>
    <li>Nombre completo</li>
    <li>Correo electrónico</li>
    <li>Número de teléfono</li>
    <li>Fecha de nacimiento</li>
    <li>Código postal y estado de residencia</li>
  </ul>
  <h3>Datos para cotizar seguros</h3>
  <ul>
    <li>Datos del vehículo (marca, modelo, año) para seguros de auto</li>
    <li>Edad y condición general de salud para gastos médicos mayores</li>
    <li>Datos de beneficiarios para seguros de vida</li>
    <li>Suma asegurada requerida</li>
  </ul>
  <h3>Datos técnicos y de origen</h3>
  <ul>
    <li>Medio por el que nos contactaste (por ejemplo, un formulario de Meta o la captura de un asesor)</li>
    <li>Dirección IP y tipo de navegador de quienes usan el sistema, que se registran por seguridad</li>
  </ul>
  <p><strong>No recabamos datos sensibles</strong> en el sentido del artículo 3, fracción VI de la LFPDPPP, salvo la información de salud estrictamente necesaria para cotizar gastos médicos mayores, que se trata con especial cuidado y solo con tu consentimiento expreso.</p>

  <h2 id="finalidades">3. Finalidades del tratamiento</h2>
  <h3>Primarias (necesarias para la relación contractual)</h3>
  <ul>
    <li>Brindarte asesoría personalizada en seguros de auto, vida y gastos médicos mayores</li>
    <li>Generar cotizaciones y comparativas entre aseguradoras</li>
    <li>Formalizar la contratación de pólizas</li>
    <li>Darte seguimiento posventa y gestionar renovaciones</li>
    <li>Atender reclamaciones y siniestros</li>
    <li>Cumplir obligaciones legales y regulatorias ante la CNSF</li>
  </ul>
  <h3>Secundarias (puedes negarte)</h3>
  <ul>
    <li>Enviarte información sobre nuevos productos y servicios de seguros</li>
    <li>Compartirte contenido sobre seguros</li>
    <li>Invitarte a eventos o campañas especiales</li>
    <li>Realizar encuestas de satisfacción</li>
  </ul>
  <p>Si no quieres que usemos tus datos para estas finalidades secundarias, escríbenos a <a href="mailto:<?= e(contacto('privacidad')) ?>"><?= e(contacto('privacidad')) ?></a>. Negarte no afecta los servicios principales.</p>

  <h2 id="transferencias">4. Transferencias de datos</h2>
  <p>Podemos transferir tus datos personales a:</p>
  <ul>
    <li><strong>Aseguradoras autorizadas por la CNSF</strong>, para cotizar y emitir pólizas. Esta transferencia es necesaria para la relación contractual.</li>
    <li><strong>Proveedores de tecnología</strong> (alojamiento, correo electrónico y almacenamiento de archivos), que actúan como encargados del tratamiento bajo acuerdos de confidencialidad.</li>
    <li><strong>Autoridades competentes</strong>, cuando lo exija la ley, una resolución judicial o la CNSF.</li>
  </ul>
  <p>En ningún caso vendemos, rentamos ni cedemos tus datos a terceros con fines comerciales propios.</p>

  <h2 id="derechos">5. Derechos ARCO</h2>
  <p>Tienes derecho a <strong>acceder, rectificar, cancelar u oponerte</strong> al tratamiento de tus datos personales, así como a revocar tu consentimiento. Para ejercerlos, envía una solicitud a <a href="mailto:<?= e(contacto('privacidad')) ?>"><?= e(contacto('privacidad')) ?></a> con:</p>
  <ol>
    <li>Tu nombre completo y el correo que tenemos registrado</li>
    <li>El derecho que quieres ejercer</li>
    <li>Una descripción clara del dato o tratamiento al que te refieres</li>
    <li>Copia de una identificación oficial</li>
  </ol>
  <p>Responderemos una vez recibida la solicitud completa, dentro de los plazos que marca la ley.</p>

  <h2 id="cookies">6. Cookies</h2>
  <p>Este sitio solo usa cookies esenciales: la de sesión, que mantiene abierta tu cuenta mientras trabajas, y las de seguridad que la protegen. No usamos cookies de analítica ni de publicidad.</p>

  <h2 id="cambios">7. Cambios a este aviso</h2>
  <p>Podemos actualizar este aviso en cualquier momento. Publicaremos cada cambio en esta página con su fecha. Si un cambio afecta de forma importante el tratamiento de tus datos, te avisaremos al correo que tenemos registrado.</p>
</main>

<footer class="pie">© <?= date('Y') ?> <?= e(razon_social()) ?></footer>

</body>
</html>
