<?php
/**
 * Landing de la campaña vehicular (anuncios). Antes era un HTML estático en
 * public/campana-vehicular/index.html con el teléfono, el WhatsApp y el
 * dominio escritos a mano; ahora salen de .env.php como el resto del sitio.
 * Sus CSS, JS e imágenes siguen en public/campana-vehicular/.
 */
?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
  <!-- =====================================================
       SEO & META TAGS — CRM Seguros
       ===================================================== -->
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <link rel="icon" href="<?= asset_url('images/logo.png') ?>">
  <!-- Primary Meta -->
  <title>CRM Seguros | Seguro de Auto, Moto y Flotillas en México — Cotiza</title>
  <meta name="description" content="Cotiza tu seguro vehicular con CRM Seguros. Cobertura para auto, moto y flotillas. Precios competitivos, atención 24/7 y asesor dedicado. ¡Cotiza ahora!" />
  <meta name="keywords" content="seguro de auto, seguro de moto, seguro flotilla, seguro vehicular México, cotizar seguro auto, seguro barato CDMX, CRM Seguros, renovar seguro auto" />
  <meta name="author" content="CRM Seguros" />
  <meta name="robots" content="noindex, nofollow" />
  <link rel="canonical" href="<?= e(url('/campana-vehicular')) ?>" />

  <!-- Open Graph / Facebook Ads -->
  <meta property="og:type" content="website" />
  <meta property="og:url" content="<?= e(url('/campana-vehicular')) ?>" />
  <meta property="og:title" content="CRM Seguros | Seguro de Auto, Moto y Flotillas — Cotiza" />
  <meta property="og:description" content="Protege tu vehículo con el respaldo de las mejores aseguradoras. Cotización Un asesor te responde pronto. Atención personalizada 24/7." />
  <meta property="og:image" content="<?= e(url('/images/banner_vehiculos.webp')) ?>" />
  <meta property="og:image:width" content="1200" />
  <meta property="og:image:height" content="630" />
  <meta property="og:image:alt" content="CRM Seguros — Seguro vehicular para auto, moto y flotillas" />
  <meta property="og:site_name" content="CRM Seguros" />
  <meta property="og:locale" content="es_MX" />

  <!-- Twitter Card -->
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" content="CRM Seguros | Cotiza tu Seguro Vehicular" />
  <meta name="twitter:description" content="Seguro de auto, moto y flotillas con las mejores aseguradoras de México. Cotización Un asesor te responde pronto." />
  <meta name="twitter:image" content="<?= e(url('/images/banner_vehiculos.webp')) ?>" />

  <!-- Geo -->
  <meta name="geo.region" content="MX-CMX" />
  <meta name="geo.placename" content="Ciudad de México" />
  <meta name="geo.position" content="19.4326;-99.1332" />
  <meta name="ICBM" content="19.4326, -99.1332" />

  <!-- Favicon -->
    <link rel="apple-touch-icon" href="<?= asset_url('images/logo.png') ?>" />

  <!-- Preconnect fonts -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" />

  <!-- Stylesheet -->
  <link rel="stylesheet" href="<?= asset_url('campana-vehicular/css/styles.css') ?>" />

  <!-- Schema.org Structured Data -->
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "InsuranceAgency",
        "@id": "<?= e(url('/#organization')) ?>",
        "name": "CRM Seguros",
        "url": "<?= e(url('')) ?>",
        "logo": "<?= e(url('/images/logo.png')) ?>",
        "description": "Agencia especializada en seguros vehiculares: auto, moto y flotillas en México.",
        "telephone": <?= json_encode(contacto('tel')) ?>,
        "email": "<?= e(contacto('correo')) ?>",
        "address": {
          "@type": "PostalAddress",
          "addressLocality": "Ciudad de México",
          "addressCountry": "MX"
        },
        "openingHoursSpecification": {
          "@type": "OpeningHoursSpecification",
          "dayOfWeek": ["Monday","Tuesday","Wednesday","Thursday","Friday","Saturday","Sunday"],
          "opens": "00:00",
          "closes": "23:59"
        }
      },
      {
        "@type": "WebPage",
        "@id": "<?= e(url('/campana-vehicular')) ?>",
        "url": "<?= e(url('/campana-vehicular')) ?>",
        "name": "Seguro de Auto, Moto y Flotillas — Cotiza | CRM Seguros",
        "description": "Obtén cotización gratuita de tu seguro vehicular. Auto, moto y flotillas con las mejores aseguradoras.",
        "inLanguage": "es-MX",
        "publisher": { "@id": "<?= e(url('/#organization')) ?>" }
      },
      {
        "@type": "FAQPage",
        "mainEntity": [
          {
            "@type": "Question",
            "name": "¿Qué tipos de seguros vehiculares ofrecen?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Ofrecemos seguro de auto, moto y flotillas con cobertura amplia, asistencia vial 24/7 y las mejores aseguradoras de México."
            }
          },
          {
            "@type": "Question",
            "name": "¿Puedo pagar mi seguro a meses sin intereses?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Sí, contamos con opciones de pago de contado y a meses. Un asesor te informará las opciones disponibles según la aseguradora y tu perfil."
            }
          },
          {
            "@type": "Question",
            "name": "¿Cuánto tarda en activarse mi póliza?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Tu póliza se activa de forma inmediata al realizar el pago. Recibirás tu póliza digital por correo electrónico."
            }
          },
          {
            "@type": "Question",
            "name": "¿Atienden flotillas de vehículos para empresas?",
            "acceptedAnswer": {
              "@type": "Answer",
              "text": "Sí, tenemos soluciones especiales para flotas empresariales con precios y coberturas adaptadas al tamaño de tu flota."
            }
          }
        ]
      }
    ]
  }
  </script>
  <?php require ROOT . '/App/Views/partials/_google_ads.php'; ?>
