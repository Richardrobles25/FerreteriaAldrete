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
require_once '../includes/caja_abierta.php';

$fechaInicio = is_scalar($_GET['fecha_inicio'] ?? null) ? $_GET['fecha_inicio'] : date('Y-m-d');
$fechaFin    = is_scalar($_GET['fecha_fin'] ?? null) ? $_GET['fecha_fin'] : date('Y-m-d');
$sucursal    = intval(is_scalar($_GET['sucursal'] ?? null) ? $_GET['sucursal'] : 0);
$usuario     = intval(is_scalar($_GET['usuario'] ?? null) ? $_GET['usuario'] : 0);

$where  = "WHERE 1=1";
$params = [];
if ($sucursal)                 { $where .= " AND c.sucursal_id = ?";                      $params[] = $sucursal; }
if ($usuario)                  { $where .= " AND c.usuario_id = ?";                       $params[] = $usuario; }
// [FIX-MEDIO-F-11] Antes el rango de fechas filtraba SIEMPRE por c.abierta_en, aunque este
// reporte es de "Cortes" (turnos ya cerrados). Un turno abierto ayer y cerrado hoy no
// aparecia al filtrar "hoy" (aunque el corte, el evento que importa, ocurrio hoy); un turno
// abierto hoy pero cerrado mañana si aparecia. Ahora un corte ya cerrado se filtra por su
// fecha de CIERRE (lo que realmente pregunta el filtro para un turno terminado); un turno
// todavia abierto (cerrada_en IS NULL, sigue mostrandose como "En curso" mas abajo) se sigue
// filtrando por su fecha de apertura, para no ocultar turnos en curso del dia.
if ($fechaInicio && $fechaFin) {
    $where .= " AND ((c.cerrada_en IS NOT NULL AND DATE(c.cerrada_en) BETWEEN ? AND ?) OR (c.cerrada_en IS NULL AND DATE(c.abierta_en) BETWEEN ? AND ?))";
    $params[] = $fechaInicio; $params[] = $fechaFin; $params[] = $fechaInicio; $params[] = $fechaFin;
} elseif ($fechaInicio) {
    $where .= " AND ((c.cerrada_en IS NOT NULL AND DATE(c.cerrada_en) >= ?) OR (c.cerrada_en IS NULL AND DATE(c.abierta_en) >= ?))";
    $params[] = $fechaInicio; $params[] = $fechaInicio;
} elseif ($fechaFin) {
    $where .= " AND ((c.cerrada_en IS NOT NULL AND DATE(c.cerrada_en) <= ?) OR (c.cerrada_en IS NULL AND DATE(c.abierta_en) <= ?))";
    $params[] = $fechaFin; $params[] = $fechaFin;
}

