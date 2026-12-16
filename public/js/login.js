/* ═══════════════════════════════════════════════════════════════
   CRM Seguros · login.js
   Pantallas de acceso (login, recuperar, restablecer, activación).

   - Ojo para mostrar u ocultar la contraseña ([data-ojo]).
   - Botón "cargando" al enviar ([data-cargando]), sin doble envío.
   - El login entra por fetch: token CSRF en el FormData, destino
     validado contra una lista blanca, y si la contraseña abre varias
     cuentas el servidor muestra a cuál entrar (/login?elegir=1).
   - Sin eval() ni innerHTML con datos del servidor.
   ═══════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  /* ── Ojo ─────────────────────────────────────────────────────── */
  document.querySelectorAll('[data-ojo]').forEach(function (b) {
    var inp = document.getElementById(b.getAttribute('aria-controls') || '');
    if (!inp) return;
    b.addEventListener('click', function () {
      var ver = inp.type === 'password';
      inp.type = ver ? 'text' : 'password';
      b.classList.toggle('on', ver);
      b.setAttribute('aria-pressed', ver ? 'true' : 'false');
      b.setAttribute('aria-label', ver ? 'Ocultar contraseña' : 'Mostrar contraseña');
      inp.focus();
    });
  });

  /* ── Formularios normales: botón cargando, un solo envío ─────── */
  document.querySelectorAll('form[data-cargando]').forEach(function (f) {
    var enviado = false;
    f.addEventListener('submit', function (e) {
      if (enviado) { e.preventDefault(); return; }
      enviado = true;
      var b = f.querySelector('.acc-boton');
      if (b) { b.classList.add('cargando'); b.setAttribute('aria-busy', 'true'); }
    });
  });

  /* ── Login ───────────────────────────────────────────────────── */
  var form = document.getElementById('loginForm');
  if (!form) return;

  /** Destinos permitidos después de entrar (lista blanca). */
  // /sso?continuar=1: volver a la landing después de entrar (SSO a medias).
  var ALLOWED_REDIRECTS = ['/dashboard', '/admin', '/admin?tab=resumen', '/plataforma', '/plataforma/empresas', '/sso'];

  function safeRedirect(url) {
    if (typeof url !== 'string' || url.length === 0) return '/dashboard';
    if (url.charAt(0) !== '/' || url.charAt(1) === '/') return '/dashboard';   // nada externo
    var ok = ALLOWED_REDIRECTS.some(function (r) { return url === r || url.indexOf(r + '?') === 0; });
    return ok ? url : '/dashboard';
  }

  var btn = document.getElementById('btnS');
  var alerta = document.getElementById('alertBox');
  var texto = alerta ? alerta.querySelector('.alert-msg') : null;
  var original = texto ? texto.textContent : '';
  var enVuelo = false;

  function showAlert(msg) {
    if (!alerta) return;
    if (texto) texto.textContent = msg || original;   // textContent: nunca HTML
    alerta.hidden = false;
  }

  function cargando(si) {
    if (!btn) return;
    btn.classList.toggle('cargando', si);
    btn.disabled = si;
    if (si) btn.setAttribute('aria-busy', 'true'); else btn.removeAttribute('aria-busy');
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (enVuelo) return;

    var correo = form.querySelector('[name="correo"]');
    var clave = form.querySelector('[name="contrasena"]');
    if (!correo.value.trim() || !clave.value) {
      showAlert('Escribe tu correo y tu contraseña.');
      (correo.value.trim() ? clave : correo).focus();
      return;
    }

    enVuelo = true;
    if (alerta) alerta.hidden = true;
    cargando(true);

    fetch(form.action, {
      method: 'POST',
      body: new FormData(form),                       // csrf_token y "recordar" van dentro
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    }).then(function (res) {
      if (res.ok) {
        return res.json().then(function (data) {
          if (data && data.elegir === true) {         // la contraseña abrió varias cuentas
            window.location.href = '/login?elegir=1';
            return;
          }
          window.location.href = safeRedirect(data ? data.redirect : null);
        });
      }
      if (res.status === 429) showAlert('Demasiados intentos. Espera unos minutos antes de volver a intentarlo.');
      else if (res.status === 403) showAlert('La página caducó. Recárgala e inténtalo de nuevo.');
      else if (res.status >= 500) showAlert('No se pudo iniciar sesión por un error del sistema. Intenta de nuevo en un momento.');
      else showAlert(null);                           // "Correo o contraseña incorrectos."
      enVuelo = false;
      cargando(false);
    }).catch(function () {
      showAlert('No hay conexión con el servidor. Revisa tu internet e intenta de nuevo.');
      enVuelo = false;
      cargando(false);
    });
  });
})();
