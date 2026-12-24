<?php
// [FIX-VENTA-REPETIDA] Si la venta se guardaba pero la respuesta no llegaba a la pantalla (se fue el internet un
// instante), al picar Cobrar otra vez se registraba DOS veces. Ahora la pantalla manda una clave por venta
// (cobro_uid) y aqui se recuerda, en la sesion, con que venta quedo: si la misma clave vuelve a llegar no se vende de
// nuevo, se contesta con la que ya existe. Mismo metodo que ya usan los movimientos de caja (mov_uid).
// Lo mismo para los pagos de credito (abonos), al final de este archivo.

const VENTA_UNICA_SEGUNDOS = 900; // la pantalla olvida la clave antes que el servidor (ver cobro_seguro.js)

function ventaUnicaClave(): string {
    $u = is_scalar($_POST['cobro_uid'] ?? null) ? (string)$_POST['cobro_uid'] : '';
    return preg_match('/^[0-9a-f]{32}$/', $u) ? $u : '';
}

// Si esta clave ya se cobro, contesta con esa venta y termina. Se llama dos veces: al inicio y ya con el candado del
// folio (por si el primer intento seguia trabajando cuando llego el segundo).
function responderSiVentaRepetida(PDO $pdo, string $metodoPago, ?string $candado = null): void {
    $uid = ventaUnicaClave();
    if ($uid === '' || empty($_POST['_ajax'])) return;
    @session_start();
    $previa = $_SESSION['ventas_uids'][$uid] ?? null;
    session_write_close();
    if (!is_array($previa) || time() - $previa['t'] > VENTA_UNICA_SEGUNDOS) return;

    $s = $pdo->prepare("SELECT venta_id, folio, metodo_pago, DATE_FORMAT(created_at, '%H:%i') AS hora FROM ventas WHERE venta_id = ? AND usuario_id = ?");
    $s->execute([$previa['id'], $_SESSION['usuario_id']]);
    $v = $s->fetch(PDO::FETCH_ASSOC);
    if (!$v) return;
    if ($candado !== null) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($candado) . ")");

    header('Content-Type: application/json');
    if ($v['metodo_pago'] === $metodoPago) {
        echo json_encode(['ok' => true, 'venta_id' => $v['venta_id'], 'repetida' => true, 'folio' => $v['folio'], 'hora' => $v['hora']]);
    } else {
        echo json_encode(['ok' => false, 'ya_registrada' => true, 'error' => 'Esta venta ya había quedado registrada a las ' . $v['hora']
            . ' con el folio ' . $v['folio'] . ' (' . $v['metodo_pago'] . '). Revísala en Historial de ventas antes de cobrarla otra vez.']);
    }
    exit();
}

// Despues del commit y antes de soltar el candado del folio.
function recordarVentaUnica($ventaId): void {
    $uid = ventaUnicaClave();
    if ($uid === '') return;
    @session_start();
    $usados = is_array($_SESSION['ventas_uids'] ?? null) ? $_SESSION['ventas_uids'] : [];
    $usados[$uid] = ['id' => intval($ventaId), 't' => time()];
    if (count($usados) > 60) $usados = array_slice($usados, -30, null, true);
    $_SESSION['ventas_uids'] = $usados;
    session_write_close();
}

// Pagos de credito. Las 4 pantallas de pagos dejan la sesion abierta, asi que dos envios de la misma persona ya se
// atienden uno por uno: basta revisar al inicio. Si ese pago ya se cancelo, el reintento es un pago nuevo.
function responderSiAbonoRepetido(PDO $pdo): void {
    $uid = ventaUnicaClave();
    $previo = $uid !== '' ? ($_SESSION['abonos_uids'][$uid] ?? null) : null;
    if (!is_array($previo) || time() - $previo['t'] > VENTA_UNICA_SEGUNDOS) return;

    $vigente = abonosCancelacionDisponible($pdo) ? 'AND a.cancelado_en IS NULL' : '';
    $s = $pdo->prepare("SELECT MIN(DATE_FORMAT(a.created_at, '%H:%i')) FROM abonos a JOIN creditos c ON c.credito_id = a.credito_id
        WHERE a.folio = ? AND c.cliente_id = ? AND a.created_at >= NOW() - INTERVAL 1 HOUR $vigente");
    $s->execute([$previo['folio'], $previo['cliente']]);
    $hora = $s->fetchColumn();
    if (!$hora) return;

    $metodo = is_scalar($_POST['metodo_pago'] ?? null) ? (string)$_POST['metodo_pago'] : '';
    if ($metodo === $previo['metodo']) {
        echo json_encode(['ok' => true, 'folio' => $previo['folio'], 'periodo' => $previo['periodo'], 'repetida' => true, 'hora' => $hora]);
    } else {
        echo json_encode(['ok' => false, 'ya_registrada' => true, 'error' => 'Este pago ya había quedado registrado a las ' . $hora
            . ' con el folio ' . $previo['folio'] . ' (' . $previo['metodo'] . '). Revisa los pagos del cliente antes de cobrarlo otra vez.']);
    }
    exit();
}

// Despues del commit del pago.
function recordarAbonoUnico(int $clienteId, string $metodo, string $folio, string $periodo): void {
    $uid = ventaUnicaClave();
    if ($uid === '') return;
    $usados = is_array($_SESSION['abonos_uids'] ?? null) ? $_SESSION['abonos_uids'] : [];
    $usados[$uid] = ['cliente' => $clienteId, 'metodo' => $metodo, 'folio' => $folio, 'periodo' => $periodo, 't' => time()];
    if (count($usados) > 60) $usados = array_slice($usados, -30, null, true);
    $_SESSION['abonos_uids'] = $usados;
}
