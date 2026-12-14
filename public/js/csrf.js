/**
 * csrf.js — adjunta el token CSRF a toda petición que modifica datos.
 *
 * El servidor (public/index.php) exige el token en cada POST de las pantallas
 * con sesión. En vez de tocar cada fetch y cada formulario del CRM, este
 * archivo lo agrega en un solo lugar:
 *
 *   - fetch() y XMLHttpRequest del mismo origen: cabecera X-CSRF-Token.
 *   - <form method="post">: campo oculto csrf_token, tanto al enviarse con
 *     el botón como con form.submit() desde JS.
 *
 * Se carga desde partials/_head.php, antes que cualquier otro script.
 */
(function () {
    'use strict';

    var meta  = document.querySelector('meta[name="csrf-token"]');
    var token = meta ? meta.getAttribute('content') : '';
    if (!token) return;

    var SEGUROS = { GET: 1, HEAD: 1, OPTIONS: 1 };

    function mismoOrigen(url) {
        try {
            return new URL(url, window.location.href).origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    // ── fetch ────────────────────────────────────────────────────────────────
    var fetchOriginal = window.fetch;
    if (fetchOriginal) {
        window.fetch = function (recurso, opciones) {
            var url    = (recurso && recurso.url) || String(recurso);
            var metodo = ((opciones && opciones.method) || (recurso && recurso.method) || 'GET').toUpperCase();

            if (!SEGUROS[metodo] && mismoOrigen(url)) {
                opciones = Object.assign({}, opciones || {});
                var cabeceras = new Headers(opciones.headers || (recurso && recurso.headers) || {});
                if (!cabeceras.has('X-CSRF-Token')) cabeceras.set('X-CSRF-Token', token);
                opciones.headers = cabeceras;
            }
            return fetchOriginal.call(this, recurso, opciones);
        };
    }

    // ── XMLHttpRequest ───────────────────────────────────────────────────────
    var abrir  = XMLHttpRequest.prototype.open;
    var enviar = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (metodo, url) {
        this.__csrf = !SEGUROS[String(metodo).toUpperCase()] && mismoOrigen(url);
        return abrir.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function () {
        if (this.__csrf) {
            try { this.setRequestHeader('X-CSRF-Token', token); } catch (e) { /* ya enviada */ }
        }
        return enviar.apply(this, arguments);
    };

    // ── Formularios ──────────────────────────────────────────────────────────
    function sellar(form) {
        if (!form || String(form.method).toLowerCase() !== 'post') return;
        if (!mismoOrigen(form.action || window.location.href)) return;
        if (form.querySelector('input[name="csrf_token"]')) return;
        var campo  = document.createElement('input');
        campo.type  = 'hidden';
        campo.name  = 'csrf_token';
        campo.value = token;
        form.appendChild(campo);
    }

    document.addEventListener('submit', function (ev) { sellar(ev.target); }, true);

    var submitOriginal = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        sellar(this);
        return submitOriginal.call(this);
    };
})();
