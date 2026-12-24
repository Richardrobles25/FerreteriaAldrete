/**
 * carrito_cantidad.js — la caja "Cant." de los renglones del carrito de Nueva venta (cajero, cajeroInventario y admin).
 *
 * CarritoCantidad.pintar(cuerpo, html, items)
 *   Pone al dia los renglones del carrito SIN destruirlos. Antes cada cambio de cantidad borraba y volvia a crear todos
 *   los renglones: la caja que el cajero acababa de tocar dejaba de existir y lo que escribia se perdia (se cobraba la
 *   cantidad anterior), y el clic en "Quitar" o "Mayoreo" justo despues de escribir una cantidad no hacia nada.
 *   html = un <tr> por cada elemento de items, en el mismo orden.
 *
 * CarritoCantidad.alLeerCodigo(cuerpo, fn)
 *   El lector de codigo de barras "teclea" donde este el cursor. Si estaba en la caja de cantidad, el codigo quedaba como
 *   cantidad y el renglon se iba al stock maximo. Aqui se reconoce esa rafaga, la cantidad se queda como estaba y el
 *   codigo se entrega a fn para que se agregue el producto. existe(codigo) dice si un codigo es exactamente el de un
 *   producto o paquete: con eso se reconocen tambien los codigos cortos de los lectores lentos.
 *
 * CarritoCantidad.escribiendo(cuerpo)
 *   true si el cursor esta en una caja de cantidad del carrito.
 */
