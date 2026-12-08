/* Contador de ventas «Quedan N» — BonosPremium */
(function () {
    'use strict';
    if (typeof bpQuedan === 'undefined') { return; }

    var TXT = bpQuedan.texto || 'Quedan %d';

    function texto(n) { return TXT.replace('%d', n); }

    function idDeLi(el) {
        var li = el ? el.closest('li') : null;
        if (!li) { return 0; }
        var m = (li.className || '').match(/\bpost-(\d+)\b/);
        return m ? parseInt(m[1], 10) : 0;
    }

    /* Pinta (o quita) la linea dentro del contenedor de precio */
    function pintar(contenedor, n, sufijo) {
        if (!contenedor) { return; }
        sufijo = sufijo || '';
        var selector = '.bp-quedan' + (sufijo ? '[data-bp-suffix="' + sufijo + '"]' : '');
        var prev = contenedor.querySelector(selector);
        if (!n || n <= 0) {
            if (prev) { prev.parentNode.removeChild(prev); }
            return;
        }
        if (!prev) {
            prev = document.createElement('span');
            prev.className = 'bp-quedan';
            if (sufijo) { prev.setAttribute('data-bp-suffix', sufijo); }
            contenedor.appendChild(prev);
        }
        // Solo se toca el DOM si cambia algo: si no, el MutationObserver que
        // vigila el bloque de precio entra en bucle infinito.
        var t = texto(n);
        if (prev.textContent !== t) { prev.textContent = t; }
        var cls = 'bp-quedan' + (n <= 10 ? ' bp-quedan--pocas' : '');
        if (prev.className !== cls) { prev.className = cls; }
    }

    /* ---------- Listado ---------- */
    function listado() {
        var mapa = bpQuedan.productos || {};

        // Tarjetas del tema
        Array.prototype.forEach.call(document.querySelectorAll('.bp-product-card'), function (card) {
            var id = idDeLi(card);
            if (!id || !mapa[id]) { return; }
            pintar(card.querySelector('.bp-product-price'), mapa[id], 'card');
        });

        // Loop por defecto de WooCommerce (busquedas, etc.)
        Array.prototype.forEach.call(document.querySelectorAll('ul.products li.product'), function (li) {
            var m = (li.className || '').match(/\bpost-(\d+)\b/);
            var id = m ? parseInt(m[1], 10) : 0;
            if (!id || !mapa[id]) { return; }
            pintar(li.querySelector('.price'), mapa[id], 'woo');
        });
    }

    /* ---------- Ficha de producto ---------- */
    function ficha() {
        if (!document.querySelector('#bp-single-price')) { return; }

        var pid = parseInt(bpQuedan.producto_id || 0, 10);
        if (!pid) {
            var body = (document.body.className || '').match(/\bpostid-(\d+)\b/);
            if (body) { pid = parseInt(body[1], 10); }
        }

        var base = (bpQuedan.productos || {})[pid] || 0;
        var seleccion = 0;          // variacion elegida (0 = ninguna)
        // Bono con variaciones: hasta que no se elige una, no se muestra nada
        var conVariaciones = !!document.querySelector('form.variations_form');
        var actual = conVariaciones ? 0 : base;
        var cajaVigilada = null;
        var observador = null;

        /* El tema (y Elementor en escritorio) redibuja el bloque de precio:
           - al elegir variacion borra lo que hay dentro,
           - al cargar la pagina puede sustituir el bloque entero.
           Por eso se vigila el bloque Y su contenedor padre (que sobrevive a
           la sustitucion) y se repinta solo si falta la linea. */
        function repintar() {
            var caja = document.querySelector('#bp-single-price');
            if (!caja) { return; }
            if (caja !== cajaVigilada) {
                cajaVigilada = caja;
                if (observador) { observador.disconnect(); }
                observador = new MutationObserver(function () {
                    pintar(cajaVigilada, actual, 'single');
                });
                observador.observe(cajaVigilada, { childList: true, subtree: true });
            }
            pintar(caja, actual, 'single');
        }

        /* Vigilancia del contenedor padre: cubre que #bp-single-price se
           sustituya entero (Elementor/WooCommerce) y ademas reintenta unas
           cuantas veces tras la carga. */
        var raiz = document.querySelector('#bp-single-price').parentNode;
        if (raiz && window.MutationObserver) {
            var pendiente = null;
            var observadorRaiz = new MutationObserver(function () {
                if (pendiente) { return; }
                pendiente = window.setTimeout(function () {
                    pendiente = null;
                    repintar();
                }, 120);
            });
            observadorRaiz.observe(raiz, { childList: true, subtree: true });
        }

        repintar();
        [80, 400, 1200, 2500].forEach(function (ms) { window.setTimeout(repintar, ms); });
        window.addEventListener('load', repintar);

        if (!window.jQuery) { return; }
        var $form = window.jQuery('form.variations_form');
        if (!$form.length) { return; }

        $form.on('found_variation', function (ev, variacion) {
            var n = 0;
            seleccion = (variacion && variacion.variation_id) ? variacion.variation_id : 0;
            if (seleccion) {
                n = (bpQuedan.variaciones || {})[seleccion] || 0;
            }
            actual = n || base;
            repintar();
            window.setTimeout(repintar, 60);
            window.setTimeout(repintar, 250);
        });

        $form.on('reset_data hide_variation', function () {
            seleccion = 0;
            actual = conVariaciones ? 0 : base;
            repintar();
            window.setTimeout(repintar, 60);
        });

        // Permite repintar con los numeros frescos que llegan por AJAX
        return function aplicarFrescos() {
            base = (bpQuedan.productos || {})[pid] || 0;
            conVariaciones = conVariaciones || !!document.querySelector('form.variations_form');
            if (seleccion) {
                actual = (bpQuedan.variaciones || {})[seleccion] || 0;
            } else {
                actual = conVariaciones ? 0 : base;
            }
            repintar();
        };
    }

    /* ---------- Numeros frescos (la pagina se sirve cacheada) ---------- */
    function pedirFrescos(callback) {
        if (!bpQuedan.ajax || !window.fetch) { return; }
        var ids = Object.keys(bpQuedan.productos || {});
        var vids = Object.keys(bpQuedan.variaciones || {});
        if (!ids.length && !vids.length) { return; }
        var url = bpQuedan.ajax
            + (bpQuedan.ajax.indexOf('?') === -1 ? '?' : '&')
            + 'action=bp_quedan&ids=' + ids.join(',')
            + '&vids=' + vids.join(',')
            + '&pid=' + (bpQuedan.producto_id || 0);
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.ok) { return; }
                bpQuedan.productos = d.productos || {};
                bpQuedan.variaciones = d.variaciones || {};
                callback();
            })
            .catch(function () { /* si falla, se queda lo local */ });
    }

    function init() {
        listado();
        var aplicarFicha = ficha();
        pedirFrescos(function () {
            listado();
            if (typeof aplicarFicha === 'function') { aplicarFicha(); }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