</head>
<body>

  <!-- ===================================================
       NAVBAR
       =================================================== -->
  <header class="navbar" role="banner">
    <div class="container">
      <a href="<?= e(url('/inicio')) ?>" class="navbar-logo" aria-label="Inicio CRM Seguros">
        <img src="<?= asset_url('images/logo.png') ?>" alt="CRM Seguros" />
      </a>
      <div class="navbar-cta">
        <a href="tel:<?= e(contacto('tel')) ?>" class="navbar-phone" aria-label="Llamar a CRM Seguros">
          <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498A1 1 0 0121 15.72V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 7V5z"/>
          </svg>
          <?= e(contacto('telefono')) ?>
        </a>
        <a href="#formulario" class="btn-primary" data-scroll="#formulario">Cotiza</a>
      </div>
    </div>
  </header>

  <main>
    <!-- ===================================================
         HERO + FORMULARIO
         =================================================== -->
    <section class="hero" aria-labelledby="hero-title">
      <div class="hero-grid-pattern" aria-hidden="true"></div>
      <div class="container">

        <!-- Contenido izquierdo -->
        <div class="hero-content">
          <div class="hero-badge" aria-hidden="true">
            <span class="hero-badge-dot"></span>
            Cotizaciones en tiempo real
          </div>
          <h1 class="hero-title" id="hero-title">
            Protege tu vehículo
            <em>con quien sí sabe.</em>
          </h1>
          <p class="hero-desc">
            Seguro de auto, moto y flotillas con las mejores aseguradoras de México.
            Atención personal, precios competitivos y respuesta inmediata cuando más lo necesitas.
          </p>
          <div class="hero-actions">
            <a href="#formulario" class="btn-primary" data-scroll="#formulario">
              <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
              </svg>
              Obtén tu cotización
            </a>
            <a href="tel:<?= e(contacto('tel')) ?>" class="btn-outline">
              <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 13a19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 3.62 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.91 9.91a16 16 0 0 0 6.07 6.07l.95-.87a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
              <?= e(contacto('telefono')) ?>
            </a>
          </div>
          <div class="hero-trust" role="list">
            <div class="hero-trust-item" role="listitem">
              <div class="hero-trust-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
              <div class="hero-trust-text">
                <strong>Cobertura amplia</strong>
                <span>Todo tipo de siniestros</span>
              </div>
            </div>
            <div class="hero-trust-item" role="listitem">
              <div class="hero-trust-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
              <div class="hero-trust-text">
                <strong>Respuesta 24/7</strong>
                <span>Asistencia inmediata</span>
              </div>
            </div>
            <div class="hero-trust-item" role="listitem">
              <div class="hero-trust-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg></div>
              <div class="hero-trust-text">
                <strong>Pago a meses</strong>
                <span>O de contado</span>
              </div>
            </div>
          </div>
        </div>

        <!-- FORMULARIO -->
        <div id="formulario" class="hero-form-card" role="complementary" aria-labelledby="form-title">
          <div id="form-wrap">
            <div class="form-header">
              <h2 id="form-title">Cotiza tu seguro vehicular</h2>
              <p>Sin costo · Sin compromiso · Un asesor te responde pronto</p>
              <div class="form-progress" aria-hidden="true">
                <span class="form-progress-label">Paso <b id="step-current">1</b> de 2</span>
                <div class="form-progress-bar">
                  <div class="form-progress-fill" id="progress-fill"></div>
                </div>
              </div>
            </div>

            <form id="lead-form" novalidate aria-label="Formulario de cotización de seguro vehicular">

              <!-- ============ PASO 1: Sobre tu vehículo ============ -->
              <div class="form-step active" id="form-step-1" data-step="1">
              <div class="form-grid">

                <!-- Tipo de vehículo -->
                <div class="form-group">
                  <label for="vehiculo">Tipo de vehículo *</label>
                  <select id="vehiculo" name="vehiculo" required>
                    <option value="" disabled selected>Selecciona</option>
                    <option value="auto">Auto</option>
                    <option value="moto">Moto</option>
                    <option value="flotilla">Flotilla / Empresa</option>
                  </select>
                </div>

                <!-- Código Postal -->
                <div class="form-group">
                  <label for="codigo_postal">Código Postal</label>
                  <input type="text" id="codigo_postal" name="codigo_postal" placeholder="Ej. 06600" maxlength="5" inputmode="numeric" />
                </div>

                <!-- ¿Tienes seguro? -->
                <div class="form-group full">
                  <label>¿Cuentas con seguro actualmente? *</label>
                  <div class="radio-group" role="radiogroup" aria-label="¿Tienes seguro actualmente?">
                    <div class="radio-opt">
                      <input type="radio" id="tiene-si" name="tiene_seguro" value="si" required />
                      <label for="tiene-si">Sí tengo</label>
                    </div>
                    <div class="radio-opt">
                      <input type="radio" id="tiene-no" name="tiene_seguro" value="no" />
                      <label for="tiene-no">No tengo</label>
                    </div>
                    <div class="radio-opt">
                      <input type="radio" id="tiene-cotizando" name="tiene_seguro" value="cotizando" />
                      <label for="tiene-cotizando">Estoy cotizando</label>
                    </div>
                  </div>
                </div>

                <!-- Intención -->
                <div class="form-group full">
                  <label for="intencion">¿Qué deseas hacer? *</label>
                  <select id="intencion" name="intencion" required>
                    <option value="" disabled selected>Selecciona una opción</option>
                    <option value="contratar">Contratar nuevo seguro</option>
                    <option value="renovar">Renovar mi seguro actual</option>
                    <option value="comparar">Comparar opciones</option>
                  </select>
                </div>

              </div><!-- /form-grid paso 1 -->

              <button type="button" class="btn-submit" id="btn-next">
                Continuar
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                </svg>
              </button>
              <p class="form-microcopy">Te toma menos de 1 minuto ⏱️</p>
              </div><!-- /form-step-1 -->

              <!-- ============ PASO 2: Datos de contacto ============ -->
              <div class="form-step" id="form-step-2" data-step="2">

              <div class="form-divider">
                <span>Tus datos de contacto</span>
              </div>
              <div class="form-grid">
                <div class="form-group">
                  <label for="nombre">Nombre completo *</label>
                  <input type="text" id="nombre" name="nombre" placeholder="Ej. Juan Pérez" required autocomplete="name" />
                </div>
                <div class="form-group">
                  <label for="telefono">WhatsApp / Teléfono *</label>
                  <input type="tel" id="telefono" name="telefono" placeholder="10 dígitos" required autocomplete="tel" maxlength="10" />
                </div>
                <div class="form-group full">
                  <label for="correo">Correo electrónico *</label>
                  <input type="email" id="correo" name="correo" placeholder="correo@ejemplo.com" required autocomplete="email" />
                </div>
              </div>

              <button type="submit" class="btn-submit">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                </svg>
                Quiero mi cotización
              </button>

              <button type="button" class="btn-back" id="btn-back">← Regresar al paso anterior</button>

              <p class="form-disclaimer">
                Al enviar, aceptas nuestro
                <a href="<?= e(url('/aviso-privacidad')) ?>" target="_blank" rel="noopener">Aviso de Privacidad</a>.
                Tus datos están protegidos y no se compartirán con terceros.
              </p>
              </div><!-- /form-step-2 -->

            </form>
          </div>

          <!-- Mensaje de éxito -->
          <div id="form-success" class="form-success" role="alert" aria-live="polite">
            <div class="form-success-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
            <h3>¡Solicitud recibida!</h3>
            <p>Un asesor de <strong>CRM Seguros</strong> se comunicará contigo a la brevedad por WhatsApp o llamada.</p>
            <a href="https://wa.me/<?= e(contacto('whatsapp')) ?>" class="btn-primary" target="_blank" rel="noopener">
              Hablar por WhatsApp ahora
            </a>
          </div>
        </div>
        <!-- /formulario -->

      </div>
    </section>

    <!-- ===================================================
         BARRA DE ASEGURADORAS
         =================================================== -->
    <div class="insurers-bar" aria-label="Aseguradoras con las que trabajamos">
      <div class="container">
        <span class="insurers-label">Trabajamos con</span>
        <div class="insurers-divider" aria-hidden="true"></div>
        <ul class="insurers-list" role="list">
          <li><span class="insurer-name">GNP</span></li>
          <li><span class="insurer-name">AXA</span></li>
          <li><span class="insurer-name">Qualitas</span></li>
          <li><span class="insurer-name">HDI Seguros</span></li>
          <li><span class="insurer-name">Mapfre</span></li>
          <li><span class="insurer-name">Chubb</span></li>
        </ul>
      </div>
    </div>

    <!-- ===================================================
         COBERTURAS
         =================================================== -->
    <section class="coverage" aria-labelledby="coverage-title">
      <div class="container">
        <div class="coverage-header fade-up">
          <span class="section-label">Nuestros productos</span>
          <h2 class="section-title" id="coverage-title">Seguros diseñados para<br /><em>cada tipo de vehículo</em></h2>
          <p class="section-sub" style="margin:0 auto;">Cobertura especializada con el respaldo de las principales aseguradoras del país.</p>
        </div>

        <div class="coverage-grid">

          <!-- Auto -->
          <article class="coverage-card fade-up" aria-labelledby="card-auto">
            <div class="coverage-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 17H3a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h1l3-4h8l3 4h1a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2h-2"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/></svg></div>
            <h3 id="card-auto">Seguro de Auto</h3>
            <p>Protección completa para tu automóvil frente a robos, choques, daños a terceros y fenómenos naturales.</p>
            <ul class="coverage-features" role="list">
              <li class="coverage-feat">Daños materiales y robo total</li>
              <li class="coverage-feat">Responsabilidad civil ampliada</li>
              <li class="coverage-feat">Asistencia vial 24/7</li>
              <li class="coverage-feat">Auto sustituto incluido</li>
              <li class="coverage-feat">Gastos médicos ocupantes</li>
            </ul>
            <a href="#formulario" class="coverage-cta" data-scroll="#formulario">
              Cotizar seguro de auto →
            </a>
          </article>

          <!-- Moto -->
          <article class="coverage-card fade-up" aria-labelledby="card-moto">
            <div class="coverage-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="18.5" cy="17.5" r="3.5"/><path d="M15 6h2l2 4H9l1.5-4H15z"/><path d="M5.5 17.5H9l3-6h4l1 3"/></svg></div>
            <h3 id="card-moto">Seguro de Moto</h3>
            <p>Especialistas en motocicletas. Cobertura pensada para el estilo de vida del motociclista con protección real en la carretera.</p>
            <ul class="coverage-features" role="list">
              <li class="coverage-feat">Robo total y parcial</li>
              <li class="coverage-feat">Daños a terceros</li>
              <li class="coverage-feat">Protección en carretera</li>
              <li class="coverage-feat">Gastos médicos al conductor</li>
              <li class="coverage-feat">Grúa y asistencia vial</li>
            </ul>
            <a href="#formulario" class="coverage-cta" data-scroll="#formulario">
              Cotizar seguro de moto →
            </a>
          </article>

          <!-- Flotillas -->
          <article class="coverage-card fade-up" aria-labelledby="card-flotilla">
            <div class="coverage-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="14" rx="2"/><path d="M2 10h20"/><path d="M7 4v6"/><path d="M17 4v6"/><circle cx="7" cy="20" r="1"/><circle cx="17" cy="20" r="1"/><path d="M7 18v2"/><path d="M17 18v2"/></svg></div>
            <h3 id="card-flotilla">Seguro de Flotilla</h3>
            <p>Soluciones integrales para empresas con múltiples vehículos. Una sola póliza, precio preferencial y gestión simplificada.</p>
            <ul class="coverage-features" role="list">
              <li class="coverage-feat">Cobertura multi-vehículo</li>
              <li class="coverage-feat">Precio por volumen</li>
              <li class="coverage-feat">Gestor de cuenta dedicado</li>
              <li class="coverage-feat">Reportes y siniestros centralizados</li>
              <li class="coverage-feat">Autos, camionetas, camiones</li>
            </ul>
            <a href="#formulario" class="coverage-cta" data-scroll="#formulario">
              Cotizar seguro de flotilla →
            </a>
          </article>

        </div>
      </div>
    </section>

    <!-- ===================================================
         POR QUÉ ELEGIRNOS
         =================================================== -->
    <section class="why" aria-labelledby="why-title">
      <div class="container">
        <div class="why-layout">
          <div class="why-left fade-up">
            <span class="section-label">Por qué elegirnos</span>
            <h2 class="section-title" id="why-title">Más de 15 años<br /><em>protegiendo lo que importa</em></h2>
            <p class="section-sub">No vendemos pólizas. Resolvemos lo que importa, cuando importa.</p>
            <div class="why-stats" role="list">
              <div class="why-stat" role="listitem">
                <div class="why-stat-num" data-count="15000" data-suffix="+">0</div>
                <div class="why-stat-label">Clientes asegurados</div>
              </div>
              <div class="why-stat" role="listitem">
                <div class="why-stat-num" data-count="15" data-suffix=" años">0</div>
                <div class="why-stat-label">De experiencia</div>
              </div>
              <div class="why-stat" role="listitem">
                <div class="why-stat-num" data-count="6" data-suffix="">0</div>
                <div class="why-stat-label">Aseguradoras aliadas</div>
              </div>
              <div class="why-stat" role="listitem">
                <div class="why-stat-num" data-count="24" data-suffix="/7">0</div>
                <div class="why-stat-label">Atención disponible</div>
              </div>
            </div>
          </div>

          <div class="why-items fade-up">
            <div class="why-item">
              <div class="why-item-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div>
              <div class="why-item-body">
                <strong>Asesor personal desde el primer día</strong>
                <p>Sin bots ni call centers. Un asesor real que te conoce y te acompaña en cada paso, desde la cotización hasta el siniestro.</p>
              </div>
            </div>
            <div class="why-item">
              <div class="why-item-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></div>
              <div class="why-item-body">
                <strong>Comparamos para encontrar el mejor precio</strong>
                <p>Analizamos las principales aseguradoras de México para ofrecerte la cobertura que necesitas al precio más competitivo.</p>
              </div>
            </div>
            <div class="why-item">
              <div class="why-item-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
              <div class="why-item-body">
                <strong>Respuesta inmediata en emergencias</strong>
                <p>Los imprevistos no esperan. Te atendemos por teléfono o WhatsApp cualquier día, a cualquier hora.</p>
              </div>
            </div>
            <div class="why-item">
              <div class="why-item-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg></div>
              <div class="why-item-body">
                <strong>Pago de contado o a meses</strong>
                <p>Elige la opción que mejor se adapte a tu presupuesto. Tenemos planes de pago flexibles con hasta 12 meses sin intereses.</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <?php /* Testimonios retirados: mencionaban a la marca anterior y no son de clientes de
   CRM Seguros. Agrega aquí reseñas reales (con su permiso) antes de volver a mostrar esta sección. */ ?>

    <!-- ===================================================
         FAQ
         =================================================== -->
    <section class="faq" aria-labelledby="faq-title">
      <div class="container">
        <div class="faq-layout">
          <div class="fade-up">
            <span class="section-label">Preguntas frecuentes</span>
            <h2 class="section-title" id="faq-title">Resolvemos<br /><em>tus dudas</em></h2>
            <p class="section-sub">¿Tienes más preguntas? Escríbenos por WhatsApp.</p>
            <a href="https://wa.me/<?= e(contacto('whatsapp')) ?>" class="btn-primary" style="margin-top:28px;display:inline-flex;" target="_blank" rel="noopener">
              Preguntar por WhatsApp
            </a>
          </div>

          <dl class="faq-list" role="list">
            <div class="faq-item" role="listitem">
              <dt class="faq-question" tabindex="0" aria-expanded="false">
                ¿Qué tipos de seguros vehiculares ofrecen?
                <span class="faq-icon" aria-hidden="true">+</span>
              </dt>
              <dd class="faq-answer">Contamos con seguros para auto particular, motocicletas y flotillas empresariales. Trabajamos con las principales aseguradoras como GNP, AXA, Qualitas, HDI, Mapfre y Chubb para darte la mejor cobertura al mejor precio.</dd>
            </div>
            <div class="faq-item" role="listitem">
              <dt class="faq-question" tabindex="0" aria-expanded="false">
                ¿Puedo pagar mi seguro a meses sin intereses?
                <span class="faq-icon" aria-hidden="true">+</span>
              </dt>
              <dd class="faq-answer">Sí. Contamos con opciones de pago de contado (con precio preferencial) y a meses sin intereses (3, 6 y hasta 12 MSI dependiendo de la aseguradora y tu tarjeta). Un asesor te indicará las opciones disponibles para tu caso.</dd>
            </div>
            <div class="faq-item" role="listitem">
              <dt class="faq-question" tabindex="0" aria-expanded="false">
                ¿Cuánto tarda en activarse mi póliza?
                <span class="faq-icon" aria-hidden="true">+</span>
              </dt>
              <dd class="faq-answer">Tu póliza se activa de forma inmediata una vez realizado el pago. Recibirás tu póliza digital en tu correo electrónico. Se aplican términos y condiciones según la aseguradora.</dd>
            </div>
            <div class="faq-item" role="listitem">
              <dt class="faq-question" tabindex="0" aria-expanded="false">
                ¿Atienden flotillas para empresas?
                <span class="faq-icon" aria-hidden="true">+</span>
              </dt>
              <dd class="faq-answer">Sí. Tenemos soluciones especiales para flotas de cualquier tamaño. Te asignamos un gestor de cuenta dedicado que centraliza reportes y siniestros, con precios por volumen.</dd>
            </div>
            <div class="faq-item" role="listitem">
              <dt class="faq-question" tabindex="0" aria-expanded="false">
                ¿Puedo cancelar o cambiar mi seguro?
                <span class="faq-icon" aria-hidden="true">+</span>
              </dt>
              <dd class="faq-answer">Sí, puedes cancelar tu seguro en cualquier momento. Te devolvemos la parte proporcional no utilizada de tu prima. Nuestro asesor te guía en todo el proceso sin complicaciones.</dd>
            </div>
          </dl>
        </div>
      </div>
    </section>

    <!-- ===================================================
         CTA FINAL
         =================================================== -->
    <section class="cta-section" aria-labelledby="cta-title">
      <div class="container">
        <span class="section-label">¿Listo para proteger tu vehículo?</span>
        <h2 class="section-title" id="cta-title">Cotización,<br /><em>Un asesor te responde pronto.</em></h2>
        <p class="section-sub">Sin letra pequeña. Sin compromisos. Un asesor real te contacta hoy.</p>
        <div class="cta-actions">
          <a href="#formulario" class="btn-primary" data-scroll="#formulario">Llenar formulario de cotización</a>
          <a href="https://wa.me/<?= e(contacto('whatsapp')) ?>" class="btn-outline" target="_blank" rel="noopener">Escribir por WhatsApp</a>
        </div>
        <div class="cta-phone">
          <span><svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 13a19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 3.62 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.91 9.91a16 16 0 0 0 6.07 6.07l.95-.87a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg></span>
          <a href="tel:<?= e(contacto('tel')) ?>" style="color:inherit;"><?= e(contacto('telefono')) ?></a>
        </div>
      </div>
    </section>

  </main>

  <!-- ===================================================
       FOOTER
       =================================================== -->
  <footer class="footer" role="contentinfo">
    <div class="container">
      <div class="footer-main">
        <div class="footer-brand">
          <div class="footer-logo-name">CRM <em>Seguros</em></div>
          <p>Protegiendo lo que más importa desde 2010. Especialistas en seguros vehiculares: auto, moto y flotillas en México.</p>
          <div class="footer-contact">
            <a href="tel:<?= e(contacto('tel')) ?>"><svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 13a19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 3.62 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L7.91 9.91a16 16 0 0 0 6.07 6.07l.95-.87a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg> <?= e(contacto('telefono')) ?></a>
            <a href="mailto:<?= e(contacto('correo')) ?>"><svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg> <?= e(contacto('correo')) ?></a>
            <span><svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg> CDMX, México</span>
          </div>
        </div>
        <nav class="footer-col" aria-label="Seguros">
          <h4>Seguros</h4>
          <ul>
            <li><a href="#formulario" data-scroll="#formulario">Seguro de Auto</a></li>
            <li><a href="#formulario" data-scroll="#formulario">Seguro de Moto</a></li>
            <li><a href="#formulario" data-scroll="#formulario">Seguro de Flotilla</a></li>
            <li><a href="#formulario" data-scroll="#formulario">Cotizar</a></li>
          </ul>
        </nav>
        <nav class="footer-col" aria-label="Legal">
          <h4>Legal</h4>
          <ul>
            <li><a href="<?= e(url('/aviso-privacidad')) ?>" target="_blank" rel="noopener">Aviso de Privacidad</a></li>
            <li><a href="<?= e(url('/terminos')) ?>" target="_blank" rel="noopener">Términos y Condiciones</a></li>
            <li><a href="<?= e(url('/condiciones')) ?>" target="_blank" rel="noopener">Condiciones Generales</a></li>
          </ul>
        </nav>
      </div>
      <div class="footer-bottom">
        <span>©CRM Seguros. Todos los derechos reservados.</span>
        <span>
          <a href="<?= e(url('/aviso-privacidad')) ?>" target="_blank" rel="noopener">Privacidad</a> ·
          <a href="<?= e(url('/terminos')) ?>" target="_blank" rel="noopener">Términos</a>
        </span>
      </div>
    </div>
  </footer>

  <!-- WhatsApp flotante -->
  <a
    href="https://wa.me/<?= e(contacto('whatsapp')) ?>?text=Hola%20CRM%20Seguros%2C%20me%20interesa%20cotizar%20un%20seguro%20vehicular"
    class="whatsapp-float"
    target="_blank"
    rel="noopener"
    aria-label="Contactar por WhatsApp"
  >
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
      <path d="M12 0C5.373 0 0 5.373 0 12c0 2.123.556 4.116 1.526 5.845L.057 23.886a.5.5 0 00.609.61l6.102-1.457A11.93 11.93 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.818a9.805 9.805 0 01-5.032-1.384l-.36-.214-3.726.889.916-3.637-.235-.374A9.817 9.817 0 012.182 12C2.182 6.57 6.57 2.182 12 2.182S21.818 6.57 21.818 12 17.43 21.818 12 21.818z"/>
    </svg>
  </a>

  <!-- JS -->
  <!-- ===================================================
       POP-UP PROMOCIONAL
       =================================================== -->
  <div id="promo-modal" class="promo-modal" role="dialog" aria-modal="true" aria-labelledby="promo-title" hidden>
    <div class="promo-overlay" data-promo-close aria-hidden="true"></div>
    <div class="promo-card promo-card--photo">
      <button type="button" class="promo-close" data-promo-close aria-label="Cerrar promoción">✕</button>

      <span class="promo-urgency">⏳ Por tiempo limitado</span>

      <h3 class="promo-title" id="promo-title">Protege tu auto hoy<br /><em>y ahorra más.</em></h3>

      <div class="promo-ticket">
        <span class="promo-ticket-top">Obtén hasta</span>
        <span class="promo-ticket-num">15<em>%</em></span>
        <span class="promo-ticket-label">de descuento</span>
      </div>

      <p class="promo-msi-line">
        <span class="promo-msi-plus">+</span>
        <b>12</b>
        <span class="promo-msi-text">meses sin<br />intereses*</span>
      </p>

      <button type="button" class="btn-primary promo-cta" id="promo-cta">
        Quiero mi descuento
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
        </svg>
      </button>

      <p class="promo-legal">
        *Promoción válida en pólizas participantes. Aplican restricciones.
        Un asesor confirmará cobertura, condiciones y formas de pago.
      </p>
    </div>
  </div>

  <script src="<?= asset_url('campana-vehicular/js/main.js') ?>" defer></script>
</body>
</html>