(function () {
    function esCantidad(el) {
        return !!el && el.nodeName === 'INPUT' && el.type === 'number';
    }

    // Deja "viejo" igual que "nuevo" cambiando solo lo que sea distinto.
    function igualar(viejo, nuevo) {
        if (viejo.nodeName !== nuevo.nodeName) { viejo.parentNode.replaceChild(nuevo, viejo); return; }
        if (viejo.nodeType !== 1) {
            if (viejo.nodeValue !== nuevo.nodeValue) viejo.nodeValue = nuevo.nodeValue;
            return;
        }
        var i, a;
        for (i = viejo.attributes.length - 1; i >= 0; i--) {
            a = viejo.attributes[i].name;
            if (!nuevo.hasAttribute(a)) viejo.removeAttribute(a);
        }
        for (i = 0; i < nuevo.attributes.length; i++) {
            a = nuevo.attributes[i];
            if (viejo.getAttribute(a.name) !== a.value) viejo.setAttribute(a.name, a.value);
        }
        // Un numero a medio escribir no se toca: se aplica cuando el cajero sale de la caja, como siempre.
        if (esCantidad(viejo) && !viejo._aMedioEscribir && viejo.value !== nuevo.value) viejo.value = nuevo.value;

        var v = viejo.firstChild, n = nuevo.firstChild, sigV, sigN;
        while (n) {
            sigN = n.nextSibling;
            if (v) { sigV = v.nextSibling; igualar(v, n); v = sigV; }
            else viejo.appendChild(n);
            n = sigN;
        }
        while (v) { sigV = v.nextSibling; viejo.removeChild(v); v = sigV; }
    }

    function pintar(cuerpo, html, items) {
        var molde = document.createElement('tbody');
        molde.innerHTML = html;

        // Cada renglon recuerda de que elemento del carrito es: asi, al quitar uno, los demas conservan el suyo.
        var filaDe = new Map();
        Array.prototype.slice.call(cuerpo.children).forEach(function (fila) {
            if (items.indexOf(fila._item) !== -1) { filaDe.set(fila._item, fila); return; }
            // Al borrar una caja a medio escribir el navegador avisa su cambio, y su numero de renglon ya es de otro producto.
            Array.prototype.forEach.call(fila.querySelectorAll('input'), function (caja) { caja.onchange = null; });
            cuerpo.removeChild(fila);
        });
        Array.prototype.slice.call(molde.children).forEach(function (nueva, i) {
            var fila = filaDe.get(items[i]);
            if (fila) igualar(fila, nueva);
            else { fila = nueva; fila._item = items[i]; }
            if (cuerpo.children[i] !== fila) cuerpo.insertBefore(fila, cuerpo.children[i] || null);
        });

        // Un boton del carrito no se queda seleccionado tras usarlo (como siempre): si no, el Enter del siguiente
        // escaneo lo volveria a apretar.
        var activo = document.activeElement;
        if (activo && cuerpo.contains(activo) && !esCantidad(activo)) activo.blur();
    }

    // Que se este escribiendo se sabe por los eventos de la propia caja: empieza con la primera tecla y termina cuando la
    // cantidad se aplica (change) o se sale de ella.
    ['input', 'change', 'focusin', 'focusout'].forEach(function (ev) {
        document.addEventListener(ev, function (e) {
            if (esCantidad(e.target)) e.target._aMedioEscribir = (ev === 'input');
        }, true);
    });

    // Ctrl+Z no deshace una cantidad que ya se aplico: como la caja ya no se rehace, el navegador la regresaba a la anterior
    // aunque el cursor estuviera en el buscador. Mientras se escribe la cantidad, si funciona.
    document.addEventListener('beforeinput', function (e) {
        if ((e.inputType === 'historyUndo' || e.inputType === 'historyRedo') && esCantidad(e.target)
            && e.target.classList.contains('qty-input') && !e.target._aMedioEscribir) e.preventDefault();
    }, true);

    function escribiendo(cuerpo) {
        return esCantidad(document.activeElement) && cuerpo.contains(document.activeElement);
    }

    // Un lector manda una tecla cada 5 a 60 ms y termina con Enter o Tab; nadie teclea asi de rapido.
    var PAUSA_MAX = 150;            // ms: con mas pausa que esta entre dos teclas ya no es la misma lectura
    var SIN_ENTER = 200;            // ms de silencio para dar por terminada la lectura de un lector que no manda Enter

    function alLeerCodigo(cuerpo, fn, existe) {
        var codigo = '', primera = 0, ultima = 0, caja = null, antes = '', espera = null;

        function esLectura(fin, conEnter) {
            var ritmo = (fin - primera) / (conEnter ? codigo.length : codigo.length - 1);
            if (codigo.length >= 8) return ritmo <= 80 || /^\d+$/.test(codigo);   // nadie vende 10 millones de piezas
            if (codigo.length < 4) return false;
            // [FIX-CODIGO-CORTO 2026-12-24] Un codigo de 4 a 7 caracteres leido a 40-60 ms por tecla se tomaba como cantidad y el
            // renglon se iba al stock maximo. A ese ritmo solo cuenta como lectura si es el codigo exacto de un producto.
            return (ritmo <= 35 && codigo.length >= (conEnter ? 4 : 6)) ||
                (ritmo <= (codigo.length > 4 ? 100 : 70) && !!existe && existe(codigo));
        }
        function entregar() {
            var leido = codigo;
            codigo = '';
            if (esCantidad(caja)) {
                caja.value = antes;
                // Lo que el cajero habia escrito antes de escanear si cuenta.
                if (antes !== caja.defaultValue) caja.dispatchEvent(new Event('change', { bubbles: true }));
                caja._aMedioEscribir = false;
            }
            caja.blur();
            fn(leido);
        }

        cuerpo.addEventListener('keydown', function (e) {
            if (e.key === 'Shift') return;                // los lectores lo mandan antes de cada mayuscula
            clearTimeout(espera);
            var ahora = e.timeStamp, seguida = codigo !== '' && e.target === caja && ahora - ultima <= PAUSA_MAX;
            if ((e.key === 'Enter' || e.key === 'Tab') && seguida && esLectura(ahora, true)) {
                e.preventDefault();
                entregar();
                return;
            }
            if (e.key.length !== 1 || e.repeat || e.ctrlKey || e.altKey || e.metaKey) { codigo = ''; return; }
            if (!seguida) { codigo = ''; primera = ahora; caja = e.target; antes = caja.value; }
            codigo += e.key;
            ultima = ahora;
            espera = setTimeout(function () { if (esLectura(ultima, false)) entregar(); }, SIN_ENTER);
        }, true);
    }

    window.CarritoCantidad = { pintar: pintar, alLeerCodigo: alLeerCodigo, escribiendo: escribiendo };
})();
