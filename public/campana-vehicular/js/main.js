/* =========================================================
   CRM Seguros — Landing JS
   ========================================================= */

document.addEventListener('DOMContentLoaded', () => {

  /* ---- NAVBAR scroll ---- */
  const navbar = document.querySelector('.navbar');
  window.addEventListener('scroll', () => {
    if (window.scrollY > 40) {
      navbar.style.boxShadow = '0 4px 24px rgba(0,0,0,0.10)';
    } else {
      navbar.style.boxShadow = 'none';
    }
  });

  /* ---- FADE-UP on scroll ---- */
  const observer = new IntersectionObserver((entries) => {
    entries.forEach(e => {
      if (e.isIntersecting) {
        e.target.classList.add('visible');
        observer.unobserve(e.target);
      }
    });
  }, { threshold: 0.12 });
  document.querySelectorAll('.fade-up').forEach(el => observer.observe(el));

  /* ---- FAQ accordion ---- */
  document.querySelectorAll('.faq-question').forEach(btn => {
    btn.addEventListener('click', () => {
      const item = btn.closest('.faq-item');
      const isOpen = item.classList.contains('open');
      document.querySelectorAll('.faq-item').forEach(i => i.classList.remove('open'));
      if (!isOpen) item.classList.add('open');
    });
  });

  /* ---- FORMULARIO de leads ---- */
  const form = document.getElementById('lead-form');
  const formWrap = document.getElementById('form-wrap');
  const formSuccess = document.getElementById('form-success');

  if (form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();

      /* El botón de submit real vive en el paso 2 del formulario */
      const btn = form.querySelector('#form-step-2 .btn-submit');
      const btnOriginalHtml = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<span>Enviando...</span>';

      /* Recopilar datos del formulario.
         Los nombres de campo (vehiculo, tiene_seguro, intencion,
         codigo_postal) coinciden con los que espera el endpoint del
         CRM en /api/vida-solicitud — ahí se traducen a los campos internos
         y se asigna automáticamente un asesor por menor carga.
         NOTA: los campos "vencimiento" y "pago" ya no se recolectan porque
         se eliminaron del formulario (paso 1). Si el backend los requiere
         como obligatorios, hay que ajustar /api/vida-solicitud para que
         los acepte como opcionales antes de publicar este cambio. */
      const data = {
        nombre:         form.nombre.value.trim(),
        telefono:       form.telefono.value.trim(),
        correo:         form.correo.value.trim(),
        vehiculo:       form.vehiculo.value,
        codigo_postal:  form.codigo_postal.value.trim(),
        tiene_seguro:   form.tiene_seguro.value,
        intencion:      form.intencion.value,
      };

      try {
        const resp = await fetch('/api/vida-solicitud', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(data),
        });
        const result = await resp.json().catch(() => ({}));

        if (!resp.ok) {
          // El CRM devuelve 409 si el cliente ya tiene 3 citas activas,
          // o 400 si falta algún dato obligatorio.
          alert(result.msg || 'No se pudo enviar tu solicitud. Intenta de nuevo o escríbenos por WhatsApp.');
          btn.disabled = false;
          btn.innerHTML = btnOriginalHtml;
          return;
        }

        /* Éxito: el CRM ya asignó un asesor y le mandó el aviso en tiempo real */
        if (window.crmRegistrarConversion) window.crmRegistrarConversion();
        formWrap.style.display = 'none';
        formSuccess.classList.add('show');

      } catch (err) {
        console.error('[CRM Seguros] Error enviando lead:', err);
        alert('Hubo un problema de conexión. Por favor intenta de nuevo o escríbenos por WhatsApp.');
        btn.disabled = false;
        btn.innerHTML = btnOriginalHtml;
      }
    });
  }

  /* ---- FORMULARIO 2 PASOS ---- */
  const step1 = document.getElementById('form-step-1');
  const step2 = document.getElementById('form-step-2');
  const btnNext = document.getElementById('btn-next');
  const btnBack = document.getElementById('btn-back');
  const stepCurrent = document.getElementById('step-current');
  const progressFill = document.getElementById('progress-fill');

  function goToStep(n) {
    const showStep2 = n === 2;
    step1.classList.toggle('active', !showStep2);
    step2.classList.toggle('active', showStep2);
    if (stepCurrent) stepCurrent.textContent = n;
    if (progressFill) progressFill.style.width = showStep2 ? '100%' : '50%';
    const card = document.querySelector('.hero-form-card');
    if (card) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function clearFieldError(el) {
    el.classList.remove('field-error');
  }

  function validateStep1() {
    let firstInvalid = null;

    /* Tipo de vehículo e intención (selects requeridos) */
    ['vehiculo', 'intencion'].forEach(name => {
      const field = form[name];
      clearFieldError(field);
      if (!field.value) {
        field.classList.add('field-error');
        if (!firstInvalid) firstInvalid = field;
      }
      field.addEventListener('change', () => clearFieldError(field), { once: true });
    });

    /* ¿Tienes seguro? (radio requerido) */
    const radioGroup = document.querySelector('.radio-group');
    radioGroup.classList.remove('field-error');
    if (!form.tiene_seguro.value) {
      radioGroup.classList.add('field-error');
      if (!firstInvalid) firstInvalid = radioGroup;
      form.querySelectorAll('input[name="tiene_seguro"]').forEach(r => {
        r.addEventListener('change', () => radioGroup.classList.remove('field-error'), { once: true });
      });
    }

    if (firstInvalid) {
      firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
      if (firstInvalid.focus) firstInvalid.focus({ preventScroll: true });
      return false;
    }
    return true;
  }

  if (btnNext) {
    btnNext.addEventListener('click', () => {
      if (validateStep1()) {
        goToStep(2);
        console.log('[CRM Seguros] Paso 1 completado');
      }
    });
  }
  if (btnBack) {
    btnBack.addEventListener('click', () => goToStep(1));
  }

  /* ---- POP-UP PROMOCIONAL ---- */
  const promoModal = document.getElementById('promo-modal');
  const promoCta = document.getElementById('promo-cta');
  const PROMO_KEY = 'lux_promo_visto';
  let promoShown = false;

  function openPromo() {
    if (promoShown || sessionStorage.getItem(PROMO_KEY)) return;
    promoShown = true;
    sessionStorage.setItem(PROMO_KEY, '1');
    promoModal.hidden = false;
    document.body.style.overflow = 'hidden';
  }

  function closePromo() {
    promoModal.hidden = true;
    document.body.style.overflow = '';
  }

  if (promoModal) {
    /* Aparece a los 2.5 segundos, o al 45% de scroll — lo que ocurra primero */
    setTimeout(openPromo, 2500);
    window.addEventListener('scroll', () => {
      const scrolled = window.scrollY / (document.body.scrollHeight - window.innerHeight);
      if (scrolled > 0.45) openPromo();
    }, { passive: true });

    /* Cerrar: botón ✕, clic en overlay o tecla Escape */
    promoModal.querySelectorAll('[data-promo-close]').forEach(el => {
      el.addEventListener('click', closePromo);
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !promoModal.hidden) closePromo();
    });

    /* CTA: cerrar y llevar directo al formulario */
    if (promoCta) {
      promoCta.addEventListener('click', () => {
        closePromo();
        const target = document.getElementById('formulario');
        if (target) target.scrollIntoView({ behavior: 'smooth', block: 'center' });
      });
    }
  }

  /* ---- Smooth scroll a #formulario desde botones ---- */
  document.querySelectorAll('[data-scroll]').forEach(el => {
    el.addEventListener('click', (e) => {
      e.preventDefault();
      const target = document.querySelector(el.dataset.scroll);
      if (target) target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  });

  /* ---- Contar estadísticas (animación numérica) ---- */
  const counters = document.querySelectorAll('[data-count]');
  const countObserver = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      const el = entry.target;
      const target = parseInt(el.dataset.count, 10);
      const suffix = el.dataset.suffix || '';
      let current = 0;
      const step = Math.ceil(target / 60);
      const timer = setInterval(() => {
        current = Math.min(current + step, target);
        el.textContent = current.toLocaleString('es-MX') + suffix;
        if (current >= target) clearInterval(timer);
      }, 22);
      countObserver.unobserve(el);
    });
  }, { threshold: 0.5 });
  counters.forEach(c => countObserver.observe(c));

});