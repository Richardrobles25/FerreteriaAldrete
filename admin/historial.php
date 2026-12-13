<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once __DIR__ . '/_admin_sidebar.php';
verificarSesion();
verificarRol(['Administrador']);
require_once '../includes/topbar_info.php';

$fechaInicio = is_scalar($_GET['fecha_inicio'] ?? null) ? $_GET['fecha_inicio'] : date('Y-m-d', strtotime('-7 days'));
$fechaFin    = is_scalar($_GET['fecha_fin'] ?? null) ? $_GET['fecha_fin'] : date('Y-m-d');
$tipo        = is_scalar($_GET['tipo'] ?? null) ? $_GET['tipo'] : '';
$sucursal    = intval(is_scalar($_GET['sucursal'] ?? null) ? $_GET['sucursal'] : 0);
$busqueda    = trim(is_scalar($_GET['buscar'] ?? null) ? (string)$_GET['buscar'] : '');

// [FIX-FILTROS-HISTORIAL] Solo fechas reales AAAA-MM-DD entre 2000 y 2100. Al teclear el año en el calendario el navegador
// pasa por 0002, 0020, 0202... y cada uno se mandaba como filtro (resultados "muy diferentes"); una fecha invalida o
// incompleta ahora se ignora. Tipo solo de la lista conocida.
$fechaValidaHist = function ($f) {
    if (!is_string($f) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $mF)) return '';
    return (checkdate((int)$mF[2], (int)$mF[3], (int)$mF[1]) && (int)$mF[1] >= 2000 && (int)$mF[1] <= 2100) ? $f : '';
};
if (!in_array($tipo, ['Entrada', 'Salida', 'Ajuste', 'Transferencia'], true)) $tipo = '';
$fechaInicio = $fechaValidaHist($fechaInicio);
$fechaFin    = $fechaValidaHist($fechaFin);
// Rango al reves (inicio despues del fin): se acomoda en vez de dar una lista vacia sin explicacion.
if ($fechaInicio && $fechaFin && $fechaInicio > $fechaFin) { [$fechaInicio, $fechaFin] = [$fechaFin, $fechaInicio]; }

$where  = "WHERE 1=1";
$params = [];