// [FIX-CORTES-FANOUT] La version anterior unia "cajas" con "ventas" Y "movimientos_caja" en
// LA MISMA consulta (dos LEFT JOIN de tablas hijas independientes) con un solo GROUP BY -- un
// fan-out clasico: por cada caja con N ventas y M movimientos_caja, el JOIN produce N*M filas
// antes de agrupar, asi que SUM(v.total) queda multiplicado por M (una vez por cada movimiento)
// y SUM(mc.monto) queda multiplicado por N (una vez por cada venta). Probado en vivo con datos
// reales: caja_id=130 (8 ventas, 14 movimientos) mostraba Cobrado=$38,165.12 cuando el real es
// $2,726.08 (2726.08 x 14 = 38165.12, exacto); caja_id=132 (11 ventas, 5 movimientos) mostraba
// $4,133.70 contra un real de $826.74 (826.74 x 5 = 4133.70). No es un caso raro: CUALQUIER
// caja con 2+ ventas normalmente ya tiene 2+ movimientos_caja (cada venta escribe al menos uno),
// asi que la mayoria de las filas de este reporte financiero estaban infladas. Se reescribe
// usando subconsultas correlacionadas (una por columna, cada una escaneando solo su propia
// tabla hija por caja_id) en vez de JOIN+GROUP BY -- ya no hay fan-out posible porque ninguna
// subconsulta ve a la otra tabla. El comentario [FIX-MEDIO-F-12] de mas abajo ya usaba este
// mismo diagnostico para separar los TOTALES agregados en dos consultas; aqui se aplica el
// mismo principio a las filas individuales, que se habian quedado con el JOIN original.
$estadosVenta = "'Completada','Modificado','Devuelto'";
$excluirSufijo = "mc.nota NOT REGEXP '\\\\[(Terminal|Transferencia)\\\\]\$'";
$stmt = $pdo->prepare("
    SELECT c.*,
        u.nombre_completo,
        s.nombre AS nombre_sucursal,
        (SELECT COUNT(*) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS total_ventas,
        (SELECT COALESCE(SUM(v.total),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS total_cobrado,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Efectivo' THEN v.total ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS ef,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Terminal' THEN v.total ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS term,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Credito' THEN v.total ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS cred,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Mixto' THEN v.monto_efectivo ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS mixto_ef,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Mixto' THEN v.monto_terminal ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS mixto_term,
        (SELECT COALESCE(SUM(CASE WHEN v.metodo_pago='Transferencia' THEN v.total ELSE 0 END),0) FROM ventas v WHERE v.caja_id = c.caja_id AND v.estado IN ($estadosVenta)) AS transf,
        -- [FIX-MEDIO-F-13] Para una caja todavia Abierta, monto_esperado es NULL (esa columna
        -- solo se llena al cerrar, en cajero_corteCaja.php) -- la columna Esperado mostraba
        -- $0.00 para cualquier turno en curso, aunque ya tuviera ventas y movimientos reales.
        -- Se agregan aqui los mismos ingresos/retiros EN EFECTIVO (excluyendo el sufijo legado
        -- Terminal/Transferencia, igual que cajero_corteCaja.php) para poder calcular un
        -- esperado en tiempo real para las cajas abiertas en el PHP de abajo.
        (SELECT COALESCE(SUM(CASE WHEN mc.tipo='Ingreso' AND $excluirSufijo THEN mc.monto ELSE 0 END),0) FROM movimientos_caja mc WHERE mc.caja_id = c.caja_id) AS ingresos_cash,
        (SELECT COALESCE(SUM(CASE WHEN mc.tipo='Retiro'  AND $excluirSufijo THEN mc.monto ELSE 0 END),0) FROM movimientos_caja mc WHERE mc.caja_id = c.caja_id) AS retiros_cash
    FROM cajas c
    JOIN usuarios u ON c.usuario_id = u.usuario_id
    JOIN sucursales s ON c.sucursal_id = s.sucursal_id
    $where
    ORDER BY c.abierta_en DESC
    LIMIT 200
");
$stmt->execute($params);
$cortes = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($cortes as &$c) {
    if ($c['estado'] === 'Abierta') {
        // [FIX-CORTE-DEVOLUCION-OTRA-CAJA] mismo ajuste que hace el corte de caja
        [$devPagadasEnOtra, $devCanceladasEnOtra] = ajusteDevolucionesOtraCaja($pdo, $c['caja_id']);
        $c['esperado_tiempo_real'] = floatval($c['monto_apertura']) + floatval($c['ef']) + floatval($c['mixto_ef'])
            + floatval($c['ingresos_cash']) - floatval($c['retiros_cash']) + $devPagadasEnOtra - $devCanceladasEnOtra;
    }
}
unset($c);

// [FIX-MEDIO-F-12] Los totales de las tarjetas de arriba se calculaban en PHP sumando
// SOLO las filas de $cortes, que trae "LIMIT 200" — con mas de 200 cortes coincidiendo con
// el filtro (facil en "Todas las sucursales" sin rango de fechas), las tarjetas quedaban
// truncadas silenciosamente a los primeros 200. Se recalculan con una consulta agregada
// separada, sin LIMIT, sobre el mismo $where.
// Nota: se separan en dos consultas porque el JOIN a ventas multiplica cada fila de cajas
// (fan-out por cada venta) — sumar c.diferencia directamente sobre ese join la contaria una
// vez por cada venta de la caja. Se agrega por separado ventas (que si necesita el join) y
// cajas (diferencia, que es un solo valor por caja).
$stmtTotalesVentas = $pdo->prepare("
    SELECT COUNT(v.venta_id) AS total_ventas, COALESCE(SUM(v.total),0) AS total_cobrado
    FROM cajas c
    JOIN usuarios u ON c.usuario_id = u.usuario_id
    JOIN sucursales s ON c.sucursal_id = s.sucursal_id
    LEFT JOIN ventas v ON c.caja_id = v.caja_id AND v.estado IN ('Completada','Modificado','Devuelto')
    $where
");
$stmtTotalesVentas->execute($params);
$totalesVentasAgg = $stmtTotalesVentas->fetch(PDO::FETCH_ASSOC);
$totalVentas  = intval($totalesVentasAgg['total_ventas']);
$totalCobrado = floatval($totalesVentasAgg['total_cobrado']);

$stmtTotalesCajas = $pdo->prepare("
    SELECT
        COUNT(*) AS total_cortes,
        COALESCE(SUM(CASE WHEN c.diferencia < 0 THEN c.diferencia ELSE 0 END),0) AS total_faltante,
        COALESCE(SUM(CASE WHEN c.diferencia > 0 THEN c.diferencia ELSE 0 END),0) AS total_sobrante
    FROM cajas c
    JOIN usuarios u ON c.usuario_id = u.usuario_id
    JOIN sucursales s ON c.sucursal_id = s.sucursal_id
    $where
");
$stmtTotalesCajas->execute($params);
$totalesCajasAgg = $stmtTotalesCajas->fetch(PDO::FETCH_ASSOC);
$totalCortesReal = intval($totalesCajasAgg['total_cortes']);
$totalFaltante = floatval($totalesCajasAgg['total_faltante']);
$totalSobrante = floatval($totalesCajasAgg['total_sobrante']);

$sucursales = $pdo->query("SELECT sucursal_id, nombre FROM sucursales WHERE activo = 1")->fetchAll(PDO::FETCH_ASSOC);
$usuarios   = $pdo->query("SELECT usuario_id, nombre_completo FROM usuarios WHERE activo = 1 AND rol IN ('Cajero','Inventario/Cajero') ORDER BY nombre_completo")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cortes de Caja — Ferretería Aldrete</title>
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
    .stat h3 { font-size: 18px; font-weight: 700; color: #222; margin: 0; }
    .tabla-wrapper { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; overflow: hidden; }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f9f9f9; }
    th { padding: 11px 13px; text-align: left; font-size: 11px; color: #888; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #eee; }
    td { padding: 11px 13px; font-size: 12px; color: #444; border-bottom: 0.5px solid #f5f5f5; }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: #fafafa; }
    .badge-estado { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .estado-cerrada { background: #e8f5e9; color: #2e7d32; }
    .estado-abierta { background: #e3f2fd; color: #1565c0; }
    .dif-ok  { color: #2e7d32; font-weight: 600; }
    .dif-neg { color: #c0392b; font-weight: 600; }
    .dif-pos { color: #1565c0; font-weight: 600; }
    .desglose { font-size: 10px; color: #aaa; margin-top: 4px; display: flex; flex-wrap: wrap; gap: 4px; }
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

<?php renderAdminSidebar('cortes_admin'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Cortes de Caja</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <form method="GET">
            <div class="filtros">
                <div class="filtro-group">
                    <label>Fecha inicio</label>
                    <input type="date" name="fecha_inicio" value="<?= htmlspecialchars($fechaInicio) ?>">
                </div>
                <div class="filtro-group">
                    <label>Fecha fin</label>
                    <input type="date" name="fecha_fin" value="<?= htmlspecialchars($fechaFin) ?>">
                </div>
                <div class="filtro-group">
                    <label>Sucursal</label>
                    <select name="sucursal">
                        <option value="0">Todas</option>
                        <?php foreach ($sucursales as $s): ?>
                            <option value="<?= $s['sucursal_id'] ?>" <?= $sucursal===$s['sucursal_id']?'selected':'' ?>><?= htmlspecialchars($s['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filtro-group">
                    <label>Cajero</label>
                    <select name="usuario">
                        <option value="0">Todos</option>
                        <?php foreach ($usuarios as $u): ?>
                            <option value="<?= $u['usuario_id'] ?>" <?= $usuario===$u['usuario_id']?'selected':'' ?>><?= htmlspecialchars($u['nombre_completo']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn-filtrar" type="submit">Filtrar</button>
                <?php if ($fechaInicio||$fechaFin||$sucursal||$usuario): ?><a class="btn-limpiar" href="cortes.php">Limpiar</a><?php endif; ?>
            </div>
        </form>

        <?php if ($totalCortesReal > count($cortes)): ?>
            <div style="background:#fff8e1;color:#8a6d00;border-left:3px solid #f9a825;padding:10px 14px;border-radius:6px;font-size:12px;margin-bottom:12px;">
                Mostrando los <?= count($cortes) ?> cortes más recientes de <?= $totalCortesReal ?> que coinciden con estos filtros (las tarjetas de arriba sí reflejan el total real).
            </div>
        <?php endif; ?>

        <div class="stats">
            <div class="stat"><p>Total cortes</p><h3><?= $totalCortesReal ?></h3></div>
            <div class="stat"><p>Total ventas</p><h3><?= $totalVentas ?></h3></div>
            <div class="stat"><p>Total cobrado</p><h3>$<?= number_format($totalCobrado,0) ?></h3></div>
            <div class="stat"><p>Faltantes</p><h3 style="color:#c0392b;">$<?= number_format(abs($totalFaltante),0) ?></h3></div>
            <div class="stat"><p>Sobrantes</p><h3 style="color:#1565c0;">$<?= number_format($totalSobrante,0) ?></h3></div>
        </div>

        <div class="tabla-wrapper">
            <?php if (count($cortes) > 0): ?>
            <table>
                <thead>
                    <tr><th>Turno</th><th>Cajero</th><th>Sucursal</th><th>Apertura</th><th>Cierre</th><th>Ventas</th><th>Cobrado</th><th>Esperado</th><th>Contado</th><th>Diferencia</th><th>Estado</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($cortes as $c): ?>
                    <tr>
                        <td style="color:#aaa;">#<?= $c['numero_turno'] ?></td>
                        <td><?= htmlspecialchars($c['nombre_completo']) ?></td>
                        <td style="font-size:11px;"><?= htmlspecialchars($c['nombre_sucursal']) ?></td>
                        <td>
                            <?= date('d/m/Y', strtotime($c['abierta_en'])) ?>
                            <div style="font-size:10px;color:#aaa;"><?= date('H:i', strtotime($c['abierta_en'])) ?></div>
                        </td>
                        <td>
                            <?php if ($c['cerrada_en']): ?>
                                <?= date('d/m/Y', strtotime($c['cerrada_en'])) ?>
                                <div style="font-size:10px;color:#aaa;"><?= date('H:i', strtotime($c['cerrada_en'])) ?></div>
                            <?php else: ?>
                                <span style="color:#14ace7;font-size:11px;">En curso</span>
                            <?php endif; ?>
                        </td>
                        <td><?= $c['total_ventas'] ?></td>
                        <td>
                            $<?= number_format($c['total_cobrado'],2) ?>
                            <div class="desglose">
                                Ef:$<?= number_format($c['ef']+$c['mixto_ef'],0) ?>
                                Term:$<?= number_format($c['term']+$c['mixto_term'],0) ?>
                                <?php if ($c['transf'] > 0): ?>Transf:$<?= number_format($c['transf'],0) ?><?php endif; ?>
                                <?php if ($c['cred'] > 0): ?>Cred:$<?= number_format($c['cred'],0) ?><?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($c['estado'] === 'Abierta'): ?>
                                $<?= number_format($c['esperado_tiempo_real'] ?? 0, 2) ?>
                                <div style="font-size:10px;color:#aaa;">en curso</div>
                            <?php else: ?>
                                $<?= number_format($c['monto_esperado']??0,2) ?>
                            <?php endif; ?>
                        </td>
                        <td>$<?= number_format($c['monto_cierre']??0,2) ?></td>
                        <td>
                            <?php if ($c['diferencia'] !== null): ?>
                                <?php $dif = floatval($c['diferencia']); ?>
                                <span class="<?= $dif==0?'dif-ok':($dif<0?'dif-neg':'dif-pos') ?>">
                                    <?= $dif==0?'Cuadrado':($dif<0?'-$'.number_format(abs($dif),2):'+$'.number_format($dif,2)) ?>
                                </span>
                            <?php else: ?>
                                <span style="color:#aaa;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge-estado <?= $c['estado']==='Cerrada'?'estado-cerrada':'estado-abierta' ?>">
                                <?= $c['estado'] ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="sin-resultados">No hay cortes registrados.</div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }
</script>
<script src="../includes/auto_filter.js"></script>
</body>
</html>


