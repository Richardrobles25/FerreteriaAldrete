/**
 * auto_filter.js — Oculta el botón "Filtrar" y envía el formulario
 * automáticamente al cambiar cualquier campo del bloque .filtros.
 * - Selects / dates / checkboxes: envío inmediato al cambiar.
 * - Inputs de texto: envío con 600 ms de debounce (permite escribir sin recargar en cada tecla).
 */
(function () {
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.filtros').forEach(function (filtros) {
            var form = filtros.closest('form');
            if (!form) return;

            // Ocultar botón Filtrar
            filtros.querySelectorAll('.btn-filtrar').forEach(function (btn) {
                btn.style.display = 'none';
            });

            // Envío inmediato al cambiar selects, checkboxes y radios
            filtros.querySelectorAll('select, input[type="checkbox"], input[type="radio"]')
                .forEach(function (el) {
                    el.addEventListener('change', function () { form.submit(); });
                });

            // [FIX-FILTROS-FECHA] Fechas: al teclear el año el navegador avisa un cambio por cada dígito (año 0002, 0020,
            // 0202...) y cada uno recargaba la página con ese filtro a medio escribir. Ahora solo se envía una fecha
            // completa (año 1900-2099) o un campo vaciado, y se espera un momento por si se sigue escribiendo.
            var timerFecha;
            filtros.querySelectorAll('input[type="date"]').forEach(function (el) {
                el.addEventListener('change', function () {
                    clearTimeout(timerFecha);
                    if (el.value !== '' && !/^(19|20)\d{2}-\d{2}-\d{2}$/.test(el.value)) return;
                    timerFecha = setTimeout(function () { form.submit(); }, 700);
                });
            });

            // Envío con debounce para inputs de texto (omite los que tengan data-no-auto)
            var timer;
            filtros.querySelectorAll('input[type="text"], input[type="search"], input[type="number"]')
                .forEach(function (el) {
                    if (el.hasAttribute('data-no-auto')) return;
                    el.addEventListener('input', function () {
                        clearTimeout(timer);
                        timer = setTimeout(function () { form.submit(); }, 600);
                    });
                });
        });
    });
})();