if ($sucursal)                      { $where .= " AND m.sucursal_id = ?";                        $params[] = $sucursal; }
if ($fechaInicio && $fechaFin)      { $where .= " AND DATE(m.created_at) BETWEEN ? AND ?";       $params[] = $fechaInicio; $params[] = $fechaFin; }
elseif ($fechaInicio)               { $where .= " AND DATE(m.created_at) >= ?";                  $params[] = $fechaInicio; }
elseif ($fechaFin)                  { $where .= " AND DATE(m.created_at) <= ?";                  $params[] = $fechaFin; }
if ($tipo)                          { $where .= " AND m.tipo = ?";                               $params[] = $tipo; }
// [FIX-BUSQUEDA-HISTORIAL] Busca por nombre O codigo (el buscador viejo filtraba en pantalla cualquier texto de la fila,
// incluido el codigo). addcslashes: un "%" o "_" escrito por el usuario se busca tal cual, no como comodin.
// Varias palabras: cada una debe aparecer (en cualquier orden) en el nombre o en el codigo, p. ej. "blanco cemento".
foreach (array_slice(preg_split('/\s+/u', $busqueda, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8) as $termBus) {
    $likeBus = '%' . addcslashes($termBus, '%_\\') . '%';
    $where  .= " AND (p.nombre_producto LIKE ? OR p.codigo LIKE ?)";
    $params[] = $likeBus; $params[] = $likeBus;
}

// [FIX-MEDIO-F-07] "JOIN sucursales" era INNER: movimientos_inventario.sucursal_id es
// nullable (ver cajero_devoluciones.php, que ya documenta registros viejos con sucursal_id
// NULL), asi que cualquier movimiento sin sucursal capturada desaparecia por completo del
// historial (lista, resumen y exportacion) sin ningun aviso — ni siquiera contaba en los
// totales. Se cambia a LEFT JOIN en las tres consultas de abajo para conservarlos.

// ── Exportar ─────────────────────────────────────────────────────────
if (isset($_GET['exportar']) && in_array($_GET['exportar'], ['pdf','excel'])) {
    require_once __DIR__ . '/export_helper.php';

    $stmtExp = $pdo->prepare("
        SELECT m.*, p.nombre_producto, p.codigo, u.nombre_completo AS usuario, s.nombre AS sucursal
        FROM movimientos_inventario m
        JOIN productos p ON m.producto_id = p.producto_id
        JOIN usuarios u ON m.usuario_id = u.usuario_id
        LEFT JOIN sucursales s ON m.sucursal_id = s.sucursal_id
        $where
        ORDER BY m.created_at DESC
    ");
    $stmtExp->execute($params);
    $expData = $stmtExp->fetchAll(PDO::FETCH_ASSOC);

    $titulo = 'Historial General de Movimientos';
    $rangoFecha = $fechaInicio && $fechaFin ? "Del $fechaInicio al $fechaFin"
                : ($fechaInicio ? "Desde $fechaInicio" : ($fechaFin ? "Hasta $fechaFin" : ''));
    $subtitulo = implode(' | ', array_filter([
        $rangoFecha,
        $tipo     ? "Tipo: $tipo"    : '',
        $sucursal ? "Sucursal ID: $sucursal" : '',
        $busqueda ? "Búsqueda: $busqueda" : '',
    ])) ?: 'Todos los movimientos';
    $columnas = ['Producto','Código','Tipo','Cantidad','Stock Ant.','Stock Nuevo','Motivo','Usuario','Sucursal','Fecha'];
    $filas = array_map(fn($r) => [
        $r['nombre_producto'],
        $r['codigo'],
        $r['tipo'],
        $r['cantidad'],
        $r['stock_anterior'],
        $r['stock_nuevo'],
        $r['motivo'] ?? '',
        $r['usuario'],
        $r['sucursal'] ?? 'Sin sucursal',
        date('d/m/Y H:i', strtotime($r['created_at'])),
    ], $expData);

    if ($_GET['exportar'] === 'pdf') {
        exportarPDF($titulo, $subtitulo, $columnas, $filas, [], 'L');
    } else {
        exportarExcel($titulo, $subtitulo, $columnas, $filas, []);
    }
}

$stmt = $pdo->prepare("
    SELECT m.*, p.nombre_producto, p.codigo, u.nombre_completo AS usuario, s.nombre AS sucursal
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    JOIN usuarios u ON m.usuario_id = u.usuario_id
    LEFT JOIN sucursales s ON m.sucursal_id = s.sucursal_id
    $where
    ORDER BY m.created_at DESC
    LIMIT 300
");
$stmt->execute($params);
$movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// [FIX-MEDIO-F-10] La lista siempre se corta en 300 filas (LIMIT 300 arriba) sin decir nada —
// con los filtros por defecto (ultimos 7 dias) es facil que una sucursal con mucho movimiento
// tenga mas de 300 y el admin vea la lista como "completa" sin saber que faltan filas. Se
// cuenta el total real (mismo $where, sin LIMIT) solo para mostrar un aviso cuando se trunca.
$stmtCount = $pdo->prepare("
    SELECT COUNT(*)
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    JOIN usuarios u ON m.usuario_id = u.usuario_id
    LEFT JOIN sucursales s ON m.sucursal_id = s.sucursal_id
    $where
");
$stmtCount->execute($params);
$totalMovimientos = intval($stmtCount->fetchColumn());

// Resumen
$stmtRes = $pdo->prepare("
    SELECT
        SUM(CASE WHEN m.tipo='Entrada' OR (m.tipo IN ('Ajuste','Transferencia') AND m.stock_nuevo > m.stock_anterior) THEN m.cantidad ELSE 0 END) AS total_entradas,
        SUM(CASE WHEN m.tipo='Salida' OR (m.tipo IN ('Ajuste','Transferencia') AND m.stock_nuevo < m.stock_anterior) THEN m.cantidad ELSE 0 END) AS total_salidas,
        COUNT(CASE WHEN m.tipo='Ajuste' THEN 1 END) AS total_ajustes,
        COUNT(CASE WHEN m.tipo='Transferencia' THEN 1 END) AS total_transf
    FROM movimientos_inventario m
    JOIN productos p ON m.producto_id = p.producto_id
    JOIN usuarios u ON m.usuario_id = u.usuario_id
    LEFT JOIN sucursales s ON m.sucursal_id = s.sucursal_id
    $where
");
$stmtRes->execute($params);
$resumen = $stmtRes->fetch(PDO::FETCH_ASSOC);

// [FIX-FILTROS-HISTORIAL] Tambien las sucursales cerradas: su historial seguia sumando en "Todas" pero no se podia elegir sola.
$sucursales = $pdo->query("SELECT sucursal_id, nombre, activo FROM sucursales ORDER BY activo DESC, nombre")->fetchAll(PDO::FETCH_ASSOC);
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
    .filtros { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 14px; margin-bottom: 14px; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
    .filtro-group { display: flex; flex-direction: column; gap: 5px; }
    .filtro-group label { font-size: 11px; color: #888; font-weight: 600; text-transform: uppercase; }
    .filtro-group input, .filtro-group select { padding: 8px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; }
    .filtro-group input:focus, .filtro-group select:focus { outline: none; border-color: #14ace7; }
    .btn-filtrar { background: #14ace7; color: white; border: none; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-limpiar { background: white; color: #666; border: 1px solid #ddd; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-block; }
    .stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px,1fr)); gap: 12px; margin-bottom: 14px; }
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

<?php renderAdminSidebar('historial_admin'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Historial de Movimientos</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <div class="content-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
            <h1 style="font-size:20px;color:#222;font-weight:600;">Historial de Movimientos</h1>
            <div style="display:flex;gap:8px;">
                <a href="?<?= http_build_query(array_merge($_GET, ['exportar'=>'pdf'])) ?>" style="background:#c0392b;color:white;padding:8px 14px;border-radius:6px;font-size:12px;font-weight:600;text-decoration:none;"><?= icono('download') ?> PDF</a>
                <a href="?<?= http_build_query(array_merge($_GET, ['exportar'=>'excel'])) ?>" style="background:#1b5e20;color:white;padding:8px 14px;border-radius:6px;font-size:12px;font-weight:600;text-decoration:none;"><?= icono('download') ?> Excel</a>
            </div>
        </div>
        <form method="GET">
            <div class="filtros">
                <div class="filtro-group">
                    <label>Buscar producto</label>
                    <input type="text" name="buscar" placeholder="Nombre..." value="<?= htmlspecialchars($busqueda) ?>" style="width:160px;" title="Busca por nombre o código en todo el historial" data-busqueda-servidor data-no-auto>
                </div>
                <div class="filtro-group">
                    <label>Fecha inicio</label>
                    <input type="date" name="fecha_inicio" value="<?= htmlspecialchars($fechaInicio) ?>">
                </div>
                <div class="filtro-group">
                    <label>Fecha fin</label>
                    <input type="date" name="fecha_fin" value="<?= htmlspecialchars($fechaFin) ?>">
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
                <div class="filtro-group">
                    <label>Sucursal</label>
                    <select name="sucursal">
                        <option value="0">Todas</option>
                        <?php foreach ($sucursales as $s): ?>
                            <option value="<?= $s['sucursal_id'] ?>" <?= $sucursal===intval($s['sucursal_id'])?'selected':'' ?>><?= htmlspecialchars($s['nombre']) ?><?= intval($s['activo']) ? '' : ' (cerrada)' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn-filtrar" type="submit">Filtrar</button>
                <?php if ($fechaInicio||$fechaFin||$tipo||$sucursal||$busqueda): ?><a class="btn-limpiar" href="historial.php">Limpiar</a><?php endif; ?>
            </div>
        </form>

        <!-- [FIX-BUSQUEDA-HISTORIAL] zona que se vuelve a pedir al servidor al escribir en "Buscar producto" -->
        <div id="resultadosHistorial">
        <div class="stats">
            <div class="stat"><p>Entradas</p><h3><?= number_format($resumen['total_entradas'] ?? 0, 2) ?></h3></div>
            <div class="stat"><p>Salidas</p><h3><?= number_format($resumen['total_salidas'] ?? 0, 2) ?></h3></div>
            <div class="stat"><p>Ajustes</p><h3><?= $resumen['total_ajustes'] ?? 0 ?></h3></div>
            <div class="stat"><p>Transferencias</p><h3><?= $resumen['total_transf'] ?? 0 ?></h3></div>
        </div>

        <?php if ($totalMovimientos > count($movimientos)): ?>
            <div style="background:#fff8e1;color:#8a6d00;border-left:3px solid #f9a825;padding:10px 14px;border-radius:6px;font-size:12px;margin-bottom:12px;">
                Mostrando los <?= count($movimientos) ?> movimientos más recientes de <?= $totalMovimientos ?> que coinciden con estos filtros. Ajusta los filtros o usa "Exportar" para ver todos.
            </div>
        <?php endif; ?>

        <div class="tabla-wrapper">
            <?php if (count($movimientos) > 0): ?>
            <table>
                <thead>
                    <tr><th>Producto</th><th>Sucursal</th><th>Tipo</th><th>Cantidad</th><th>Stock ant.</th><th>Stock nuevo</th><th>Motivo</th><th>Usuario</th><th>Fecha</th></tr>
                </thead>
                <tbody id="tablaFiltrable">
                    <?php foreach ($movimientos as $m): ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars($m['nombre_producto']) ?></strong>
                            <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($m['codigo']) ?></div>
                        </td>
                        <td style="font-size:12px;"><?= htmlspecialchars($m['sucursal'] ?? 'Sin sucursal') ?></td>
                        <td><span class="badge-tipo tipo-<?= strtolower($m['tipo']) ?>"><?= $m['tipo'] ?></span></td>
                        <?php $sube = $m['stock_nuevo'] >= $m['stock_anterior']; ?>
                        <td class="<?= $sube?'cantidad-entrada':'cantidad-salida' ?>">
                            <?= ($sube?'+':'-').number_format($m['cantidad'],3) ?>
                        </td>
                        <td><?= number_format($m['stock_anterior'],3) ?></td>
                        <td><?= number_format($m['stock_nuevo'],3) ?></td>
                        <td style="font-size:12px;color:#888;"><?= htmlspecialchars($m['motivo']??'—') ?></td>
                        <td style="font-size:12px;"><?= htmlspecialchars($m['usuario']) ?></td>
                        <td style="font-size:12px;color:#aaa;"><?= date('d/m/Y H:i', strtotime($m['created_at'])) ?></td>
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


