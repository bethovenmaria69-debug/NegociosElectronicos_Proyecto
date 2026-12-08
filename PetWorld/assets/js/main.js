/* =====================================================================
   PetWorld · main.js — Carrito, favoritos (AJAX) y UI helpers
   ===================================================================== */
   (function () {
    'use strict';
  
    // ---------- Toast ----------
    function showToast(msg, type) {
      let t = document.getElementById('toast');
      if (!t) {
        t = document.createElement('div');
        t.id = 'toast';
        document.body.appendChild(t);
      }
      t.textContent = msg;
      t.style.background = type === 'error' ? '#E63946' : (type === 'ok' ? '#2D6A4F' : '#2A1F14');
      t.classList.add('show');
      clearTimeout(t._timer);
      t._timer = setTimeout(() => t.classList.remove('show'), 2600);
    }
    window.showToast = showToast;
  
    // ---------- Navbar mobile ----------
    document.addEventListener('DOMContentLoaded', () => {
      const btn = document.getElementById('nav-toggle');
      const nav = document.querySelector('.nav');
      if (btn && nav) {
        btn.addEventListener('click', () => nav.classList.toggle('open'));
      }
    });
  
    // ---------- Favoritos: botón corazón (AJAX) ----------
    // Requiere endpoint: api/favoritos.php  (POST con producto_id)
    async function toggleFav(btn) {
      const id = btn.dataset.id;
      if (!id) return;
      btn.disabled = true;
      try {
        const fd = new FormData();
        fd.append('producto_id', id);
        const res = await fetch('api/favoritos.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.ok) {
          btn.classList.toggle('is-fav', data.fav);
          showToast(data.fav ? '♥ Añadido a favoritos' : 'Quitado de favoritos', 'ok');
          // Actualizar contador en navbar
          const badge = document.querySelector('.nav-icon-btn[aria-label="Favoritos"] .badge-count');
          if (badge) {
            if (data.count > 0) { badge.textContent = data.count; badge.style.display = 'flex'; }
            else badge.style.display = 'none';
          } else if (data.count > 0) {
            const favBtn = document.querySelector('.nav-icon-btn[aria-label="Favoritos"]');
            if (favBtn) {
              const b = document.createElement('span');
              b.className = 'badge-count';
              b.textContent = data.count;
              favBtn.appendChild(b);
            }
          }
        } else {
          showToast('Error al actualizar favoritos', 'error');
        }
      } catch (e) {
        showToast('No se pudo conectar con el servidor', 'error');
      } finally {
        btn.disabled = false;
      }
    }
  
    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.heart-btn');
      if (btn) {
        e.preventDefault();
        e.stopPropagation();
        toggleFav(btn);
      }
    });
  
    // ---------- Carrito: feedback al agregar ----------
    document.addEventListener('submit', (e) => {
      const f = e.target;
      if (f.classList.contains('prod-add') || f.classList.contains('add-cart-form')) {
        // dejamos que el form POST normalmente a carrito.php?action=add,
        // pero mostramos toast antes de redirigir
        showToast('🛒 Agregando al carrito...', 'ok');
      }
    });
  
    // ---------- PayPal: SDK + botones (usado en checkout.php) ----------
    // opts: { clientId, currency, container }
    window.loadPayPalSDK = function (opts) {
      const container = opts.container || '#paypal-button-container';
      const form = document.getElementById('checkout-form');
  
      if (window.paypal) { renderButtons(); return; }
      const s = document.createElement('script');
      s.id  = 'paypal-sdk-script';
      s.src = 'https://www.paypal.com/sdk/js'
            + '?client-id=' + encodeURIComponent(opts.clientId)
            + '&currency=' + encodeURIComponent(opts.currency)
            + '&intent=capture&components=buttons&locale=es_MX';
      s.onload  = renderButtons;
      s.onerror = () => {
        const c = document.querySelector(container);
        if (c) c.innerHTML = '<div class="alert alert-err">✗ No se pudo cargar PayPal. Revisa tu conexión y que el Client ID sea válido.</div>';
      };
      document.head.appendChild(s);
  
      function datosFormulario() {
        const fd = new FormData();
        form.querySelectorAll('input, select, textarea').forEach(el => { if (el.name) fd.append(el.name, el.value); });
        fd.set('metodo_pago', 'PayPal');
        return fd;
      }
  
      async function postJSON(url, fd) {
        const res = await fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' });
        let data = null;
        try { data = await res.json(); } catch (e) { data = { ok: false, error: 'Respuesta inválida del servidor (HTTP ' + res.status + ')' }; }
        return data;
      }
  
      function renderButtons() {
        if (!window.paypal) { console.error('PayPal SDK no cargó'); return; }
        let procesando = false;
        let ultimoError = '';   // mensaje real del servidor (para no taparlo con uno genérico)
  
        window.paypal.Buttons({
          style: { layout: 'vertical', color: 'gold', shape: 'rect', label: 'pay' },
  
          // Valida el formulario ANTES de abrir PayPal
          onClick: (data, actions) => {
            if (!form.reportValidity()) {
              showToast('Completa tus datos de envío antes de pagar', 'error');
              return actions.reject();
            }
            return actions.resolve();
          },
  
          // El servidor calcula el total desde la BD y crea la orden
          createOrder: async () => {
            const data = await postJSON('api/paypal_crear_orden.php', datosFormulario());
            if (!data.ok) {
              ultimoError = data.error || 'No se pudo crear la orden de PayPal';
              console.error('crear_orden:', data);
              showToast(ultimoError, 'error');
              throw new Error(ultimoError);
            }
            return data.orderID;
          },
  
          // El cliente aprobó: el servidor captura y registra el pedido
          onApprove: async (data, actions) => {
            if (procesando) return;
            procesando = true;
            showToast('Procesando tu pago...', 'ok');
            const fd = new FormData();
            fd.append('orderID', data.orderID);
            const r = await postJSON('api/paypal_capturar_orden.php', fd);
            if (r.ok && r.redirect) {
              showToast('✓ Pago aprobado. Redirigiendo...', 'ok');
              setTimeout(() => { window.location.href = r.redirect; }, 900);
              return;
            }
            procesando = false;
            if (r.restart) return actions.restart();   // medio de pago rechazado → elegir otro
            showToast(r.error || 'Error al capturar el pago', 'error');
          },
  
          onCancel: () => showToast('Pago cancelado. No se realizó ningún cobro.', 'error'),
  
          onError: (err) => {
            console.error('PayPal error:', err);
            showToast(ultimoError || 'Ocurrió un error con PayPal. Intenta de nuevo.', 'error');
            ultimoError = '';
          }
        }).render(container);
      }
    };
  
    // ---------- Helper formato moneda ----------
    window.fmtMXN = (n) => '$' + Number(n).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  
  })();


  