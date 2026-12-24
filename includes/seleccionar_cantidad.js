/**
 * seleccionar_cantidad.js — al entrar a una caja de cantidad (clic, tabulador o foco por codigo) se selecciona
 * TODO su contenido, para que lo que se escriba reemplace el numero que hubiera (el "1" por defecto, por
 * ejemplo) sin tener que borrarlo antes.
 *
 * Funciona por delegacion de eventos en todo el documento, asi que tambien cubre las cajas que se dibujan
 * despues con JavaScript (renglones del carrito, devoluciones, etc.) sin tocar cada pantalla.
 *
 * Aplica a TODO <input type="number"> (cantidades, montos, precios, descuentos, horas...) y a las cajas de
 * texto que son cantidades por su nombre (id / name / clase con "cant" o "qty": cantidad_inicial, qty-input...,
 * y el stock minimo / maximo). Telefonos, cuentas, CLABE, RFC y demas texto NO se tocan. Los campos de solo
 * lectura o deshabilitados se dejan en paz.
 *
 * Ademas, en toda caja numerica: cada clic en la flechita da UN paso, un clic en cualquier otra parte de la caja nunca
 * cambia el valor, y la rueda del mouse baja o sube la pagina sin mover el numero.
 */
(function () {
    var PATRON = /cant|qty|stock_minimo|stock_maximo/i;

    function esCajaCantidad(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        var tipo = (el.type || 'text').toLowerCase();
        if (tipo !== 'number' && tipo !== 'text') return false;
        if (el.readOnly || el.disabled) return false;
        // Cualquier campo numerico (cantidades, montos, precios, descuentos, horas...) selecciona todo al entrar.
        if (tipo === 'number' || el.hasAttribute('data-restante')) return true;
        // Cajas de texto que son cantidades (por su nombre).
        return PATRON.test((el.id || '') + ' ' + (el.name || '') + ' ' + (typeof el.className === 'string' ? el.className : ''));
    }

    function esNumerica(el) {
        return !!el && el.tagName === 'INPUT' && (el.type || '').toLowerCase() === 'number' && !el.readOnly && !el.disabled;
    }

    function seleccionar(el) {
        if (document.activeElement !== el) return;
        try { el.select(); } catch (err) { /* algunos navegadores no permiten select() en ciertos tipos */ }
    }
    // Seleccionar en cuanto el navegador termine de colocar el cursor. Si antes de eso llega una tecla (computadora lenta), se
    // selecciona justo ANTES de que escriba: hacerlo despues borraria el primer numero tecleado.
    var porSeleccionar = null;
    function seleccionarPendiente() {
        if (porSeleccionar) seleccionar(porSeleccionar);
        porSeleccionar = null;
    }
    function seleccionarEnseguida(el) {
        porSeleccionar = el;
        setTimeout(seleccionarPendiente, 0);
    }
    document.addEventListener('keydown', seleccionarPendiente, true);

    // Tope por defecto: una caja numerica SIN max dejaba que la flechita (mantenida) subiera el valor sin parar.
    // Al interactuar con ella se le pone el maximo de las columnas DECIMAL(10,x) de la base (99,999,999); donde la
    // pantalla conoce un limite real (stock, restante, enviado...) ya trae su propio max y no se toca.
    var MAX_POR_DEFECTO = '99999999';
    function ponerTopeSiFalta(e) {
        var el = e.target;
        if (!esNumerica(el) || el.hasAttribute('max')) return;
        el.setAttribute('max', MAX_POR_DEFECTO);
    }
    ['mouseover', 'pointerdown', 'focusin'].forEach(function (ev) { document.addEventListener(ev, ponerTopeSiFalta, true); });

    // [FIX-CANTIDAD-SUBE-SOLA 2026-12-23] La flechita nativa de Chrome/Edge repite el paso 20 veces por segundo y solo se
    // detiene cuando ELLA recibe el "mouseup". Este archivo cancelaba ese mouseup (para no perder la seleccion del numero),
    // asi que si el clic caia en la parte de la flechita que no cubria la franja fija de 22 px de antes, la cantidad seguia
    // subiendo (o bajando) sola con el boton ya suelto. Ahora la flechita nativa no recibe el mouse: su repeticion no puede
    // arrancar. El paso lo da este archivo, uno por clic (arriba suma, abajo resta), respetando min, max y step. Despues de
    // cada paso el numero queda seleccionado: si no, lo que se teclea enseguida se pegaba al final (6 y un 8 = 68).
    var estilo = document.createElement('style');
    estilo.textContent = 'input[type="number"]::-webkit-inner-spin-button{pointer-events:none!important}' +
        '.sin-flechita::-webkit-inner-spin-button{display:none!important}';
    (document.head || document.documentElement).appendChild(estilo);

    // Ancho real de la flechita en ESTA computadora (cambia segun el sistema; 0 en celulares, donde no se dibuja): es lo que
    // se acorta una caja identica al quitarsela. 17 es el de Windows, para navegadores donde no se puede medir.
    var anchoFlechita = null;
    var trasPaso = null;      // caja cuyo ultimo cambio fue un paso y en la que todavia no se escribe nada
    var recienEnfocado = null; // caja que hay que seleccionar completa al soltar el clic
    function medirFlechita() {
        if (anchoFlechita !== null) return anchoFlechita;
        anchoFlechita = 17;
        if (!window.CSS || !CSS.supports || !CSS.supports('field-sizing', 'content')) return anchoFlechita;
        function anchoDeCaja(clase) {
            var caja = document.createElement('input');
            caja.type = 'number';
            caja.value = '8';
            caja.className = clase;
            caja.style.cssText = 'field-sizing:content!important;position:fixed!important;top:0;left:0;visibility:hidden!important;' +
                'width:auto!important;min-width:0!important;max-width:none!important;padding:0!important;border:0!important;margin:0!important';
            document.body.appendChild(caja);
            var ancho = caja.getBoundingClientRect().width;
            document.body.removeChild(caja);
            return ancho;
        }
        var medido = anchoDeCaja('') - anchoDeCaja('sin-flechita');
        if (medido >= 0 && medido < 40) anchoFlechita = medido;
        return anchoFlechita;
    }

    // 1 = flechita de arriba, -1 = la de abajo, 0 = cualquier otra parte de la caja (ahi un clic solo selecciona).
    function zonaFlechita(el, x, y) {
        var r = el.getBoundingClientRect(), c = getComputedStyle(el);
        var fin = r.right - (parseFloat(c.borderRightWidth) || 0) - (parseFloat(c.paddingRight) || 0);
        if (x >= fin || x < fin - medirFlechita()) return 0;
        return y < r.top + r.height / 2 ? 1 : -1;
    }
    function darPaso(el, arriba) {
        try { arriba ? el.stepUp() : el.stepDown(); } catch (err) { return; }   // stepUp falla si no hay paso valido
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }
    document.addEventListener('mousedown', function (e) {
        var el = e.target;
        if (e.button !== 0 || !esNumerica(el)) return;
        var zona = zonaFlechita(el, e.clientX, e.clientY);
        if (!zona) {
            // [FIX-CANTIDAD-PEGADA 2026-12-24] Despues de un paso (flechita o flecha del teclado) la caja ya tiene el cursor:
            // un clic en el numero solo quitaba la seleccion y lo tecleado se pegaba (6 y un 8 = 86). Ese clic vuelve a
            // seleccionar todo, como el primero. En el carrito, siempre que no se este a medio escribir la cantidad.
            if (el === document.activeElement && (el === trasPaso || (el.classList.contains('qty-input') && !el._aMedioEscribir))) recienEnfocado = el;
            return;
        }
        e.preventDefault();                       // el clic en la flechita no mueve el cursor del texto
        if (document.activeElement !== el) el.focus();
        darPaso(el, zona === 1);
        seleccionar(el);
        trasPaso = el;
    }, true);
    // Sobre la flechita, el puntero normal (sin esto se veria el cursor de texto).
    document.addEventListener('mousemove', function (e) {
        if (!esNumerica(e.target)) return;
        var cursor = zonaFlechita(e.target, e.clientX, e.clientY) ? 'default' : '';
        if (e.target.style.cursor !== cursor) e.target.style.cursor = cursor;
    }, true);

    // [FIX-RUEDA-DEL-MOUSE 2026-12-23] Con una caja numerica seleccionada, girar la rueda encima de ella le cambiaba el valor
    // en vez de mover la pagina, y se guardaba una cantidad que nadie habia escrito. El navegador nunca cambia una caja de
    // solo lectura, asi que se marca asi SOLO mientras atiende ese giro (se quita antes de que la pantalla se redibuje): el
    // numero no se mueve, la pagina si se desplaza y la caja sigue seleccionada.
    document.addEventListener('wheel', function (e) {
        var el = e.target;
        if (el !== document.activeElement || !esNumerica(el)) return;
        el.readOnly = true;
        girando = el;
        requestAnimationFrame(soltarRueda);
    }, { capture: true, passive: true });
    var girando = null;
    function soltarRueda() {
        if (girando) girando.readOnly = false;
        girando = null;
    }
    // Lo que se teclea mientras la rueda sigue girando no se pierde: la caja vuelve a aceptar escritura antes de la tecla.
    document.addEventListener('keydown', soltarRueda, true);

    // Con el teclado (flecha arriba / abajo) tambien es un paso por pulsacion, aunque se deje apretada.
    document.addEventListener('keydown', function (e) {
        var el = e.target;
        if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !esNumerica(el)) return;
        if (e.repeat) e.preventDefault();
        else { seleccionarEnseguida(el); trasPaso = el; }
    }, true);
    // Al escribir de verdad, el siguiente clic ya coloca el cursor normal (para corregir un digito), tambien cuando a la caja
    // se llego con Tab o el foco lo puso la pantalla.
    document.addEventListener('beforeinput', function () { trasPaso = null; recienEnfocado = null; }, true);

    // Arrastrar el numero seleccionado de una caja y soltarlo en otra le cambiaba la cantidad a esa otra sin teclear nada.
    document.addEventListener('dragstart', function (e) { if (esNumerica(e.target)) e.preventDefault(); }, true);
    document.addEventListener('drop', function (e) { if (esNumerica(e.target)) e.preventDefault(); }, true);

    document.addEventListener('focusin', function (e) {
        trasPaso = null;
        if (!esCajaCantidad(e.target)) return;
        recienEnfocado = e.target;
        seleccionar(e.target);
    }, true);

    // El clic que acaba de dar el foco suelta el boton DESPUES de seleccionar y el navegador coloca el cursor, deshaciendo la
    // seleccion: se vuelve a seleccionar enseguida. Un segundo clic ya coloca el cursor normal. Ese "mouseup" NO se cancela
    // nunca: el navegador lo necesita para saber que ya se solto el boton (ver [FIX-CANTIDAD-SUBE-SOLA]).
    document.addEventListener('mouseup', function (e) {
        var el = recienEnfocado;
        recienEnfocado = null;
        if (el && e.target === el) seleccionarEnseguida(el);
    }, true);
})();
