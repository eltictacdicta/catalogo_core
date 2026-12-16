/**
 * Componente Alpine `articulosImagenes`: modal «Imágenes de artículos» del
 * listado (ALC-09). Imágenes sueltas, una a una, o un ZIP subido por trozos.
 */
(function () {
    'use strict';
    if (window.__articulosImagenes === true) { return; }
    window.__articulosImagenes = true;

    var TIPOS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    var extension = function (nombre) { return nombre.split('.').pop().toLowerCase(); };

    var leer = function (file) {
        return new Promise(function (ok, mal) {
            var lector = new FileReader();
            lector.onload = function () { ok(lector.result); };
            lector.onerror = function () { mal(new Error('No se pudo leer el archivo')); };
            lector.readAsDataURL(file);
        });
    };

    document.addEventListener('alpine:init', function () {
        window.Alpine.data('articulosImagenes', function () {
            // Fuera del estado reactivo: ficheros, subida y turno (al cerrar o
            // reiniciar, lo que siga en vuelo deja de contar).
            var ficheros = {};
            var subida = null;
            var turno = 0;
            var clave = 0;
            var origen = null; // botón que abrió el modal: recupera el foco al cerrar

            return {
                abierto: false,
                encima: false,
                omitir: true,
                ocupado: false,
                terminado: false,
                lista: [],
                zip: null,
                tarea: '',
                porcentaje: 0,
                hecho: '',
                error: '',
                url: '',

                init: function () {
                    var self = this;
                    this.url = this.$root.dataset.url;
                    this._alClic = function (evt) {
                        if (!evt.target.closest || !evt.target.closest('[data-articulos-imagenes]')) { return; }
                        evt.preventDefault();
                        origen = evt.target.closest('[data-articulos-imagenes]');
                        self.reiniciar();
                        self.abierto = true;
                        document.body.classList.add('modal-open');
                        self.$nextTick(function () { self.$refs.cerrar.focus(); });
                    };
                    document.addEventListener('click', this._alClic);
                },
                destroy: function () { document.removeEventListener('click', this._alClic); },

                get eligiendo() { return !this.ocupado && !this.terminado && !this.zip; },
                get hayZip() { return this.zip !== null && !this.terminado; },
                get hayLista() { return this.lista.length > 0; },
                get claseZona() { return this.encima ? 'art-img-zona-sobre' : ''; },
                get ancho() { return { width: this.porcentaje + '%' }; },
                get validas() { return this.lista.filter(function (i) { return i.valida; }).length; },
                get resumen() {
                    return this.lista.length + ' imágenes' + (this.terminado ? '' : ', ' + this.validas + ' listas para importar');
                },
                get textoZip() {
                    if (!this.zip) { return ''; }
                    return this.zip.total_images + ' imágenes en el ZIP. ' + (this.zip.has_manifest
                        ? 'Trae el artículo, la destacada y el orden de cada una.'
                        : 'Se usará el nombre de cada archivo como referencia.');
                },
                get puedeReiniciar() { return !this.ocupado && (this.terminado || this.hayLista || this.zip !== null || this.error !== ''); },
                get puedeImportar() {
                    return !this.ocupado && !this.terminado && (this.zip ? this.zip.total_images > 0 : this.validas > 0);
                },

                cerrar: function () {
                    if (!this.abierto || this.ocupado) { return; }
                    this.reiniciar();
                    this.abierto = false;
                    document.body.classList.remove('modal-open');
                    if (origen) { origen.focus(); }
                },
                reiniciar: function () {
                    turno++;
                    if (subida) { subida.cancel(); subida = null; }
                    ficheros = {};
                    this.lista = [];
                    this.zip = null;
                    this.ocupado = this.terminado = false;
                    this.hecho = this.error = this.tarea = '';
                    this.porcentaje = 0;
                    if (this.$refs.archivo) { this.$refs.archivo.value = ''; }
                },

                sobre: function () { this.encima = true; },
                fuera: function () { this.encima = false; },
                soltar: function (evt) { this.encima = false; this.recibir(evt.dataTransfer.files); },
                elegir: function (evt) { this.recibir(evt.target.files); },

                recibir: function (archivos) {
                    var self = this;
                    archivos = Array.from(archivos);
                    this.error = '';
                    var zip = archivos.find(function (f) { return extension(f.name) === 'zip'; });
                    if (zip) {
                        this.reiniciar();
                        this.subirZip(zip);
                        return;
                    }
                    // El artículo sale del nombre: dos archivos que se llaman igual no se distinguen.
                    var vistos = {};
                    var repetidos = [];
                    this.lista.forEach(function (i) { vistos['n:' + i.nombre] = true; });
                    var nuevos = archivos.filter(function (f) {
                        if (TIPOS.indexOf(extension(f.name)) < 0) { return false; }
                        if (vistos['n:' + f.name]) { repetidos.push(f.name); return false; }
                        return (vistos['n:' + f.name] = true);
                    });
                    if (nuevos.length === 0) {
                        this.error = 'No hay imágenes nuevas entre esos archivos.';
                        return;
                    }
                    if (repetidos.length > 0) {
                        this.error = 'No se han añadido, porque ya hay otro archivo con ese nombre: ' + repetidos.join(', ') + '.';
                    }
                    nuevos.forEach(function (f) {
                        ficheros[++clave] = f;
                        self.lista.push({ clave: clave, nombre: f.name, referencia: '', valida: false, mensaje: 'Comprobando…', clase: 'text-muted' });
                    });
                    if (this.$refs.archivo) { this.$refs.archivo.value = ''; }
                    this.validar();
                },

                /** Comprueba por el nombre qué imágenes tienen artículo. */
                validar: async function () {
                    if (this.lista.length === 0) { return; }
                    var mio = ++turno;
                    // Hasta que conteste no se puede importar con lo de antes.
                    this.lista.forEach(function (i) { i.valida = false; i.mensaje = 'Comprobando…'; i.clase = 'text-muted'; });
                    try {
                        var r = await this.pedir('imagenes_validar', {
                            image_names: JSON.stringify(this.lista.map(function (i) { return i.nombre; })),
                            skip_existing: this.omitir ? '1' : '0'
                        });
                        if (mio !== turno) { return; }
                        var porNombre = {};
                        r.images.forEach(function (i) { porNombre[i.filename] = i; });
                        this.lista.forEach(function (i) {
                            var v = porNombre[i.nombre];
                            if (!v) { return; }
                            i.valida = v.valid;
                            i.referencia = v.referencia;
                            i.mensaje = v.valid ? 'Lista' : v.message;
                            i.clase = v.valid ? 'text-success' : 'text-muted';
                        });
                    } catch (e) {
                        if (mio === turno) { this.error = e.message; }
                    }
                },

                importar: function () {
                    return this.zip ? this.importarZip() : this.importarSueltas();
                },

                importarSueltas: async function () {
                    var mio = ++turno;
                    var pendientes = this.lista.filter(function (i) { return i.valida; });
                    var bien = 0;
                    this.ocupado = true;
                    this.error = '';
                    for (var n = 0; n < pendientes.length; n++) {
                        var img = pendientes[n];
                        this.tarea = 'Guardando ' + img.nombre + ' (' + (n + 1) + ' de ' + pendientes.length + ')';
                        this.porcentaje = Math.round(n * 100 / pendientes.length);
                        try {
                            await this.pedir('imagenes_guardar', { filename: img.nombre, referencia: img.referencia, image_data: await leer(ficheros[img.clave]) });
                            img.mensaje = 'Guardada';
                            img.clase = 'text-success';
                            bien++;
                        } catch (e) {
                            img.mensaje = e.message;
                            img.clase = 'text-danger';
                        }
                        if (mio !== turno) { return; }
                    }
                    this.terminar(bien, pendientes.length - bien, this.lista.length - pendientes.length);
                },

                subirZip: function (zip) {
                    var self = this;
                    var mio = turno;
                    var fallo = function (texto) {
                        if (mio !== turno) { return; }
                        var datos = {};
                        try { datos = JSON.parse(texto); } catch (e) { /* no era JSON */ }
                        self.ocupado = false;
                        self.error = datos.error || datos.message || 'No se pudo subir el ZIP.';
                    };
                    subida = new window.FsChunkedUpload({
                        target: this.url + '&action=imagenes_zip_trozo',
                        chunkSize: 10 * 1024 * 1024,
                        simultaneousUploads: 3,
                        testChunks: true,
                        fileType: ['zip'],
                        maxFiles: 1,
                        maxFileSize: 2 * 1024 * 1024 * 1024,
                        query: { _csrf_token: this.token() }
                    });
                    subida.on('fileSizeError', function (f, mensaje) { self.error = mensaje; });
                    subida.on('fileAdded', function () {
                        self.ocupado = true;
                        self.tarea = 'Subiendo ' + zip.name;
                    });
                    subida.on('fileProgress', function (f) { self.porcentaje = Math.floor(f.progress() * 100); });
                    subida.on('fileError', function (f, mensaje) { fallo(mensaje); });
                    subida.on('fileSuccess', function (f, mensaje) {
                        if (mio !== turno) { return; }
                        var r = {};
                        try { r = JSON.parse(mensaje); } catch (e) { /* se trata como fallo */ }
                        if (!r.success || !r.complete) { fallo(mensaje); return; }
                        self.ocupado = false;
                        self.zip = r;
                    });
                    if (subida.addFile(zip).length > 0) { subida.upload(); }
                },

                importarZip: async function () {
                    this.ocupado = true;
                    this.porcentaje = 100;
                    this.tarea = 'Importando las imágenes del ZIP…';
                    this.error = '';
                    try {
                        var s = (await this.pedir('imagenes_zip_importar', { zip: this.zip.id, skip_existing: this.omitir ? '1' : '0' })).stats;
                        this.lista = s.details.filter(function (d) { return d.status !== 'ok'; }).map(function (d) {
                            return { clave: ++clave, nombre: d.file, referencia: '', valida: false, mensaje: d.reason, clase: d.status === 'error' ? 'text-danger' : 'text-muted' };
                        });
                        this.terminar(s.imported, s.errors, s.skipped_existing + s.skipped_no_article + s.skipped_invalid);
                    } catch (e) {
                        this.ocupado = false;
                        this.error = e.message;
                    }
                },

                terminar: function (bien, mal, omitidas) {
                    this.ocupado = false;
                    this.terminado = true;
                    this.hecho = bien + ' imágenes importadas' + (omitidas ? ', ' + omitidas + ' omitidas' : '') + (mal ? ', ' + mal + ' con error' : '') + '.';
                },

                token: function () { return document.querySelector('input[name="_csrf_token"]').value; },

                /** POST a una acción de la página; lanza el error que diga el servidor. */
                pedir: async function (accion, datos) {
                    datos._csrf_token = this.token();
                    var r = null;
                    try {
                        var http = await fetch(this.url + '&action=' + accion, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: new URLSearchParams(datos) });
                        r = await http.json();
                    } catch (e) {
                        throw new Error('Error de conexión con el servidor.');
                    }
                    if (!r.success) { throw new Error(r.error || 'Error desconocido.'); }
                    return r;
                }
            };
        });
    });
})();
