/*
 * busqueda_servidor.js -- [FIX-BUSQUEDA-HISTORIAL] buscador de las pantallas de Movimientos (historial.php).
 *
 * Antes el cuadro "Buscar producto" solo escondia filas de las que ya estaban en pantalla (maximo 200/300, las mas
 * recientes), pero al cambiar la sucursal, el tipo o una fecha la palabra escrita se mandaba al servidor como filtro.
 * Resultado: despues de cambiar un filtro, una palabra nueva se buscaba DENTRO de los resultados de la anterior (tabla
 * vacia y totales viejos), y la misma palabra daba resultados distintos en "Todas" que en una sola sucursal.
 *
 * Ahora la busqueda SIEMPRE la hace el servidor (en todo el historial que cumpla los demas filtros) mientras se escribe,
 * sin recargar la pagina: se pide la misma pagina con los filtros del formulario y se reemplaza solo la zona de
 * resultados (#resultadosHistorial: totales, aviso de limite y tabla). Tambien se actualizan los links de PDF/Excel y la
 * direccion de la pagina, para que exportar o recargar respeten la busqueda.
 *
 * Uso: <input name="buscar" data-busqueda-servidor data-no-auto ...> dentro del <form> de filtros, y la zona de
 * resultados envuelta en <div id="resultadosHistorial">.
 */
(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var input = document.querySelector('input[data-busqueda-servidor]');
        var zona  = document.getElementById('resultadosHistorial');
        if (!input || !input.form || !zona) return;
        var form = input.form;
        var timer = null, ctrl = null, turno = 0;

        function urlActual() {
            return location.pathname + '?' + new URLSearchParams(new FormData(form)).toString();
        }
        function actualizarExportar(url) {
            var base = new URLSearchParams(url.split('?')[1] || '');
            document.querySelectorAll('a[href*="exportar="]').forEach(function (a) {
                var q = new URLSearchParams(a.getAttribute('href').replace(/^[^?]*\?/, ''));
                var n = new URLSearchParams(base);
                n.set('exportar', q.get('exportar'));
                a.setAttribute('href', '?' + n.toString());
            });
        }
        function buscar() {
            var url = urlActual();
            var mio = ++turno;                       // solo la respuesta de la ULTIMA busqueda se pinta
            if (ctrl) ctrl.abort();
            ctrl = window.AbortController ? new AbortController() : null;
            zona.style.opacity = '0.55';
            fetch(url, { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
                .then(function (html) {
                    if (mio !== turno) return;
                    var nueva = new DOMParser().parseFromString(html, 'text/html').getElementById('resultadosHistorial');
                    // Sin la zona (sesion cerrada, etc.): se navega normal y el sistema hace lo que corresponda.
                    if (!nueva) { location.href = url; return; }
                    zona.innerHTML = nueva.innerHTML;
                    zona.style.opacity = '';
                    try { history.replaceState(null, '', url); } catch (e) {}
                    actualizarExportar(url);
                })
                .catch(function (e) {
                    if (e && e.name === 'AbortError') return;
                    if (mio !== turno) return;
                    location.href = url;               // cualquier falla: recarga normal con los filtros
                });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(buscar, 350);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); buscar(); }
        });
    });
})();
