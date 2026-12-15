/**
 * Previsualización de traducciones importadas (partials/traducciones/previa).
 * Filtra por estado y, al guardar, manda en un solo campo las filas marcadas
 * con sus correcciones; el servidor las vuelve a comprobar.
 */
(function () {
    'use strict';

    var form = document.getElementById('previa-traducciones');
    if (!form) {
        return;
    }
    var filas = Array.prototype.slice.call(form.querySelectorAll('[data-linea]'));
    var todas = form.querySelector('[data-todas]');
    var boton = form.querySelector('[data-guardar]');

    function casilla(fila) {
        return fila.querySelector('[data-incluir]');
    }

    function texto(fila) {
        return fila.querySelector('[data-texto]').value.trim();
    }

    /** Filas marcadas que tienen algo que guardar. */
    function elegidas() {
        return filas.filter(function (fila) {
            return casilla(fila) && casilla(fila).checked && texto(fila) !== '';
        });
    }

    function actualizar() {
        var n = elegidas().length;
        var visibles = filas.filter(function (fila) { return !fila.hidden && casilla(fila); });
        boton.disabled = n === 0;
        boton.querySelector('[data-etiqueta]').textContent = boton.getAttribute('data-guardar') + ' (' + n + ')';
        todas.checked = visibles.length > 0 && visibles.every(function (fila) { return casilla(fila).checked; });
    }

    form.querySelector('[data-filtros]').addEventListener('click', function (evt) {
        var pulsado = evt.target.closest('[data-filtro]');
        if (!pulsado) {
            return;
        }
        var filtro = pulsado.getAttribute('data-filtro');
        form.querySelectorAll('[data-filtro]').forEach(function (b) { b.classList.toggle('active', b === pulsado); });
        filas.forEach(function (fila) {
            fila.hidden = filtro !== '' && (filtro === 'revisar'
                ? !fila.hasAttribute('data-revisar')
                : fila.getAttribute('data-estado') !== filtro);
        });
        actualizar();
    });

    todas.addEventListener('change', function () {
        filas.forEach(function (fila) {
            if (!fila.hidden && casilla(fila)) {
                casilla(fila).checked = todas.checked;
            }
        });
        actualizar();
    });

    form.addEventListener('input', function (evt) {
        if (evt.target.matches('[data-texto]')) {
            // Corregir un texto es querer guardarlo.
            casilla(evt.target.closest('[data-linea]')).checked = evt.target.value.trim() !== '';
        }
        if (!evt.target.matches('[data-todas]')) {
            actualizar();
        }
    });

    // Intro en un campo enviaría el formulario entero.
    form.addEventListener('keydown', function (evt) {
        if (evt.key === 'Enter' && evt.target.matches('input')) {
            evt.preventDefault();
        }
    });

    form.addEventListener('submit', function () {
        form.elements.json.value = JSON.stringify({
            formato: 'traducciones_catalogo',
            idioma_destino: form.getAttribute('data-idioma'),
            textos: elegidas().map(function (fila) {
                return {
                    tipo: fila.getAttribute('data-tipo'),
                    clave: fila.getAttribute('data-clave'),
                    origen: fila.getAttribute('data-origen'),
                    traduccion: texto(fila)
                };
            })
        });
    });

    actualizar();
})();
