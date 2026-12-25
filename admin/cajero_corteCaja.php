<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once __DIR__ . '/_admin_sidebar.php';
verificarSesion();
verificarRol(['Administrador', 'Cajero', 'Inventario/Cajero']);
require_once '../includes/topbar_info.php';
require_once '../includes/caja_abierta.php';
require_once __DIR__ . '/_admin_sucursal_filtro.php';

if ($sucursalVista === 0) {
    header('Location: cajero_inicio.php?msg=sinCaja');
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM cajas WHERE usuario_id = ? AND sucursal_id = ? AND estado = 'Abierta' ORDER BY abierta_en DESC LIMIT 1");
$stmt->execute([$_SESSION['usuario_id'], $sucursalVista]);
$caja = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$caja) {
    header('Location: cajero_inicio.php?msg=sinCaja');
    exit();
}

// [FIX-CORTE-SIMULTANEO] Al cerrar, la caja se aparta ANTES de sumar (ver includes/caja_abierta.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST') apartarCajaParaCorte($pdo, $caja['caja_id']);

// Resumen de ventas de la caja actual
$stmtVentas = $pdo->prepare("
    SELECT
        COUNT(*) AS total_ventas,
        COALESCE(SUM(total),0) AS total_cobrado,
        COALESCE(SUM(CASE WHEN metodo_pago='Efectivo' THEN total ELSE 0 END),0) AS ef,
        COALESCE(SUM(CASE WHEN metodo_pago='Terminal' THEN total ELSE 0 END),0) AS term,
        COALESCE(SUM(CASE WHEN metodo_pago='Credito'      OR metodo_pago='Crédito' THEN total ELSE 0 END),0) AS cred,
        COALESCE(SUM(CASE WHEN metodo_pago='Mixto' THEN monto_efectivo ELSE 0 END),0) AS mixto_ef,
        COALESCE(SUM(CASE WHEN metodo_pago='Mixto' THEN monto_terminal ELSE 0 END),0) AS mixto_term,
        COALESCE(SUM(CASE WHEN metodo_pago='Transferencia' THEN total ELSE 0 END),0) AS transf,
        COALESCE(SUM(comision_terminal),0) AS comisiones
    FROM ventas
    WHERE caja_id = ? AND estado IN ('Completada', 'Modificado', 'Devuelto')
");
$stmtVentas->execute([$caja['caja_id']]);
$resumen = $stmtVentas->fetch(PDO::FETCH_ASSOC);

// Ventas pendientes sin liquidar — del USUARIO, no solo de la caja actual
$stmtPend = $pdo->prepare("SELECT COUNT(*) FROM ventas WHERE usuario_id = ? AND estado = 'Pendiente'");
$stmtPend->execute([$_SESSION['usuario_id']]);
$ventasPendientes = $stmtPend->fetchColumn();

// Movimientos de caja (retiros e ingresos) del turno actual
$stmtMov = $pdo->prepare("
    SELECT tipo, monto, nota, created_at
    FROM movimientos_caja
    WHERE caja_id = ?
    ORDER BY created_at ASC
");
$stmtMov->execute([$caja['caja_id']]);
$movimientos = $stmtMov->fetchAll(PDO::FETCH_ASSOC);

// Separar ingresos: efectivo vs terminal/transferencia (no cuentan como físico en caja)
$ingresosCash   = array_filter($movimientos, fn($m) => $m['tipo'] === 'Ingreso' && !preg_match('/\[(Terminal|Transferencia)\]$/', $m['nota']));
$ingresosNoCash = array_filter($movimientos, fn($m) => $m['tipo'] === 'Ingreso' &&  preg_match('/\[(Terminal|Transferencia)\]$/', $m['nota']));
$totalIngresosCash   = array_sum(array_column(array_values($ingresosCash),   'monto'));
$totalIngresosNoCash = array_sum(array_column(array_values($ingresosNoCash), 'monto'));
$totalIngresos       = $totalIngresosCash + $totalIngresosNoCash;
// Retiros: los reembolsos por devolución SIEMPRE se entregan en efectivo, así que los
// retiros de devolución cuentan como salida de caja física. Los retiros con sufijo
// [Terminal]/[Transferencia] son solo registros antiguos y se mantienen excluidos.
$retirosCash         = array_filter($movimientos, fn($m) => $m['tipo'] === 'Retiro' && !preg_match('/\[(Terminal|Transferencia)\]$/', $m['nota'] ?? ''));
$retirosNoCash       = array_filter($movimientos, fn($m) => $m['tipo'] === 'Retiro' &&  preg_match('/\[(Terminal|Transferencia)\]$/', $m['nota'] ?? ''));
$totalRetiros        = array_sum(array_column(array_values($retirosCash),   'monto'));
$totalRetirosNoCash  = array_sum(array_column(array_values($retirosNoCash), 'monto'));

// Efectivo esperado = apertura + ventas en efectivo + ingresos en efectivo - retiros en efectivo
// [FIX-CORTE-DEVOLUCION-OTRA-CAJA] +/- devoluciones de ventas de esta caja cuyo dinero se movio en otra (ver includes/caja_abierta.php)
[$devPagadasEnOtra, $devCanceladasEnOtra] = ajusteDevolucionesOtraCaja($pdo, $caja['caja_id']);
$efectivoEsperado = floatval($caja['monto_apertura'])
                  + floatval($resumen['ef'])
                  + floatval($resumen['mixto_ef'])
                  + $totalIngresosCash
                  - $totalRetiros
                  + $devPagadasEnOtra
                  - $devCanceladasEnOtra;

// Procesar cierre
$errores = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verificar CSRF antes de procesar el cierre de caja
    requerirCSRF($_POST['_token'] ?? '', 'cajero_corteCaja.php');
    // Verificar que el campo no esté vacío antes de convertir a float.
    // floatval('') = 0.0, lo que permitía cerrar sin escribir nada.
    $monto_cierre_raw = is_scalar($_POST['monto_cierre'] ?? null) ? $_POST['monto_cierre'] : '';
    // [FIX-MEDIO-D3-09] Antes se guardaba en la MISMA columna "observaciones" que ya
    // tenia las notas de apertura, borrandolas sin dejar rastro. Ahora las de cierre van
    // a su propia columna (observaciones_cierre) y las de apertura ya no se tocan.
    $observaciones_cierre = trim(is_scalar($_POST['observaciones'] ?? null) ? (string)$_POST['observaciones'] : '');

    if ($monto_cierre_raw === '') {
        $errores[] = 'El monto contado es obligatorio. Escribe la cantidad que encontraste en caja.';
        $monto_cierre = 0.0;
    } else {
        $monto_cierre = floatval($monto_cierre_raw);
        if ($monto_cierre < 0) $errores[] = 'El monto contado no puede ser negativo.';
        // [FIX-CONSISTENCIA] Mismo problema que ya se corrigio en cajero_abrirCaja.php
        // (monto_apertura > 50000): cajas.monto_cierre es DECIMAL(10,2), y sin este tope un
        // error de captura (un digito de mas) lanzaba una PDOException sin capturar al
        // chocar con el limite de la columna — HTTP 500 crudo en vez de un mensaje claro.
        elseif ($monto_cierre > 500000) $errores[] = 'El monto contado no puede ser mayor a $500,000.00. Verifica la cantidad capturada.';
    }

    if (empty($errores)) {
        $diferencia = $monto_cierre - $efectivoEsperado;

        // "AND estado = 'Abierta'": un doble envio del formulario (doble clic, reenvio)
        // ya no sobrescribe el corte con otro monto.
        $stmtCierre = $pdo->prepare("
            UPDATE cajas SET
                estado = 'Cerrada',
                monto_cierre = ?,
                monto_esperado = ?,
                diferencia = ?,
                observaciones_cierre = ?,
                cerrada_en = NOW()
            WHERE caja_id = ? AND estado = 'Abierta'
        ");
        $stmtCierre->execute([$monto_cierre, $efectivoEsperado, $diferencia, $observaciones_cierre, $caja['caja_id']]);
        $pdo->commit();

        // [FIX-MEDIO-D3-07] Antes se redirigia a "cajaCerrada" sin verificar si el UPDATE
        // realmente afecto una fila. Si dos peticiones de cierre llegaban casi juntas (doble
        // clic en dos pestañas, o un reenvio tras timeout), ambas pasaban la lectura inicial
        // de $caja con estado='Abierta', pero solo la primera UPDATE (con el guard
        // "AND estado='Abierta'") afectaba una fila real — la segunda afectaba 0 filas y
        // aun asi mostraba el mismo mensaje de exito, ocultando que su monto contado nunca
        // se guardo.
        if ($stmtCierre->rowCount() === 0) {
            header('Location: cajero_inicio.php?msg=error_ya_cerrada');
            exit();
        }

        header('Location: cajero_inicio.php?msg=cajaCerrada');
        exit();
    }
    $pdo->rollBack(); // no se cerro (monto invalido): se suelta la caja
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Corte de Caja — Ferretería Aldrete</title>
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
    .content { flex: 1; padding: 28px; overflow-y: auto; display: grid; grid-template-columns: 1fr 400px; gap: 20px; align-items: start; }
    .card { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 22px; }
    .card h2 { font-size: 16px; font-weight: 600; color: #222; margin: 0 0 18px; }
    .card h3 { font-size: 14px; font-weight: 600; color: #333; margin: 0 0 14px; }
    .seccion { margin-bottom: 22px; padding-bottom: 22px; border-bottom: 0.5px solid #f0f0f0; }
    .seccion:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
    .fila { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; font-size: 13px; color: #555; border-bottom: 0.5px solid #f9f9f9; }
    .fila:last-child { border-bottom: none; }
    .fila.subtotal { font-weight: 600; color: #333; }
    .fila.total-ef { font-size: 15px; font-weight: 700; color: #222; border-top: 1px solid #eee; padding-top: 12px; margin-top: 4px; }
    .fila.positivo span:last-child { color: #2e7d32; font-weight: 700; }
    .fila.negativo span:last-child { color: #c0392b; font-weight: 700; }
    .alerta-pend { background: #e3f2fd; border: 1px solid #bbdefb; border-radius: 8px; padding: 12px 16px; font-size: 13px; color: #1565c0; margin-bottom: 18px; }
    .errores { background: #fdecea; color: #c0392b; padding: 12px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 16px; border-left: 3px solid #c0392b; }
    .form-group { margin-bottom: 16px; }
    .form-group label { display: block; font-size: 13px; color: #555; margin-bottom: 6px; font-weight: 600; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; font-family: Arial, sans-serif; }
    .form-group input:focus, .form-group textarea:focus { outline: none; border-color: #14ace7; }
    .form-group textarea { min-height: 80px; resize: vertical; }
    .diferencia-preview { border-radius: 8px; padding: 14px 16px; margin-bottom: 18px; font-size: 14px; font-weight: 600; text-align: center; display: none; }
    .dif-cuadrado { background: #e8f5e9; color: #2e7d32; }
    .dif-faltante { background: #fdecea; color: #c0392b; }
    .dif-sobrante { background: #fff8e1; color: #1565c0; }
    .btn-cerrar { width: 100%; background: #c0392b; color: white; border: none; padding: 14px; border-radius: 8px; font-size: 15px; font-weight: 700; cursor: pointer; }
    .btn-cerrar:hover { background: #a93226; }
    .turno-info { background: #f9f9f9; border-radius: 8px; padding: 14px 16px; margin-bottom: 18px; font-size: 13px; }
    .turno-info strong { display: block; font-size: 15px; color: #222; margin-bottom: 4px; }
    .turno-info span { color: #888; }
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
        .content > div + div { margin-top: 12px; }
        .card { overflow-x: auto; }
        th, td { padding: 8px 10px; font-size: 12px; }
        .form-group input, .form-group select, .form-group textarea { font-size: 16px; }
        .logout-btn { padding: 5px 10px; font-size: 11px; }
    }
    </style>

<?php renderAdminSidebar('cajero_corte_caja'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Corte de Caja — <?= htmlspecialchars($nombreSucursalVista) ?></h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <!-- Resumen del turno -->
        <div>
            <div class="card">
                <h2>Resumen del turno #<?= $caja['numero_turno'] ?></h2>

                <div class="turno-info">
                    <strong><?= htmlspecialchars($_SESSION['nombre_completo']) ?></strong>
                    <span>Abierta el <?= date('d/m/Y \a \l\a\s H:i', strtotime($caja['abierta_en'])) ?></span>
                </div>

                <?php if ($ventasPendientes > 0): ?>
                <div class="alerta-pend">
                    <?= icono('triangle-alert') ?> Tienes <strong><?= $ventasPendientes ?></strong> venta(s) a domicilio sin liquidar.
                    <a href="cajero_ventasPendientes.php" style="color:#1565c0;font-weight:700;margin-left:6px;">Ver</a>
                </div>
                <?php endif; ?>

                <!-- Ventas -->
                <div class="seccion">
                    <h3>Ventas del turno</h3>
                    <div class="fila"><span>Total de ventas completadas</span><span><?= $resumen['total_ventas'] ?></span></div>
                    <div class="fila"><span>Total cobrado</span><span style="font-weight:700;">$<?= number_format($resumen['total_cobrado'],2) ?></span></div>
                    <?php if (floatval($resumen['comisiones']) > 0): ?>
                    <div class="fila" style="font-size:12px;color:#888;">
                        <span>Incluye comisión de terminal</span>
                        <span>$<?= number_format($resumen['comisiones'],2) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Desglose por método -->
                <div class="seccion">
                    <h3>Desglose por método de pago</h3>
                    <div class="fila"><span>Efectivo directo</span><span>$<?= number_format($resumen['ef'],2) ?></span></div>
                    <div class="fila"><span>Terminal directa</span><span>$<?= number_format($resumen['term'],2) ?></span></div>
                    <div class="fila"><span>Mixto — parte efectivo</span><span>$<?= number_format($resumen['mixto_ef'],2) ?></span></div>
                    <div class="fila"><span>Mixto — parte terminal</span><span>$<?= number_format($resumen['mixto_term'],2) ?></span></div>
                    <?php if (floatval($resumen['transf']) > 0): ?>
                    <div class="fila"><span>Transferencia bancaria</span><span>$<?= number_format($resumen['transf'],2) ?></span></div>
                    <?php endif; ?>
                    <div class="fila"><span>Crédito (no cobrado en caja)</span><span>$<?= number_format($resumen['cred'],2) ?></span></div>
                </div>

                <!-- Movimientos de caja del turno -->
                <?php if (count($movimientos) > 0): ?>
                <div class="seccion">
                    <h3>Movimientos de caja</h3>
                    <?php foreach ($movimientos as $m): ?>
                    <div class="fila <?= $m['tipo'] === 'Ingreso' ? 'positivo' : 'negativo' ?>">
                        <span>
                            <?= $m['tipo'] === 'Ingreso' ? '&#8593;' : '&#8595;' ?>
                            <?= htmlspecialchars($m['tipo']) ?>
                            <span style="font-size:11px;color:#aaa;margin-left:6px;"><?= htmlspecialchars($m['nota']) ?></span>
                        </span>
                        <span><?= $m['tipo'] === 'Ingreso' ? '+' : '-' ?>$<?= number_format($m['monto'],2) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php if (count($movimientos) > 1): ?>
                    <div class="fila subtotal" style="margin-top:4px;">
                        <span>Neto de movimientos</span>
                        <?php $netoMovimientos = $totalIngresos - ($totalRetiros + $totalRetirosNoCash); ?>
                        <span style="color:<?= $netoMovimientos >= 0 ? '#2e7d32' : '#c0392b' ?>;">
                            <?= $netoMovimientos >= 0 ? '+' : '' ?>$<?= number_format($netoMovimientos, 2) ?>
                        </span>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- Efectivo esperado -->
                <div class="seccion">
                    <h3>Efectivo esperado en caja</h3>
                    <div class="fila"><span>Monto de apertura</span><span>$<?= number_format($caja['monto_apertura'],2) ?></span></div>
                    <div class="fila"><span>+ Ventas en efectivo</span><span>$<?= number_format($resumen['ef'],2) ?></span></div>
                    <div class="fila"><span>+ Efectivo de pagos mixtos</span><span>$<?= number_format($resumen['mixto_ef'],2) ?></span></div>
                    <?php if (floatval($resumen['transf']) > 0): ?>
                    <div class="fila" style="font-size:12px;color:#888;"><span><?= icono('arrow-up-right', '', 13) ?> Transferencias bancarias <em style="font-size:11px;">(no entran a caja física)</em></span><span>$<?= number_format($resumen['transf'],2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($totalIngresosCash > 0): ?>
                    <div class="fila positivo"><span>+ Ingresos en efectivo</span><span>+$<?= number_format($totalIngresosCash,2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($totalIngresosNoCash > 0): ?>
                    <div class="fila" style="font-size:12px;color:#888;"><span><?= icono('arrow-up-right', '', 13) ?> Pagos crédito terminal/transferencia <em style="font-size:11px;">(no afectan caja física)</em></span><span>$<?= number_format($totalIngresosNoCash,2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($totalRetiros > 0): ?>
                    <div class="fila negativo"><span>- Retiros de caja (efectivo)</span><span>-$<?= number_format($totalRetiros,2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($devPagadasEnOtra > 0): ?>
                    <div class="fila positivo"><span>+ Devoluciones de tus ventas pagadas en otra caja <em style="font-size:11px;">(ese dinero no salió de aquí)</em></span><span>+$<?= number_format($devPagadasEnOtra,2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($devCanceladasEnOtra > 0): ?>
                    <div class="fila negativo"><span>- Devoluciones canceladas en otra caja <em style="font-size:11px;">(ese dinero entró allá)</em></span><span>-$<?= number_format($devCanceladasEnOtra,2) ?></span></div>
                    <?php endif; ?>
                    <?php if ($totalRetirosNoCash > 0): ?>
                    <div class="fila" style="font-size:12px;color:#888;"><span><?= icono('arrow-down-left', '', 13) ?> Cancelaciones de pagos con terminal/transferencia <em style="font-size:11px;">(y devoluciones antiguas; no restan del físico)</em></span><span>-$<?= number_format($totalRetirosNoCash,2) ?></span></div>
                    <?php endif; ?>
                    <div class="fila total-ef">
                        <span>Total esperado en caja</span>
                        <span>$<?= number_format($efectivoEsperado,2) ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Formulario de cierre -->
        <div>
            <div class="card">
                <h3>Registrar cierre</h3>

                <?php
                // [FIX-MEDIO-D3-08] requerirCSRF() redirige con "?msg=error_token" cuando el
                // token es invalido/expirado, pero esta pagina no mostraba ningun aviso para
                // ese caso — el cierre simplemente no se guardaba y el cajero se quedaba sin
                // saber por que, viendo el mismo formulario vacio otra vez.
                $msgsCorte = [
                    'error_token' => 'Tu sesión expiró o la página estuvo abierta demasiado tiempo. Recarga la página e intenta cerrar la caja de nuevo.',
                ];
                $msgCorte = is_scalar($_GET['msg'] ?? null) ? $_GET['msg'] : '';
                ?>
                <?php if (isset($msgsCorte[$msgCorte])): ?>
                    <div class="errores"><?= htmlspecialchars($msgsCorte[$msgCorte]) ?></div>
                <?php endif; ?>

                <?php if (!empty($errores)): ?>
                    <div class="errores"><?= htmlspecialchars($errores[0]) ?></div>
                <?php endif; ?>

                <form method="POST" onsubmit="return confirmarCierre()">
                    <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <div class="form-group">
                        <label>Monto contado en caja *</label>
                        <input type="number" name="monto_cierre" id="inputMontoCierre"
                            placeholder="0.00" step="0.01" min="0" required
                            oninput="calcularDiferencia(this.value)" autofocus>
                    </div>

                    <!-- Preview de diferencia -->
                    <div class="diferencia-preview" id="difPreview"></div>

                    <div class="form-group">
                        <label>Observaciones del corte (opcional)</label>
                        <textarea name="observaciones" placeholder="Notas sobre el cierre, diferencias, etc..."></textarea>
                    </div>

                    <button class="btn-cerrar" type="submit">
                        Cerrar caja — Turno #<?= $caja['numero_turno'] ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
const efectivoEsperado = <?= $efectivoEsperado ?>;
// Iconos del sistema (en vez de emojis) para el aviso de diferencia al cerrar la caja.
const ICONS = <?= json_encode([
    'cuadrada' => icono('circle-check-big', '', 18),
    'faltante' => icono('triangle-alert', '', 18),
    'sobrante' => icono('pin', '', 18),
]) ?>;

function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }

function calcularDiferencia(val) {
    const contado   = parseFloat(val) || 0;
    const diferencia = contado - efectivoEsperado;
    const div        = document.getElementById('difPreview');

    if (val === '') { div.style.display = 'none'; return; }

    div.style.display = 'block';

    if (Math.abs(diferencia) < 0.01) {
        div.className  = 'diferencia-preview dif-cuadrado';
        div.innerHTML = ICONS.cuadrada + ' Caja cuadrada — Sin diferencia';
    } else if (diferencia < 0) {
        div.className  = 'diferencia-preview dif-faltante';
        div.innerHTML = ICONS.faltante + ` Faltante: $${Math.abs(diferencia).toFixed(2)} (contaste menos de lo esperado)`;
    } else {
        div.className  = 'diferencia-preview dif-sobrante';
        div.innerHTML = ICONS.sobrante + ` Sobrante: $${diferencia.toFixed(2)} (contaste más de lo esperado)`;
    }
}

function confirmarCierre() {
    const raw     = document.getElementById('inputMontoCierre').value.trim();
    const contado = parseFloat(raw);

    if (raw === '' || isNaN(contado)) {
        alert('Escribe el monto que contaste en caja antes de cerrar.');
        return false;
    }
    if (contado === 0 && !confirm('Estás cerrando la caja con $0.00 contados. ¿Es correcto?')) {
        return false;
    }

    const diferencia = contado - efectivoEsperado;
    if (Math.abs(diferencia) > 0.01) {
        const tipo = diferencia < 0 ? 'faltante' : 'sobrante';
        return confirm(`Hay un ${tipo} de $${Math.abs(diferencia).toFixed(2)}. ¿Confirmas el cierre de caja?`);
    }
    return confirm('¿Confirmas el cierre de caja?');
}
</script>
<script src="../includes/seleccionar_cantidad.js?v=3"></script>
<script src="../includes/anti_doble_envio.js"></script>
</body>
</html>
