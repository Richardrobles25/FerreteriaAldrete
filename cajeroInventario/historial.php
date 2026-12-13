<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
verificarSesion();
verificarRol(['Administrador', 'Inventario', 'Inventario/Cajero']);

$fecha    = is_scalar($_GET['fecha'] ?? null) ? $_GET['fecha'] : date('Y-m-d');
$tipo     = is_scalar($_GET['tipo'] ?? null) ? $_GET['tipo'] : '';
$busqueda = trim(is_scalar($_GET['buscar'] ?? null) ? (string)$_GET['buscar'] : '');

// [FIX-FILTROS-HISTORIAL] Solo fechas reales AAAA-MM-DD entre 2000 y 2100. Al teclear el año en el calendario el navegador
// pasa por 0002, 0020, 0202... y cada uno se mandaba como filtro (resultados "muy diferentes"); una fecha invalida o
// incompleta ahora se ignora. Tipo solo de la lista conocida.
$fechaValidaHist = function ($f) {
    if (!is_string($f) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $mF)) return '';
    return (checkdate((int)$mF[2], (int)$mF[3], (int)$mF[1]) && (int)$mF[1] >= 2000 && (int)$mF[1] <= 2100) ? $f : '';
};
if (!in_array($tipo, ['Entrada', 'Salida', 'Ajuste', 'Transferencia'], true)) $tipo = '';
$fecha = $fechaValidaHist($fecha);

$where  = "WHERE m.sucursal_id = ?";
$params = [$_SESSION['sucursal_id']];

