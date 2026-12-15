/**
 * Teclado del panel de revisión (partials/traducciones/revision): Intro valida
 * el texto y pasa al siguiente pendiente, Mayús+Intro es un salto de línea.
 * Guardar lo hace htmx con los botones de cada fila.
 */
(function () {
    'use strict';

    var tabla = document.getElementById('revision-filas');
    if (!tabla) {
        return;
    }

    function campo(fila) {
        return fila.querySelector('[name="texto"]');
    }

    function escribir(fila, opciones) {
        campo(fila).focus(opciones);
        campo(fila).setSelectionRange(campo(fila).value.length, campo(fila).value.length);
    }

    function enfocar(fila) {
        escribir(fila);
        fila.scrollIntoView({block: 'nearest'});
        // El pie fijo tapa el final de la ventana: la fila queda hacia el centro.
        if (fila.getBoundingClientRect().bottom > window.innerHeight - 120) {
            fila.scrollIntoView({block: 'center'});
        }
    }

    /** Siguiente fila por revisar; al acabar, el botón de las siguientes. */
    function avanzar(fila) {
        for (var f = fila.nextElementSibling; f; f = f.nextElementSibling) {
            if (f.getAttribute('data-estado') === 'pendiente' && !f.hasAttribute('data-enviada')) {
                enfocar(f);
                return;
            }
        }
        var siguientes = document.querySelector('[data-siguientes]');
        if (siguientes) {
            siguientes.focus();
        }
    }

    tabla.addEventListener('keydown', function (evt) {
        if (evt.key !== 'Enter' || evt.shiftKey || evt.isComposing || !evt.target.matches('[name="texto"]')) {
            return;
        }
        evt.preventDefault();
        evt.target.closest('tr').querySelector('[data-validar]').click();
    });

    tabla.addEventListener('click', function (evt) {
        var boton = evt.target.closest('[data-validar], [data-descartar]');
        var fila = boton && boton.closest('tr');
        if (!fila) {
            return;
        }
        if (fila.hasAttribute('data-enviada')) {
            // Ya se está guardando: un segundo clic no lo repite.
            evt.preventDefault();
            evt.stopPropagation();
            return;
        }
        fila.setAttribute('data-enviada', '');
        avanzar(fila);
    }, true);

    // Sin respuesta que sustituya la fila (red, sesión), se puede reintentar.
    document.addEventListener('htmx:finally:request', function () {
        window.setTimeout(function () {
            tabla.querySelectorAll('[data-enviada]').forEach(function (fila) {
                if (!fila.querySelector('.htmx-request')) {
                    fila.removeAttribute('data-enviada');
                }
            });
        }, 0);
    });

    // El servidor devuelve la fila; si no la ha podido guardar, hay que volver a ella.
    new MutationObserver(function (cambios) {
        cambios.forEach(function (cambio) {
            cambio.addedNodes.forEach(function (fila) {
                if (fila.nodeType === 1 && fila.classList.contains('danger')) {
                    enfocar(fila);
                }
            });
        });
    }).observe(tabla, {childList: true});

    window.addEventListener('beforeunload', function (evt) {
        var sinGuardar = Array.prototype.some.call(tabla.querySelectorAll('[name="texto"]'), function (c) {
            return c.value !== c.defaultValue;
        });
        if (sinGuardar) {
            evt.preventDefault();
        }
    });

    var primera = tabla.querySelector('[data-estado="pendiente"]');
    if (primera) {
        escribir(primera, {preventScroll: true});
    }
})();
