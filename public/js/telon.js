/* Telón: la pantalla del color del sistema que une libertyfin.com.mx/acceso/ con
   Seguros. Al entrar, la página abre desde el mismo color con que se despidió el
   inicio de sesión; al salir, se cubre y /acceso/ abre desde ahí. El núcleo es
   el mismo archivo en la landing (assets/acceso/js/telon.js) y en los otros
   sistemas: si se cambia aquí, se cambia allá.
   Con "reducir movimiento" no hay animaciones. */
var LfTelon = (function () {
  'use strict';
  var capa = null, nombre = null, desde = 0;
  var CURVA = 'cubic-bezier(.76,0,.18,1)', SUAVE = 'cubic-bezier(.22,1,.36,1)';

  function quieto() {
    try { return matchMedia('(prefers-reduced-motion: reduce)').matches || !Element.prototype.animate; } catch (e) { return true; }
  }
  /* Primer nombre, solo letras: puede venir en la dirección. */
  function limpio(n) {
    n = String(n || '').trim().split(/\s+/)[0] || '';
    return /^[A-Za-zÀ-ÖØ-öø-ÿ'’.-]{1,24}$/.test(n) ? n : '';
  }
  function hola(n) { n = limpio(n); return n ? 'Hola, ' + n : 'Entrando…'; }
  function linea(estilo, contenido) {
    var d = document.createElement('div');
    d.style.cssText = estilo;
    if (contenido) d.textContent = contenido;
    return d;
  }

  /* Cubre la pantalla. o: { fondo, tinta, nombre, texto, clip, origen }.
     clip: desde qué recorte crece ('' = ya cubierta). origen: rectángulo del
     nombre en la página, para que viaje al centro. */
  function poner(o) {
    if (capa) capa.remove();
    desde = Date.now();
    capa = linea('position:fixed;inset:0;z-index:2147483000;display:flex;flex-direction:column;align-items:center;justify-content:center;'
      + 'background:' + o.fondo + ';color:' + o.tinta + ';font-family:"Google Sans",system-ui,sans-serif;text-align:center;overflow:hidden;will-change:clip-path');
    capa.id = 'lf-telon';
    capa.setAttribute('role', 'status');
    nombre = linea('font-size:clamp(76px,11vw,160px);line-height:1;letter-spacing:-.035em;font-weight:700;white-space:nowrap', o.nombre);
    var texto = linea('margin-top:clamp(14px,2vw,28px);font-size:clamp(17px,1.6vw,23px);line-height:1.4;font-weight:500', o.texto);
    var barra = linea('margin-top:28px;width:132px;height:4px;border-radius:4px;overflow:hidden;position:relative');
    barra.appendChild(linea('position:absolute;inset:0;background:currentColor;opacity:.22'));
    var punto = linea('position:absolute;inset:0 60% 0 0;border-radius:4px;background:currentColor');
    barra.appendChild(punto);
    capa.appendChild(nombre); capa.appendChild(texto); capa.appendChild(barra);
    document.documentElement.appendChild(capa);
    if (quieto()) return 0;
    /* La barra va con el reloj: al pasar de una página a otra no se reinicia. */
    punto.animate([{ transform: 'translateX(-110%)' }, { transform: 'translateX(260%)' }], { duration: 1300, iterations: Infinity, easing: 'ease-in-out' })
      .currentTime = Date.now() % 1300;
    if (!o.clip) return 0;
    capa.animate([{ clipPath: o.clip }, { clipPath: o.clipFin || 'inset(0 0 0 0)' }], { duration: 620, easing: CURVA });
    if (o.origen) viajar(o.origen, false, 620);
    else nombre.animate([{ opacity: 0, transform: 'translateY(28px)' }, { opacity: 1, transform: 'none' }], { duration: 520, delay: 160, easing: SUAVE, fill: 'backwards' });
    [texto, barra].forEach(function (x, i) {
      x.animate([{ opacity: 0, transform: 'translateY(16px)' }, { opacity: 1, transform: 'none' }], { duration: 420, delay: 300 + i * 70, easing: SUAVE, fill: 'backwards' });
    });
    return 620;
  }

  /* El nombre va del rectángulo r al centro, o de regreso. */
  function viajar(r, regreso, ms) {
    var c = nombre.getBoundingClientRect();
    if (!c.width || !r.width) return;
    var alla = 'translate(' + (r.left - c.left) + 'px,' + (r.top - c.top) + 'px) scale(' + (r.width / c.width) + ')';
    nombre.style.transformOrigin = '0 0';
    nombre.animate(regreso ? [{ transform: 'none' }, { transform: alla }] : [{ transform: alla }, { transform: 'none' }],
      { duration: ms, easing: CURVA, fill: 'both' });
  }

  function quitar() { if (capa) capa.remove(); capa = null; }

  /* Descubre la página. o: { clip, ms, minimo, origen, desvanecer, alAbrir }. */
  function abrir(o) {
    if (!capa) return;
    if (quieto()) { quitar(); return; }
    var esta = capa, ms = o.ms || 700;
    setTimeout(function () {
      if (esta !== capa) return;
      esta.style.pointerEvents = 'none';
      Array.prototype.forEach.call(esta.children, function (x) {
        if (x === nombre && o.origen) return;
        x.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 200, fill: 'forwards' });
      });
      if (o.origen) viajar(o.origen, true, ms);
      esta.animate([{ clipPath: 'inset(0 0 0 0)' }, { clipPath: o.clip }], { duration: ms, delay: o.origen ? 0 : 120, easing: CURVA, fill: 'forwards' });
      if (o.desvanecer) esta.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 260, delay: ms - 60, fill: 'forwards' });
      if (o.alAbrir) o.alAbrir();
      setTimeout(function () { if (esta === capa) quitar(); }, ms + (o.desvanecer ? 220 : 130));
    }, Math.max(0, (o.minimo || 0) - (Date.now() - desde)));
  }

  /* Dentro de un sistema: se recoge hacia el menú lateral y el contenido sube. */
  function abrirHacia(menu, piezas) {
    var m = document.querySelector(menu), r = m ? m.getBoundingClientRect() : null;
    var lado = r && r.width > 40 && r.left > -2 && innerWidth > 820;
    abrir({
      minimo: 380, ms: 720, desvanecer: lado,
      clip: lado ? 'inset(0 ' + Math.max(0, innerWidth - r.right) + 'px 0 0)' : 'inset(0 0 100% 0)',
      alAbrir: function () {
        Array.prototype.slice.call(document.querySelectorAll(piezas), 0, 10).forEach(function (x, i) {
          x.animate([{ opacity: 0, transform: 'translateY(22px)' }, { opacity: 1, transform: 'none' }],
            { duration: 560, delay: 220 + i * 55, easing: SUAVE, fill: 'backwards' });
        });
      }
    });
  }

  return { poner: poner, abrir: abrir, abrirHacia: abrirHacia, quitar: quitar, quieto: quieto, limpio: limpio, hola: hola };
})();

