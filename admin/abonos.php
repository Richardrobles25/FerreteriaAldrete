<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once '../includes/abonos_cancelacion.php';
require_once __DIR__ . '/_admin_sidebar.php';
verificarSesion();
// [REWRITE-ABONOS] Modulo exclusivo del Administrador (a diferencia de cajero_creditos.php,
// que tambien lo puede usar un Cajero/Inventario-Cajero desde el panel admin).
verificarRol(['Administrador']);
require_once '../includes/topbar_info.php';
require_once '../includes/caja_abierta.php';
require_once '../includes/venta_unica.php';
require_once __DIR__ . '/_admin_sucursal_filtro.php';

if ($sucursalVista === 0) {
    recordarModuloSinCaja(); header('Location: cajero_abrirCaja.php?msg=sinCaja');
    exit();
}

// [FEATURE-MORA-CADA-15-DIAS 2026-10-06] Plazo del credito y de la mora: SIEMPRE se cuenta desde la fecha
// de la COMPRA. El credito vence a los 15 dias de comprarlo (fecha_limite, ya asignada al crearlo); si no
// se paga, se cobra la mora y se le conceden OTROS 15 dias (la nueva fecha_limite es la anterior + 15 dias),
// y asi sucesivamente. Ya NO se usan los cortes fijos del dia 15 y ultimo dia del mes (ni se recorre a
// lunes los domingos): cada credito lleva su propio ritmo de 15 en 15 dias a partir de su compra.
function siguienteVencimientoMora(string $fechaDesde): string {
    return date('Y-m-d', strtotime($fechaDesde . ' +15 days'));
}

// Datos bancarios de la sucursal
$sucursalInfo = $pdo->prepare("SELECT banco, titular_cuenta, numero_cuenta, clabe_interbancaria, alias_tarjeta, banco_fact, titular_cuenta_fact, numero_cuenta_fact, clabe_interbancaria_fact, alias_tarjeta_fact, comision_terminal_pct, porcentaje_mora FROM sucursales WHERE sucursal_id = ?");
$sucursalInfo->execute([$sucursalVista]);
$datosBanco  = $sucursalInfo->fetch(PDO::FETCH_ASSOC);
$comisionPct = floatval($datosBanco['comision_terminal_pct'] ?? 0);

// [FEATURE-TICKET-ABONO] (espejo de admin/cajero_creditos.php) Datos completos de la sucursal
// para el comprobante de pago.
$stmtSucTicketAb = $pdo->prepare("SELECT * FROM sucursales WHERE sucursal_id = ?");
$stmtSucTicketAb->execute([$sucursalVista]);
$sucursalTicketAb = $stmtSucTicketAb->fetch(PDO::FETCH_ASSOC);

// [AUTOFIX] BUG-07: Envolver en try/catch para evitar crash si la BD falla
try {
    // [FIX-MORA-DIA-GRACIA 2026-09-12] (espejo de cajeroInventario/creditos.php) el cliente
    // tiene TODO el dia del corte para pagar sin marcarse Vencido -- antes "<= CURDATE()"
    // marcaba Vencido y cobraba mora ese MISMO dia del corte, sin el dia completo de gracia.
    $pdo->exec("UPDATE creditos SET estado='Vencido' WHERE estado='Activo' AND fecha_limite IS NOT NULL AND fecha_limite < CURDATE()");
} catch (\PDOException $e) {
    error_log('[Ferreteria/abonos] Error al actualizar vencidos: ' . $e->getMessage());
}

