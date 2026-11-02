<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../config/database.php';
require_once '../includes/topbar_info.php';
require_once '../includes/icons.php';
require_once '../includes/transferencias_lib.php';   // agrupar pedidos de transferencia (folio) y dar formato a cantidades
verificarSesion();
verificarRol(['Administrador', 'Inventario', 'Inventario/Cajero']);

// Productos con stock bajo
$stmtBajo = $pdo->prepare("
    SELECT p.producto_id, p.codigo, p.nombre_producto, ss.stock_actual, ss.stock_minimo
    FROM productos p
    INNER JOIN stock_sucursal ss ON ss.producto_id = p.producto_id AND ss.sucursal_id = ?
    WHERE p.activo = 1 AND ss.activo = 1 AND ss.stock_actual <= ss.stock_minimo
    ORDER BY (ss.stock_actual / NULLIF(ss.stock_minimo,0)) ASC
    LIMIT 10
");
$stmtBajo->execute([$_SESSION['sucursal_id']]);
$stockBajo = $stmtBajo->fetchAll(PDO::FETCH_ASSOC);

// Estadísticas generales
$stmtStats = $pdo->prepare("
    SELECT
        COUNT(*) AS total_productos,
        SUM(CASE WHEN ss.stock_actual <= ss.stock_minimo THEN 1 ELSE 0 END) AS con_stock_bajo,
        SUM(CASE WHEN ss.stock_actual = 0 THEN 1 ELSE 0 END) AS sin_stock,
        COALESCE(SUM(ss.stock_actual * p.precio_compra), 0) AS valor_inventario
    FROM productos p
    INNER JOIN stock_sucursal ss ON ss.producto_id = p.producto_id AND ss.sucursal_id = ?
    WHERE p.activo = 1 AND ss.activo = 1
");
$stmtStats->execute([$_SESSION['sucursal_id']]);
$stats = $stmtStats->fetch(PDO::FETCH_ASSOC);

// Últimos movimientos
$stmtMov = $pdo->prepare("
    SELECT m.tipo, m.cantidad, m.created_at, p.nombre_producto, m.motivo
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    INNER JOIN stock_sucursal ss ON ss.producto_id = p.producto_id AND ss.sucursal_id = ?
    ORDER BY m.created_at DESC
    LIMIT 8
");
$stmtMov->execute([$_SESSION['sucursal_id']]);
$movimientos = $stmtMov->fetchAll(PDO::FETCH_ASSOC);

// Notificaciones de transferencias
$mySuc = $_SESSION['sucursal_id'];

$stmt = $pdo->prepare("
    SELECT t.transferencias_id, t.cantidad,
           COALESCE(p.nombre_producto,'?') AS nombre_producto,
           COALESCE(ss.stock_actual,0) AS mi_stock,
           sd.nombre AS sucursal_destino
    FROM transferencias t
    LEFT JOIN productos p ON t.producto_id = p.producto_id
    LEFT JOIN stock_sucursal ss ON ss.producto_id = t.producto_id AND ss.sucursal_id = ?
    JOIN sucursales sd ON t.sucursal_destino_id = sd.sucursal_id
    WHERE t.sucursal_origen_id = ? AND t.estado = 'Pendiente'
    ORDER BY t.created_at ASC LIMIT 5
");
$stmt->execute([$mySuc, $mySuc]);
$solicitudesPendientes = $stmt->fetchAll(PDO::FETCH_ASSOC);
$transfParaAprobar = count($solicitudesPendientes);

// [FEATURE-ENVIO-DIRECTO] Las alertas de transferencias se cuentan por PEDIDO (todas las filas con el mismo folio), no por producto.
// Los envios directos (el origen manda sin que el destino autorice nada) avisan en el inicio de las dos sucursales:
//   - origen : "listos para enviar" mientras estan en preparacion (Aprobada) hasta que se marcan enviados;
//   - destino: "en preparacion" (aviso, aun no sale) y despues "en camino" (hay que confirmar la recepcion).
$notifPedidos = function (string $where, array $params) use ($pdo) {
    $st = $pdo->prepare("
        SELECT t.transferencias_id, t.folio, t.folio_periodo, t.tipo_pedido, t.cantidad, t.created_at,
               t.sucursal_origen_id, t.sucursal_destino_id, t.usuario_solicita_id,
               COALESCE(p.nombre_producto,'?') AS nombre_producto,
               so.nombre AS sucursal_origen, sd.nombre AS sucursal_destino
        FROM transferencias t
        LEFT JOIN productos p ON t.producto_id = p.producto_id
        JOIN sucursales so ON t.sucursal_origen_id = so.sucursal_id
        JOIN sucursales sd ON t.sucursal_destino_id = sd.sucursal_id
        WHERE $where
        ORDER BY t.created_at ASC, t.transferencias_id ASC
    ");
    $st->execute($params);
    return transfAgruparPedidos($st->fetchAll(PDO::FETCH_ASSOC));
};
$pedidosPorEnviar    = $notifPedidos("t.sucursal_origen_id = ? AND t.estado = 'Aprobada'", [$mySuc]);
$transfParaEnviar    = count($pedidosPorEnviar);
$pedidosEnCamino     = $notifPedidos("t.sucursal_destino_id = ? AND t.estado = 'En tránsito'", [$mySuc]);
$transfParaRecibir   = count($pedidosEnCamino);
// Envios directos que otra sucursal esta preparando para mi (solo aviso: aun no salen, no hay nada que hacer todavia).
$pedidosPreparandose = $notifPedidos("t.sucursal_destino_id = ? AND t.estado = 'Aprobada' AND t.tipo_pedido = 'Directo'", [$mySuc]);

// Transferencias con cantidad modificada por origen que esperan confirmación del destino (mi sucursal)
$stmtMod = $pdo->prepare("
    SELECT t.transferencias_id, t.cantidad,
           COALESCE(p.nombre_producto,'?') AS nombre_producto,
           so.nombre AS sucursal_origen
    FROM transferencias t
    LEFT JOIN productos p ON t.producto_id = p.producto_id
    JOIN sucursales so ON t.sucursal_origen_id = so.sucursal_id
    WHERE t.sucursal_destino_id = ? AND t.estado = 'Modificada'
    ORDER BY t.created_at ASC LIMIT 5
");
$stmtMod->execute([$mySuc]);
$transfModificadas    = $stmtMod->fetchAll(PDO::FETCH_ASSOC);
$transfParaConfirmar  = count($transfModificadas);

$totalTransfAlertas = $transfParaAprobar + $transfParaEnviar + $transfParaRecibir + $transfParaConfirmar;

// Últimas compras a proveedor
$stmtCompras = $pdo->prepare("
    SELECT cp.compras_proveedor_id, cp.total, cp.created_at, p.nombre AS proveedor
    FROM compras_proveedor cp
    JOIN proveedores p ON cp.proveedor_id = p.proveedor_id
    WHERE cp.sucursal_id = ?
    ORDER BY cp.created_at DESC
    LIMIT 5
");
$stmtCompras->execute([$_SESSION['sucursal_id']]);
$ultimasCompras = $stmtCompras->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario — Ferretería Aldrete</title>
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
    .menu-label { padding: 8px 16px 4px; font-size: 10px; color: #14ace7; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px; }
    .divider { height: 1px; background: #f0f0f0; margin: 6px 8px; }
    .sidebar-footer { padding: 12px 16px; border-top: 1px solid #f0f0f0; font-size: 11px; color: #bbb; white-space: nowrap; }
    .main { flex: 1; display: flex; flex-direction: column; overflow: hidden; background: #f7f7f7; }
    .topbar { background: #14ace7; color: white; padding: 0 20px; height: 52px; display: flex; align-items: center; justify-content: space-between; flex-shrink: 0; }
    .topbar-left { display: flex; align-items: center; gap: 12px; }
    .topbar h2 { font-size: 15px; font-weight: 600; }
    .toggle-btn { background: none; border: none; color: white; cursor: pointer; font-size: 20px; padding: 4px 8px; border-radius: 4px; }
    .toggle-btn:hover { background: rgba(255,255,255,0.2); }
    .topbar-right { display: flex; align-items: center; gap: 14px; font-size: 13px; }
    .logout-btn { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.4); color: white; padding: 5px 14px; border-radius: 5px; cursor: pointer; font-size: 12px; }
    .logout-btn:hover { background: rgba(255,255,255,0.3); }
    .content { flex: 1; padding: 24px; overflow-y: auto; }
    .alerta-stock { background: #fdecea; border: 1px solid #ffcdd2; border-radius: 8px; padding: 14px 18px; margin-bottom: 18px; }
    .alerta-stock-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
    .alerta-stock-header h3 { font-size: 14px; font-weight: 700; color: #c0392b; margin: 0; }
    .alerta-stock-header a { font-size: 12px; color: #c0392b; font-weight: 600; text-decoration: none; }
    .alerta-item { display: flex; justify-content: space-between; align-items: center; padding: 7px 0; border-bottom: 0.5px solid #ffcdd2; font-size: 13px; }
    .alerta-item:last-child { border-bottom: none; }
    .alerta-nombre { color: #333; font-weight: 500; }
    .alerta-stock-val { color: #c0392b; font-weight: 700; font-size: 12px; }
    .alerta-minimo { color: #aaa; font-size: 11px; margin-left: 6px; }
    .notif-transf { background: #e3f2fd; border: 1px solid #bbdefb; border-radius: 8px; padding: 12px 18px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: flex-start; font-size: 13px; color: #1565c0; }
    .notif-transf a { color: #1565c0; font-weight: 700; text-decoration: none; white-space: nowrap; margin-left: 16px; }
    .notif-transf-enviar { background: #e8f5e9; border: 1px solid #c8e6c9; border-radius: 8px; padding: 12px 18px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: #2e7d32; }
    .notif-transf-enviar a { color: #2e7d32; font-weight: 700; text-decoration: none; }
    .notif-transf-recibir { background: #f3e5f5; border: 1px solid #e1bee7; border-radius: 8px; padding: 12px 18px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: #6a1b9a; }
    .notif-transf-recibir a { color: #6a1b9a; font-weight: 700; text-decoration: none; }
    .notif-transf-aviso { background: #f1f4f7; border: 1px solid #dde3e9; border-radius: 8px; padding: 12px 18px; margin-bottom: 12px; display: flex; justify-content: space-between; font-size: 13px; color: #4a5560; }
    .notif-transf-aviso a { color: #4a5560; font-weight: 700; text-decoration: none; }
    .notif-tag { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 99px; background: #fff3e0; color: #c25b00; font-size: 10.5px; font-weight: 700; }
    .notif-transf-modificada { background: #e8eaf6; border: 1px solid #c5cae9; border-radius: 8px; padding: 12px 18px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: flex-start; font-size: 13px; color: #283593; }
    .notif-transf-modificada a { color: #283593; font-weight: 700; text-decoration: none; white-space: nowrap; margin-left: 16px; }
    .stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px,1fr)); gap: 14px; margin-bottom: 20px; }
    .stat { background: white; border-radius: 8px; padding: 16px; border: 0.5px solid #e8e8e8; border-top: 3px solid #14ace7; }
    .stat p { font-size: 11px; color: #999; margin: 0 0 6px; text-transform: uppercase; letter-spacing: 0.5px; }
    .stat h3 { font-size: 22px; font-weight: 700; color: #222; margin: 0; }
    .stat small { font-size: 11px; color: #14ace7; }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
    .tabla { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; overflow: hidden; }
    .tabla-header { padding: 14px 18px; border-bottom: 0.5px solid #eee; font-size: 14px; font-weight: 600; color: #333; display: flex; justify-content: space-between; align-items: center; }
    .tabla-header a { font-size: 12px; color: #14ace7; text-decoration: none; font-weight: 400; }
    .tabla-row { padding: 10px 18px; border-bottom: 0.5px solid #f5f5f5; font-size: 13px; color: #555; display: flex; justify-content: space-between; align-items: center; }
    .tabla-row:last-child { border-bottom: none; }
    .badge-tipo { display: inline-block; padding: 2px 7px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .tipo-entrada { background: #e8f5e9; color: #2e7d32; }
    .tipo-salida { background: #fdecea; color: #c0392b; }
    .tipo-ajuste { background: #e3f2fd; color: #1565c0; }
    .tipo-transferencia { background: #f3e5f5; color: #6a1b9a; }
    .accesos { display: grid; grid-template-columns: repeat(3,1fr); gap: 10px; margin-bottom: 20px; }
    .acceso { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 14px; text-decoration: none; display: flex; align-items: center; gap: 10px; transition: border-color 0.15s; }
    .acceso:hover { border-color: #14ace7; }
    .acceso-icon { font-size: 20px; }
    .acceso-label { font-size: 13px; font-weight: 600; color: #333; }
    .acceso-sub { font-size: 11px; color: #aaa; }
</style>

<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <h3>Ferretería Aldrete</h3>
        <p>Inventario</p>
    </div>
    <div class="sidebar-menu">
        <a class="menu-item active" href="inicioInventario.php">Inicio</a>
        <div class="divider"></div>

        <div class="menu-label">Inventario</div>
        <a class="menu-item" href="productos.php">Productos</a>
        <a class="menu-item" href="categorias.php">Categorías</a>
        <a class="menu-item" href="unidades.php">Unidades de medida</a>
        <a class="menu-item" href="entradas.php">Entradas</a>
        <a class="menu-item" href="salidas.php">Salidas y mermas</a>
        <a class="menu-item" href="historial.php">Movimientos</a>
        <div class="divider"></div>

        <div class="menu-label">Proveedores</div>
        <a class="menu-item" href="proveedores.php">Proveedores</a>
        <a class="menu-item" href="compras.php">Compras</a>
        <div class="divider"></div>

        <div class="menu-label">Más</div>
        <a class="menu-item" href="paquetes.php">Paquetes</a>
        <a class="menu-item" href="transferencias.php">Transferencias <?= $totalTransfAlertas>0?"({$totalTransfAlertas})":'' ?></a>
        <a class="menu-item" href="promociones.php">Promociones</a>
        <a class="menu-item" href="masVendidos.php">Más vendidos</a>
    </div>
    <div class="sidebar-footer">v1.0.0</div>
</div>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()">&#9776;</button>
            <h2>Panel de Inventario</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <!-- Alerta de stock bajo -->
        <?php if (count($stockBajo) > 0): ?>
        <div class="alerta-stock">
            <div class="alerta-stock-header">
                <h3>⚠ <?= count($stockBajo) ?> producto(s) con stock bajo</h3>
                <a href="productos.php?stock_bajo=1">Ver todos</a>
            </div>
            <?php foreach ($stockBajo as $p): ?>
            <div class="alerta-item">
                <div>
                    <span class="alerta-nombre"><?= htmlspecialchars($p['nombre_producto']) ?></span>
                    <span style="font-size:11px;color:#aaa;margin-left:6px;"><?= htmlspecialchars($p['codigo']) ?></span>
                </div>
                <div>
                    <span class="alerta-stock-val"><?= number_format($p['stock_actual'],2) ?></span>
                    <span class="alerta-minimo">mín: <?= number_format($p['stock_minimo'],2) ?></span>
                    <a href="entradas.php?producto_id=<?= $p['producto_id'] ?>"
                       style="background:#14ace7;color:white;font-size:11px;padding:2px 8px;border-radius:4px;text-decoration:none;margin-left:8px;">
                       Entrada
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Notificaciones de transferencias -->
        <?php if ($transfParaAprobar > 0): ?>
        <div class="notif-transf">
            <div>
                <div><?= icono('package') ?> <strong><?= $transfParaAprobar ?></strong> solicitud(es) de productos esperando tu aprobacion:</div>
                <?php foreach ($solicitudesPendientes as $sp): ?>
                <div style="font-size:12px;margin-top:5px;padding-left:6px;">
                    &bull; <strong><?= htmlspecialchars($sp['nombre_producto']) ?></strong>
                    &times; <?= number_format($sp['cantidad'], 0) ?>
                    &mdash; Tu stock: <strong style="color:<?= $sp['mi_stock'] < $sp['cantidad'] ? '#c0392b' : '#2e7d32' ?>;"><?= number_format($sp['mi_stock'], 0) ?></strong>
                    <span style="opacity:.65;">(pide: <?= htmlspecialchars($sp['sucursal_destino']) ?>)</span>
                </div>
                <?php endforeach; ?>
            </div>
            <a href="transferencias.php">Ver</a>
        </div>
        <?php endif; ?>
        <?php
        // Pinta un pedido de las alertas: folio, la otra sucursal, etiqueta de envio directo y los primeros productos.
        $lineaPedidoNotif = function (array $pc, string $otraSucursal) {
            $f0 = $pc['filas'][0];
            $esDirNotif = (($f0['tipo_pedido'] ?? 'Solicitud') === 'Directo');
            $nombresNotif = array_map(fn($f) => htmlspecialchars($f['nombre_producto']) . ' &times; ' . transfFmtCant($f['cantidad']), array_slice($pc['filas'], 0, 3)); ?>
                <div style="font-size:12px;margin-top:6px;padding-left:6px;">
                    &bull; <strong><?= $pc['folio'] !== null ? 'Folio ' . htmlspecialchars($pc['folio']) : '#' . intval($f0['transferencias_id']) ?></strong>
                    <span style="opacity:.65;"><?= $otraSucursal === 'destino' ? '(para: ' . htmlspecialchars($f0['sucursal_destino']) . ')' : '(envia: ' . htmlspecialchars($f0['sucursal_origen']) . ')' ?></span>
                    <?php if ($esDirNotif): ?><span class="notif-tag">Envío directo &mdash; no necesita autorización</span><?php endif; ?>
                    <div style="opacity:.85;padding-left:12px;"><?= implode(', ', $nombresNotif) ?><?= count($pc['filas']) > 3 ? ' <span style="opacity:.7;">y ' . (count($pc['filas']) - 3) . ' más</span>' : '' ?></div>
                </div>
        <?php }; ?>
        <?php if ($transfParaEnviar > 0): ?>
        <div class="notif-transf-enviar" style="align-items:flex-start;">
            <div>
                <div><?= icono('circle-check-big') ?> Tienes <strong><?= $transfParaEnviar ?></strong> pedido(s) listos para enviar. Cuando salgan con el repartidor, márcalos como enviados:</div>
                <?php foreach (array_slice($pedidosPorEnviar, 0, 5) as $pc) { $lineaPedidoNotif($pc, 'destino'); } ?>
                <?php if ($transfParaEnviar > 5): ?><div style="font-size:12px;margin-top:6px;padding-left:6px;opacity:.75;">y <?= $transfParaEnviar - 5 ?> pedido(s) más.</div><?php endif; ?>
            </div>
            <a href="transferencias.php" style="white-space:nowrap;margin-left:16px;">Ver transferencias</a>
        </div>
        <?php endif; ?>
        <?php if ($transfParaRecibir > 0): ?>
        <div class="notif-transf-recibir" style="align-items:flex-start;">
            <div>
                <div><?= icono('truck') ?> Tienes <strong><?= $transfParaRecibir ?></strong> pedido(s) en camino. Confirma la recepcion cuando lleguen:</div>
                <?php foreach (array_slice($pedidosEnCamino, 0, 5) as $pc) { $lineaPedidoNotif($pc, 'origen'); } ?>
                <?php if ($transfParaRecibir > 5): ?><div style="font-size:12px;margin-top:6px;padding-left:6px;opacity:.75;">y <?= $transfParaRecibir - 5 ?> pedido(s) más.</div><?php endif; ?>
            </div>
            <a href="transferencias.php" style="white-space:nowrap;margin-left:16px;">Confirmar recepción</a>
        </div>
        <?php endif; ?>
        <?php if (count($pedidosPreparandose) > 0): ?>
        <div class="notif-transf-aviso" style="align-items:flex-start;">
            <div>
                <div><?= icono('package') ?> <strong><?= count($pedidosPreparandose) ?></strong> envío(s) directo(s) se están preparando para tu sucursal (todavía no salen):</div>
                <?php foreach (array_slice($pedidosPreparandose, 0, 5) as $pc) { $lineaPedidoNotif($pc, 'origen'); } ?>
                <?php if (count($pedidosPreparandose) > 5): ?><div style="font-size:12px;margin-top:6px;padding-left:6px;opacity:.75;">y <?= count($pedidosPreparandose) - 5 ?> más.</div><?php endif; ?>
            </div>
            <a href="transferencias.php" style="white-space:nowrap;margin-left:16px;">Ver</a>
        </div>
        <?php endif; ?>
        <?php if ($transfParaConfirmar > 0): ?>
        <div class="notif-transf-modificada">
            <div>
                <div><?= icono('pencil') ?> <strong><?= $transfParaConfirmar ?></strong> transferencia(s) con cantidad modificada esperan tu confirmacion:</div>
                <?php foreach ($transfModificadas as $tm): ?>
                <div style="font-size:12px;margin-top:5px;padding-left:6px;">
                    &bull; <strong><?= htmlspecialchars($tm['nombre_producto']) ?></strong>
                    &times; <?= number_format($tm['cantidad'], 2) ?>
                    <span style="opacity:.65;">(envia: <?= htmlspecialchars($tm['sucursal_origen']) ?>)</span>
                </div>
                <?php endforeach; ?>
            </div>
            <a href="transferencias.php">Revisar</a>
        </div>
        <?php endif; ?>

        <!-- Stats -->
        <div class="stats">
            <div class="stat">
                <p>Total productos</p>
                <h3><?= $stats['total_productos'] ?></h3>
                <small>En esta sucursal</small>
            </div>
            <div class="stat">
                <p>Stock bajo</p>
                <h3 style="color:<?= $stats['con_stock_bajo']>0?'#c0392b':'#2e7d32' ?>;"><?= $stats['con_stock_bajo'] ?></h3>
                <small>Bajo mínimo</small>
            </div>
            <div class="stat">
                <p>Sin stock</p>
                <h3 style="color:<?= $stats['sin_stock']>0?'#c0392b':'#2e7d32' ?>;"><?= $stats['sin_stock'] ?></h3>
                <small>En cero</small>
            </div>
            <div class="stat">
                <p>Valor inventario</p>
                <h3 style="font-size:17px;">$<?= number_format($stats['valor_inventario'],0) ?></h3>
                <small>A precio de compra</small>
            </div>
        </div>

        <!-- Accesos rápidos -->
        <div class="accesos">
            <a class="acceso" href="entradas.php">
                <span class="acceso-icon">📥</span>
                <div><div class="acceso-label">Entradas</div><div class="acceso-sub">Registrar mercancía</div></div>
            </a>
            <a class="acceso" href="salidas.php">
                <span class="acceso-icon">📤</span>
                <div><div class="acceso-label">Salidas</div><div class="acceso-sub">Mermas y ajustes</div></div>
            </a>
            <a class="acceso" href="compras.php">
                <span class="acceso-icon">🛒</span>
                <div><div class="acceso-label">Compras</div><div class="acceso-sub">Pedidos a proveedor</div></div>
            </a>
            <a class="acceso" href="transferencias.php">
                <span class="acceso-icon">🔄</span>
                <div><div class="acceso-label">Transferencias</div><div class="acceso-sub"><?= $totalTransfAlertas>0?$totalTransfAlertas.' pendiente(s)':'Entre sucursales' ?></div></div>
            </a>
            <a class="acceso" href="productos.php">
                <span class="acceso-icon">🔧</span>
                <div><div class="acceso-label">Productos</div><div class="acceso-sub">Ver inventario completo</div></div>
            </a>
            <a class="acceso" href="masVendidos.php">
                <span class="acceso-icon">📊</span>
                <div><div class="acceso-label">Más vendidos</div><div class="acceso-sub">Estadísticas</div></div>
            </a>
        </div>

        <div class="grid-2">
            <!-- Últimos movimientos -->
            <div class="tabla">
                <div class="tabla-header">
                    <span>Últimos movimientos</span>
                    <a href="historial.php">Ver todos</a>
                </div>
                <?php if (count($movimientos) > 0): ?>
                    <?php foreach ($movimientos as $m): ?>
                    <div class="tabla-row">
                        <div>
                            <div style="font-size:13px;color:#333;"><?= htmlspecialchars($m['nombre_producto']) ?></div>
                            <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($m['motivo']??'—') ?></div>
                        </div>
                        <div style="text-align:right;">
                            <span class="badge-tipo tipo-<?= strtolower($m['tipo']) ?>"><?= $m['tipo'] ?></span>
                            <div style="font-size:11px;color:#aaa;margin-top:2px;"><?= date('d/m H:i', strtotime($m['created_at'])) ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="tabla-row"><span style="color:#aaa;">Sin movimientos recientes.</span></div>
                <?php endif; ?>
            </div>

            <!-- Últimas compras -->
            <div class="tabla">
                <div class="tabla-header">
                    <span>Últimas compras a proveedor</span>
                    <a href="compras.php">Ver todas</a>
                </div>
                <?php if (count($ultimasCompras) > 0): ?>
                    <?php foreach ($ultimasCompras as $c): ?>
                    <div class="tabla-row">
                        <div>
                            <div style="font-size:13px;color:#333;"><?= htmlspecialchars($c['proveedor']) ?></div>
                            <div style="font-size:11px;color:#aaa;"><?= date('d/m/Y', strtotime($c['created_at'])) ?></div>
                        </div>
                        <strong style="color:#2e7d32;">$<?= number_format($c['total'],2) ?></strong>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="tabla-row"><span style="color:#aaa;">Sin compras registradas.</span></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }
</script>
</body>
</html>