if ($fecha) { $where .= " AND DATE(m.created_at) = ?"; $params[] = $fecha; }
if ($tipo)  { $where .= " AND m.tipo = ?"; $params[] = $tipo; }
// [FIX-BUSQUEDA-HISTORIAL] Busca por nombre O codigo (el buscador viejo filtraba en pantalla cualquier texto de la fila,
// incluido el codigo). addcslashes: un "%" o "_" escrito por el usuario se busca tal cual, no como comodin.
// Varias palabras: cada una debe aparecer (en cualquier orden) en el nombre o en el codigo, p. ej. "blanco cemento".
foreach (array_slice(preg_split('/\s+/u', $busqueda, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8) as $termBus) {
    $likeBus = '%' . addcslashes($termBus, '%_\\') . '%';
    $where  .= " AND (p.nombre_producto LIKE ? OR p.codigo LIKE ?)";
    $params[] = $likeBus; $params[] = $likeBus;
}

require_once '../includes/topbar_info.php';

$stmt = $pdo->prepare("
    SELECT m.*, p.nombre_producto, p.codigo, u.nombre_completo as usuario
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    JOIN usuarios u ON m.usuario_id = u.usuario_id
    $where
    ORDER BY m.created_at DESC
    LIMIT 200
");
$stmt->execute($params);
$movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Resumen
// [FIX-HISTORIAL-TOPE-200] total_movimientos agregado para detectar cuando la tabla de abajo
// (LIMIT 200) se queda corta -- si se limpia el campo fecha, el filtro de fecha se salta por
// completo (linea 18: "if ($fecha)") y se busca en TODO el historico de la sucursal sin avisar
// que solo se muestran los 200 mas recientes. Probado en vivo: sucursal con 295 movimientos
// reales mostraba 200 sin ningun indicio de que faltaban 95.
// [FIX-HISTORIAL-TRANSF-SUMA] La primera pasada de este fix (misma sesion) solo agrego
// 'Ajuste' a la formula, copiando el patron de admin/inventario_masVendidos.php sin revisar
// que admin/historial.php (el reporte global, mas maduro) YA incluia 'Transferencia' tambien
// -- una transferencia entre sucursales SI mueve stock real (confirmado con datos reales:
// stock_anterior != stock_nuevo en las filas tipo=Transferencia). Probado en vivo: mismo
// filtro (fecha 2026-04-30, sucursal 1) daba Entradas=123.00 aqui contra 134.00 en
// admin/historial.php -- 11 de diferencia, exactos a las transferencias de ese dia.
$stmtRes = $pdo->prepare("
    SELECT
        SUM(CASE WHEN m.tipo='Entrada' OR (m.tipo IN ('Ajuste','Transferencia') AND m.stock_nuevo > m.stock_anterior) THEN m.cantidad ELSE 0 END) as total_entradas,
        SUM(CASE WHEN m.tipo='Salida' OR (m.tipo IN ('Ajuste','Transferencia') AND m.stock_nuevo < m.stock_anterior) THEN m.cantidad ELSE 0 END) as total_salidas,
        COUNT(CASE WHEN m.tipo='Ajuste' THEN 1 END) as total_ajustes,
        COUNT(CASE WHEN m.tipo='Transferencia' THEN 1 END) as total_transferencias,
        COUNT(*) as total_movimientos
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    $where
");
$stmtRes->execute($params);
$resumen = $stmtRes->fetch(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Movimientos — Ferretería Aldrete</title>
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
    .content { flex: 1; padding: 24px; overflow-y: auto; }
    .content-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
    .content-header h1 { font-size: 20px; color: #222; font-weight: 600; }
    .filtros { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 16px; margin-bottom: 16px; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
    .filtro-group { display: flex; flex-direction: column; gap: 5px; }
    .filtro-group label { font-size: 11px; color: #888; font-weight: 600; text-transform: uppercase; }
    .filtro-group input, .filtro-group select { padding: 8px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; }
    .filtro-group input:focus, .filtro-group select:focus { outline: none; border-color: #14ace7; }
    .btn-filtrar { background: #14ace7; color: white; border: none; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-limpiar { background: white; color: #666; border: 1px solid #ddd; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-block; }
    .stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px,1fr)); gap: 12px; margin-bottom: 16px; }
    .stat { background: white; border-radius: 8px; padding: 14px; border: 0.5px solid #e8e8e8; border-top: 3px solid #14ace7; }
    .stat p { font-size: 11px; color: #999; margin: 0 0 4px; text-transform: uppercase; }
    .stat h3 { font-size: 20px; font-weight: 700; color: #222; margin: 0; }
    .tabla-wrapper { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; overflow: hidden; }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f9f9f9; }
    th { padding: 11px 14px; text-align: left; font-size: 12px; color: #888; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #eee; }
    td { padding: 11px 14px; font-size: 13px; color: #444; border-bottom: 0.5px solid #f5f5f5; }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: #fafafa; }
    .badge-tipo { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .tipo-entrada { background: #e8f5e9; color: #2e7d32; }
    .tipo-salida { background: #fdecea; color: #c0392b; }
    .tipo-ajuste { background: #e3f2fd; color: #1565c0; }
    .tipo-transferencia { background: #f3e5f5; color: #6a1b9a; }
    .cantidad-entrada { color: #2e7d32; font-weight: 700; }
    .cantidad-salida { color: #c0392b; font-weight: 700; }
    .sin-resultados { padding: 40px; text-align: center; color: #aaa; font-size: 14px; }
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

<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <h3>Ferretería Aldrete</h3>
        <p>Cajero / Inventario</p>
    </div>
    <div class="sidebar-menu">
        <a class="menu-item" href="inicioCajeroInventario.php">Inicio</a>
        <div class="divider"></div>

        <div class="menu-label">Ventas</div>
        <a class="menu-item" href="nuevaVenta.php">Nueva venta</a>
        <a class="menu-item" href="historialVentas.php">Historial de ventas</a>
        <a class="menu-item" href="ventasPendientes.php">Ventas a Domicilio</a>
        <a class="menu-item" href="devoluciones.php">Devoluciones</a>
        <div class="divider"></div>

        <div class="menu-label">Caja</div>
        <a class="menu-item" href="abrirCaja.php">Abrir caja</a>
        <a class="menu-item" href="corteCaja.php">Corte de caja</a>
        <a class="menu-item" href="historialCortes.php">Historial de cortes</a>
        <div class="divider"></div>

        <div class="menu-label">Clientes</div>
        <a class="menu-item" href="clientes.php">Clientes</a>
        <a class="menu-item" href="creditos.php">Créditos</a>
        <div class="divider"></div>

        <div class="menu-label">Inventario</div>
        <a class="menu-item" href="productos.php">Productos</a>
        <a class="menu-item" href="categorias.php">Categorías</a>
        <a class="menu-item" href="unidades.php">Unidades de medida</a>
        <a class="menu-item" href="entradas.php">Entradas</a>
        <a class="menu-item" href="salidas.php">Salidas y mermas</a>
        <a class="menu-item active" href="historial.php">Movimientos</a>
        <div class="divider"></div>

        <div class="menu-label">Proveedores</div>
        <a class="menu-item" href="proveedores.php">Proveedores</a>
        <a class="menu-item" href="compras.php">Compras</a>
        <div class="divider"></div>

        <div class="menu-label">Más</div>
        <a class="menu-item" href="paquetes.php">Paquetes</a>
        <a class="menu-item" href="transferencias.php">Transferencias</a>
        <a class="menu-item" href="promociones.php">Promociones</a>
        <a class="menu-item" href="masVendidos.php">Más vendidos</a>
    </div>
    <div class="sidebar-footer">v1.0.0</div>
</div>
<script>
// Restaurar el scroll del sidebar ANTES de que se pinte el resto de la pagina — si se
// hace hasta el <script> del final, primero se ve el sidebar en 0 y luego "salta" a la
// posicion guardada, dando sensacion de lag. Aqui corre justo despues del sidebar, antes
// de que el navegador tenga que parsear el resto del contenido de la pagina.
(function() {
    var menu = document.querySelector('.sidebar-menu');
    if (!menu) return;
    var saved = sessionStorage.getItem('cajeroInvSidebarScroll');
    if (saved !== null) menu.scrollTop = parseInt(saved, 10) || 0;
    menu.addEventListener('scroll', function() {
        sessionStorage.setItem('cajeroInvSidebarScroll', menu.scrollTop);
    });
})();
</script>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Historial de Movimientos</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php">
                <button class="logout-btn" type="submit">Cerrar sesión</button>
            </form>
        </div>
    </div>

    <div class="content">
        <div class="content-header">
            <h1>Movimientos de inventario</h1>
        </div>

        <form method="GET">
            <div class="filtros">
                <div class="filtro-group">
                    <label>Buscar producto</label>
                    <input type="text" name="buscar" placeholder="Nombre..." value="<?= htmlspecialchars($busqueda) ?>" style="width:160px;" title="Busca por nombre o código en todo el historial" data-busqueda-servidor data-no-auto>
                </div>
                <div class="filtro-group">
                    <label>Fecha</label>
                    <input type="date" name="fecha" value="<?= htmlspecialchars($fecha) ?>">
                </div>
                <div class="filtro-group">
                    <label>Tipo</label>
                    <select name="tipo">
                        <option value="">Todos</option>
                        <option value="Entrada" <?= $tipo==='Entrada'?'selected':'' ?>>Entrada</option>
                        <option value="Salida" <?= $tipo==='Salida'?'selected':'' ?>>Salida</option>
                        <option value="Ajuste" <?= $tipo==='Ajuste'?'selected':'' ?>>Ajuste</option>
                        <option value="Transferencia" <?= $tipo==='Transferencia'?'selected':'' ?>>Transferencia</option>
                    </select>
                </div>
                <button class="btn-filtrar" type="submit">Filtrar</button>
                <?php if ($fecha || $tipo || $busqueda): ?>
                    <a class="btn-limpiar" href="historial.php">Limpiar</a>
                <?php endif; ?>
            </div>
        </form>

        <!-- [FIX-BUSQUEDA-HISTORIAL] zona que se vuelve a pedir al servidor al escribir en "Buscar producto" -->
        <div id="resultadosHistorial">
        <div class="stats">
            <div class="stat"><p>Entradas</p><h3><?= number_format(floatval($resumen['total_entradas']),2) ?></h3></div>
            <div class="stat"><p>Salidas</p><h3><?= number_format(floatval($resumen['total_salidas']),2) ?></h3></div>
            <div class="stat"><p>Ajustes</p><h3><?= $resumen['total_ajustes'] ?></h3></div>
            <div class="stat"><p>Transferencias</p><h3><?= $resumen['total_transferencias'] ?></h3></div>
        </div>

        <?php if (intval($resumen['total_movimientos']) > 200): ?>
        <div style="background:#fff8e1;border:1px solid #ffe082;border-radius:8px;padding:10px 14px;margin-bottom:12px;font-size:12px;color:#8d6e00;">
            Mostrando los 200 movimientos más recientes de <?= number_format(intval($resumen['total_movimientos'])) ?> que coinciden con este filtro. Agrega una fecha o una búsqueda más específica para ver los demás.
        </div>
        <?php endif; ?>

        <div class="tabla-wrapper">
            <?php if (count($movimientos) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Tipo</th>
                        <th>Cantidad</th>
                        <th>Stock anterior</th>
                        <th>Stock nuevo</th>
                        <th>Motivo</th>
                        <th>Usuario</th>
                        <th>Fecha</th>
                    </tr>
                </thead>
                <tbody id="tablaFiltrable">
                    <?php foreach ($movimientos as $m): ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars($m['nombre_producto']) ?></strong>
                            <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($m['codigo']) ?></div>
                        </td>
                        <td>
                            <span class="badge-tipo tipo-<?= strtolower($m['tipo']) ?>"><?= $m['tipo'] ?></span>
                        </td>
                        <?php $esPos = $m['stock_nuevo'] >= $m['stock_anterior']; ?>
                        <td class="<?= $esPos ? 'cantidad-entrada' : 'cantidad-salida' ?>">
                            <?= ($esPos ? '+' : '-') . number_format(abs($m['cantidad']), 3) ?>
                        </td>
                        <td><?= number_format($m['stock_anterior'],3) ?></td>
                        <td><?= number_format($m['stock_nuevo'],3) ?></td>
                        <td style="color:#888;font-size:12px;"><?= htmlspecialchars($m['motivo'] ?? '—') ?></td>
                        <td style="font-size:12px;"><?= htmlspecialchars($m['usuario']) ?></td>
                        <td style="color:#aaa;font-size:12px;"><?= date('d/m/Y H:i', strtotime($m['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="sin-resultados">No hay movimientos con estos filtros.</div>
            <?php endif; ?>
        </div>
        </div><!-- /resultadosHistorial -->
    </div>
</div>

<script>
function normalizar(str) {
    return String(str || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}
function filtrarTabla(q) {
    q = normalizar(q);
    document.querySelectorAll('#tablaFiltrable tr').forEach(function(tr) {
        tr.style.display = normalizar(tr.textContent).includes(q) ? '' : 'none';
    });
}
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }

</script>
<script src="../includes/busqueda_servidor.js?v=1"></script>
<script src="../includes/auto_filter.js?v=2"></script>
</body>
</html>
