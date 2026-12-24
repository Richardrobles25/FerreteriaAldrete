// [FIX-VENTA-REPETIDA] Envio del cobro en Nueva venta (los 3 roles) y de los pagos de credito (4 pantallas). Resuelve dos cosas:
// 1) Si la venta se guardo pero la respuesta se perdio, volver a picar Cobrar no la registra dos veces: el reintento
//    lleva la misma clave (cobro_uid) y el servidor contesta con la venta que ya existe (includes/venta_unica.php).
// 2) Si el servidor nunca contesta, la pantalla ya no se queda para siempre en "Procesando...".
var CobroSeguro = (function () {
    var GUARDADO = 'cobrosSinRespuesta', DURACION = 10 * 60 * 1000, ESPERA = 45000;
    var TEXTOS = {
        venta: { sinRespuesta: 'No llegó la respuesta del servidor y la venta pudo haber quedado registrada. '
                    + 'Vuelve a picar Cobrar sin cambiar nada: si ya estaba registrada, no se cobra dos veces.',
                 sinSesion: 'La venta no se registró porque tu sesión se cerró. Recarga la página y vuelve a entrar; el carrito se conserva.' },
        pago:  { sinRespuesta: 'No llegó la respuesta del servidor y el pago pudo haber quedado registrado. '
                    + 'Vuelve a picar Registrar pago sin cambiar nada: si ya estaba registrado, no se cobra dos veces.',
                 sinSesion: 'El pago no se registró porque tu sesión se cerró. Recarga la página y vuelve a entrar.' }
    };

    function leer() {
        var vivos = {}, todos = {};
        try { todos = JSON.parse(localStorage.getItem(GUARDADO)) || {}; } catch (e) {}
        Object.keys(todos).forEach(function (f) { if (Date.now() - todos[f].t < DURACION) vivos[f] = todos[f]; });
        return vivos;
    }
    function guardar(x) { try { localStorage.setItem(GUARDADO, JSON.stringify(x)); } catch (e) {} }
    function claveNueva() {
        var b = new Uint8Array(16), s = '';
        window.crypto.getRandomValues(b);
        for (var i = 0; i < 16; i++) s += ('0' + b[i].toString(16)).slice(-2);
        return s;
    }
    // La misma venta = mismo cliente y mismos productos, cantidades y precios. El mismo pago = mismo cliente y monto.
    function firma(tipo, datos, sucursal) {
        return [tipo, sucursal, datos.get('cliente_id') || '', datos.get(tipo === 'venta' ? 'items' : 'monto') || ''].join('|');
    }

    // Manda el cobro. Cumple con la respuesta del servidor; falla con un mensaje en español listo para mostrarse.
    function enviar(tipo, url, datos, sucursal) {
        var f = firma(tipo, datos, sucursal), textos = TEXTOS[tipo], pendientes = leer();
        if (!pendientes[f]) pendientes[f] = { uid: claveNueva(), t: Date.now() };
        guardar(pendientes);
        datos.append('cobro_uid', pendientes[f].uid);
        function olvidar() { var p = leer(); delete p[f]; guardar(p); }

        var control = window.AbortController ? new AbortController() : null;
        var reloj = control ? setTimeout(function () { control.abort(); }, ESPERA) : null;
        return fetch(url, { method: 'POST', body: datos, signal: control ? control.signal : undefined })
            .then(function (r) { return r.text().then(function (t) { return { r: r, t: t }; }); })
            .catch(function () { throw new Error(textos.sinRespuesta); })
            .then(function (x) {
                var res = null;
                try { res = JSON.parse(x.t); } catch (e) {}
                if (!res) throw new Error(x.r.redirected ? textos.sinSesion : textos.sinRespuesta);
                if (res.ok || res.ya_registrada) olvidar();
                return res;
            })
            .finally(function () { clearTimeout(reloj); });
    }
    return { enviar: enviar };
})();