// [FIX-MORA-QUINCENAL] La mora ahora se cobra de forma recurrente cada quincena (15 dias)
// que el credito siga sin liquidarse, no solo una vez. El gatillo ya no es
// "mora_acumulada = 0" (que solo permitia una unica aplicacion en la vida del credito) sino
// que la fecha_limite ya haya pasado; al cobrar la mora se recorre fecha_limite otros 15 dias
// para que sirva como el proximo punto de corte. El while interno alcanza al credito si paso
// mas de una quincena sin que nadie visitara esta pagina (aplica una mora por cada quincena
// vencida, compuesta sobre el saldo que ya trae mora anterior).
try {
    $pdo->beginTransaction();
    // [FEATURE-IMPORTAR-CLIENTES 2026-09-22] Los JOIN hacia venta/caja/sucursal ahora son LEFT:
    // un credito importado (venta_id NULL, saldo heredado del sistema anterior) no tiene una
    // venta real detras, y aun asi debe poder recibir mora si algun dia se le activa -- se usa
    // el % global (todas las sucursales comparten el mismo valor, ver admin/formSucursal.php)
    // como respaldo cuando no hay una sucursal real ligada. "cli.cobrar_mora = 0" excluye por
    // completo a los clientes marcados como exentos, sin importar su saldo o cuanto se atrasen.
    // [FIX-MORA-CLIENTE-INACTIVO 2026-09-25] "cli.activo = 1" congela la mora cuando el cliente
    // esta desactivado -- verificado en vivo que sin esto, un cliente inactivo seguia acumulando
    // recargo cada sabado exactamente igual que uno activo. La deuda ya acumulada no se toca,
    // solo deja de crecer mientras el cliente siga inactivo (igual que cobrar_mora=0).
    $stmtMoraList = $pdo->query("
        SELECT cr.credito_id, COALESCE(s.porcentaje_mora, (SELECT porcentaje_mora FROM sucursales LIMIT 1)) AS porcentaje_mora
        FROM creditos cr
        JOIN clientes cli      ON cr.cliente_id = cli.cliente_id
        LEFT JOIN ventas v     ON cr.venta_id    = v.venta_id
        LEFT JOIN cajas  ca    ON v.caja_id      = ca.caja_id
        LEFT JOIN sucursales s ON ca.sucursal_id = s.sucursal_id
        WHERE cr.estado = 'Vencido' AND cr.fecha_limite < CURDATE() AND cli.cobrar_mora = 1 AND cli.activo = 1
          AND COALESCE(s.porcentaje_mora, (SELECT porcentaje_mora FROM sucursales LIMIT 1)) > 0
    ");
    foreach ($stmtMoraList->fetchAll(PDO::FETCH_ASSOC) as $cm) {
        $stmtLockCred = $pdo->prepare("SELECT saldo_pendiente, fecha_limite, estado FROM creditos WHERE credito_id = ? FOR UPDATE");
        $stmtLockCred->execute([$cm['credito_id']]);
        $credLock = $stmtLockCred->fetch(PDO::FETCH_ASSOC);
        if (!$credLock || $credLock['estado'] !== 'Vencido') continue;

        $pct               = floatval($cm['porcentaje_mora']);
        $saldoActual       = round(floatval($credLock['saldo_pendiente']), 2);
        $fechaLimiteActual = $credLock['fecha_limite'];
        $ultimaMora        = 0.0;

        while (strtotime($fechaLimiteActual) < strtotime(date('Y-m-d'))) {
            $moraAmt           = round($saldoActual * $pct / 100, 2);
            $saldoBase         = $saldoActual;
            $saldoActual       = round($saldoActual + $moraAmt, 2);
            // Se registra con la fecha real en que vencio ese plazo (no "hoy"), para que
            // el historial no muestre la misma fecha repetida al ponerse al dia de golpe.
            $fechaEstaMora     = $fechaLimiteActual;
            $fechaLimiteActual = siguienteVencimientoMora($fechaLimiteActual);
            $ultimaMora        = $moraAmt;
            $pdo->prepare("INSERT INTO movimientos_mora (credito_id, monto, saldo_base, porcentaje, created_at) VALUES (?,?,?,?,?)")
                ->execute([$cm['credito_id'], $moraAmt, $saldoBase, $pct, $fechaEstaMora]);
        }
        if ($ultimaMora > 0) {
            $pdo->prepare("UPDATE creditos SET mora_acumulada = ?, saldo_pendiente = ?, fecha_limite = ? WHERE credito_id = ?")
                ->execute([$ultimaMora, $saldoActual, $fechaLimiteActual, $cm['credito_id']]);
        }
    }
    $pdo->commit();
} catch (\PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[Ferreteria/abonos] Error al aplicar mora: ' . $e->getMessage());
}

// Caja abierta del usuario actual EN LA SUCURSAL ELEGIDA — si no hay, redirigir a abrirCaja
$stmtCajaCheck = $pdo->prepare("SELECT caja_id FROM cajas WHERE usuario_id = ? AND sucursal_id = ? AND estado = 'Abierta' LIMIT 1");
$stmtCajaCheck->execute([$_SESSION['usuario_id'], $sucursalVista]);
$cajaAbiertaId = $stmtCajaCheck->fetchColumn() ?: null;
if (!$cajaAbiertaId) {
    recordarModuloSinCaja(); header('Location: cajero_abrirCaja.php?msg=sinCaja');
    exit();
}

// AJAX: historial de pagos de un cliente (todos sus créditos)
if (isset($_GET['get_abonos_cliente'])) {
    header('Content-Type: application/json');
    $cliente_id = intval($_GET['get_abonos_cliente']);
    if ($cliente_id <= 0) { echo json_encode([]); exit(); }
    $stmt = $pdo->prepare("
        SELECT a.abono_id, a.folio AS folio_pago, DATE_FORMAT(a.created_at, '%Y%m') AS periodo_pago, a.monto, a.comision_terminal, a.metodo_pago, a.notas, a.created_at,
               " . abonoSqlColsHistorial($pdo, intval($sucursalVista)) . ",
               u.nombre_completo AS cajero,
               COALESCE(v.folio, CONCAT('Crédito #', cr.credito_id)) AS folio
        FROM abonos a
        JOIN creditos cr ON a.credito_id = cr.credito_id
        JOIN usuarios u  ON a.usuario_id = u.usuario_id
        LEFT JOIN ventas v ON cr.venta_id = v.venta_id
        WHERE cr.cliente_id = ?
        ORDER BY a.created_at DESC
        LIMIT 60
    ");
    $stmt->execute([$cliente_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

// [FEATURE-TICKET-ABONO] (espejo de cajeroInventario/creditos.php) AJAX: comprobante de un
// pago ya registrado, agrupado por folio (un pago puede tocar varios creditos por FIFO).
if (isset($_GET['ticket_abono'])) {
    header('Content-Type: application/json');
    try {
        $folioPago = trim(is_scalar($_GET['ticket_abono'] ?? null) ? (string)$_GET['ticket_abono'] : '');
        if ($folioPago === '') { echo json_encode(null); exit(); }
        // [FIX-TICKET-ABONO-PERIODO] El folio de un pago se reinicia cada mes (0001, 0002...), asi que el MISMO folio
        // existe en varios meses (ej. el 0018 de octubre y el 0018 de noviembre). Antes se buscaba solo por folio:
        // el comprobante mezclaba pagos de clientes y meses distintos (cliente, fecha y cajero del pago MAS VIEJO y
        // el total de ambos). Ahora la clave es folio + periodo (AAAAMM). Sin periodo valido se usa el mes actual,
        // que es el del comprobante que se imprime justo despues de registrar un pago.
        $periodoPago = is_scalar($_GET['periodo'] ?? null) ? trim((string)$_GET['periodo']) : '';
        if (!preg_match('/^\d{6}$/', $periodoPago)) $periodoPago = date('Ym');
        // Filtro de sucursal via caja: un admin viendo la sucursal X no puede pedir el
        // comprobante de un pago registrado en otra sucursal.
        $stmtTA = $pdo->prepare("
            SELECT a.abono_id, a.monto, a.comision_terminal, a.metodo_pago, a.notas,
                   a.monto_efectivo, a.monto_terminal, a.referencia_transferencia, " . abonoSqlSaldoDespues($pdo) . ",
                   a.monto_recibido, a.folio_terminal, " . abonoSqlColCancelado($pdo) . ",
                   a.created_at, u.nombre_completo AS cajero, cl.nombre_completo AS cliente,
                   cl.cliente_id,
                   COALESCE(v.folio, CONCAT('Crédito #', cr.credito_id)) AS folio_venta
            FROM abonos a
            JOIN creditos cr ON a.credito_id = cr.credito_id
            JOIN clientes cl ON cr.cliente_id = cl.cliente_id
            JOIN usuarios u  ON a.usuario_id = u.usuario_id
            LEFT JOIN ventas v ON cr.venta_id = v.venta_id
            JOIN cajas ca ON a.caja_id = ca.caja_id AND ca.sucursal_id = ?
            WHERE a.folio = ? AND DATE_FORMAT(a.created_at, '%Y%m') = ?
            ORDER BY a.abono_id ASC
        ");
        $stmtTA->execute([$sucursalVista, $folioPago, $periodoPago]);
        $filasTA = $stmtTA->fetchAll(PDO::FETCH_ASSOC);
        if (!$filasTA) { echo json_encode(null); exit(); }

        $primeraTA = $filasTA[0];
        $montoTotalTA = round(array_sum(array_column($filasTA, 'monto')), 2);
        // monto_recibido se guarda igual en cada fila del mismo folio (es el total entregado
        // por el pago completo, no por credito) -- basta con leerlo de la primera fila.
        $recibidoTA = $primeraTA['monto_recibido'] !== null ? floatval($primeraTA['monto_recibido']) : null;
        // [FEATURE-TICKET-ABONO-SALDO-TOTAL 2026-09-20] (portado de cajeroInventario/creditos.php)
        $stmtSaldoTotalTA = $pdo->prepare("SELECT COALESCE(SUM(saldo_pendiente), 0) FROM creditos WHERE cliente_id = ? AND estado IN ('Activo','Vencido')");
        $stmtSaldoTotalTA->execute([$primeraTA['cliente_id']]);
        $saldoTotalPendienteTA = round(floatval($stmtSaldoTotalTA->fetchColumn()), 2);
        echo json_encode([
            'folio'                    => $folioPago,
            // [FEATURE-CANCELAR-ABONO] el comprobante de un pago cancelado se imprime marcado como CANCELADO
            'cancelado'                => count(array_filter(array_column($filasTA, 'cancelado_en'))) > 0,
            'fecha_formateada'         => date('d/m/Y H:i', strtotime($primeraTA['created_at'])),
            'cajero'                   => $primeraTA['cajero'],
            'cliente'                  => $primeraTA['cliente'],
            'metodo_pago'              => $primeraTA['metodo_pago'],
            'monto'                    => $montoTotalTA,
            'comision_terminal'        => round(array_sum(array_column($filasTA, 'comision_terminal')), 2),
            'monto_efectivo'           => floatval($primeraTA['monto_efectivo']),
            'monto_terminal'           => floatval($primeraTA['monto_terminal']),
            'referencia_transferencia' => $primeraTA['referencia_transferencia'],
            'folio_terminal'           => $primeraTA['folio_terminal'],
            'monto_recibido'           => $recibidoTA,
            'cambio'                   => $recibidoTA !== null ? round($recibidoTA - $montoTotalTA, 2) : 0,
            'notas'                    => $primeraTA['notas'],
            'saldo_total_pendiente'    => $saldoTotalPendienteTA,
            'detalle'                  => array_map(fn($f) => [
                'folio_venta'    => $f['folio_venta'],
                'monto'          => floatval($f['monto']),
                'saldo_despues'  => $f['saldo_despues'] !== null ? floatval($f['saldo_despues']) : null,
            ], $filasTA),
        ]);
    } catch (\Throwable $e) {
        error_log('[Ferreteria/abonos] Error ticket_abono: ' . $e->getMessage());
        echo json_encode(['error' => 'Error al cargar el comprobante.']);
    }
    exit();
}

// AJAX: registrar pago (distribuye automáticamente a créditos del más antiguo al más reciente)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'registrar_abono') {
    header('Content-Type: application/json');
    // [FIX-CSRF-AJAX-CREDITOS] Este formulario SIEMPRE se envia por fetch() (submitAbono()
    // hace e.preventDefault(), nunca navega). requerirCSRF() hace un redirect Location: en
    // vez de responder JSON -- el fetch().then(r=>r.json()) del cliente truena al intentar
    // parsear el 302 como JSON y cae en el .catch() generico ("Error de conexion"), sin
    // decirle al cajero que su token expiro y debe recargar. Mismo patron ya corregido en
    // cajero_nuevaVenta.php (FIX-A1): usar verificarCSRF() y responder JSON directamente.
    if (!verificarCSRF($_POST['_token'] ?? '')) {
        echo json_encode(['ok' => false, 'error' => 'Token de seguridad inválido. Recarga la página e intenta de nuevo.']);
        exit();
    }
    responderSiAbonoRepetido($pdo); // [FIX-VENTA-REPETIDA] reintento de un pago que si se habia guardado
    try {
        // Caja abierta obligatoria, en la sucursal que se esta viendo/operando
        if ($sucursalVista === 0) throw new Exception('Selecciona una sucursal específica para registrar un pago.');
        $stmtCajaAb = $pdo->prepare("SELECT caja_id FROM cajas WHERE usuario_id = ? AND sucursal_id = ? AND estado = 'Abierta' LIMIT 1");
        $stmtCajaAb->execute([$_SESSION['usuario_id'], $sucursalVista]);
        $cajaIdAb = $stmtCajaAb->fetchColumn();
        if (!$cajaIdAb) throw new Exception('No hay caja abierta. Abre la caja antes de registrar un pago.');

        // [FIX-TIPO-ARRAY-ID] (mismo patron ya corregido en admin/gastos*.php) un campo
        // mandado como array truena trim()/htmlspecialchars() o se coacciona en silencio.
        $cliente_id = intval(is_scalar($_POST['cliente_id'] ?? null) ? $_POST['cliente_id'] : 0);
        $monto      = floatval(is_scalar($_POST['monto'] ?? null) ? $_POST['monto'] : 0);
        $metodo     = is_scalar($_POST['metodo_pago'] ?? null) ? $_POST['metodo_pago'] : '';
        $notas      = trim(is_scalar($_POST['notas'] ?? null) ? (string)$_POST['notas'] : '');
        $referencia = trim(is_scalar($_POST['referencia'] ?? null) ? (string)$_POST['referencia'] : '');
        // [FEATURE-FOLIO-TERMINAL] Folio del voucher de la terminal (evidencia del cargo),
        // obligatorio en Terminal y en la parte de terminal de Mixto.
        $folio_terminal = in_array($metodo, ['Terminal', 'Mixto'], true)
            ? trim(is_scalar($_POST['folio_terminal'] ?? null) ? (string)$_POST['folio_terminal'] : '') : '';
        $monto_ef   = floatval(is_scalar($_POST['monto_efectivo'] ?? null) ? $_POST['monto_efectivo'] : 0);
        $monto_term = floatval(is_scalar($_POST['monto_terminal'] ?? null) ? $_POST['monto_terminal'] : 0);
        $monto_recibido = floatval(is_scalar($_POST['monto_recibido'] ?? null) ? $_POST['monto_recibido'] : 0);

        if ($monto <= 0) throw new Exception('El monto debe ser mayor a 0.');
        if (!in_array($metodo, ['Efectivo','Terminal','Transferencia','Mixto'])) throw new Exception('Selecciona el método de pago.');
        if ($metodo === 'Transferencia' && $referencia === '') throw new Exception('Ingresa la referencia de la transferencia.');
        if (in_array($metodo, ['Terminal', 'Mixto'], true) && $folio_terminal === '') throw new Exception('Ingresa el número de folio de la terminal.');
        if (mb_strlen($folio_terminal) > 100) throw new Exception('El folio de la terminal no puede tener más de 100 caracteres.');
        // [FEATURE-TICKET-ABONO-CAMBIO 2026-09-12] Igual que "Cantidad recibida" en
        // nuevaVenta.php: la pantalla ya exige recibido >= monto antes de habilitar el boton,
        // pero eso solo era del lado del cliente -- se revalida aqui para que el comprobante
        // (Recibido/Cambio) no pueda mentir con un valor manipulado desde DevTools.
        if ($metodo === 'Efectivo') {
            if ($monto_recibido < $monto - 0.005) {
                throw new Exception('La cantidad recibida debe cubrir el monto del abono.');
            }
            $monto_recibido = round($monto_recibido, 2);
        } else {
            $monto_recibido = 0.0;
        }
        // [FIX] Igual que en nuevaVenta.php: monto_efectivo/monto_terminal llegaban del
        // navegador sin verificarse contra $monto. Si no cuadraban (error de captura o un
        // valor viejo que quedo en el formulario), el Ingreso registrado en movimientos_caja
        // no coincidia con el efectivo real que entro y el corte de caja marcaba una
        // diferencia que no existia. Ahora el servidor recalcula monto_terminal a partir
        // de monto_efectivo (ya validado) en vez de confiar en el valor recibido.
        if ($metodo === 'Mixto') {
            if ($monto_ef <= 0.005) throw new Exception('Ingresa el monto en efectivo para el pago mixto.');
            if ($monto_ef >= $monto - 0.005) throw new Exception('El efectivo cubre el pago completo. Usa el método Efectivo en lugar de Mixto.');
            $monto_ef = round($monto_ef, 2);
        }

        $stmtCl = $pdo->prepare("SELECT nombre_completo FROM clientes WHERE cliente_id = ?");
        $stmtCl->execute([$cliente_id]);
        $clienteNombre = $stmtCl->fetchColumn();
        if (!$clienteNombre) throw new Exception('Cliente no encontrado.');

        // [FEATURE-TICKET-ABONO] (espejo de cajeroInventario/creditos.php) Folio del
        // comprobante de pago -- todas las filas de "abonos" que este pago genere (si toca
        // varios creditos por FIFO) comparten este mismo folio.
        $mesFolioAb      = date('m');
        $anioFolioAb     = date('Y');
        $folioLockAb     = 'folio_abonos_' . $anioFolioAb . '_' . $mesFolioAb;
        $lockAbAdquirido = $pdo->query("SELECT GET_LOCK(" . $pdo->quote($folioLockAb) . ", 10)")->fetchColumn();
        if (!$lockAbAdquirido) throw new Exception('El sistema está procesando otro pago. Intenta de nuevo en unos segundos.');

        // [FIX-A5] Bloquear las filas de creditos del cliente dentro de la transaccion para
        // evitar que dos abonos simultaneos lean el mismo saldo_pendiente y uno sobrescriba
        // al otro (perdida de actualizacion). Se adelanta el beginTransaction() a antes de
        // esta lectura; lo que sigue (validacion de monto, calculo de comision) no toca la
        // base de datos, asi que no le afecta quedar dentro de la transaccion.
        $pdo->beginTransaction();
        if (!cajaSigueAbierta($pdo, $cajaIdAb)) throw new Exception(CAJA_YA_CERRADA);

        $stmtFolioAb = $pdo->prepare("
            SELECT COALESCE(MAX(CAST(folio AS UNSIGNED)), 0) + 1
            FROM abonos
            WHERE folio IS NOT NULL
              AND MONTH(created_at) = ? AND YEAR(created_at) = ?
        ");
        $stmtFolioAb->execute([$mesFolioAb, $anioFolioAb]);
        $folioAbono = str_pad(intval($stmtFolioAb->fetchColumn()), 4, '0', STR_PAD_LEFT);

        // Créditos del cliente, del más antiguo al más reciente (globales — el cliente paga en cualquier sucursal)
        $stmtCrs = $pdo->prepare("
            SELECT credito_id, saldo_pendiente, estado
            FROM creditos
            WHERE cliente_id = ? AND estado IN ('Activo', 'Vencido')
            ORDER BY created_at ASC
            FOR UPDATE
        ");
        $stmtCrs->execute([$cliente_id]);
        $creditsRows = $stmtCrs->fetchAll(PDO::FETCH_ASSOC);

        $totalPendiente = array_sum(array_column($creditsRows, 'saldo_pendiente'));
        if ($monto > $totalPendiente + 0.001) {
            throw new Exception('El monto excede el total pendiente ($'.number_format($totalPendiente,2).').');
        }

        // Calcular comisión según método
        $comisionTotal = 0;
        if ($metodo === 'Terminal' && $comisionPct > 0) {
            $comisionTotal = round($monto * $comisionPct / 100, 2);
        }
        if ($metodo === 'Mixto') {
            // monto_terminal se recalcula server-side: base restante (ya validada > 0) + comisión.
            // Reemplaza el valor recibido del navegador para que coincida exactamente con
            // lo que se registrara en movimientos_caja.
            $baseTerminal  = round($monto - $monto_ef, 2);
            $comisionTotal = $comisionPct > 0 ? round($baseTerminal * $comisionPct / 100, 2) : 0.0;
            $monto_term    = round($baseTerminal + $comisionTotal, 2);
        }
        if ($metodo === 'Transferencia' && $referencia !== '') {
            $notas = 'Ref: ' . $referencia . ($notas !== '' ? ' — ' . $notas : '');
        }
        if ($folio_terminal !== '') {
            $notas = 'Folio terminal: ' . $folio_terminal . ($notas !== '' ? ' — ' . $notas : '');
        }

        // Aplicar FIFO: liquidar créditos del más antiguo al más reciente
        // [FIX-MORA-QUINCENAL] Un abono parcial ya NO regresa el crédito a "Activo" ni le
        // toca fecha_limite — el crédito fiado sigue viéndose "Vencido" (si ya lo estaba)
        // hasta liquidarse por completo. La fecha_limite es ahora exclusivamente el reloj de
        // la mora quincenal (ver bloque de arriba), independiente de los abonos.
        // [FIX-MORA-BADGE-ABONO] mora_acumulada SI se limpia con cada abono (a diferencia de
        // fecha_limite): es solo un campo de despliegue ("la ultima mora que se cobro"), no un
        // saldo aparte — el saldo real ya vive completo en saldo_pendiente. Sin este reset, el
        // badge "Mora actual: +$X" en el modal se quedaba mostrando la mora vieja despues de
        // pagar, aunque el saldo ya bajara correctamente, dando la impresion de que el abono no
        // toco nada de la mora. El historial completo de mora (tabla movimientos_mora, ver abajo)
        // no se toca -- sigue intacto para consulta.
        $restante        = $monto;
        // [FIX-COMISION-REDONDEO] (espejo de cajeroInventario/creditos.php): round() por
        // separado en cada credito perdia centavos frente al comisionTotal realmente cobrado
        // (movimientos_caja). Se acumula lo ya asignado y al ULTIMO credito de este abono se le
        // da el resto exacto en vez de su propio round().
        $comisionAsignada = 0.0;
        foreach ($creditsRows as $cr) {
            if ($restante <= 0.001) break;
            $pagoEste    = min($restante, floatval($cr['saldo_pendiente']));
            $nuevoSaldo  = max(0, floatval($cr['saldo_pendiente']) - $pagoEste);
            $seLiquida   = $nuevoSaldo <= 0.001;
            $esUltimoPago = ($restante - $pagoEste) <= 0.001;
            if ($monto <= 0 || $comisionTotal <= 0) {
                $comisionEste = 0;
            } elseif ($esUltimoPago) {
                $comisionEste = round($comisionTotal - $comisionAsignada, 2);
            } else {
                $comisionEste = round($comisionTotal * $pagoEste / $monto, 2);
            }
            $comisionAsignada += $comisionEste;

            // [FEATURE-TICKET-ABONO] (espejo de cajeroInventario/creditos.php)
            $pdo->prepare("
                INSERT INTO abonos
                    (credito_id, usuario_id, monto, saldo_despues, comision_terminal, metodo_pago, notas,
                     folio, caja_id, sucursal_id, monto_efectivo, monto_terminal, referencia_transferencia, monto_recibido, folio_terminal)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ")->execute([
                $cr['credito_id'], $_SESSION['usuario_id'], $pagoEste, $nuevoSaldo, $comisionEste, $metodo, $notas,
                $folioAbono, $cajaIdAb, $sucursalVista, $monto_ef, $monto_term,
                ($metodo === 'Transferencia' ? $referencia : null),
                ($metodo === 'Efectivo' ? $monto_recibido : null),
                ($folio_terminal !== '' ? $folio_terminal : null),
            ]);
            if ($seLiquida) {
                $pdo->prepare("UPDATE creditos SET saldo_pendiente = 0, estado = 'Liquidado', mora_acumulada = 0 WHERE credito_id = ?")
                    ->execute([$cr['credito_id']]);
            } else {
                $pdo->prepare("UPDATE creditos SET saldo_pendiente = ?, mora_acumulada = 0 WHERE credito_id = ?")
                    ->execute([$nuevoSaldo, $cr['credito_id']]);
            }

            $restante -= $pagoEste;
        }

        // Movimientos de caja — Mixto genera dos entradas (efectivo + terminal)
        $notaBase = 'Pago crédito — ' . $clienteNombre . ($notas !== '' ? ': ' . $notas : '');
        if ($metodo === 'Mixto') {
            if ($monto_ef > 0) {
                $pdo->prepare("INSERT INTO movimientos_caja (caja_id, usuario_id, sucursal_id, tipo, monto, nota) VALUES (?,?,?,'Ingreso',?,?)")
                    ->execute([$cajaIdAb, $_SESSION['usuario_id'], $sucursalVista, $monto_ef, $notaBase . ' [Efectivo]']);
            }
            if ($monto_term > 0) {
                $pdo->prepare("INSERT INTO movimientos_caja (caja_id, usuario_id, sucursal_id, tipo, monto, nota) VALUES (?,?,?,'Ingreso',?,?)")
                    ->execute([$cajaIdAb, $_SESSION['usuario_id'], $sucursalVista, $monto_term, $notaBase . ' [Terminal]']);
            }
        } else {
            // Terminal: registrar lo que el cliente paga (monto + comisión)
            $montoMov  = ($metodo === 'Terminal') ? $monto + $comisionTotal : $monto;
            $pdo->prepare("INSERT INTO movimientos_caja (caja_id, usuario_id, sucursal_id, tipo, monto, nota) VALUES (?,?,?,'Ingreso',?,?)")
                ->execute([$cajaIdAb, $_SESSION['usuario_id'], $sucursalVista, $montoMov, $notaBase . ' [' . $metodo . ']']);
        }

        $pdo->commit();
        if ($lockAbAdquirido) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($folioLockAb) . ")");
        recordarAbonoUnico($cliente_id, $metodo, $folioAbono, $anioFolioAb . $mesFolioAb);
        echo json_encode(['ok' => true, 'folio' => $folioAbono, 'periodo' => $anioFolioAb . $mesFolioAb]);
    } catch (\PDOException $e) {
        // [AUTOFIX] BUG-08: Errores PDO (técnicos) no se exponen al cliente
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($lockAbAdquirido)) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($folioLockAb) . ")");
        error_log('[Ferreteria/creditos] Error PDO abono: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'Error al registrar el pago. Intenta de nuevo.']);
    } catch (Exception $e) {
        // Excepciones de validación lanzadas manualmente — el mensaje es seguro
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!empty($lockAbAdquirido)) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($folioLockAb) . ")");
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit();
}

// [MORA-POR-MORA] Moras de un credito con su marca de cancelada. Una mora esta cancelada si hay una fila
// en mora_cancelaciones con su mora_id. Las cancelaciones anteriores a esta funcion (mora_id NULL)
// perdonaron siempre la mora mas reciente de ese momento: se empatan con la mora mas reciente de
// mismo monto que aun no este marcada, para que nunca se pueda perdonar la misma mora dos veces.
function moraEstadoCredito(PDO $pdo, int $creditoId, bool $bloquear = false): array {
    $st = $pdo->prepare("SELECT mora_id, monto, saldo_base, porcentaje, created_at FROM movimientos_mora WHERE credito_id = ? ORDER BY mora_id ASC" . ($bloquear ? " FOR UPDATE" : ""));
    $st->execute([$creditoId]);
    $moras = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($moras as &$m) $m['cancelada'] = false;
    unset($m);
    $sc = $pdo->prepare("SELECT mora_id, monto FROM mora_cancelaciones WHERE credito_id = ? ORDER BY cancelacion_id ASC");
    $sc->execute([$creditoId]);
    $canc = $sc->fetchAll(PDO::FETCH_ASSOC);
    foreach ($canc as $c) {
        if ($c['mora_id'] === null) continue;
        foreach ($moras as &$m) { if ((int)$m['mora_id'] === (int)$c['mora_id']) { $m['cancelada'] = true; break; } }
        unset($m);
    }
    foreach ($canc as $c) {
        if ($c['mora_id'] !== null) continue;
        for ($k = count($moras) - 1; $k >= 0; $k--) {
            if (!$moras[$k]['cancelada'] && abs(floatval($moras[$k]['monto']) - floatval($c['monto'])) < 0.005) { $moras[$k]['cancelada'] = true; break; }
        }
    }
    return $moras;
}

// [MORA-POR-MORA] AJAX: cancelar las moras que el Administrador elija de un credito (una, varias o todas).
// Descuenta del saldo solo el monto de las moras elegidas (nunca mas que el saldo que queda), guarda una
// fila por mora en mora_cancelaciones con el motivo (obligatorio) y quien la cancelo. No cambia el estado
// "Vencido" del credito (solo pasa a Liquidado si el saldo llega a cero).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancelar_moras') {
    header('Content-Type: application/json');
    requerirCSRF($_POST['_token'] ?? '', 'abonos.php');
    try {
        $cred_id_mora = is_scalar($_POST['credito_id'] ?? null) ? intval($_POST['credito_id']) : 0;
        $motivoCancel = is_scalar($_POST['motivo_cancelacion'] ?? null) ? trim((string)$_POST['motivo_cancelacion']) : '';
        $idsPedidos   = $_POST['mora_ids'] ?? [];
        if (!$cred_id_mora) throw new Exception('Crédito no válido.');
        if ($motivoCancel === '') throw new Exception('El motivo es obligatorio para cancelar la mora.');
        if (mb_strlen($motivoCancel) > 200) throw new Exception('El motivo no puede pasar de 200 caracteres.');
        if (textoConEmoji($motivoCancel)) throw new Exception('El motivo no puede llevar emojis.');
        if (!is_array($idsPedidos) || !$idsPedidos) throw new Exception('Selecciona al menos una mora.');
        $ids = [];
        foreach ($idsPedidos as $idp) {
            if (!is_scalar($idp) || !ctype_digit((string)$idp) || intval($idp) <= 0) throw new Exception('Selección de moras no válida.');
            $ids[intval($idp)] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        if (count($ids) > 500) throw new Exception('Selección de moras no válida.');

        $pdo->beginTransaction();
        $stmtLockMora = $pdo->prepare("SELECT saldo_pendiente, mora_acumulada, estado FROM creditos WHERE credito_id = ? FOR UPDATE");
        $stmtLockMora->execute([$cred_id_mora]);
        $credLockMora = $stmtLockMora->fetch(PDO::FETCH_ASSOC);
        if (!$credLockMora) throw new Exception('Crédito no encontrado.');
        if (!in_array($credLockMora['estado'], ['Activo', 'Vencido'], true)) throw new Exception('Este crédito ya está liquidado.');

        $moras = moraEstadoCredito($pdo, $cred_id_mora, true);
        $porId = [];
        foreach ($moras as $m) $porId[(int)$m['mora_id']] = $m;
        foreach ($ids as $id) {
            if (!isset($porId[$id])) throw new Exception('Una de las moras elegidas no pertenece a este crédito.');
            if ($porId[$id]['cancelada']) throw new Exception('Una de las moras elegidas ya estaba cancelada. Actualiza la ventana e intenta de nuevo.');
        }

        $saldo      = round(floatval($credLockMora['saldo_pendiente']), 2);
        $restante   = $saldo;
        $descontado = 0.0;
        $insMC = $pdo->prepare("INSERT INTO mora_cancelaciones (credito_id, mora_id, usuario_id, monto, motivo) VALUES (?,?,?,?,?)");
        foreach ($ids as $id) {
            $ded = min(round(floatval($porId[$id]['monto']), 2), $restante);
            // [FIX-MORA-PERDONADA-SIN-SALDO 2026-12-24] Aunque ya no quede saldo que descontar, la mora elegida queda anotada como
            // perdonada (con $0): si despues se cancela un pago de este credito, no se le vuelve a cobrar.
            $insMC->execute([$cred_id_mora, $id, $_SESSION['usuario_id'], $ded, $motivoCancel]);
            $restante   = round($restante - $ded, 2);
            $descontado = round($descontado + $ded, 2);
        }
        if ($descontado <= 0) throw new Exception('El crédito ya no tiene saldo del cual descontar la mora.');

        $ultimaMoraId   = (int)end($moras)['mora_id'];
        $moraAcumNueva  = in_array($ultimaMoraId, $ids, true) ? 0 : floatval($credLockMora['mora_acumulada']);
        $nuevoEstadoMora = $restante <= 0.001 ? 'Liquidado' : $credLockMora['estado'];
        $pdo->prepare("UPDATE creditos SET saldo_pendiente = ?, mora_acumulada = ?, estado = ? WHERE credito_id = ?")
            ->execute([$restante, $moraAcumNueva, $nuevoEstadoMora, $cred_id_mora]);

        $pdo->commit();
        echo json_encode(['ok' => true, 'descontado' => $descontado]);
    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[Ferreteria/abonos] Error PDO cancelar moras: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'No se pudo cancelar la mora. Intenta de nuevo.']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit();
}

// [FEATURE-CANCELAR-ABONO] Cancelar un pago dentro de sus primeras 24 horas (pagos recientes, resumen del pago y
// la cancelacion). Toda la logica esta en includes/abonos_cancelacion.php, compartida por las 4 pantallas de pagos.
manejarCancelacionAbonos($pdo, intval($sucursalVista), $cajaAbiertaId, 'abonos');

// AJAX: créditos activos de un cliente
if (isset($_GET['get_creditos_cliente'])) {
    header('Content-Type: application/json');
    if (intval($_GET['get_creditos_cliente']) <= 0) { echo json_encode([]); exit(); }
    try {
        $cliente_id = intval($_GET['get_creditos_cliente']);
        $stmt = $pdo->prepare("
            SELECT cr.credito_id, cr.monto_total, cr.saldo_pendiente, cr.mora_acumulada, cr.estado,
                   cr.created_at, cr.fecha_limite,
                   (SELECT COALESCE(SUM(a.monto), 0) FROM abonos a WHERE a.credito_id = cr.credito_id" . abonoSqlVigente($pdo) . ") AS total_abonado,
                   v.folio, v.total AS total_venta, v.created_at AS fecha_venta,
                   GROUP_CONCAT(
                       CASE
                           WHEN (vp.cantidad - COALESCE(dev.cantidad_devuelta, 0)) > 0.0009
                           THEN CONCAT(
                               p.nombre_producto, '||',
                               (vp.cantidad - COALESCE(dev.cantidad_devuelta, 0)), '||',
                               vp.precio_unitario
                           )
                           ELSE NULL
                       END
                       ORDER BY p.nombre_producto SEPARATOR ';;'
                   ) AS prods_raw
            FROM creditos cr
            LEFT JOIN ventas v ON cr.venta_id = v.venta_id
            LEFT JOIN venta_productos vp ON cr.venta_id = vp.venta_id
            LEFT JOIN productos p ON vp.producto_id = p.producto_id
            LEFT JOIN (
                SELECT mi.producto_id, mi.paquete_id, d.venta_id, SUM(mi.cantidad) AS cantidad_devuelta
                FROM movimientos_inventario mi
                JOIN devoluciones d ON mi.devolucion_id = d.devolucion_id
                WHERE mi.tipo = 'Entrada' AND d.cancelada_en IS NULL
                GROUP BY mi.producto_id, mi.paquete_id, d.venta_id
            ) dev ON dev.producto_id = vp.producto_id AND dev.paquete_id <=> vp.paquete_id AND dev.venta_id = vp.venta_id
            WHERE cr.cliente_id = ? AND cr.estado IN ('Activo', 'Vencido')
            GROUP BY cr.credito_id
            ORDER BY cr.created_at ASC
        ");
        $stmt->execute([$cliente_id]);
        $creditos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($creditos as &$cr) {
            $cr['productos'] = [];
            if (!empty($cr['prods_raw'])) {
                foreach (explode(';;', $cr['prods_raw']) as $prod) {
                    $parts = explode('||', $prod, 3);
                    if (count($parts) === 3) {
                        $cr['productos'][] = [
                            'nombre'   => $parts[0],
                            'cantidad' => floatval($parts[1]),
                            'precio'   => floatval($parts[2]),
                        ];
                    }
                }
            }
            unset($cr['prods_raw']);
            $cr['historial_mora'] = moraEstadoCredito($pdo, (int)$cr['credito_id']);

            // [REWRITE-ABONOS] Historial de moras canceladas por un administrador (auditoria).
            $stmtMC = $pdo->prepare("
                SELECT mc.monto, mc.motivo, mc.created_at, u.nombre_completo AS admin_nombre
                FROM mora_cancelaciones mc
                JOIN usuarios u ON mc.usuario_id = u.usuario_id
                WHERE mc.credito_id = ?
                ORDER BY mc.created_at ASC
            ");
            $stmtMC->execute([$cr['credito_id']]);
            $cr['mora_cancelada'] = $stmtMC->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($creditos);
    } catch (\Throwable $e) {
        error_log('[Ferreteria/abonos] Error get_creditos: ' . $e->getMessage());
        echo json_encode(['error' => 'Error al obtener los créditos. Intenta de nuevo.']);
    }
    exit();
}

// Clientes con deuda activa (globales — un cliente puede tener créditos en varias sucursales)
$stmt = $pdo->prepare("
    SELECT c.cliente_id, c.nombre_completo, c.telefono, c.activo,
           COUNT(cr.credito_id)                                      AS num_creditos,
           SUM(cr.saldo_pendiente)                                   AS total_pendiente,
           MIN(cr.created_at)                                        AS primer_credito,
           MAX(CASE WHEN cr.estado = 'Vencido' THEN 1 ELSE 0 END)   AS tiene_vencido,
           MIN(cr.fecha_limite)                                      AS proxima_fecha
    FROM creditos cr
    JOIN clientes c ON cr.cliente_id = c.cliente_id
    WHERE cr.estado IN ('Activo', 'Vencido')
    GROUP BY c.cliente_id
    ORDER BY tiene_vencido DESC, total_pendiente DESC
");
$stmt->execute();
$clientesDeudaTodos     = $stmt->fetchAll(PDO::FETCH_ASSOC);
$clientesDeuda          = array_values(array_filter($clientesDeudaTodos, fn($cl) => $cl['activo']));
$clientesDeudaInactivos = array_values(array_filter($clientesDeudaTodos, fn($cl) => !$cl['activo']));

// Estadísticas globales de créditos (todas las sucursales)
$totales = $pdo->query("
    SELECT
        COUNT(DISTINCT cr.cliente_id)                           AS clientes_con_deuda,
        COALESCE(SUM(cr.saldo_pendiente), 0)                    AS total_pendiente,
        COUNT(CASE WHEN cr.estado = 'Vencido' THEN 1 END)       AS creditos_vencidos,
        COUNT(cr.credito_id)                                    AS total_creditos
    FROM creditos cr
    WHERE cr.estado IN ('Activo', 'Vencido')
")->fetch(PDO::FETCH_ASSOC);

// [REWRITE-ABONOS] Deep-link: admin/creditos.php sigue enlazando "Ver abonos" como
// abonos.php?ver=<credito_id> — se resuelve a que cliente pertenece ese credito para abrir
// su modal automaticamente al cargar la pagina, igual que si lo hubieras buscado a mano.
$deepLinkCliente = null;
$verCreditoId = intval($_GET['ver'] ?? 0);
if ($verCreditoId) {
    $stmtDl = $pdo->prepare("SELECT cr.cliente_id, c.nombre_completo FROM creditos cr JOIN clientes c ON cr.cliente_id = c.cliente_id WHERE cr.credito_id = ?");
    $stmtDl->execute([$verCreditoId]);
    $deepLinkCliente = $stmtDl->fetch(PDO::FETCH_ASSOC);
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Abonos — Ferretería Aldrete</title>
<link rel="stylesheet" href="../includes/ticket_impresion.css" media="print">
</head>
<body>
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: Arial, sans-serif; display: flex; height: 100vh; overflow: hidden; }
    .sidebar { width: 220px; background: white; border-right: 1px solid #e8e8e8; display: flex; flex-direction: column; transition: width 0.3s; flex-shrink: 0; overflow: hidden; }
    .sidebar.collapsed { width: 0; }
    .sidebar-header { padding: 18px 16px; border-bottom: 1px solid #f0f0f0; }
    .sidebar-header h3 { font-size: 14px; font-weight: 700; color: #14ace7; margin: 0; }
    .sidebar-header p { font-size: 11px; color: #999; margin: 4px 0 0; }
    .sidebar-menu { flex: 1; padding: 8px 0; overflow-y: auto; }
    .menu-item { display: block; padding: 10px 16px; font-size: 13px; color: #555; cursor: pointer; border-left: 3px solid transparent; text-decoration: none; transition: all 0.15s; white-space: nowrap; }
    .menu-item:hover { background: #eef8ff; color: #14ace7; }
    .menu-item.active { background: #eef8ff; border-left-color: #14ace7; color: #14ace7; font-weight: 600; }
    .divider { height: 1px; background: #f0f0f0; margin: 6px 8px; }
    .menu-label { padding: 8px 16px 4px; font-size: 10px; font-weight: 700; color: #14ace7; text-transform: uppercase; letter-spacing: 0.5px; }
    .sidebar-footer { padding: 12px 16px; border-top: 1px solid #f0f0f0; font-size: 11px; color: #bbb; white-space: nowrap; }
    .main { flex: 1; display: flex; flex-direction: column; overflow: hidden; background: #f7f7f7; }
    .topbar { background: #14ace7; color: white; padding: 0 20px; height: 52px; display: flex; align-items: center; justify-content: space-between; flex-shrink: 0; }
    .topbar-left { display: flex; align-items: center; gap: 12px; }
    .topbar h2 { font-size: 15px; font-weight: 600; }
    .toggle-btn { background: none; border: none; color: white; cursor: pointer; font-size: 20px; padding: 4px 8px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; }
    .toggle-btn:hover { background: rgba(255,255,255,0.2); }
    .topbar-right { display: flex; align-items: center; gap: 14px; font-size: 13px; }
    .logout-btn { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.4); color: white; padding: 5px 14px; border-radius: 5px; cursor: pointer; font-size: 12px; }
    .logout-btn:hover { background: rgba(255,255,255,0.3); }
    .content { flex: 1; padding: 20px; overflow-y: auto; }

    .stats { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 4px; }
    .stat { background: white; border-radius: 8px; padding: 14px 16px; border: 0.5px solid #e8e8e8; border-top: 3px solid #14ace7; }
    .stat p { font-size: 11px; color: #999; margin: 0 0 4px; text-transform: uppercase; letter-spacing: 0.4px; }
    .stat h3 { font-size: 20px; font-weight: 700; color: #222; margin: 0; }

    .tabla-top { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
    .buscar-clientes { flex: 1; padding: 9px 14px; border: 1px solid #ddd; border-radius: 8px; font-size: 13px; background: white; }
    .buscar-clientes:focus { outline: none; border-color: #14ace7; }
    .tabla-wrapper { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; overflow: hidden; }
    .tabla-creditos { width: 100%; border-collapse: collapse; }
    .tabla-creditos thead th { padding: 10px 14px; text-align: left; font-size: 11px; font-weight: 700; color: #999; text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 1px solid #eee; background: #fafafa; white-space: nowrap; }
    .tabla-creditos tbody td { padding: 11px 14px; font-size: 13px; color: #444; border-bottom: 0.5px solid #f5f5f5; vertical-align: middle; }
    .tabla-creditos tbody tr:last-child td { border-bottom: none; }
    .tabla-creditos tbody tr:hover td { background: #f9fbff; }
    .badge-vencido { display: inline-block; background: #fdecea; color: #c0392b; border-radius: 99px; padding: 2px 9px; font-size: 11px; font-weight: 700; }
    .badge-activo-tbl { display: inline-block; background: #e8f5e9; color: #2e7d32; border-radius: 99px; padding: 2px 9px; font-size: 11px; font-weight: 700; }
    .btn-cobrar { background: #14ace7; color: white; border: none; padding: 6px 14px; border-radius: 5px; font-size: 12px; font-weight: 600; cursor: pointer; white-space: nowrap; }
    .btn-cobrar:hover { background: #0d8fc0; }
    .sin-resultados { padding: 48px; text-align: center; color: #aaa; font-size: 14px; }

    .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.4); z-index: 500; align-items: center; justify-content: center; }
    .modal-overlay.visible { display: flex; }
    .modal { background: white; border-radius: 10px; width: 560px; max-width: 95vw; max-height: 85vh; display: flex; flex-direction: column; overflow: hidden; }
    .modal-header { padding: 18px 20px; border-bottom: 1px solid #eee; display: flex; align-items: center; justify-content: space-between; }
    .modal-header h3 { font-size: 16px; font-weight: 700; color: #222; margin: 0; }
    .modal-header .modal-subtitulo { font-size: 12px; color: #888; margin-top: 2px; }
    .modal-close { background: none; border: none; font-size: 22px; color: #aaa; cursor: pointer; line-height: 1; }
    .modal-close:hover { color: #555; }
    .modal-body { flex: 1; overflow-y: auto; padding: 18px 20px; }
    .credito-det { border: 0.5px solid #eee; border-radius: 8px; margin-bottom: 14px; overflow: hidden; }
    .credito-det:last-child { margin-bottom: 0; }
    .credito-det-header { background: #f9f9f9; padding: 10px 14px; border-bottom: 0.5px solid #eee; display: flex; align-items: center; gap: 10px; }
    .credito-det-folio { font-size: 13px; font-weight: 700; color: #333; }
    .credito-det-fecha { font-size: 11px; color: #aaa; flex: 1; }
    .credito-det-saldo { font-size: 14px; font-weight: 700; color: #c0392b; }
    .credito-det-badge { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 10px; font-weight: 700; }
    .badge-activo { background: #e8f5e9; color: #2e7d32; }
    .badge-vencido2 { background: #fdecea; color: #c0392b; }
    .credito-det-prods { padding: 10px 14px; }
    .prod-det-row { display: flex; align-items: center; justify-content: space-between; padding: 4px 0; border-bottom: 0.5px solid #f5f5f5; font-size: 13px; color: #444; }
    .prod-det-row:last-child { border-bottom: none; }
    .prod-det-nombre { flex: 1; color: #333; }
    .prod-det-cant { color: #888; font-size: 12px; margin: 0 10px; white-space: nowrap; }
    .prod-det-precio { font-weight: 600; color: #14ace7; white-space: nowrap; }
    .credito-det-footer { padding: 8px 14px; border-top: 0.5px solid #eee; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 6px 14px; }
    .btn-abonar-modal { background: #2e7d32; color: white; border: none; padding: 6px 14px; border-radius: 5px; font-size: 12px; font-weight: 600; cursor: pointer; }
    .btn-abonar-modal:hover { background: #1b5e20; }
    .btn-cancelar-mora { background: none; color: #e67e22; border: 1px solid #f5c99a; padding: 3px 10px; border-radius: 5px; font-size: 11px; font-weight: 600; cursor: pointer; }
    .btn-cancelar-mora:hover { background: #fff3e0; }
    .modal-sin-creditos { text-align: center; color: #aaa; padding: 32px; font-size: 13px; }
    .det-cargando { text-align: center; color: #aaa; padding: 40px; font-size: 13px; }

    .modal-ab-overlay { z-index: 600; }
    .modal-ab { background: white; border-radius: 10px; width: 580px; max-width: 95vw; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; }
    .ab-info { background: #f0f9e8; border: 1px solid #c8e6c9; border-radius: 8px; padding: 12px 16px; margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .ab-info-cliente { font-size: 14px; font-weight: 700; color: #222; }
    .ab-saldo-lbl { font-size: 11px; color: #666; text-align: right; }
    .ab-saldo-val { font-size: 18px; font-weight: 700; color: #c0392b; white-space: nowrap; }
    .ab-msg-ok { background: #e8f5e9; color: #2e7d32; border-left: 3px solid #2e7d32; padding: 10px 14px; border-radius: 6px; font-size: 13px; margin-bottom: 12px; display: none; }
    .ab-msg-err { background: #fdecea; color: #c0392b; border-left: 3px solid #c0392b; padding: 10px 14px; border-radius: 6px; font-size: 13px; margin-bottom: 12px; display: none; }
    .ab-fg { margin-bottom: 12px; }
    .ab-fg label { display: block; font-size: 12px; color: #555; margin-bottom: 5px; font-weight: 600; }
    .ab-fg input, .ab-fg select { width: 100%; padding: 9px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; font-family: Arial, sans-serif; }
    .ab-fg input:focus, .ab-fg select:focus { outline: none; border-color: #2e7d32; }
    .btn-ab-submit { width: 100%; background: #2e7d32; color: white; border: none; padding: 11px; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer; }
    .btn-ab-submit:hover { background: #1b5e20; }
    .btn-ab-submit:disabled { background: #aaa; cursor: not-allowed; }
    .ab-divider { border: none; border-top: 1px solid #eee; margin: 16px 0 12px; }
    .ab-hist-titulo { font-size: 12px; font-weight: 700; color: #777; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 10px; }
    .tabla-abonos { width: 100%; border-collapse: collapse; }
    .tabla-abonos th { padding: 7px 10px; text-align: left; font-size: 11px; color: #999; font-weight: 600; text-transform: uppercase; border-bottom: 1px solid #eee; }
    .tabla-abonos td { padding: 7px 10px; font-size: 12px; color: #444; border-bottom: 0.5px solid #f5f5f5; }
    .tabla-abonos tr:last-child td { border-bottom: none; }
    .ab-panel { display: none; border-radius: 8px; padding: 11px 14px; margin-bottom: 12px; }
    .ab-panel.visible { display: block; }
    .ab-panel-terminal { background: #e3f2fd; border: 1px solid #90caf9; }
    .ab-panel-trans { background: #f0f9ff; border: 1px solid #b3e0f7; }
    .ab-panel h4 { font-size: 12px; font-weight: 700; margin: 0 0 8px; }
    .ab-panel-terminal h4 { color: #1565c0; }
    .ab-panel-trans h4 { color: #0077a8; }
    .ab-dato { display: flex; justify-content: space-between; font-size: 12px; color: #444; margin-bottom: 4px; }
    .ab-dato span:first-child { color: #888; }
    .ab-dato span:last-child { font-weight: 600; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .badge-efectivo { background: #e8f5e9; color: #2e7d32; }
    .badge-terminal { background: #e3f2fd; color: #1565c0; }
    .badge-transferencia { background: #fff8e1; color: #e65100; }
    .badge-mixto { background: #f3e5f5; color: #6a1b9a; }

    .modal-footer-pago { padding: 12px 20px; border-top: 1px solid #eee; display: flex; justify-content: space-between; align-items: center; flex-shrink: 0; background: white; }
    .modal-footer-total { font-size: 13px; color: #555; }
    .modal-footer-total strong { color: #c0392b; font-size: 15px; }

    .ab-metodos { display: grid; grid-template-columns: 1fr 1fr; gap: 7px; margin-bottom: 0; }
    .ab-metodo-btn { padding: 8px; border: 2px solid #e8e8e8; border-radius: 6px; text-align: center; cursor: pointer; font-size: 13px; color: #555; background: white; transition: all 0.15s; }
    .ab-metodo-btn:hover { border-color: #2e7d32; color: #2e7d32; }
    .ab-metodo-btn.selected { border-color: #2e7d32; background: #f0f9e8; color: #2e7d32; font-weight: 600; }
    .ab-campos-pago { display: none; }
    .ab-campos-pago.visible { display: block; }
    .ab-cambio-fila { display: flex; justify-content: space-between; font-size: 13px; padding: 5px 0 2px; }
    .ab-cambio-fila span:first-child { color: #888; }
    .ab-cambio-fila span:last-child { font-weight: 600; }

    .ab-fifo-titulo { font-size: 11px; font-weight: 700; color: #999; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 8px; }
    .ab-cred-row { border: 0.5px solid #eee; border-radius: 6px; margin-bottom: 6px; overflow: hidden; }
    .ab-cred-head { display: flex; align-items: center; justify-content: space-between; padding: 8px 12px; background: #fafafa; gap: 8px; }
    .ab-cred-left { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .ab-cred-folio { font-size: 12px; font-weight: 700; color: #333; }
    .ab-cred-fecha { font-size: 11px; color: #aaa; }
    .ab-cred-saldo { font-size: 13px; font-weight: 700; color: #c0392b; white-space: nowrap; flex-shrink: 0; }
    @media (max-width: 768px) {
        body { overflow-x: hidden; }
        .sidebar { position: fixed; top: 0; left: 0; height: 100%; z-index: 300; width: 0; transition: width 0.3s; }
        .sidebar.collapsed { width: 260px; box-shadow: 4px 0 16px rgba(0,0,0,.15); }
        .main { width: 100%; }
        .topbar { padding: 0 12px; height: 48px; }
        .topbar h2 { font-size: 13px; }
        .topbar-right { gap: 8px; font-size: 12px; }
        .topbar-right > span { display: none; }
        .content { padding: 12px !important; display: block !important; }
    }
    /* [FEATURE-TICKET-ABONO] Ticket de impresión — mismo patron que cajero_nuevaVenta.php */
    @page { size: 80mm auto; margin: 0; }
    @media print {
        html, body { height: auto !important; margin: 0 !important; padding: 0 !important; overflow: hidden !important; }
        body > * { display: none !important; }
        @page { margin: 0; size: 58mm auto; }
        body { margin: 0 !important; padding: 0 !important; }
        #ticketImprimir { display: block !important; page-break-after: avoid; break-after: avoid; }
    }
    #ticketImprimir {
        display: none;
        font-family: 'Courier New', monospace;
        font-size: 11px;
        width: 72mm;
        margin: 0;
        padding: 3mm 4mm 2mm;
    }
    #ticketImprimir .t-centro { text-align: center; }
    #ticketImprimir .t-linea  { border-top: 1px dashed #000; margin: 4px 0; }
    #ticketImprimir .t-fila   { display: flex; justify-content: space-between; }
    #ticketImprimir .t-bold   { font-weight: bold; }
    #ticketImprimir .t-grande { font-size: 13px; font-weight: bold; }
    .btn-print-ticket { background: #2e7d32; color: white; border: none; padding: 5px 11px; border-radius: 5px; cursor: pointer; font-size: 12px; font-weight: 600; }
    .btn-estado-cuenta { background: #fff; color: #2e7d32; border: 1px solid #2e7d32; padding: 8px 14px; border-radius: 5px; cursor: pointer; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
    .btn-estado-cuenta:hover { background: #e8f5e9; }
    .btn-estado-cuenta:disabled { opacity: .6; cursor: wait; }
    </style>

<!-- Ticket oculto para impresión -->
<div id="ticketImprimir"></div>

<?php renderAdminSidebar('abonos_admin'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Abonos a créditos (global) — operando en <?= htmlspecialchars($nombreSucursalVista) ?></h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <div class="stats">
            <div class="stat">
                <p>Clientes con deuda</p>
                <h3><?= intval($totales['clientes_con_deuda']) ?></h3>
            </div>
            <div class="stat">
                <p>Créditos activos</p>
                <h3><?= intval($totales['total_creditos']) ?></h3>
            </div>
            <div class="stat" style="border-top-color:#c0392b;">
                <p>Créditos vencidos</p>
                <h3 style="color:<?= $totales['creditos_vencidos'] > 0 ? '#c0392b' : '#222' ?>;"><?= intval($totales['creditos_vencidos']) ?></h3>
            </div>
            <div class="stat" style="border-top-color:#e67e22;">
                <p>Total pendiente</p>
                <h3 style="color:#e67e22;">$<?= number_format($totales['total_pendiente'], 2) ?></h3>
            </div>
        </div>

        <div class="tabla-top">
            <input type="text" class="buscar-clientes" placeholder="Buscar cliente..." oninput="filtrarTabla(this.value)" autocomplete="off">
            <?php if (abonosCancelacionDisponible($pdo)): ?>
            <!-- [FEATURE-CANCELAR-ABONO] pagos de las ultimas 24 horas (para cancelar uno, aunque el cliente ya no deba nada) -->
            <button type="button" class="btn-pagos-recientes" onclick="abAbrirPagosRecientes()">Pagos de las últimas 24 h</button>
            <?php endif; ?>
        </div>
        <div class="tabla-wrapper">
            <table class="tabla-creditos" id="tablaFiltrable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Cliente</th>
                        <th>Créditos</th>
                        <th>Total pendiente</th>
                        <th>Próximo vencimiento</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (count($clientesDeuda) > 0): ?>
                    <?php foreach ($clientesDeuda as $i => $cl): ?>
                    <tr data-texto="<?= htmlspecialchars(mb_strtolower($cl['nombre_completo'] . ' ' . ($cl['telefono'] ?? ''))) ?>">
                        <td style="color:#bbb;font-size:12px;"><?= $i + 1 ?></td>
                        <td>
                            <div style="font-weight:700;color:#222;"><?= htmlspecialchars($cl['nombre_completo']) ?></div>
                            <?php if ($cl['telefono']): ?>
                                <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($cl['telefono']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= intval($cl['num_creditos']) ?></td>
                        <td style="font-weight:700;color:#c0392b;">$<?= number_format($cl['total_pendiente'], 2) ?></td>
                        <td>
                            <?php if ($cl['proxima_fecha']): ?>
                                <?= date('d/m/Y', strtotime($cl['proxima_fecha'])) ?>
                            <?php else: ?>
                                <span style="color:#ccc;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($cl['tiene_vencido']): ?>
                                <span class="badge-vencido">Vencido</span>
                            <?php else: ?>
                                <span class="badge-activo-tbl">Activo</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn-cobrar" onclick="abrirDetalles(<?= $cl['cliente_id'] ?>, '<?= htmlspecialchars(addslashes($cl['nombre_completo']), ENT_QUOTES) ?>')">Ver / Cobrar</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="sin-resultados">No hay clientes con crédito pendiente.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (count($clientesDeudaInactivos) > 0): ?>
        <div class="tabla-top" style="margin-top:24px;">
            <h3 style="font-size:14px;color:#666;">Clientes inactivos con deuda pendiente</h3>
        </div>
        <div class="tabla-wrapper">
            <table class="tabla-creditos">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Cliente</th>
                        <th>Créditos</th>
                        <th>Total pendiente</th>
                        <th>Próximo vencimiento</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($clientesDeudaInactivos as $i => $cl): ?>
                    <tr style="opacity:0.7;">
                        <td style="color:#bbb;font-size:12px;"><?= $i + 1 ?></td>
                        <td>
                            <div style="font-weight:700;color:#222;">
                                <?= htmlspecialchars($cl['nombre_completo']) ?>
                                <span style="font-size:10px;background:#f5f5f5;color:#999;padding:1px 6px;border-radius:99px;margin-left:5px;">Inactivo</span>
                            </div>
                            <?php if ($cl['telefono']): ?>
                                <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($cl['telefono']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= intval($cl['num_creditos']) ?></td>
                        <td style="font-weight:700;color:#c0392b;">$<?= number_format($cl['total_pendiente'], 2) ?></td>
                        <td>
                            <?php if ($cl['proxima_fecha']): ?>
                                <?= date('d/m/Y', strtotime($cl['proxima_fecha'])) ?>
                            <?php else: ?>
                                <span style="color:#ccc;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($cl['tiene_vencido']): ?>
                                <span class="badge-vencido">Vencido</span>
                            <?php else: ?>
                                <span class="badge-activo-tbl">Activo</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn-cobrar" onclick="abrirDetalles(<?= $cl['cliente_id'] ?>, '<?= htmlspecialchars(addslashes($cl['nombre_completo']), ENT_QUOTES) ?>')">Ver / Cobrar</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

    </div>
</div>

<!-- Modal detalles (ver créditos) -->
<div class="modal-overlay" id="modalOverlay" onclick="if(event.target===this)cerrarModal()">
    <div class="modal">
        <div class="modal-header">
            <div>
                <h3 id="modalTitulo">Créditos</h3>
                <div class="modal-subtitulo" id="modalSubtitulo"></div>
            </div>
            <button class="modal-close" onclick="cerrarModal()">✕</button>
        </div>
        <div class="modal-body" id="modalBody">
            <div class="det-cargando">Cargando...</div>
        </div>
        <div class="modal-footer-pago" id="modalFooterPago" style="display:none;">
            <div class="modal-footer-total" id="modalFooterTotal"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
                <button type="button" class="btn-estado-cuenta" onclick="imprimirEstadoCuenta()" title="Imprimir estado de cuenta del cliente"><?= icono('printer', '', 16) ?> Estado de Cuenta</button>
                <button class="btn-abonar-modal" style="padding:8px 20px;font-size:13px;" onclick="abrirAbonar()">Registrar pago →</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal abonar -->
<div class="modal-overlay modal-ab-overlay" id="modalAbonarOverlay" onclick="if(event.target===this)cerrarAbonar()">
    <div class="modal modal-ab">
        <div class="modal-header">
            <div>
                <h3>Registrar pago</h3>
                <div class="modal-subtitulo" id="abSubtitulo"></div>
            </div>
            <button class="modal-close" onclick="cerrarAbonar()">✕</button>
        </div>
        <div class="modal-body">
            <div class="ab-info">
                <div>
                    <div class="ab-info-cliente" id="abCliente"></div>
                    <div style="font-size:11px;color:#888;margin-top:2px;">Se liquidarán del crédito más antiguo al más reciente</div>
                </div>
                <div style="text-align:right;flex-shrink:0;">
                    <div class="ab-saldo-lbl">Total pendiente</div>
                    <div class="ab-saldo-val" id="abSaldo"></div>
                </div>
            </div>

            <div class="ab-fifo-titulo">Créditos pendientes</div>
            <div id="abCreditosList" style="margin-bottom:14px;"></div>

            <div class="ab-msg-ok" id="abMsgOk">Abono registrado correctamente. Actualizando...</div>
            <div class="ab-msg-err" id="abMsgErr"></div>

            <form id="formAbono" onsubmit="submitAbono(event)">
                <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div id="abCajaCerrada" style="<?= $cajaAbiertaId ? 'display:none;' : '' ?>background:#fff3e0;border:1px solid #ffcc80;border-radius:6px;padding:10px 14px;margin-bottom:12px;font-size:13px;color:#e65100;">
                    Sin caja abierta. <a href="cajero_abrirCaja.php" style="color:#e65100;font-weight:700;">Abrir caja →</a>
                </div>

                <div class="ab-fg">
                    <label>Monto del abono *</label>
                    <input type="number" name="monto" id="abMonto" placeholder="0.00" step="0.01" min="0.01" required oninput="verificarPagoAb()">
                    <small id="abMontoError" style="color:#c0392b;font-size:11px;margin-top:3px;display:none;"></small>
                </div>

                <div class="ab-fg">
                    <label>Método de pago</label>
                    <div class="ab-metodos">
                        <button type="button" class="ab-metodo-btn" onclick="seleccionarMetodoAb('Efectivo',this)">Efectivo</button>
                        <button type="button" class="ab-metodo-btn" onclick="seleccionarMetodoAb('Terminal',this)">Terminal</button>
                        <button type="button" class="ab-metodo-btn" onclick="seleccionarMetodoAb('Transferencia',this)">Transferencia</button>
                        <button type="button" class="ab-metodo-btn" onclick="seleccionarMetodoAb('Mixto',this)">Mixto</button>
                    </div>
                    <input type="hidden" name="metodo_pago" id="abMetodoPago">
                </div>

                <div class="ab-campos-pago" id="abCamposEfectivo">
                    <div class="ab-fg">
                        <label>Cantidad recibida</label>
                        <input type="number" id="abRecibido" name="monto_recibido" placeholder="0.00" step="0.01" oninput="calcularCambioAb()">
                    </div>
                    <div class="ab-cambio-fila"><span id="abCambioLabel">Cambio</span><span id="abCambioVal" style="color:#2e7d32;">$0.00</span></div>
                </div>

                <div class="ab-panel ab-panel-terminal ab-campos-pago" id="abCamposTerminal">
                    <h4><?= icono('credit-card') ?> Comisión de terminal</h4>
                    <?php if ($comisionPct > 0): ?>
                        <div class="ab-dato"><span>Porcentaje</span><span style="color:#1565c0;"><?= number_format($comisionPct,2) ?>%</span></div>
                        <div class="ab-dato"><span>Comisión (cargo extra)</span><span id="abComisionMonto" style="color:#c0392b;">$0.00</span></div>
                        <div style="border-top:1px dashed #90caf9;margin:6px 0;"></div>
                        <div class="ab-dato" style="font-size:13px;"><span><strong>Total que paga el cliente</strong></span><span id="abTotalTerminal" style="color:#1565c0;font-weight:700;">$0.00</span></div>
                        <div style="font-size:11px;color:#666;margin-top:4px;">El abono al crédito es solo el monto base.</div>
                    <?php else: ?>
                        <div style="font-size:12px;color:#888;">Sin comisión de terminal configurada para esta sucursal.</div>
                    <?php endif; ?>
                    <div class="ab-fg" style="margin-top:10px;">
                        <label>Folio de la terminal *</label>
                        <input type="text" id="abFolioTerminal" maxlength="100" placeholder="Número de folio del voucher" autocomplete="off" oninput="verificarPagoAb()">
                    </div>
                </div>

                <div class="ab-campos-pago" id="abCamposTransferencia">
                    <div class="ab-panel-trans" style="border-radius:8px;padding:11px 14px;margin-bottom:10px;">
                        <h4><?= icono('clipboard-list') ?> Datos para transferencia</h4>
                        <?php if (!empty($datosBanco['banco'])): ?>
                            <div class="ab-dato"><span>Banco</span><span><?= htmlspecialchars($datosBanco['banco']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['titular_cuenta'])): ?>
                            <div class="ab-dato"><span>Titular</span><span><?= htmlspecialchars($datosBanco['titular_cuenta']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['numero_cuenta'])): ?>
                            <div class="ab-dato"><span>N° cuenta</span><span><?= htmlspecialchars($datosBanco['numero_cuenta']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['clabe_interbancaria'])): ?>
                            <div class="ab-dato"><span>CLABE</span><span><?= htmlspecialchars($datosBanco['clabe_interbancaria']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['alias_tarjeta'])): ?>
                            <div class="ab-dato"><span>Alias / tarjeta</span><span><?= htmlspecialchars($datosBanco['alias_tarjeta']) ?></span></div>
                        <?php endif; ?>
                    </div>
                    <?php // [FEATURE-DATOS-FACTURACION] (espejo de admin/cajero_creditos.php) segunda cuenta, solo para facturacion.
                    $hayDatosFactAb = !empty($datosBanco['banco_fact']) || !empty($datosBanco['titular_cuenta_fact'])
                        || !empty($datosBanco['numero_cuenta_fact']) || !empty($datosBanco['clabe_interbancaria_fact']);
                    ?>
                    <?php if ($hayDatosFactAb): ?>
                    <div class="ab-panel-trans" style="border-radius:8px;padding:11px 14px;margin-bottom:10px;background:#fff8e1;border-color:#f0d68a;">
                        <h4 style="color:#8a6d00;"><?= icono('clipboard-list') ?> Datos para facturación</h4>
                        <?php if (!empty($datosBanco['banco_fact'])): ?>
                            <div class="ab-dato"><span>Banco</span><span><?= htmlspecialchars($datosBanco['banco_fact']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['titular_cuenta_fact'])): ?>
                            <div class="ab-dato"><span>Titular</span><span><?= htmlspecialchars($datosBanco['titular_cuenta_fact']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['numero_cuenta_fact'])): ?>
                            <div class="ab-dato"><span>N° cuenta</span><span><?= htmlspecialchars($datosBanco['numero_cuenta_fact']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['clabe_interbancaria_fact'])): ?>
                            <div class="ab-dato"><span>CLABE</span><span><?= htmlspecialchars($datosBanco['clabe_interbancaria_fact']) ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($datosBanco['alias_tarjeta_fact'])): ?>
                            <div class="ab-dato"><span>Alias / tarjeta</span><span><?= htmlspecialchars($datosBanco['alias_tarjeta_fact']) ?></span></div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="ab-fg">
                        <label>Referencia de transferencia *</label>
                        <input type="text" name="referencia" id="abCampoRef" placeholder="Número de folio o referencia..." oninput="verificarPagoAb()">
                    </div>
                </div>

                <div class="ab-campos-pago" id="abCamposMixto">
                    <div class="ab-dato" style="font-size:13px;font-weight:600;padding:6px 0 10px;border-bottom:1px solid #eee;margin-bottom:10px;">
                        <span style="color:#555;">Total del abono</span>
                        <span id="abMixtoTotalRef" style="color:#c0392b;">$0.00</span>
                    </div>
                    <div class="ab-fg">
                        <label>Monto en efectivo</label>
                        <input type="number" id="abMixtoEf" placeholder="0.00" step="0.01" oninput="calcularMixtoAb()">
                    </div>
                    <div class="ab-fg">
                        <label>Cargo a terminal <span style="font-size:11px;color:#888;font-weight:400;">(resto + comisión)</span></label>
                        <input type="number" id="abMixtoTerm" placeholder="0.00" readonly style="background:#f5f5f5;color:#555;cursor:not-allowed;">
                    </div>
                    <?php if ($comisionPct > 0): ?>
                        <div class="ab-dato" style="font-size:12px;padding:2px 0 6px;"><span>Comisión terminal</span><span id="abMixtoComision" style="color:#c0392b;">$0.00</span></div>
                    <?php endif; ?>
                    <div class="ab-fg">
                        <label>Folio de la terminal *</label>
                        <input type="text" id="abMixtoFolio" maxlength="100" placeholder="Número de folio del voucher" autocomplete="off" oninput="calcularMixtoAb()">
                    </div>
                </div>

                <div class="ab-fg">
                    <label>Notas (opcional)</label>
                    <input type="text" name="notas" placeholder="Observaciones del abono...">
                </div>

                <input type="hidden" name="monto_efectivo" id="abHiddenEf" value="0">
                <input type="hidden" name="monto_terminal" id="abHiddenTerm" value="0">
                <input type="hidden" name="folio_terminal" id="abHiddenFolio" value="">

                <button class="btn-ab-submit" type="submit" id="btnSubmitAbono" disabled>Registrar pago</button>
            </form>

            <hr class="ab-divider">
            <div class="ab-hist-titulo">Historial de abonos</div>
            <div id="historialAbonosCont"><div style="text-align:center;color:#aaa;font-size:13px;padding:12px;">Cargando...</div></div>
        </div>
    </div>
</div>

<script>
const ICONS = <?= json_encode([
    'checkBig' => icono('circle-check-big', '', 12),
    'warning'  => icono('triangle-alert', '', 12),
]) ?>;
function esc(s) { const d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML; }
function intval(n) { return parseInt(n, 10) || 0; }
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }
function normalizar(s) { return String(s||'').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g,''); }

function filtrarTabla(q) {
    q = normalizar(q);
    document.querySelectorAll('#tablaFiltrable tbody tr').forEach(tr => {
        tr.style.display = normalizar(tr.dataset.texto || '').includes(q) ? '' : 'none';
    });
}

let _clienteIdActual  = null;
let _creditosActuales = [];

function abrirDetalles(clienteId, nombre) {
    _clienteIdActual = clienteId;
    document.getElementById('modalTitulo').textContent    = nombre;
    document.getElementById('modalSubtitulo').textContent = 'Créditos y productos pendientes de pago';
    document.getElementById('modalBody').innerHTML        = '<div class="det-cargando">Cargando...</div>';
    document.getElementById('modalFooterPago').style.display = 'none';
    document.getElementById('modalOverlay').classList.add('visible');

    fetch('abonos.php?get_creditos_cliente=' + clienteId)
        .then(r => r.json())
        .then(creditos => {
            _creditosActuales = creditos || [];
            if (!creditos || !creditos.length) {
                document.getElementById('modalBody').innerHTML = '<div class="modal-sin-creditos">No hay créditos activos para este cliente.</div>';
                return;
            }
            let html = '';
            let totalPend = 0;
            creditos.forEach(cr => {
                const badgeClass = cr.estado === 'Vencido' ? 'badge-vencido2' : 'badge-activo';
                const folio = cr.folio ? 'Folio ' + esc(cr.folio) : 'Crédito #' + intval(cr.credito_id);
                const saldo = parseFloat(cr.saldo_pendiente);
                totalPend += saldo;
                html += `<div class="credito-det">
                    <div class="credito-det-header">
                        <div>
                            <div class="credito-det-folio">${folio}</div>
                            <div class="credito-det-fecha">${formatFecha(cr.fecha_venta)}</div>
                        </div>
                        <span class="credito-det-badge ${badgeClass}">${esc(cr.estado)}</span>
                        <div class="credito-det-saldo">$${saldo.toFixed(2)}</div>
                    </div>`;
                if (cr.productos && cr.productos.length) {
                    html += '<div class="credito-det-prods">';
                    cr.productos.forEach(p => {
                        const cant = Number.isInteger(p.cantidad) ? p.cantidad : parseFloat(p.cantidad).toFixed(2).replace(/\.?0+$/,'');
                        html += `<div class="prod-det-row">
                            <span class="prod-det-nombre">${esc(p.nombre)}</span>
                            <span class="prod-det-cant">x ${cant}</span>
                            <span class="prod-det-precio">$${(p.cantidad * p.precio).toFixed(2)}</span>
                        </div>`;
                    });
                    html += '</div>';
                }
                const mora = parseFloat(cr.mora_acumulada || 0);
                let moraHistHtml = '';
                if (cr.historial_mora && cr.historial_mora.length > 0) {
                    const cid = intval(cr.credito_id);
                    const hayActivas = cr.historial_mora.some(m => !m.cancelada);
                    moraHistHtml = `<div style="padding:8px 14px;background:#fff8f0;border-top:0.5px solid #fde8cc;">
                        <div style="font-size:11px;font-weight:700;color:#e67e22;margin-bottom:5px;">Historial de mora</div>
                        <table style="width:100%;border-collapse:collapse;font-size:11px;color:#666;">
                            <tr>${hayActivas ? `<th style="width:22px;text-align:left;"><input type="checkbox" title="Seleccionar todas" onchange="moraSelTodas(${cid}, this.checked)"></th>` : ''}<th style="text-align:left;padding:2px 6px 2px 0;font-weight:600;">Fecha</th><th style="text-align:right;padding:2px 0;font-weight:600;">Saldo base</th><th style="text-align:right;padding:2px 0 2px 6px;font-weight:600;">%</th><th style="text-align:right;padding:2px 0;font-weight:600;color:#e67e22;">Mora</th></tr>
                            ${cr.historial_mora.map(m => `<tr${m.cancelada ? ' style="opacity:.55;"' : ''}>
                                ${hayActivas ? `<td>${m.cancelada ? '' : `<input type="checkbox" class="chk-mora-${cid}" value="${intval(m.mora_id)}" data-monto="${parseFloat(m.monto).toFixed(2)}" onchange="moraSelCambio(${cid})">`}</td>` : ''}
                                <td style="padding:2px 6px 2px 0;">${esc(m.created_at ? m.created_at.substring(0,10) : '')}</td>
                                <td style="text-align:right;">$${parseFloat(m.saldo_base).toFixed(2)}</td>
                                <td style="text-align:right;padding:0 6px;">${parseFloat(m.porcentaje).toFixed(1)}%</td>
                                <td style="text-align:right;color:#e67e22;font-weight:600;${m.cancelada ? 'text-decoration:line-through;' : ''}">+$${parseFloat(m.monto).toFixed(2)}${m.cancelada ? ' <span style="font-weight:600;color:#2e7d32;text-decoration:none;display:inline-block;">cancelada</span>' : ''}</td>
                            </tr>`).join('')}
                        </table>
                        ${hayActivas ? `<div style="display:flex;align-items:center;gap:10px;margin-top:8px;">
                            <button type="button" class="btn-cancelar-mora" id="btnCancMora${cid}" disabled onclick="cancelarMoras(${cid})">Cancelar las seleccionadas</button>
                            <span id="moraSelInfo${cid}" style="font-size:11px;color:#888;">Marca las moras que quieras cancelar.</span>
                        </div>` : ''}
                    </div>`;
                }
                // [REWRITE-ABONOS] Historial de moras canceladas por un administrador.
                let moraCancHtml = '';
                if (cr.mora_cancelada && cr.mora_cancelada.length > 0) {
                    moraCancHtml = `<div style="padding:8px 14px;background:#f0f9e8;border-top:0.5px solid #cfe8c0;">
                        <div style="font-size:11px;font-weight:700;color:#2e7d32;margin-bottom:5px;">Moras canceladas</div>
                        <table style="width:100%;border-collapse:collapse;font-size:11px;color:#666;">
                            <tr><th style="text-align:left;padding:2px 6px 2px 0;font-weight:600;">Fecha</th><th style="text-align:left;padding:2px 6px;font-weight:600;">Motivo</th><th style="text-align:left;padding:2px 6px;font-weight:600;">Admin</th><th style="text-align:right;padding:2px 0;font-weight:600;color:#2e7d32;">Monto</th></tr>
                            ${cr.mora_cancelada.map(m => `<tr>
                                <td style="padding:2px 6px 2px 0;">${esc(m.created_at ? m.created_at.substring(0,10) : '')}</td>
                                <td style="padding:2px 6px;">${esc(m.motivo)}</td>
                                <td style="padding:2px 6px;">${esc(m.admin_nombre)}</td>
                                <td style="text-align:right;color:#2e7d32;font-weight:600;">-$${parseFloat(m.monto).toFixed(2)}</td>
                            </tr>`).join('')}
                        </table>
                    </div>`;
                }
                const abonado = parseFloat(cr.total_abonado || 0);
                html += `<div class="credito-det-footer">
                    <span style="font-size:12px;color:#888;">Monto original: $${parseFloat(cr.monto_total).toFixed(2)}</span>
                    ${abonado > 0 ? `<span style="font-size:12px;color:#2e7d32;font-weight:600;">${ICONS.checkBig} Abonado: $${abonado.toFixed(2)}</span>` : ''}
                    ${mora > 0 ? `<span style="font-size:12px;color:#e67e22;font-weight:600;">${ICONS.warning} Mora actual: +$${mora.toFixed(2)}</span>` : ''}
                    ${saldo <= 0 ? '<span style="font-size:12px;color:#2e7d32;font-weight:600;">Liquidado</span>' : ''}
                </div>
                ${moraHistHtml}
                ${moraCancHtml}
                </div>`;
            });
            document.getElementById('modalBody').innerHTML = html;
            document.getElementById('modalFooterTotal').innerHTML =
                'Total pendiente: <strong>$' + totalPend.toFixed(2) + '</strong>';
            document.getElementById('modalFooterPago').style.display = 'flex';
        })
        .catch(() => {
            document.getElementById('modalBody').innerHTML = '<div class="modal-sin-creditos">Error al cargar los créditos.</div>';
        });
}

// [MORA-POR-MORA] El administrador marca cuales moras de un credito cancelar (una, varias o todas),
// escribe el motivo (obligatorio) y la ventana se refresca sin recargar toda la pagina.
function moraSelCambio(cid) {
    const marcadas = Array.from(document.querySelectorAll('.chk-mora-' + cid + ':checked'));
    const total = marcadas.reduce((t, c) => t + parseFloat(c.dataset.monto), 0);
    const btn = document.getElementById('btnCancMora' + cid);
    const info = document.getElementById('moraSelInfo' + cid);
    if (btn) btn.disabled = marcadas.length === 0;
    if (info) info.textContent = marcadas.length === 0 ? 'Marca las moras que quieras cancelar.'
        : marcadas.length + (marcadas.length === 1 ? ' mora seleccionada' : ' moras seleccionadas') + ': -$' + total.toFixed(2);
}

function moraSelTodas(cid, marcar) {
    document.querySelectorAll('.chk-mora-' + cid).forEach(c => { c.checked = marcar; });
    moraSelCambio(cid);
}

function cancelarMoras(creditoId) {
    const marcadas = Array.from(document.querySelectorAll('.chk-mora-' + creditoId + ':checked'));
    if (marcadas.length === 0) return;
    const total = marcadas.reduce((t, c) => t + parseFloat(c.dataset.monto), 0);
    const motivo = prompt('Motivo para cancelar ' + marcadas.length + (marcadas.length === 1 ? ' mora' : ' moras') + ' (-$' + total.toFixed(2) + ') (obligatorio):');
    if (motivo === null) return;
    if (motivo.trim() === '') { alert('El motivo es obligatorio para cancelar la mora.'); return; }

    const tok = document.querySelector('#formAbono input[name="_token"]').value;
    const body = new URLSearchParams();
    body.set('_token', tok);
    body.set('action', 'cancelar_moras');
    body.set('credito_id', creditoId);
    body.set('motivo_cancelacion', motivo.trim());
    marcadas.forEach(c => body.append('mora_ids[]', c.value));

    fetch('abonos.php', { method: 'POST', body })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                abrirDetalles(_clienteIdActual, document.getElementById('modalTitulo').textContent);
            } else {
                alert(res.error || 'Error al cancelar la mora.');
            }
        })
        .catch(() => alert('Error de conexión al cancelar la mora.'));
}

function cerrarModal() {
    document.getElementById('modalOverlay').classList.remove('visible');
}

function formatFecha(str) {
    if (!str) return '';
    const d = new Date(str);
    return d.toLocaleDateString('es-MX', { day: '2-digit', month: '2-digit', year: 'numeric' });
}

// [FEATURE-TICKET-ABONO] (espejo de cajeroInventario/creditos.php)
const datosTicket = <?= json_encode([
    'nombre'              => $sucursalTicketAb['nombre']              ?? 'Ferretería Aldrete',
    'rfc'                 => $sucursalTicketAb['rfc']                 ?? '',
    'direccion'           => $sucursalTicketAb['direccion']           ?? '',
    'telefono'            => $sucursalTicketAb['telefono']            ?? '',
    'datos_ticket'        => $sucursalTicketAb['datos_ticket']        ?? '',
    'ticket_logo'         => $sucursalTicketAb['ticket_logo']         ?? null,
    'ticket_font_size'    => intval($sucursalTicketAb['ticket_font_size'] ?? 12),
    'ticket_ancho_mm'     => intval($sucursalTicketAb['ticket_ancho_mm']  ?? 58),
    'ticket_pie'          => $sucursalTicketAb['ticket_pie']          ?? '',
]) ?>;
const cajeroNombre = <?= json_encode($_SESSION['nombre_completo']) ?>;

const COMISION_PCT  = <?= $comisionPct ?>;
const CAJA_ABIERTA  = <?= $cajaAbiertaId ? 'true' : 'false' ?>;
let   _metodoPagoAb = null;

function abrirAbonar() {
    const totalPend = _creditosActuales.reduce((s, c) => s + parseFloat(c.saldo_pendiente||0), 0);
    const nombre    = document.getElementById('modalTitulo').textContent;

    document.getElementById('abCliente').textContent      = nombre;
    document.getElementById('abSubtitulo').textContent    = nombre;
    document.getElementById('abSaldo').textContent        = '$' + totalPend.toFixed(2);
    document.getElementById('abMonto').max                = totalPend;
    document.getElementById('abMsgOk').style.display      = 'none';
    document.getElementById('abMsgErr').style.display     = 'none';
    document.getElementById('formAbono').reset();
    document.querySelectorAll('.ab-metodo-btn').forEach(b => b.classList.remove('selected'));
    document.querySelectorAll('.ab-campos-pago').forEach(c => c.classList.remove('visible'));
    document.getElementById('abMetodoPago').value         = '';
    document.getElementById('abHiddenEf').value           = '0';
    document.getElementById('abHiddenTerm').value         = '0';
    document.getElementById('abCajaCerrada').style.display = CAJA_ABIERTA ? 'none' : 'block';
    document.getElementById('btnSubmitAbono').disabled    = true;
    document.getElementById('btnSubmitAbono').textContent = 'Registrar pago';
    _metodoPagoAb = null;

    let listHtml = '';
    _creditosActuales.forEach(cr => {
        const folio      = cr.folio ? 'Folio ' + esc(cr.folio) : 'Credito #' + intval(cr.credito_id);
        const badgeClass = cr.estado === 'Vencido' ? 'badge-vencido2' : 'badge-activo';
        listHtml += `<div class="ab-cred-row">
            <div class="ab-cred-head">
                <div class="ab-cred-left">
                    <span class="ab-cred-folio">${folio}</span>
                    <span class="credito-det-badge ${badgeClass}">${esc(cr.estado)}</span>
                    <span class="ab-cred-fecha">${formatFecha(cr.fecha_venta)}</span>
                </div>
                <span class="ab-cred-saldo">$${parseFloat(cr.saldo_pendiente).toFixed(2)}</span>
            </div>`;
        if (cr.productos && cr.productos.length) {
            listHtml += '<div class="credito-det-prods">';
            cr.productos.forEach(p => {
                const cant = Number.isInteger(p.cantidad) ? p.cantidad : parseFloat(p.cantidad).toFixed(2).replace(/\.?0+$/,'');
                listHtml += `<div class="prod-det-row">
                    <span class="prod-det-nombre">${esc(p.nombre)}</span>
                    <span class="prod-det-cant">× ${cant}</span>
                    <span class="prod-det-precio">$${(p.cantidad * p.precio).toFixed(2)}</span>
                </div>`;
            });
            listHtml += '</div>';
        }
        const abonadoAb = parseFloat(cr.total_abonado || 0);
        if (abonadoAb > 0) {
            listHtml += `<div style="padding:2px 0 6px;font-size:12px;color:#2e7d32;font-weight:600;">${ICONS.checkBig} Abonado hasta ahora: $${abonadoAb.toFixed(2)}</div>`;
        }
        listHtml += '</div>';
    });
    document.getElementById('abCreditosList').innerHTML = listHtml;

    document.getElementById('modalAbonarOverlay').classList.add('visible');
    cargarHistorialPagos(_clienteIdActual);
    setTimeout(() => document.getElementById('abMonto').focus(), 100);
}

function cerrarAbonar() {
    document.getElementById('modalAbonarOverlay').classList.remove('visible');
}

function cargarHistorialPagos(clienteId) {
    const cont = document.getElementById('historialAbonosCont');
    cont.innerHTML = '<div style="text-align:center;color:#aaa;font-size:13px;padding:12px;">Cargando...</div>';
    fetch('abonos.php?get_abonos_cliente=' + clienteId)
        .then(r => r.json())
        .then(abonos => {
            if (!abonos.length) {
                cont.innerHTML = '<div style="text-align:center;color:#aaa;font-size:12px;padding:12px;">Sin pagos registrados.</div>';
                return;
            }
            const badges = { Efectivo:'badge-efectivo', Terminal:'badge-terminal', Transferencia:'badge-transferencia', Mixto:'badge-mixto' };
            cont.innerHTML = '<table class="tabla-abonos"><thead><tr><th>Monto</th><th>Metodo</th><th>Folio</th><th>Cajero</th><th>Fecha</th><th></th></tr></thead><tbody>' +
                abonos.map(a => {
                    const com    = parseFloat(a.comision_terminal||0);
                    const metodo = esc(a.metodo_pago);
                    // [FEATURE-TICKET-ABONO] a.folio_pago solo existe en pagos registrados con el
                    // comprobante activo -- los abonos viejos no tienen ticket.
                    const btnTicket = a.folio_pago
                        ? `<button type="button" class="btn-print-ticket" onclick="imprimirTicketAbono('${esc(a.folio_pago)}', '${esc(a.periodo_pago)}')">Ticket</button>`
                        : '';
                    // [FEATURE-CANCELAR-ABONO] un pago cancelado se queda en el historial, tachado; uno reciente
                    // (menos de 24 horas, cobrado en esta sucursal) trae el boton para cancelarlo.
                    const cancelado   = !!a.cancelado_en;
                    const btnCancelar = (!cancelado && Number(a.cancelable) === 1)
                        ? `<button type="button" class="btn-cancel-abono" onclick="abCancelarPago(${intval(a.abono_id)})">Cancelar</button>`
                        : '';
                    const notaCancel  = cancelado
                        ? `<br><span class="abc-badge-cancel" title="${esc((a.cancelado_por_nombre ? 'Canceló ' + a.cancelado_por_nombre + ': ' : '') + (a.motivo_cancelacion || '')).replace(/"/g, '&quot;').replace(/'/g, '&#39;')}">Cancelado</span>`
                        : '';
                    return `<tr class="${cancelado ? 'abono-cancelado' : ''}">
                        <td><span class="abono-monto" style="font-weight:700;color:#2e7d32;">$${parseFloat(a.monto).toFixed(2)}</span>${notaCancel}${com>0?'<br><span style="font-size:11px;color:#1565c0;">+$'+com.toFixed(2)+' com.</span>':''}</td>
                        <td><span class="badge ${badges[a.metodo_pago]||''}">${metodo}</span></td>
                        <td style="font-size:11px;color:#888;">${a.folio ? esc(a.folio) : '&mdash;'}</td>
                        <td style="font-size:11px;">${esc(a.cajero)}</td>
                        <td style="font-size:11px;color:#aaa;">${formatFecha(a.created_at)}</td>
                        <td style="white-space:nowrap;">${btnTicket}${btnCancelar}</td>
                    </tr>`;
                }).join('') + '</tbody></table>';
        })
        .catch(() => { cont.innerHTML = '<div style="text-align:center;color:#c0392b;font-size:12px;padding:12px;">Error al cargar.</div>'; });
}

// [FEATURE-TICKET-ABONO] (espejo de cajeroInventario/creditos.php)
function imprimirTicketAbono(folio, periodo) {
    if (!folio) return;
    fetch(`abonos.php?ticket_abono=${encodeURIComponent(folio)}&periodo=${encodeURIComponent(periodo || '')}`)
        .then(r => r.json())
        .then(pago => {
            if (!pago || pago.error) { alert('No se pudo cargar el comprobante.'); return; }
            generarTicketAbonoHTML(pago);
            const _doImprimir = () => {
                let estilo = document.getElementById('__ticketPageStyle');
                if (!estilo) {
                    estilo = document.createElement('style');
                    estilo.id = '__ticketPageStyle';
                    document.head.appendChild(estilo);
                }
                estilo.textContent = `@page { size: ${datosTicket.ticket_ancho_mm}mm auto; margin: 0; }`;
                setTimeout(() => window.print(), 150);
            };
            const imgTicket = document.querySelector('#ticketImprimir img');
            if (imgTicket && !imgTicket.complete) {
                imgTicket.onload  = _doImprimir;
                imgTicket.onerror = _doImprimir;
            } else {
                _doImprimir();
            }
        })
        .catch(() => alert('No se pudo cargar el comprobante.'));
}

function generarTicketAbonoHTML(pago) {
    const elTicket = document.getElementById('ticketImprimir');
    elTicket.style.fontSize = datosTicket.ticket_font_size + 'px';
    elTicket.style.width    = datosTicket.ticket_ancho_mm  + 'mm';

    let html = '';
    if (datosTicket.ticket_logo) {
        const maxW = datosTicket.ticket_ancho_mm >= 80 ? '140px' : '100px';
        html += `<div class="t-centro" style="margin-bottom:6px;"><img src="../${datosTicket.ticket_logo}" style="height:24mm;width:auto;max-width:70%;object-fit:contain;"></div>`;
    }
    html += `<div class="t-centro t-bold t-grande">${esc(datosTicket.nombre)}</div>`;

    if (datosTicket.datos_ticket) {
        html += `<div class="t-centro" style="white-space:pre-line;font-size:11px;">${esc(datosTicket.datos_ticket)}</div>`;
    } else {
        if (datosTicket.rfc)       html += `<div class="t-centro">RFC: ${esc(datosTicket.rfc)}</div>`;
        if (datosTicket.direccion) html += `<div class="t-centro">${esc(datosTicket.direccion)}</div>`;
        if (datosTicket.telefono)  html += `<div class="t-centro">Tel: ${esc(datosTicket.telefono)}</div>`;
    }

    html += `
        <div class="t-linea"></div>
        <div class="t-centro t-bold">COMPROBANTE DE PAGO</div>
        ${pago.cancelado ? '<div class="t-centro t-bold">*** PAGO CANCELADO ***</div>' : ''}
        <div class="t-linea"></div>
        <div class="t-fila"><span>Folio:</span><span>${esc(pago.folio)}</span></div>
        <div class="t-fila"><span>Fecha:</span><span>${esc(pago.fecha_formateada)}</span></div>
        <div class="t-fila"><span>Cajero:</span><span>${esc(pago.cajero || cajeroNombre)}</span></div>
        <div class="t-fila"><span>Cliente:</span><span>${esc(pago.cliente)}</span></div>
        <div class="t-linea"></div>
        <div class="t-fila t-bold"><span>Crédito</span><span>Abonado</span></div>
        <div class="t-linea"></div>`;

    (pago.detalle || []).forEach(d => {
        const saldoTxt = d.saldo_despues === null
            ? ''
            : (d.saldo_despues <= 0.001 ? 'LIQUIDADO' : ('Saldo: $' + d.saldo_despues.toFixed(2)));
        html += `
        <div class="t-fila">
            <span>Folio ${esc(d.folio_venta)}</span>
            <span>$${parseFloat(d.monto).toFixed(2)}</span>
        </div>`;
        if (saldoTxt) {
            html += `<div class="t-fila" style="font-size:10px;color:#555;"><span>${saldoTxt}</span><span></span></div>`;
        }
    });

    html += `
        <div class="t-linea"></div>
        <div class="t-fila t-bold t-grande">
            <span>TOTAL PAGADO</span><span>$${parseFloat(pago.monto).toFixed(2)}</span>
        </div>
        <div class="t-linea"></div>
        <div class="t-fila"><span>Método de pago</span><span>${esc(pago.metodo_pago)}</span></div>`;

    if (parseFloat(pago.comision_terminal) > 0) {
        html += `<div class="t-fila"><span>Comisión terminal</span><span>$${parseFloat(pago.comision_terminal).toFixed(2)}</span></div>`;
    }
    if (pago.metodo_pago === 'Transferencia' && pago.referencia_transferencia) {
        html += `<div class="t-fila"><span>Referencia</span><span>${esc(pago.referencia_transferencia)}</span></div>`;
    }
    if ((pago.metodo_pago === 'Terminal' || pago.metodo_pago === 'Mixto') && pago.folio_terminal) {
        html += `<div class="t-fila"><span>Folio terminal</span><span>${esc(pago.folio_terminal)}</span></div>`;
    }
    if (pago.metodo_pago === 'Efectivo' && pago.monto_recibido !== null && parseFloat(pago.cambio) > 0) {
        html += `
        <div class="t-fila"><span>Recibido</span><span>$${parseFloat(pago.monto_recibido).toFixed(2)}</span></div>
        <div class="t-fila"><span>Cambio</span><span>$${parseFloat(pago.cambio).toFixed(2)}</span></div>`;
    }
    if (pago.metodo_pago === 'Mixto') {
        html += `
        <div class="t-fila"><span>Efectivo</span><span>$${parseFloat(pago.monto_efectivo).toFixed(2)}</span></div>
        <div class="t-fila"><span>Terminal</span><span>$${parseFloat(pago.monto_terminal).toFixed(2)}</span></div>`;
    }

    // [FEATURE-TICKET-ABONO-SALDO-TOTAL 2026-09-20] (portado de cajeroInventario/creditos.php)
    // Saldo que el cliente sigue debiendo en TODOS sus creditos activos/vencidos, no solo el/los
    // que este pago toco. Se muestra siempre, incluso en $0.00.
    const saldoTotalTA = parseFloat(pago.saldo_total_pendiente || 0);
    html += `
        <div class="t-linea"></div>
        <div class="t-fila t-bold"><span>SALDO TOTAL PENDIENTE</span><span>$${saldoTotalTA.toFixed(2)}</span></div>`;

    const pieTexto = datosTicket.ticket_pie || '¡Gracias por su pago!';
    html += `
        <div class="t-linea"></div>
        <div class="t-centro">${esc(pieTexto)}</div>
        <div class="t-centro" style="font-size:10px;margin-top:4px;">Conserve su ticket</div>`;

    document.getElementById('ticketImprimir').innerHTML = html;
}

// [FEATURE-ESTADO-CUENTA] Estado de cuenta del cliente: lo que debe de TODAS sus compras a
// credito (los creditos son globales entre sucursales), impreso con el formato de ticket de la
// sucursal (logo, datos, fuente, ancho y pie). Vuelve a pedir los creditos al servidor para
// imprimir el saldo vigente y no el que se cargo al abrir la ventana.
function imprimirEstadoCuenta() {
    if (!_clienteIdActual) return;
    const btn = document.querySelector('.btn-estado-cuenta');
    if (btn) btn.disabled = true;
    const nombreCliente = document.getElementById('modalTitulo').textContent;
    fetch('abonos.php?get_creditos_cliente=' + encodeURIComponent(_clienteIdActual))
        .then(r => r.json())
        .then(creditos => {
            if (!Array.isArray(creditos)) { alert('No se pudo cargar el estado de cuenta.'); return; }
            if (!creditos.length) { alert('Este cliente no tiene créditos pendientes.'); return; }
            generarTicketEstadoCuentaHTML(nombreCliente, creditos);
            let estilo = document.getElementById('__ticketPageStyle');
            if (!estilo) {
                estilo = document.createElement('style');
                estilo.id = '__ticketPageStyle';
                document.head.appendChild(estilo);
            }
            estilo.textContent = `@page { size: ${datosTicket.ticket_ancho_mm}mm auto; margin: 0; }`;
            const _doImprimir = () => setTimeout(() => window.print(), 150);
            const imgTicket = document.querySelector('#ticketImprimir img');
            if (imgTicket && !imgTicket.complete) {
                imgTicket.onload  = _doImprimir;
                imgTicket.onerror = _doImprimir;
            } else {
                _doImprimir();
            }
        })
        .catch(() => alert('No se pudo cargar el estado de cuenta.'))
        .finally(() => { if (btn) btn.disabled = false; });
}

function generarTicketEstadoCuentaHTML(nombreCliente, creditos) {
    const elTicket = document.getElementById('ticketImprimir');
    elTicket.style.fontSize = datosTicket.ticket_font_size + 'px';
    elTicket.style.width    = datosTicket.ticket_ancho_mm  + 'mm';
    const dinero = n => '$' + (parseFloat(n) || 0).toFixed(2);
    const fechaCorta = str => {
        if (!str) return '';
        const t = String(str).replace(' ', 'T');
        const d = new Date(t.length === 10 ? t + 'T00:00:00' : t);
        return isNaN(d) ? '' : d.toLocaleDateString('es-MX', { day: '2-digit', month: '2-digit', year: 'numeric' });
    };

    let html = '';
    if (datosTicket.ticket_logo) {
        const maxW = datosTicket.ticket_ancho_mm >= 80 ? '140px' : '100px';
        html += `<div class="t-centro" style="margin-bottom:6px;"><img src="../${esc(datosTicket.ticket_logo)}" style="height:24mm;width:auto;max-width:70%;object-fit:contain;"></div>`;
    }
    html += `<div class="t-centro t-bold t-grande">${esc(datosTicket.nombre)}</div>`;
    if (datosTicket.datos_ticket) {
        html += `<div class="t-centro" style="white-space:pre-line;font-size:11px;">${esc(datosTicket.datos_ticket)}</div>`;
    } else {
        if (datosTicket.rfc)       html += `<div class="t-centro">RFC: ${esc(datosTicket.rfc)}</div>`;
        if (datosTicket.direccion) html += `<div class="t-centro">${esc(datosTicket.direccion)}</div>`;
        if (datosTicket.telefono)  html += `<div class="t-centro">Tel: ${esc(datosTicket.telefono)}</div>`;
    }

    const ahora = new Date();
    const fechaHoy = ahora.toLocaleDateString('es-MX', { day: '2-digit', month: '2-digit', year: 'numeric' })
        + ' ' + ahora.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', hour12: false });
    html += `
        <div class="t-linea"></div>
        <div class="t-centro t-bold">ESTADO DE CUENTA</div>
        <div class="t-linea"></div>
        <div class="t-fila"><span>Fecha:</span><span>${esc(fechaHoy)}</span></div>
        <div class="t-fila"><span>Cliente:</span><span style="text-align:right;">${esc(nombreCliente)}</span></div>
        <div class="t-linea"></div>
        <div class="t-centro t-bold">COMPRAS A CRÉDITO PENDIENTES</div>`;

    const _hoy = new Date();
    const hoyIso = _hoy.getFullYear() + '-' + String(_hoy.getMonth() + 1).padStart(2, '0') + '-' + String(_hoy.getDate()).padStart(2, '0');
    let totalSaldo = 0, totalMora = 0, hayVencido = false;
    creditos.forEach(cr => {
        const saldo   = parseFloat(cr.saldo_pendiente) || 0;
        const mora    = parseFloat(cr.mora_acumulada)  || 0;
        const abonado = parseFloat(cr.total_abonado)   || 0;
        const vencido = cr.estado === 'Vencido';
        totalSaldo += saldo;
        totalMora  += mora;
        if (vencido) hayVencido = true;
        const etiqueta = cr.folio ? 'Folio ' + cr.folio : 'Crédito #' + (parseInt(cr.credito_id, 10) || 0);
        html += `
        <div class="t-linea"></div>
        <div class="t-fila t-bold"><span>${esc(etiqueta)}</span><span>${esc(fechaCorta(cr.fecha_venta || cr.created_at))}</span></div>`;
        (cr.productos || []).forEach(p => {
            const cant = Number.isInteger(p.cantidad) ? p.cantidad : parseFloat(p.cantidad).toFixed(2).replace(/\.?0+$/, '');
            html += `<div style="font-size:10px;">${esc(cant)} x ${esc(p.nombre)}</div>`;
        });
        html += `<div class="t-fila"><span>Monto original</span><span>${dinero(cr.monto_total)}</span></div>`;
        if (abonado > 0.001) html += `<div class="t-fila"><span>Abonado</span><span>-${dinero(abonado)}</span></div>`;
        if (mora > 0.001)    html += `<div class="t-fila"><span>Mora (incluida)</span><span>+${dinero(mora)}</span></div>`;
        html += `<div class="t-fila t-bold"><span>Saldo</span><span>${dinero(saldo)}</span></div>`;
        if (vencido) {
            // Tras cobrar la mora, fecha_limite se recorre 15 dias adelante: si esa fecha ya es futura NO es
            // cuando vencio sino cuando se cobrara la siguiente mora.
            const proxima = cr.fecha_limite && String(cr.fecha_limite).slice(0, 10) >= hoyIso;
            html += `<div class="t-fila t-bold"><span>VENCIDO${cr.fecha_limite && !proxima ? ' el ' + esc(fechaCorta(cr.fecha_limite)) : ''}</span><span></span></div>`;
            if (proxima) html += `<div class="t-fila"><span>Próxima mora</span><span>${esc(fechaCorta(cr.fecha_limite))}</span></div>`;
        } else if (cr.fecha_limite) {
            html += `<div class="t-fila"><span>Fecha límite</span><span>${esc(fechaCorta(cr.fecha_limite))}</span></div>`;
        }
    });

    html += `
        <div class="t-linea"></div>
        <div class="t-fila t-bold t-grande"><span>TOTAL ADEUDADO</span><span>${dinero(totalSaldo)}</span></div>`;
    if (totalMora > 0.001) {
        html += `<div class="t-fila" style="font-size:10px;"><span>Incluye mora de</span><span>${dinero(totalMora)}</span></div>`;
    }
    if (hayVencido) {
        html += `<div class="t-centro t-bold" style="margin-top:4px;">Tiene saldo vencido</div>`;
    }
    html += `
        <div class="t-linea"></div>
        <div class="t-fila"><span>Impreso por:</span><span>${esc(cajeroNombre)}</span></div>
        <div class="t-linea"></div>
        <div class="t-centro">${esc(datosTicket.ticket_pie || 'Gracias por su preferencia')}</div>`;

    elTicket.innerHTML = html;
}

function seleccionarMetodoAb(metodo, btn) {
    _metodoPagoAb = metodo;
    document.getElementById('abMetodoPago').value = metodo;
    document.querySelectorAll('.ab-metodo-btn').forEach(b => b.classList.remove('selected'));
    btn.classList.add('selected');
    document.querySelectorAll('.ab-campos-pago').forEach(c => c.classList.remove('visible'));
    document.getElementById('abHiddenEf').value   = '0';
    document.getElementById('abHiddenTerm').value = '0';
    if (metodo === 'Efectivo')      document.getElementById('abCamposEfectivo').classList.add('visible');
    if (metodo === 'Terminal')      document.getElementById('abCamposTerminal').classList.add('visible');
    if (metodo === 'Transferencia') document.getElementById('abCamposTransferencia').classList.add('visible');
    if (metodo === 'Mixto') {
        document.getElementById('abCamposMixto').classList.add('visible');
        document.getElementById('abMixtoEf').value   = '';
        document.getElementById('abMixtoTerm').value = '0.00';
    }
    actualizarComisionAb();
    verificarPagoAb();
}

function calcularCambioAb() {
    const monto    = parseFloat(document.getElementById('abMonto').value) || 0;
    const recibido = parseFloat(document.getElementById('abRecibido').value) || 0;
    const falta    = monto - recibido;
    const labelEl  = document.getElementById('abCambioLabel');
    const valEl    = document.getElementById('abCambioVal');
    if (recibido <= 0) {
        labelEl.textContent = 'Cambio'; valEl.textContent = '$0.00'; valEl.style.color = '#2e7d32';
    } else if (falta > 0.001) {
        labelEl.textContent = 'Falta'; valEl.textContent = '$' + falta.toFixed(2); valEl.style.color = '#c0392b';
    } else {
        labelEl.textContent = 'Cambio'; valEl.textContent = '$' + Math.abs(falta).toFixed(2); valEl.style.color = '#2e7d32';
    }
    document.getElementById('abHiddenEf').value = recibido.toFixed(2);
    verificarPagoAb();
}

// [FEATURE-FOLIO-TERMINAL] Folio capturado en el panel visible (Terminal o Mixto).
function folioTerminalAb() {
    const id = _metodoPagoAb === 'Mixto' ? 'abMixtoFolio' : 'abFolioTerminal';
    return String(document.getElementById(id)?.value || '').trim();
}

function calcularMixtoAb() {
    const monto = parseFloat(document.getElementById('abMonto').value) || 0;
    const ef    = parseFloat(document.getElementById('abMixtoEf').value) || 0;
    let termDisplay = 0, com = 0;
    if (ef > 0 && ef < monto) {
        const resto = monto - ef;
        com         = resto * (COMISION_PCT / 100);
        termDisplay = resto + com;
    }
    document.getElementById('abMixtoTerm').value = termDisplay.toFixed(2);
    const totalRefEl = document.getElementById('abMixtoTotalRef');
    if (totalRefEl) totalRefEl.textContent = '$' + monto.toFixed(2);
    const comEl = document.getElementById('abMixtoComision');
    if (comEl) comEl.textContent = '$' + com.toFixed(2);
    document.getElementById('abHiddenEf').value   = ef.toFixed(2);
    document.getElementById('abHiddenTerm').value = termDisplay.toFixed(2);
    const maxMonto = parseFloat(document.getElementById('abMonto').max) || 0;
    document.getElementById('btnSubmitAbono').disabled =
        !CAJA_ABIERTA || monto <= 0 || ef <= 0 || ef >= monto || (maxMonto > 0 && monto > maxMonto + 0.001)
        || folioTerminalAb() === '';
}

function actualizarComisionAb() {
    if (COMISION_PCT <= 0 || _metodoPagoAb !== 'Terminal') return;
    const monto = parseFloat(document.getElementById('abMonto').value) || 0;
    const com   = Math.round(monto * COMISION_PCT / 100 * 100) / 100;
    const comEl = document.getElementById('abComisionMonto');
    const totEl = document.getElementById('abTotalTerminal');
    if (comEl) comEl.textContent = '$' + com.toFixed(2);
    if (totEl) totEl.textContent = '$' + (monto + com).toFixed(2);
}

function verificarPagoAb() {
    actualizarComisionAb();
    const btn      = document.getElementById('btnSubmitAbono');
    const errEl    = document.getElementById('abMontoError');
    const monto    = parseFloat(document.getElementById('abMonto').value) || 0;
    const maxMonto = parseFloat(document.getElementById('abMonto').max) || 0;

    if (maxMonto > 0 && monto > maxMonto + 0.001) {
        if (errEl) { errEl.textContent = 'Excede el total pendiente ($' + maxMonto.toFixed(2) + ')'; errEl.style.display = 'block'; }
        btn.disabled = true;
        return;
    }
    if (errEl) errEl.style.display = 'none';

    if (!CAJA_ABIERTA || !_metodoPagoAb || monto <= 0) { btn.disabled = true; return; }

    if (_metodoPagoAb === 'Efectivo') {
        const recibido = parseFloat(document.getElementById('abRecibido').value) || 0;
        btn.disabled = recibido < monto - 0.001;
        return;
    }
    if (_metodoPagoAb === 'Transferencia') {
        btn.disabled = String(document.getElementById('abCampoRef').value || '').trim() === '';
        return;
    }
    if (_metodoPagoAb === 'Mixto') {
        calcularMixtoAb();
        return;
    }
    btn.disabled = folioTerminalAb() === ''; // Terminal: requiere folio del voucher
}

function submitAbono(e) {
    e.preventDefault();
    const btn  = document.getElementById('btnSubmitAbono');
    document.getElementById('abHiddenFolio').value =
        (_metodoPagoAb === 'Terminal' || _metodoPagoAb === 'Mixto') ? folioTerminalAb() : '';
    const data = new FormData(document.getElementById('formAbono'));
    data.append('action', 'registrar_abono');
    data.append('cliente_id', _clienteIdActual);
    btn.disabled = true;
    btn.textContent = 'Registrando...';
    document.getElementById('abMsgErr').style.display = 'none';

    CobroSeguro.enviar('pago', 'abonos.php', data, <?= intval($sucursalVista) ?>)
        .then(res => {
            if (res.ok) {
                if (res.repetida) document.getElementById('abMsgOk').textContent = 'Este pago ya había quedado registrado a las ' + res.hora + ' (folio ' + res.folio + '). No se cobró otra vez.';
                document.getElementById('abMsgOk').style.display = 'block';
                // [FEATURE-TICKET-ABONO] Imprimir automaticamente el comprobante; el reload se
                // retrasa para dar tiempo a que abra el dialogo de impresion.
                if (res.folio) imprimirTicketAbono(res.folio, res.periodo);
                setTimeout(() => location.reload(), 2200);
            } else {
                btn.disabled = false;
                btn.textContent = 'Registrar pago';
                document.getElementById('abMsgErr').textContent = res.error || 'Error al registrar.';
                document.getElementById('abMsgErr').style.display = 'block';
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.textContent = 'Registrar pago';
            document.getElementById('abMsgErr').textContent = err.message || 'Error de conexion.';
            document.getElementById('abMsgErr').style.display = 'block';
        });
}

document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (document.getElementById('modalAbonarOverlay').classList.contains('visible')) { cerrarAbonar(); return; }
    cerrarModal();
});

<?php if ($deepLinkCliente): ?>
// [REWRITE-ABONOS] Entrada directa desde admin/creditos.php ("Ver abonos" -> ?ver=<credito_id>)
abrirDetalles(<?= intval($deepLinkCliente['cliente_id']) ?>, <?= json_encode($deepLinkCliente['nombre_completo'], JSON_UNESCAPED_UNICODE) ?>);
<?php endif; ?>
</script>
<script src="../includes/seleccionar_cantidad.js?v=3"></script>
<script src="../includes/cobro_seguro.js?v=1"></script>
<!-- [FEATURE-CANCELAR-ABONO] ventanas para cancelar un pago (compartidas por las 4 pantallas de pagos) -->
<script>window.AB_CANCEL = { url: 'abonos.php', token: <?= json_encode($_SESSION['csrf_token'] ?? '') ?> };</script>
<script src="../includes/abonos_cancelar.js?v=5"></script>
<script src="../includes/anti_doble_envio.js"></script>
</body>
</html>
