/*
 * abonos_cancelar.js -- [FEATURE-CANCELAR-ABONO] ventanas para cancelar un pago de credito (abono) dentro de sus
 * primeras 24 horas. Lo usan las 4 pantallas que registran pagos (cajeroInventario/creditos.php,
 * cajero/creditos.php, admin/cajero_creditos.php, admin/abonos.php). La logica real esta en el servidor
 * (includes/abonos_cancelacion.php); aqui solo se muestra y se confirma.
 *
 * La pagina define ANTES de cargar este archivo:
 *     window.AB_CANCEL = { url: 'creditos.php', token: '<csrf>' };
 * y llama a:
 *     abCancelarPago(abonoId)      -> ventana de confirmacion (resumen del pago + motivo obligatorio)
 *     abAbrirPagosRecientes()      -> lista de los pagos de las ultimas 24 horas de la sucursal
 */
(function () {
    var CFG = window.AB_CANCEL || {};
    var enviando = false;
    var pedido = 0; // numero de la ultima ventana abierta: una respuesta atrasada de otra ya no se pinta

    // Escapa tambien comillas: varios valores van dentro de atributos (data-*, title).
    function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
    function dinero(n) {
        var v = (parseFloat(n) || 0).toFixed(2).split('.');
        return '$' + v[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + v[1];
    }
    function tiempoRestante(seg) {
        seg = Math.max(0, parseInt(seg, 10) || 0);
        var h = Math.floor(seg / 3600), m = Math.floor((seg % 3600) / 60);
        if (h > 0) return h + ' h ' + m + ' min';
        if (m > 0) return m + ' min';
        return 'menos de 1 minuto';
    }
    // Lee la respuesta como JSON. Si la sesion se cerro (caduco, o el usuario fue desactivado), el servidor
    // redirige a la pantalla de inicio de sesion y llega HTML: eso se reporta como SESION, no como falla de red.
    // Si lo que se cerro fue la caja (en otra pestaña), redirige a "Abrir caja" y se avisa eso.
    var SESION = 'Tu sesión se cerró. Vuelve a iniciar sesión y revisa en "Pagos de las últimas 24 h" si el pago quedó cancelado.';
    var SIN_CAJA = 'Tu caja ya no está abierta. Abre la caja para poder cancelar un pago.';
    function leerJson(r) {
        var tipo = (r.headers.get('Content-Type') || '').toLowerCase();
        if (tipo.indexOf('application/json') === -1) {
            var e = new Error('sin json');
            e.aviso = /abrirCaja/i.test(r.url || '') ? SIN_CAJA : SESION;
            throw e;
        }
        return r.json();
    }
    function urlCon(param) { return CFG.url + (String(CFG.url).indexOf('?') === -1 ? '?' : '&') + param; }

    function estilos() {
        if (document.getElementById('abcEstilos')) return;
        var st = document.createElement('style');
        st.id = 'abcEstilos';
        st.textContent = [
            '.abc-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.45); align-items: center; justify-content: center; font-family: Arial, sans-serif; }',
            '.abc-overlay.visible { display: flex; }',
            '.abc-modal { background: #fff; border-radius: 10px; max-width: 95vw; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; }',
            '.abc-head { padding: 16px 20px; border-bottom: 1px solid #eee; display: flex; align-items: center; justify-content: space-between; gap: 12px; }',
            '.abc-head h3 { font-size: 16px; font-weight: 700; color: #222; margin: 0; }',
            '.abc-head small { display: block; font-size: 12px; color: #888; margin-top: 2px; font-weight: 400; }',
            '.abc-x { background: none; border: none; font-size: 22px; color: #aaa; cursor: pointer; line-height: 1; }',
            '.abc-x:hover { color: #555; }',
            '.abc-body { padding: 16px 20px; overflow-y: auto; font-size: 13px; color: #444; }',
            '.abc-foot { padding: 12px 20px; border-top: 1px solid #eee; display: flex; justify-content: flex-end; gap: 8px; }',
            '.abc-btn { border: 1px solid #ccc; background: #fff; color: #555; padding: 8px 16px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; }',
            '.abc-btn:hover { background: #f5f5f5; }',
            '.abc-btn-rojo { background: #c0392b; border-color: #c0392b; color: #fff; }',
            '.abc-btn-rojo:hover { background: #a93226; }',
            '.abc-btn:disabled { opacity: .6; cursor: not-allowed; }',
            '.abc-datos { background: #f9f9f9; border: 1px solid #eee; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; }',
            '.abc-dato { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; }',
            '.abc-dato span:first-child { color: #888; }',
            '.abc-dato span:last-child { font-weight: 600; color: #333; text-align: right; }',
            '.abc-aviso { border-radius: 6px; padding: 10px 14px; margin-bottom: 12px; line-height: 1.45; }',
            '.abc-aviso-naranja { background: #fff3e0; border: 1px solid #ffcc80; color: #a04b00; }',
            '.abc-aviso-rojo { background: #fdecea; border-left: 3px solid #c0392b; color: #c0392b; }',
            '.abc-aviso-verde { background: #e8f5e9; border-left: 3px solid #2e7d32; color: #2e7d32; }',
            '.abc-aviso ul { margin: 4px 0 0 18px; padding: 0; }',
            '.abc-label { display: block; font-size: 12px; font-weight: 600; color: #555; margin-bottom: 5px; }',
            '.abc-motivo { width: 100%; min-height: 64px; padding: 9px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; font-family: Arial, sans-serif; resize: vertical; box-sizing: border-box; }',
            '.abc-motivo:focus { outline: none; border-color: #c0392b; }',
            '.abc-cuenta { font-size: 11px; color: #aaa; text-align: right; margin-top: 2px; }',
            '.abc-tabla { width: 100%; border-collapse: collapse; }',
            '.abc-tabla th { padding: 7px 10px; text-align: left; font-size: 11px; color: #999; font-weight: 600; text-transform: uppercase; border-bottom: 1px solid #eee; white-space: nowrap; }',
            '.abc-tabla td { padding: 8px 10px; font-size: 12px; color: #444; border-bottom: 0.5px solid #f5f5f5; vertical-align: middle; }',
            '.abc-cancelado td { color: #aaa; }',
            '.abc-tachado { text-decoration: line-through; }',
            '.abc-badge-cancel { display: inline-block; background: #fdecea; color: #c0392b; border-radius: 99px; padding: 2px 8px; font-size: 10px; font-weight: 700; }',
            '.abc-vacio { text-align: center; color: #aaa; padding: 28px 12px; }',
            '.btn-cancel-abono { background: #fff; color: #c0392b; border: 1px solid #e6b0aa; padding: 5px 11px; border-radius: 5px; cursor: pointer; font-size: 12px; font-weight: 600; margin-left: 4px; }',
            '.btn-cancel-abono:hover { background: #fdecea; }',
            '.btn-pagos-recientes { background: #fff; color: #555; border: 1px solid #ddd; padding: 9px 14px; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; white-space: nowrap; }',
            '.btn-pagos-recientes:hover { border-color: #14ace7; color: #14ace7; }',
            '.abono-cancelado td { color: #aaa !important; }',
            '.abono-cancelado .abono-monto { text-decoration: line-through; color: #aaa !important; }'
        ].join('\n');
        document.head.appendChild(st);
    }

    function overlay(id, z, ancho) {
        estilos();
        var ov = document.getElementById(id);
        if (!ov) {
            ov = document.createElement('div');
            ov.id = id;
            ov.className = 'abc-overlay';
            ov.style.zIndex = z;
            ov.innerHTML = '<div class="abc-modal" style="width:' + ancho + 'px;"></div>';
            ov.addEventListener('click', function (e) { if (e.target === ov && !enviando) ov.classList.remove('visible'); });
            document.body.appendChild(ov);
        }
        return ov;
    }
    function cerrar(id) { var ov = document.getElementById(id); if (ov) ov.classList.remove('visible'); }

    /* ── Ventana de confirmacion ── */
    window.abCancelarPago = function (abonoId) {
        abonoId = parseInt(abonoId, 10) || 0;
        if (!abonoId) return;
        var ov = overlay('abcConfirmar', 800, 520);
        var caja = ov.firstChild;
        caja.innerHTML = '<div class="abc-head"><h3>Cancelar pago</h3><button type="button" class="abc-x" onclick="abCerrarCancelar()">&#10005;</button></div>'
            + '<div class="abc-body"><div class="abc-vacio">Cargando...</div></div>';
        ov.classList.add('visible');
        var mio = ++pedido;
        fetch(urlCon('info_cancelar_abono=' + encodeURIComponent(abonoId)))
            .then(leerJson)
            .then(function (info) { if (mio === pedido) pintarConfirmacion(caja, info); })
            .catch(function (e) {
                if (mio !== pedido) return;
                caja.querySelector('.abc-body').innerHTML = '<div class="abc-aviso abc-aviso-rojo">' + esc((e && e.aviso) || 'No se pudo cargar el pago. Revisa tu conexión e intenta de nuevo.') + '</div>';
            });
    };
    window.abCerrarCancelar = function () { if (!enviando) cerrar('abcConfirmar'); };

    function pintarConfirmacion(caja, info) {
        var cuerpo = caja.querySelector('.abc-body');
        if (!info || !info.ok) {
            cuerpo.innerHTML = '<div class="abc-aviso abc-aviso-rojo">' + esc((info && info.error) || 'No se pudo cargar el pago.') + '</div>';
            return;
        }
        var h = '<div class="abc-datos">'
            + '<div class="abc-dato"><span>Cliente</span><span>' + esc(info.cliente) + '</span></div>'
            + (info.folio ? '<div class="abc-dato"><span>Folio del pago</span><span>' + esc(info.folio) + '</span></div>' : '')
            + '<div class="abc-dato"><span>Fecha</span><span>' + esc(info.fecha) + '</span></div>'
            + '<div class="abc-dato"><span>Cobró</span><span>' + esc(info.cajero) + '</span></div>'
            + '<div class="abc-dato"><span>Método</span><span>' + esc(info.metodo) + '</span></div>'
            + '<div class="abc-dato"><span>Monto del pago</span><span style="color:#c0392b;font-size:15px;">' + dinero(info.total) + '</span></div>'
            + (parseFloat(info.comision) > 0 ? '<div class="abc-dato"><span>Comisión de terminal</span><span>' + dinero(info.comision) + '</span></div>' : '')
            + '</div>';

        if (!info.cancelable) {
            h += '<div class="abc-aviso abc-aviso-rojo" id="abcMotivoNo">' + esc(info.motivo_no || 'Este pago no se puede cancelar.') + '</div>';
            cuerpo.innerHTML = h;
            ponerPie(caja, '<button type="button" class="abc-btn" onclick="abCerrarCancelar()">Cerrar</button>');
            return;
        }

        var lineas = (info.detalle || []).map(function (d) {
            var cambia = d.estado_actual !== d.estado_nuevo ? ' (vuelve a quedar ' + esc(d.estado_nuevo) + ')' : '';
            return '<li><strong>' + esc(d.credito) + '</strong>: el saldo sube de ' + dinero(d.saldo_actual) + ' a <strong>' + dinero(d.saldo_nuevo) + '</strong>' + (parseFloat(d.mora_perdonada) > 0 ? ' (ya sin ' + dinero(d.mora_perdonada) + ' de mora que se le había perdonado)' : '') + cambia + '</li>';
        }).join('');
        h += '<div class="abc-aviso abc-aviso-naranja"><strong>Al cancelar este pago:</strong><ul>' + lineas;
        if (parseFloat(info.retiro_efectivo) > 0) {
            h += '<li>Se registra un <strong>retiro de ' + dinero(info.retiro_efectivo) + ' en efectivo</strong> en tu caja (ese dinero sale del cajón).</li>';
        }
        if (parseFloat(info.retiro_no_efectivo) > 0) {
            h += '<li>' + dinero(info.retiro_no_efectivo) + ' se cobraron con terminal o transferencia: se anota la cancelación en tu caja <strong>sin tocar el efectivo</strong>.</li>';
        }
        h += '<li>El pago queda en el historial marcado como <strong>Cancelado</strong>.</li></ul></div>';
        h += '<div style="font-size:12px;color:#888;margin-bottom:12px;">Tiempo restante para cancelarlo: <strong>' + tiempoRestante(info.segundos_restantes) + '</strong> (solo se puede dentro de las primeras 24 horas).</div>';
        h += '<div id="abcMsg"></div>';
        h += '<label class="abc-label" for="abcMotivo">Motivo de la cancelación *</label>'
           + '<textarea id="abcMotivo" class="abc-motivo" maxlength="200" placeholder="Ej. Se cobró al cliente equivocado"></textarea>'
           + '<div class="abc-cuenta"><span id="abcCuenta">0</span>/200</div>';
        cuerpo.innerHTML = h;
        ponerPie(caja, '<button type="button" class="abc-btn" id="abcBtnNo" onclick="abCerrarCancelar()">No cancelar</button>'
            + '<button type="button" class="abc-btn abc-btn-rojo" id="abcBtnSi">Cancelar pago</button>');
        var ta = document.getElementById('abcMotivo');
        ta.addEventListener('input', function () { document.getElementById('abcCuenta').textContent = ta.value.length; });
        document.getElementById('abcBtnSi').addEventListener('click', function () { enviarCancelacion(info.abono_id); });
        setTimeout(function () { ta.focus(); }, 80);
    }

    function ponerPie(caja, html) {
        var pie = caja.querySelector('.abc-foot');
        if (!pie) { pie = document.createElement('div'); pie.className = 'abc-foot'; caja.appendChild(pie); }
        pie.innerHTML = html;
    }

    function mensaje(tipo, texto) {
        var m = document.getElementById('abcMsg');
        if (m) m.innerHTML = '<div class="abc-aviso abc-aviso-' + tipo + '">' + esc(texto) + '</div>';
    }

    function enviarCancelacion(abonoId) {
        if (enviando) return;
        var ta = document.getElementById('abcMotivo');
        var motivo = String(ta.value || '').trim();
        if (motivo === '') { mensaje('rojo', 'Escribe el motivo de la cancelación.'); ta.focus(); return; }
        var btnSi = document.getElementById('abcBtnSi'), btnNo = document.getElementById('abcBtnNo');
        enviando = true;
        btnSi.disabled = true; btnNo.disabled = true; btnSi.textContent = 'Cancelando...';
        var datos = new FormData();
        datos.append('action', 'cancelar_abono');
        datos.append('abono_id', abonoId);
        datos.append('motivo', motivo);
        datos.append('_token', CFG.token || '');
        fetch(CFG.url, { method: 'POST', body: datos })
            .then(leerJson)
            .then(function (res) {
                if (res && res.ok) {
                    var txt = 'Pago cancelado. Se regresaron ' + dinero(res.devuelto) + ' al saldo de ' + res.cliente + '.';
                    if (parseFloat(res.retiro_efectivo) > 0) txt += ' Retiro en tu caja: ' + dinero(res.retiro_efectivo) + ' en efectivo.';
                    mensaje('verde', txt + ' Actualizando...');
                    ta.disabled = true;
                    btnSi.style.display = 'none';
                    setTimeout(function () { location.reload(); }, 1800);
                } else {
                    enviando = false;
                    btnSi.disabled = false; btnNo.disabled = false; btnSi.textContent = 'Cancelar pago';
                    mensaje('rojo', (res && res.error) || 'No se pudo cancelar el pago.');
                }
            })
            .catch(function (e) {
                enviando = false;
                btnSi.disabled = false; btnNo.disabled = false; btnSi.textContent = 'Cancelar pago';
                if (e && e.aviso) { mensaje('rojo', e.aviso); return; }
                mensaje('rojo', 'Error de conexión. Revisa en "Pagos de las últimas 24 h" si el pago quedó cancelado antes de intentar otra vez.');
            });
    }

    /* ── Pagos de las ultimas 24 horas ── */
    window.abAbrirPagosRecientes = function () {
        var ov = overlay('abcRecientes', 700, 820);
        var caja = ov.firstChild;
        caja.innerHTML = '<div class="abc-head"><div><h3>Pagos de las últimas 24 horas</h3><small>Pagos de crédito cobrados en esta sucursal. Un pago solo se puede cancelar dentro de sus primeras 24 horas.</small></div>'
            + '<button type="button" class="abc-x" onclick="abCerrarPagosRecientes()">&#10005;</button></div>'
            + '<div class="abc-body" id="abcRecientesCuerpo"><div class="abc-vacio">Cargando...</div></div>';
        ov.classList.add('visible');
        var cuerpo = document.getElementById('abcRecientesCuerpo');
        fetch(urlCon('pagos_recientes=1'))
            .then(leerJson)
            .then(function (res) {
                if (!res || !res.ok) { cuerpo.innerHTML = '<div class="abc-aviso abc-aviso-rojo">' + esc((res && res.error) || 'No se pudieron cargar los pagos.') + '</div>'; return; }
                if (!res.pagos.length) { cuerpo.innerHTML = '<div class="abc-vacio">No hay pagos de crédito registrados en las últimas 24 horas en esta sucursal.</div>'; return; }
                var puedeTicket = typeof window.imprimirTicketAbono === 'function';
                cuerpo.innerHTML = '<table class="abc-tabla"><thead><tr><th>Fecha</th><th>Cliente</th><th>Monto</th><th>Método</th><th>Folio</th><th>Cobró</th><th></th></tr></thead><tbody>'
                    + res.pagos.map(function (p) {
                        var com = parseFloat(p.comision) > 0 ? '<br><span style="font-size:11px;color:#1565c0;">+' + dinero(p.comision) + ' com.</span>' : '';
                        var acciones = '';
                        if (p.folio && puedeTicket) acciones += '<button type="button" class="btn-print-ticket" data-folio="' + esc(p.folio) + '" data-periodo="' + esc(p.periodo) + '" onclick="imprimirTicketAbono(this.dataset.folio, this.dataset.periodo)">Ticket</button>';
                        if (p.cancelable) acciones += '<button type="button" class="btn-cancel-abono" data-abono="' + parseInt(p.abono_id, 10) + '" onclick="abCancelarPago(this.dataset.abono)">Cancelar</button>';
                        var nota = p.cancelado
                            ? '<div style="margin-top:3px;"><span class="abc-badge-cancel">Cancelado</span> <span style="font-size:11px;">' + esc(p.cancelado_en || '') + (p.cancelado_por_nombre ? ' por ' + esc(p.cancelado_por_nombre) : '') + (p.motivo_cancelacion ? ': ' + esc(p.motivo_cancelacion) : '') + '</span></div>'
                            : '<div style="font-size:11px;color:#aaa;margin-top:2px;">Quedan ' + tiempoRestante(p.segundos_restantes) + ' para cancelarlo</div>';
                        return '<tr class="' + (p.cancelado ? 'abc-cancelado' : '') + '">'
                            + '<td style="white-space:nowrap;">' + esc(p.fecha) + '</td>'
                            + '<td><strong>' + esc(p.cliente) + '</strong>' + (p.creditos > 1 ? '<div style="font-size:11px;color:#aaa;">Repartido en ' + parseInt(p.creditos, 10) + ' créditos</div>' : '') + nota + '</td>'
                            + '<td style="white-space:nowrap;"><span class="' + (p.cancelado ? 'abc-tachado' : '') + '" style="font-weight:700;' + (p.cancelado ? '' : 'color:#2e7d32;') + '">' + dinero(p.total) + '</span>' + com + '</td>'
                            + '<td>' + esc(p.metodo) + '</td>'
                            + '<td>' + (p.folio ? esc(p.folio) : '&mdash;') + '</td>'
                            + '<td>' + esc(p.cajero) + '</td>'
                            + '<td style="white-space:nowrap;text-align:right;">' + acciones + '</td>'
                            + '</tr>';
                    }).join('') + '</tbody></table>';
            })
            .catch(function (e) { cuerpo.innerHTML = '<div class="abc-aviso abc-aviso-rojo">' + esc((e && e.aviso) || 'No se pudieron cargar los pagos. Revisa tu conexión.') + '</div>'; });
    };
    window.abCerrarPagosRecientes = function () { cerrar('abcRecientes'); };

    // Escape cierra primero estas ventanas (sin cerrar las de la pagina que quedan debajo).
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var c = document.getElementById('abcConfirmar'), r = document.getElementById('abcRecientes');
        if (c && c.classList.contains('visible')) { e.stopPropagation(); if (!enviando) c.classList.remove('visible'); return; }
        if (r && r.classList.contains('visible')) { e.stopPropagation(); r.classList.remove('visible'); }
    }, true);

    estilos();
})();