/* ── Lo propio de un sistema (va en el <head>, antes de pintar) ──
   La página puente (la que canjea el código) y la primera del sistema son dos
   páginas distintas: el nombre pasa de una a otra en sessionStorage y solo vale
   unos segundos. Si algo falla, la página se ve sin animación. */
(function () {
  'use strict';
  var YO = { fondo: '#F4F3EF', tinta: '#121212', nombre: 'Seguros' };
  var CLAVE = 'telon_entrada', yendo = false;

  function cubrir(t) { return LfTelon.poner({ fondo: YO.fondo, tinta: YO.tinta, nombre: YO.nombre, texto: t }); }

  /* Página puente: se ve igual que como quedó /acceso/ al irse. */
  LfTelon.puente = function (nombre) {
    if (nombre === undefined) {
      var m = /[#&]n=([^&]*)/.exec(location.hash || '');
      try { nombre = m ? decodeURIComponent(m[1]) : ''; } catch (e) { nombre = ''; }
    }
    LfTelon.quien = LfTelon.limpio(nombre);
    cubrir(LfTelon.hola(nombre));
  };
  /* Ya hay sesión: la página que sigue empieza cubierta. */
  LfTelon.sigue = function (nombre) {
    try { sessionStorage.setItem(CLAVE, Date.now() + '|' + (LfTelon.limpio(nombre) || LfTelon.quien || '')); } catch (e) { /* sin animación */ }
  };
  /* Primera página del sistema: true si llega cubierta. */
  LfTelon.llega = function () {
    var v = '';
    try { v = sessionStorage.getItem(CLAVE) || ''; sessionStorage.removeItem(CLAVE); } catch (e) { /* sin animación */ }
    var p = v.split('|');
    if (LfTelon.quieto() || !(Date.now() - Number(p[0]) < 15000)) return false;
    cubrir(LfTelon.hola(p[1]));
    setTimeout(LfTelon.quitar, 8000);   // pase lo que pase, la página se destapa
    return true;
  };
  /* Al salir, el color entra por el lado del menú y, ya cubierto, se va. */
  LfTelon.salir = function (menu, irse) {
    if (yendo) return;
    yendo = true;
    var m = document.querySelector(menu), r = m ? m.getBoundingClientRect() : null, ms = 0;
    var lado = r && r.width > 40 && r.left > -2 && innerWidth > 820;
    try {
      ms = LfTelon.poner({ fondo: YO.fondo, tinta: YO.tinta, nombre: YO.nombre, texto: 'Hasta pronto',
        clip: lado ? 'inset(0 100% 0 0)' : 'inset(100% 0 0 0)' });
    } catch (e) { /* salir importa más que la animación */ }
    setTimeout(irse, ms);
  };
  window.addEventListener('pageshow', function (e) { if (e.persisted) { yendo = false; LfTelon.quitar(); } });
})();

/* Seguros: la página puente (/entrar, data-puente) y las del CRM (_head.php). */
(function () {
  'use strict';
  var yo = document.currentScript;
  if (yo && yo.hasAttribute('data-puente')) { LfTelon.puente(); return; }
  if (LfTelon.llega()) document.addEventListener('DOMContentLoaded', function () {
    LfTelon.abrirHacia('.crm-sidebar', '.main-content > *');
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || f.id !== 'formLogout') return;
    e.preventDefault();
    LfTelon.salir('.crm-sidebar', function () { f.submit(); });   // el token ya va en el formulario
  });
})();
