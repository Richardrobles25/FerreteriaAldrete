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

$msg    = '';
$error  = '';
// [FIX-PROMO-PRG 2026-10-10] Tras crear/pausar/activar/eliminar con exito se redirige (patron POST-redirect-GET)
// y el mensaje viaja por sesion: antes la pagina quedaba "viva" como POST y al recargar (F5) el navegador
// preguntaba si reenviar el formulario o repetia la accion.
if (!empty($_SESSION['promo_flash'])) {
    $msg = (string)$_SESSION['promo_flash'];
    unset($_SESSION['promo_flash']);
}
if (($_GET['msg'] ?? '') === 'error_token') {
    $error = 'La sesión expiró o el formulario no es válido. Recarga la página e intenta de nuevo.';
}

// ── Búsqueda de productos por sucursal (AJAX) ────────────────────────────────
if (isset($_GET['buscar_prods'])) {
    $sucursalParam = is_scalar($_GET['sucursal_id'] ?? null) ? (string)$_GET['sucursal_id'] : '';
    $q             = trim(is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '');
    header('Content-Type: application/json');
    $like = '%' . addcslashes($q, '%_\\') . '%';
    if ($sucursalParam === 'ambas') {
        // [FEATURE-PROMO-AMBAS-SUCURSALES] "Ambas sucursales" solo debe ofrecer productos que
        // tengan stock activo en TODAS las sucursales activas -- si faltara en una, esa
        // sucursal se quedaría sin poder aplicar la promoción. Doble NOT EXISTS = "no existe
        // ninguna sucursal activa donde el producto NO tenga stock activo".
        $stmt = $pdo->prepare("
            SELECT p.producto_id, p.codigo, p.nombre_producto, p.precio_venta, p.tipo_venta
            FROM productos p
            WHERE p.activo = 1
              AND (p.nombre_producto LIKE ? OR p.codigo LIKE ?)
              AND NOT EXISTS (
                  SELECT 1 FROM sucursales s2
                  WHERE s2.activo = 1
                    AND NOT EXISTS (
                        SELECT 1 FROM stock_sucursal ss2
                        WHERE ss2.producto_id = p.producto_id AND ss2.sucursal_id = s2.sucursal_id AND ss2.activo = 1
                    )
              )
            ORDER BY (p.codigo = ?) DESC, (p.codigo LIKE ?) DESC, p.nombre_producto ASC LIMIT 30
        ");
        // [FEATURE-BUSQUEDA-CODIGO] el producto cuyo codigo es exactamente lo escrito va primero
        $stmt->execute([$like, $like, $q, $q . '%']);
    } else {
        $sucursalId = intval($sucursalParam);
        if (!$sucursalId) { echo json_encode([]); exit(); }
        $stmt = $pdo->prepare("
            SELECT p.producto_id, p.codigo, p.nombre_producto, p.precio_venta, p.tipo_venta
            FROM productos p
            INNER JOIN stock_sucursal ss ON ss.producto_id = p.producto_id AND ss.sucursal_id = ? AND ss.activo = 1
            WHERE p.activo = 1
              AND (p.nombre_producto LIKE ? OR p.codigo LIKE ?)
            ORDER BY (p.codigo = ?) DESC, (p.codigo LIKE ?) DESC, p.nombre_producto ASC LIMIT 30
        ");
        $stmt->execute([$sucursalId, $like, $like, $q, $q . '%']);
    }
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

// ── Acciones POST ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // [FIX-CRIT-B-03] CSRF ausente antes en las 4 acciones (crear/desactivar/activar/eliminar).
    requerirCSRF($_POST['_token'] ?? '', 'promociones.php');
    $accion = is_scalar($_POST['accion'] ?? null) ? $_POST['accion'] : '';

    if ($accion === 'crear') {
        $productoId       = intval(is_scalar($_POST['producto_id'] ?? null) ? $_POST['producto_id'] : 0);
        // [FIX-ALTO-B-09] Antes la sucursal elegida en el formulario solo servia para
        // filtrar la busqueda de productos; la promocion se guardaba sin sucursal_id
        // (columna que ni existia) y quedaba activa en TODAS las sucursales sin que el
        // admin lo supiera, y el listado la mostraba con la sucursal del creador (que
        // para un Administrador es NULL, ocultandola por completo del listado).
        // [FEATURE-PROMO-AMBAS-SUCURSALES] "ambas" es un valor especial (no un id numerico)
        // que representa "aplica a todas las sucursales activas" -- se guarda como
        // sucursal_id NULL, el mismo mecanismo que ya usaban las promociones legacy sin
        // sucursal (cajero_nuevaVenta.php/nuevaVenta.php ya tratan sucursal_id IS NULL como
        // "aplica en cualquier sucursal" al calcular el precio de venta).
        $sucursalIdRaw    = is_scalar($_POST['sucursal_id'] ?? null) ? (string)$_POST['sucursal_id'] : '';
        $esAmbas          = $sucursalIdRaw === 'ambas';
        $sucursalId       = $esAmbas ? 0 : intval($sucursalIdRaw);
        // [FIX-PROMO-PRECIO-DECIMALES 2026-10-10] El precio llegaba como float y se comparaba ANTES de que MySQL lo
        // redondeara a centavos: 109.996 sobre un producto de $110.00 pasaba la validacion "menor al normal" y se
        // guardaba como $110.00 (una promocion sin descuento). Ahora se exige un monto con maximo 2 decimales.
        $precioRaw        = trim(is_scalar($_POST['precio_promocional'] ?? null) ? (string)$_POST['precio_promocional'] : '');
        $precioFormatoOk  = (bool)preg_match('/^\d{1,8}(\.\d{1,2})?$/', $precioRaw);
        $precioPromo      = $precioFormatoOk ? floatval($precioRaw) : 0.0;
        $fechaInicio      = trim(is_scalar($_POST['fecha_inicio'] ?? null) ? (string)$_POST['fecha_inicio'] : '');
        $fechaFin         = trim(is_scalar($_POST['fecha_fin'] ?? null) ? (string)$_POST['fecha_fin'] : '');
        $descripcion      = trim(is_scalar($_POST['descripcion'] ?? null) ? (string)$_POST['descripcion'] : '');

        // [FIX-ALTO-B-10] precio_promocional es DECIMAL(10,2): un valor como 0.001 pasaba
        // la validacion "> 0" en PHP pero se guardaba redondeado a $0.00 en la BD,
        // regalando el producto. Se exige al menos 1 centavo.
        // [FIX-MEDIO-B-18] "!$fechaInicio || !$fechaFin" solo comprobaba que no vinieran
        // vacías, no que fueran fechas reales — un valor no-fecha (posible con un POST
        // directo, sin pasar por el <input type="date"> del navegador) se guardaba tal
        // cual en columnas DATE, y se truncaba a '0000-00-00' en silencio (local) o
        // tiraba error 500 (producción, sql_mode estricto). Mismo patrón que ya se aplicó
        // en formEmpleado.php (G-07): exigir formato YYYY-MM-DD real.
        $fechaInicioValida = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fechaInicio, $mFI) && checkdate((int)$mFI[2], (int)$mFI[3], (int)$mFI[1]);
        $fechaFinValida    = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fechaFin, $mFF)    && checkdate((int)$mFF[2], (int)$mFF[3], (int)$mFF[1]);

        // [FIX-PROMO-FECHAS 2026-10-10] Antes se aceptaban fechas absurdas (0001-01-01 a 9999-12-31) y promociones
        // cuya fecha de fin ya pasó (nacian "Vencida" sin servir para nada). Tambien la descripcion: la columna es
        // VARCHAR(255) y una mas larga se truncaba en silencio en local y daba error 500 en el servidor (modo estricto).
        $anioOk = $fechaInicioValida && $fechaFinValida
            && (int)$mFI[1] >= 2000 && (int)$mFI[1] <= 2100 && (int)$mFF[1] >= 2000 && (int)$mFF[1] <= 2100;
        if (!$productoId)         $error = 'Selecciona un producto.';
        elseif (!$esAmbas && !$sucursalId) $error = 'Selecciona la sucursal donde aplicará la promoción.';
        elseif ($precioRaw !== '' && !$precioFormatoOk) $error = 'Escribe el precio promocional solo con números y máximo 2 decimales (ej. 45.50).';
        elseif ($precioPromo < 0.01) $error = 'El precio promocional debe ser de al menos $0.01.';
        elseif (!$fechaInicioValida || !$fechaFinValida) $error = 'Ingresa fechas válidas para la promoción.';
        elseif (!$anioOk) $error = 'Las fechas de la promoción deben estar entre los años 2000 y 2100.';
        elseif ($fechaFin < $fechaInicio)    $error = 'La fecha de fin no puede ser anterior al inicio.';
        elseif ($fechaFin < date('Y-m-d'))   $error = 'La fecha de fin (' . date('d/m/Y', strtotime($fechaFin)) . ') ya pasó: la promoción nacería vencida. Elige una fecha de fin de hoy en adelante.';
        elseif (mb_strlen($descripcion) > 255) $error = 'La descripción no puede tener más de 255 caracteres (escribiste ' . mb_strlen($descripcion) . ').';
        else {
            // Verificar que el precio promo es menor al precio normal
            $stmtP = $pdo->prepare("SELECT precio_venta, nombre_producto FROM productos WHERE producto_id = ?");
            $stmtP->execute([$productoId]);
            $prod = $stmtP->fetch(PDO::FETCH_ASSOC);
            $sucNombre = null;
            $stockActivoSuc = true;
            if (!$esAmbas) {
                $stmtSuc = $pdo->prepare("SELECT nombre FROM sucursales WHERE sucursal_id = ? AND activo = 1");
                $stmtSuc->execute([$sucursalId]);
                $sucNombre = $stmtSuc->fetchColumn();
                // [FIX-PROMO-PRODUCTO-ACTIVO 2026-09-20] El buscador de productos ("Buscar
                // producto") solo ofrece productos con stock activo en la sucursal elegida,
                // pero eso es cosmetico -- este POST nunca lo revalidaba antes de crear la
                // promocion. Confirmado en vivo: se armo la promocion con un producto activo,
                // se dio de baja ese producto de la sucursal desde otra pestana, y al guardar
                // se acepto igual, dejando una promocion activa colgada de un producto ya
                // inactivo ahi. Mismo patron ya corregido en entradas.php/compras.php.
                $stmtStockActivoProm = $pdo->prepare("SELECT activo FROM stock_sucursal WHERE producto_id = ? AND sucursal_id = ?");
                $stmtStockActivoProm->execute([$productoId, $sucursalId]);
                $stockActivoSuc = (bool) $stmtStockActivoProm->fetchColumn();
            }
            // [FEATURE-PROMO-AMBAS-SUCURSALES] El buscador ya solo ofrece productos con stock
            // en TODAS las sucursales activas cuando se elige "Ambas sucursales", pero eso es
            // cosmético -- un POST directo podía mandar cualquier producto_id. Se revalida aquí
            // antes de aceptar la promoción, misma lógica de doble NOT EXISTS del buscador.
            $tieneEnTodas = true;
            if ($esAmbas && $prod) {
                $stmtChk = $pdo->prepare("
                    SELECT NOT EXISTS (
                        SELECT 1 FROM sucursales s2
                        WHERE s2.activo = 1
                          AND NOT EXISTS (
                              SELECT 1 FROM stock_sucursal ss2
                              WHERE ss2.producto_id = ? AND ss2.sucursal_id = s2.sucursal_id AND ss2.activo = 1
                          )
                    )
                ");
                $stmtChk->execute([$productoId]);
                $tieneEnTodas = (bool)$stmtChk->fetchColumn();
            }
            if (!$prod) { $error = 'Producto no encontrado.'; }
            elseif (!$esAmbas && $sucNombre === false) { $error = 'La sucursal seleccionada no existe o está inactiva.'; }
            elseif (!$esAmbas && !$stockActivoSuc) { $error = 'El producto ya no está activo en esa sucursal (fue dado de baja). Recarga la página e intenta de nuevo.'; }
            elseif ($esAmbas && !$tieneEnTodas) {
                $error = 'El producto no tiene stock activo en todas las sucursales -- no se puede crear una promoción para "Ambas sucursales".';
            }
            elseif ($precioPromo >= $prod['precio_venta']) {
                $error = 'El precio promocional ($' . number_format($precioPromo,2) . ') debe ser menor al precio normal ($' . number_format($prod['precio_venta'],2) . ').';
            } else {
                // [FIX-PROMO-TRASLAPE-RACE 2026-09-20] El candado de traslape de abajo es un
                // check-then-insert sin transaccion, sin FOR UPDATE y sin GET_LOCK -- ni
                // siquiera hay un UNIQUE de respaldo en la base de datos. Mismo patron de
                // condicion de carrera ya visto en proveedores.php (ronda 4) y ya resuelto en
                // creditos.php con esta misma tecnica. Intentado en vivo con dos peticiones en
                // paralelo: no se reprodujo (el lock de sesion de PHP las serializa), pero el
                // hueco de fondo sigue siendo real bajo concurrencia genuina.
                $lockPromo   = 'promo_producto_' . $productoId;
                $lockPromoOk = (bool) $pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockPromo) . ", 5)")->fetchColumn();
                if (!$lockPromoOk) {
                    $error = 'Otro usuario está creando una promoción para este producto en este momento. Intenta de nuevo.';
                } else {
                // [FIX] No permitir crear una promoción que se traslape en fechas con otra
                // promoción YA ACTIVA del mismo producto. Antes se podían tener dos promos
                // vigentes al mismo tiempo (ej. 30% y 50%) y el módulo de ventas terminaba
                // aplicando la que el código encontrara al final del recorrido (la más cara),
                // en vez de que aquí se avisara del conflicto antes de que existiera.
                // Traslape de rangos [A_inicio,A_fin] y [B_inicio,B_fin]:
                // se traslapan si A_inicio <= B_fin Y A_fin >= B_inicio.
                // [FIX-ALTO-B-09] El traslape ahora se limita a promociones que realmente
                // aplicarian en la MISMA sucursal: la nueva sucursal exacta, o una promo
                // previa sin sucursal_id (promos antiguas antes de este fix, que siguen
                // aplicando a todas las sucursales para no romper lo ya creado).
                // [FEATURE-PROMO-AMBAS-SUCURSALES] Una promo "ambas" aplicará en TODAS las
                // sucursales, asi que conflicta con cualquier promo activa del producto sin
                // importar su sucursal (no solo con las NULL/legacy).
                if ($esAmbas) {
                    $stmtSolape = $pdo->prepare("
                        SELECT promocion_id, precio_promocional, fecha_inicio, fecha_fin
                        FROM promociones
                        WHERE producto_id = ? AND activo = 1
                          AND fecha_inicio <= ? AND fecha_fin >= ?
                        LIMIT 1
                    ");
                    $stmtSolape->execute([$productoId, $fechaFin, $fechaInicio]);
                } else {
                    $stmtSolape = $pdo->prepare("
                        SELECT promocion_id, precio_promocional, fecha_inicio, fecha_fin
                        FROM promociones
                        WHERE producto_id = ? AND activo = 1
                          AND (sucursal_id = ? OR sucursal_id IS NULL)
                          AND fecha_inicio <= ? AND fecha_fin >= ?
                        LIMIT 1
                    ");
                    $stmtSolape->execute([$productoId, $sucursalId, $fechaFin, $fechaInicio]);
                }
                $solape = $stmtSolape->fetch(PDO::FETCH_ASSOC);
                if ($solape) {
                    // [FIX-DOBLE-ESCAPE-PROMO] $error se escapa completo al mostrarlo (linea
                    // ~397 mas abajo) -- escapar aqui tambien dejaba literal el "&quot;" en
                    // pantalla para cualquier producto cuyo nombre trajera comillas (comun en
                    // este catalogo: medidas en pulgadas, ej. Tornillo 1/4").
                    $error = 'Ya existe una promoción activa para "' . $prod['nombre_producto'] . '" ' . ($esAmbas ? 'en alguna sucursal' : 'en esa sucursal') . ', del '
                        . date('d/m/Y', strtotime($solape['fecha_inicio'])) . ' al ' . date('d/m/Y', strtotime($solape['fecha_fin']))
                        . ' (precio $' . number_format($solape['precio_promocional'], 2) . '). '
                        . 'Desactívala primero o ajusta las fechas para que no se traslapen.';
                } else {
                    $pdo->prepare("INSERT INTO promociones (producto_id, sucursal_id, precio_promocional, fecha_inicio, fecha_fin, descripcion, usuario_id) VALUES (?,?,?,?,?,?,?)")
                        ->execute([$productoId, $esAmbas ? null : $sucursalId, $precioPromo, $fechaInicio, $fechaFin, $descripcion ?: null, $_SESSION['usuario_id']]);
                    // [FIX-DOBLE-ESCAPE-PROMO] mismo fix que en el error de traslape de arriba
                    // -- $msg tambien se escapa completo al mostrarse.
                    $msg = 'Promoción creada para "' . $prod['nombre_producto'] . '" en ' . ($esAmbas ? 'ambas sucursales' : $sucNombre) . '.';
                }
                $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockPromo) . ")");
                }
            }
        }

    } elseif ($accion === 'desactivar') {
        $id = intval(is_scalar($_POST['promocion_id'] ?? null) ? $_POST['promocion_id'] : 0);
        $stmtDes = $pdo->prepare("UPDATE promociones SET activo = 0 WHERE promocion_id = ?");
        $stmtDes->execute([$id]);
        // [FIX-PROMO-MSG-FALSO 2026-10-10] Antes decia "desactivada" aunque el id no existiera.
        $stmtExiste = $pdo->prepare("SELECT 1 FROM promociones WHERE promocion_id = ?");
        $stmtExiste->execute([$id]);
        if (!$stmtExiste->fetchColumn()) { $error = 'Esa promoción ya no existe.'; }
        else { $msg = 'Promoción desactivada.'; }

    } elseif ($accion === 'activar') {
        $id = intval(is_scalar($_POST['promocion_id'] ?? null) ? $_POST['promocion_id'] : 0);
        // [FIX] Reactivar una promoción también puede reintroducir un traslape: si se creó
        // otra promoción del mismo producto mientras esta estaba desactivada, al reactivarla
        // podrían quedar dos vigentes al mismo tiempo. Se aplica la misma validación que al crear.
        $stmtProm = $pdo->prepare("SELECT producto_id, sucursal_id, fecha_inicio, fecha_fin FROM promociones WHERE promocion_id = ?");
        $stmtProm->execute([$id]);
        $promAct = $stmtProm->fetch(PDO::FETCH_ASSOC);
        if (!$promAct) {
            $error = 'Promoción no encontrada.';
        } elseif ($promAct['fecha_fin'] < date('Y-m-d')) {
            // [FIX-PROMO-REACTIVAR-VENCIDA 2026-10-10] Antes decia "reactivada" y la promocion seguia Vencida.
            $error = 'No se puede reactivar: esa promoción ya venció el ' . date('d/m/Y', strtotime($promAct['fecha_fin'])) . '. Crea una nueva con fechas vigentes.';
        } else {
            // [FIX-ALTO-B-09] Traslape acotado a la misma sucursal (o promos legacy sin
            // sucursal_id), igual que al crear.
            // [FEATURE-PROMO-AMBAS-SUCURSALES] Si la promo que se reactiva es "ambas"
            // (sucursal_id NULL), aplicará en TODAS las sucursales al quedar activa, así que
            // hay que revisar traslape contra CUALQUIER promo activa del producto, no solo
            // contra otras NULL -- si no, una promo especifica de sucursal 1 creada mientras
            // esta estaba pausada no se detectaria.
            if ($promAct['sucursal_id'] === null) {
                $stmtSolapeAct = $pdo->prepare("
                    SELECT promocion_id FROM promociones
                    WHERE producto_id = ? AND activo = 1 AND promocion_id != ?
                      AND fecha_inicio <= ? AND fecha_fin >= ?
                    LIMIT 1
                ");
                $stmtSolapeAct->execute([$promAct['producto_id'], $id, $promAct['fecha_fin'], $promAct['fecha_inicio']]);
            } else {
                $stmtSolapeAct = $pdo->prepare("
                    SELECT promocion_id FROM promociones
                    WHERE producto_id = ? AND activo = 1 AND promocion_id != ?
                      AND (sucursal_id <=> ? OR sucursal_id IS NULL)
                      AND fecha_inicio <= ? AND fecha_fin >= ?
                    LIMIT 1
                ");
                $stmtSolapeAct->execute([$promAct['producto_id'], $id, $promAct['sucursal_id'], $promAct['fecha_fin'], $promAct['fecha_inicio']]);
            }
            if ($stmtSolapeAct->fetch()) {
                $error = 'No se puede reactivar: se traslapa en fechas con otra promoción activa del mismo producto. Desactívala primero.';
            } else {
                $pdo->prepare("UPDATE promociones SET activo = 1 WHERE promocion_id = ?")->execute([$id]);
                $msg = 'Promoción reactivada.';
            }
        }

    } elseif ($accion === 'eliminar') {
        $id = intval(is_scalar($_POST['promocion_id'] ?? null) ? $_POST['promocion_id'] : 0);
        $stmtEli = $pdo->prepare("DELETE FROM promociones WHERE promocion_id = ?");
        $stmtEli->execute([$id]);
        if ($stmtEli->rowCount() === 0) { $error = 'Esa promoción ya no existe.'; }
        else { $msg = 'Promoción eliminada.'; }
    }

    // [FIX-PROMO-PRG 2026-10-10] Exito -> redirigir (el mensaje viaja en sesion). Error -> se queda en la pagina
    // y, si era al crear, el formulario conserva lo que el usuario habia capturado (antes se borraba todo).
    if ($msg !== '' && $error === '') {
        $_SESSION['promo_flash'] = $msg;
        header('Location: promociones.php');
        exit();
    }
}

// [FIX-PROMO-CONSERVAR-FORM 2026-10-10] Valores del formulario: los de un intento fallido o los predeterminados.
$formPromo = ['sucursal' => '', 'producto_id' => 0, 'precio' => '', 'inicio' => date('Y-m-d'), 'fin' => date('Y-m-d', strtotime('+7 days')), 'descripcion' => ''];
$prodRestaurar = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($accion ?? '') === 'crear' && $error !== '') {
    $formPromo['sucursal']    = $sucursalIdRaw ?? '';
    $formPromo['producto_id'] = $productoId ?? 0;
    $formPromo['precio']      = $precioRaw ?? '';
    $formPromo['inicio']      = $fechaInicio ?? $formPromo['inicio'];
    $formPromo['fin']         = $fechaFin ?? $formPromo['fin'];
    $formPromo['descripcion'] = $descripcion ?? '';
    if (!empty($productoId)) {
        $stmtPR = $pdo->prepare("SELECT producto_id, codigo, nombre_producto, precio_venta, tipo_venta FROM productos WHERE producto_id = ? AND activo = 1");
        $stmtPR->execute([$productoId]);
        $prodRestaurar = $stmtPR->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

// ── Filtros ──────────────────────────────────────────────────────────────────
$filtroSucursal = intval(is_scalar($_GET['sucursal_f'] ?? null) ? $_GET['sucursal_f'] : 0);
$filtroEstado   = is_scalar($_GET['estado_f'] ?? null) ? $_GET['estado_f'] : 'todas';

$where  = '1=1';
$params = [];
// [FIX-ALTO-B-09] Filtrar por la sucursal real de la promo (pr.sucursal_id), no por la
// sucursal del usuario que la creo (u.sucursal_id) — para un Administrador esa columna
// es NULL y ocultaba sus promos del listado por completo. Las promos legacy sin
// sucursal_id (creadas antes de este fix) siguen contando como validas en cualquier filtro.
if ($filtroSucursal) { $where .= ' AND (pr.sucursal_id = ? OR pr.sucursal_id IS NULL)'; $params[] = $filtroSucursal; }
if ($filtroEstado === 'activas') {
    $where .= " AND pr.activo = 1 AND CURDATE() BETWEEN pr.fecha_inicio AND pr.fecha_fin";
} elseif ($filtroEstado === 'proximas') {
    $where .= " AND pr.activo = 1 AND pr.fecha_inicio > CURDATE()";
} elseif ($filtroEstado === 'vencidas') {
    $where .= " AND (pr.activo = 0 OR pr.fecha_fin < CURDATE())";
}

// ── Lista de promociones ─────────────────────────────────────────────────────
$stmtList = $pdo->prepare("
    SELECT pr.*,
           p.nombre_producto, p.codigo, p.precio_venta, p.tipo_venta,
           s.nombre AS sucursal_nombre,
           u.nombre_completo AS creador
    FROM promociones pr
    JOIN productos p        ON pr.producto_id = p.producto_id
    JOIN usuarios u         ON pr.usuario_id   = u.usuario_id
    LEFT JOIN sucursales s  ON pr.sucursal_id  = s.sucursal_id
    WHERE $where
    ORDER BY pr.created_at DESC
    LIMIT 200
");
$stmtList->execute($params);
$promociones = $stmtList->fetchAll(PDO::FETCH_ASSOC);

// ── Sucursales para filtros y formulario ─────────────────────────────────────
$sucursales = $pdo->query("SELECT sucursal_id, nombre FROM sucursales WHERE activo = 1 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Promociones — Ferretería Aldrete</title>
</head>
<body>
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: Arial, sans-serif; display: flex; height: 100vh; overflow: hidden; }
    .sidebar { width: 220px; background: white; border-right: 1px solid #e8e8e8; display: flex; flex-direction: column; transition: width 0.3s; flex-shrink: 0; overflow: hidden; }
    .sidebar.collapsed { width: 0; }
    .sidebar-header { padding: 18px 16px; border-bottom: 1px solid #f0f0f0; }
    .sidebar-header h3 { font-size: 14px; font-weight: 700; color: #14ace7; margin: 0; }
    .sidebar-header p  { font-size: 11px; color: #999; margin: 4px 0 0; }
    .sidebar-menu { flex: 1; padding: 8px 0; overflow-y: auto; }
    .menu-item { display: block; padding: 10px 16px; font-size: 13px; color: #555; cursor: pointer; border-left: 3px solid transparent; text-decoration: none; transition: all 0.15s; white-space: nowrap; }
    .menu-item:hover { background: #eef8ff; color: #14ace7; }
    .menu-item.active { background: #eef8ff; border-left-color: #14ace7; color: #14ace7; font-weight: 600; }
    .menu-label { padding: 8px 16px 4px; font-size: 10px; color: #14ace7; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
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
    .content { flex: 1; padding: 20px; overflow-y: auto; display: grid; grid-template-columns: 1fr 360px; gap: 16px; align-items: start; }
    .card { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 18px; margin-bottom: 14px; }
    .card h3 { font-size: 14px; font-weight: 600; color: #333; margin: 0 0 14px; }
    .msg-ok  { background: #e8f5e9; color: #2e7d32; border-left: 3px solid #2e7d32; padding: 11px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 14px; }
    .msg-err { background: #fdecea; color: #c0392b; border-left: 3px solid #c0392b; padding: 11px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 14px; }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f9f9f9; }
    th { padding: 9px 12px; text-align: left; font-size: 11px; color: #888; font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; border-bottom: 1px solid #eee; }
    td { padding: 9px 12px; font-size: 12px; color: #444; border-bottom: 0.5px solid #f5f5f5; vertical-align: middle; }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: #fafafa; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .badge-activa   { background: #e8f5e9; color: #2e7d32; }
    .badge-proxima  { background: #e3f2fd; color: #1565c0; }
    .badge-vencida  { background: #f0f0f0; color: #888; }
    .badge-inactiva { background: #fdecea; color: #c0392b; }
    .form-group { margin-bottom: 13px; }
    .form-group label { display: block; font-size: 12px; color: #555; margin-bottom: 5px; font-weight: 600; }
    .form-group input, .form-group select, .form-group textarea {
        width: 100%; padding: 9px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; font-family: Arial, sans-serif;
    }
    .form-group input:focus, .form-group select:focus { outline: none; border-color: #14ace7; }
    .btn-guardar { width: 100%; background: #14ace7; color: white; border: none; padding: 11px; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer; }
    .btn-guardar:hover { background: #1196cb; }
    .acciones { display: flex; gap: 4px; flex-wrap: wrap; }
    .btn-sm { padding: 4px 9px; border-radius: 5px; font-size: 11px; cursor: pointer; border: none; font-weight: 600; }
    .btn-desact { background: #fff8e1; color: #e65100; }
    .btn-act    { background: #e8f5e9; color: #2e7d32; }
    .btn-del    { background: #fdecea; color: #c0392b; }
    .search-wrap { position: relative; }
    .sugerencias { position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #ddd; border-top: none; border-radius: 0 0 6px 6px; z-index: 200; max-height: 200px; overflow-y: auto; display: none; box-shadow: 0 4px 12px rgba(0,0,0,.08); }
    .sug-item { padding: 9px 12px; cursor: pointer; font-size: 13px; border-bottom: 0.5px solid #f5f5f5; }
    .sug-item:hover { background: #eef8ff; }
    .prod-sel-box { background: #eef8ff; border: 1px solid #bbdefb; border-radius: 6px; padding: 10px 12px; display: none; margin-bottom: 10px; }
    .prod-sel-box strong { font-size: 13px; color: #1565c0; }
    .prod-sel-box small  { font-size: 11px; color: #666; display: block; margin-top: 2px; }
    .precio-preview { font-size: 12px; color: #2e7d32; margin-top: 4px; }
    .sin-resultados { padding: 30px; text-align: center; color: #aaa; font-size: 13px; }
    .filter-bar { display: flex; gap: 8px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 12px; }
    .filter-bar select, .filter-bar input { padding: 7px 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; }
    .filter-bar button { background: #14ace7; color: #fff; border: none; padding: 7px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; }
    .ahorro-badge { font-size: 11px; color: #2e7d32; font-weight: 700; }
    .precio-orig  { font-size: 11px; color: #aaa; text-decoration: line-through; }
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

<?php renderAdminSidebar('inventario_promociones'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2>Promociones</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <!-- Lista -->
        <div>
            <?php if ($msg):  ?><div class="msg-ok"><?=  htmlspecialchars($msg)  ?></div><?php endif; ?>
            <?php if ($error):?><div class="msg-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

            <!-- Filtros -->
            <form method="GET" class="filter-bar" style="margin-bottom:12px;">
                <div>
                    <label style="display:block;font-size:11px;color:#888;margin-bottom:3px;font-weight:600;">Sucursal</label>
                    <select name="sucursal_f">
                        <option value="">Todas</option>
                        <?php foreach ($sucursales as $s): ?>
                        <option value="<?= $s['sucursal_id'] ?>" <?= $filtroSucursal == $s['sucursal_id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['nombre']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="display:block;font-size:11px;color:#888;margin-bottom:3px;font-weight:600;">Estado</label>
                    <select name="estado_f">
                        <?php foreach (['todas'=>'Todas','activas'=>'Activas','proximas'=>'Próximas','vencidas'=>'Vencidas/Inactivas'] as $k=>$v): ?>
                        <option value="<?= $k ?>" <?= $filtroEstado===$k?'selected':'' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit">Filtrar</button>
                <a href="promociones.php" style="font-size:12px;color:#aaa;align-self:center;text-decoration:none;">Limpiar</a>
            </form>

            <div class="card" style="padding:0;">
                <?php if (count($promociones) > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Sucursal</th>
                            <th>Precio normal</th>
                            <th>Precio promo</th>
                            <th>Ahorro</th>
                            <th>Periodo</th>
                            <th>Estado</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($promociones as $pr):
                            $hoy    = date('Y-m-d');
                            $inicio = $pr['fecha_inicio'];
                            $fin    = $pr['fecha_fin'];
                            if (!$pr['activo']) {
                                $estBadge = 'badge-inactiva'; $estLabel = 'Inactiva';
                            } elseif ($hoy < $inicio) {
                                $estBadge = 'badge-proxima'; $estLabel = 'Próxima';
                            } elseif ($hoy > $fin) {
                                $estBadge = 'badge-vencida'; $estLabel = 'Vencida';
                            } else {
                                $estBadge = 'badge-activa'; $estLabel = 'Activa';
                            }
                            // [FIX-PROMO-PRECIO-OBSOLETO] Igual que cajeroInventario/promociones.php:
                            // si el precio normal se edita despues y queda por debajo del precio ya
                            // fijado de la promo, esta cuenta se volvia negativa y se mostraba como
                            // "--14.3%". No hay "ahorro" real que mostrar en ese caso.
                            $ahorroPct = ($pr['precio_venta'] > 0 && $pr['precio_promocional'] < $pr['precio_venta'])
                                ? round((1 - $pr['precio_promocional'] / $pr['precio_venta']) * 100, 1)
                                : 0;
                        ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($pr['nombre_producto']) ?></strong>
                                <div style="font-size:10px;color:#aaa;"><?= htmlspecialchars($pr['codigo']) ?></div>
                                <?php if ($pr['descripcion']): ?>
                                <div style="font-size:11px;color:#888;margin-top:2px;"><?= htmlspecialchars($pr['descripcion']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:12px;"><?= $pr['sucursal_nombre'] !== null ? htmlspecialchars($pr['sucursal_nombre']) : '<em style="color:#1565c0;">Ambas sucursales</em>' ?></td>
                            <td class="precio-orig">$<?= number_format($pr['precio_venta'], 2) ?></td>
                            <td style="font-weight:700;color:#2e7d32;">$<?= number_format($pr['precio_promocional'], 2) ?></td>
                            <td><span class="ahorro-badge">-<?= $ahorroPct ?>%</span></td>
                            <td style="font-size:11px;color:#555;">
                                <?= date('d/m/Y', strtotime($inicio)) ?><br>
                                <span style="color:#aaa;">→ <?= date('d/m/Y', strtotime($fin)) ?></span>
                            </td>
                            <td><span class="badge <?= $estBadge ?>"><?= $estLabel ?></span></td>
                            <td>
                                <!-- [AUTOFIX] BUG-09: action="promociones.php" explicito para que los botones
                                     funcionen correctamente aunque la URL tenga parametros GET de filtros -->
                                <div class="acciones">
                                    <?php if ($pr['activo']): ?>
                                    <form method="POST" action="promociones.php" style="display:inline;">
                                        <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="accion" value="desactivar">
                                        <input type="hidden" name="promocion_id" value="<?= $pr['promocion_id'] ?>">
                                        <button class="btn-sm btn-desact" type="submit">Pausar</button>
                                    </form>
                                    <?php else: ?>
                                    <form method="POST" action="promociones.php" style="display:inline;">
                                        <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="accion" value="activar">
                                        <input type="hidden" name="promocion_id" value="<?= $pr['promocion_id'] ?>">
                                        <button class="btn-sm btn-act" type="submit">Activar</button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="POST" action="promociones.php" style="display:inline;" onsubmit="return confirm('Eliminar esta promocion definitivamente?')">
                                        <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="accion" value="eliminar">
                                        <input type="hidden" name="promocion_id" value="<?= $pr['promocion_id'] ?>">
                                        <button class="btn-sm btn-del" type="submit">Eliminar</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                    <div class="sin-resultados">No hay promociones con ese filtro.</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Formulario crear -->
        <div>
            <div class="card">
                <h3>Nueva promoción</h3>

                <!-- [AUTOFIX] BUG-09: validacion movida a onsubmit del form para que funcione
                     tanto con click como con Enter, y action explicito para evitar GET params -->
                <form method="POST" action="promociones.php" id="formPromo" onsubmit="return validarForm()">
                    <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="accion" value="crear">
                    <input type="hidden" id="inputProductoId" name="producto_id" value="<?= $prodRestaurar ? intval($prodRestaurar['producto_id']) : '' ?>">

                    <div class="form-group">
                        <label>Sucursal *</label>
                        <select id="selSucursal" name="sucursal_id" onchange="onSucursalChange(this.value)">
                            <option value="">-- Selecciona sucursal --</option>
                            <?php if (count($sucursales) > 1): ?>
                            <option value="ambas" <?= $formPromo['sucursal'] === 'ambas' ? 'selected' : '' ?>>Ambas sucursales</option>
                            <?php endif; ?>
                            <?php foreach ($sucursales as $s): ?>
                            <option value="<?= $s['sucursal_id'] ?>" <?= (string)$formPromo['sucursal'] === (string)$s['sucursal_id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <!-- [FEATURE-PROMO-AMBAS-SUCURSALES] Aviso de que el buscador solo
                             ofrecera productos con stock en TODAS las sucursales cuando se
                             elige "Ambas" -- para que no parezca que el buscador esta vacio
                             o fallando cuando en realidad esta filtrando correctamente. -->
                        <div id="hintSucursal" style="font-size:11px;color:#888;margin-top:4px;display:none;">
                            Solo se muestran productos con stock disponible en <strong>ambas</strong> sucursales.
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Buscar producto *</label>
                        <div class="search-wrap">
                            <input type="text" id="busqProd" autocomplete="off"
                                   placeholder="Selecciona primero la sucursal..."
                                   disabled oninput="buscarProd()" onfocus="buscarProd()">
                            <div class="sugerencias" id="sugProd"></div>
                        </div>
                    </div>

                    <div class="prod-sel-box" id="prodSelBox">
                        <strong id="prodSelNombre"></strong>
                        <small id="prodSelInfo"></small>
                        <div class="precio-preview" id="precioPreview"></div>
                    </div>

                    <div class="form-group">
                        <label>Precio promocional ($) *</label>
                        <input type="number" name="precio_promocional" id="inputPrecioPromo"
                               step="0.01" min="0.01" placeholder="Ej. 45.00"
                               value="<?= htmlspecialchars($formPromo['precio']) ?>"
                               oninput="actualizarPreview()">
                    </div>

                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                        <div class="form-group">
                            <label>Fecha inicio *</label>
                            <input type="date" name="fecha_inicio" id="inputFechaInicio" min="2000-01-01" max="2100-12-31"
                                   value="<?= htmlspecialchars($formPromo['inicio']) ?>" onchange="sincronizarFechas()">
                        </div>
                        <div class="form-group">
                            <label>Fecha fin *</label>
                            <input type="date" name="fecha_fin" id="inputFechaFin" min="2000-01-01" max="2100-12-31"
                                   value="<?= htmlspecialchars($formPromo['fin']) ?>">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Descripción (opcional)</label>
                        <input type="text" name="descripcion" id="inputDescripcion" maxlength="255" value="<?= htmlspecialchars($formPromo['descripcion']) ?>" placeholder="Ej. Oferta de temporada, Liquidación, etc.">
                    </div>

                    <button class="btn-guardar" type="submit" id="btnCrearPromo">
                        Crear promoción
                    </button>
                </form>
            </div>

            <div class="card" style="font-size:12px;color:#666;line-height:1.7;">
                <h3 style="margin-bottom:10px;">Cómo funcionan</h3>
                <ul style="padding-left:16px;">
                    <li>El precio promocional se aplica automáticamente en <strong>Nueva venta</strong> mientras la promoción esté activa.</li>
                    <li>Se muestra el precio anterior tachado y el precio con descuento.</li>
                    <li>Al finalizar la venta se calcula el <strong>ahorro total</strong> del cliente.</li>
                    <li>Solo aplica al rango de fechas definido.</li>
                    <li>Puedes <em>pausar</em> una promoción sin eliminarla.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<script>
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }

let prodSelPrecio = 0;
let prodSelNombreTxt = '';   // nombre del producto elegido: si el usuario edita el texto, la seleccion se anula
let _busqSeq = 0;            // evita que una respuesta lenta pise a otra mas reciente
// Iconos del paquete (en lugar de emojis).
const ICONS = <?= json_encode(['warn' => icono('triangle-alert', '', 14)]) ?>;

function onSucursalChange(val) {
    const inp = document.getElementById('busqProd');
    inp.disabled = !val;
    inp.value    = '';
    inp.placeholder = val ? 'Escribe nombre o código...' : 'Selecciona primero la sucursal...';
    document.getElementById('inputProductoId').value = '';
    document.getElementById('prodSelBox').style.display = 'none';
    document.getElementById('sugProd').style.display = 'none';
    document.getElementById('hintSucursal').style.display = val === 'ambas' ? 'block' : 'none';
    prodSelPrecio = 0;
    prodSelNombreTxt = '';
    actualizarPreview();
}

// [FIX-PROMO-PRODUCTO-DESINCRONIZADO 2026-10-10] Si ya habias elegido un producto y luego cambias el texto del
// buscador, el producto elegido SEGUIA guardado (producto_id oculto) aunque el campo mostrara otra cosa: la
// promocion se creaba para el producto viejo. Ahora al editar el texto se anula la seleccion.
function anularSeleccionSiCambio() {
    const idInp = document.getElementById('inputProductoId');
    if (!idInp.value) return;
    if (document.getElementById('busqProd').value !== prodSelNombreTxt) {
        idInp.value = '';
        prodSelPrecio = 0;
        prodSelNombreTxt = '';
        document.getElementById('prodSelBox').style.display = 'none';
        actualizarPreview();
    }
}

function buscarProd() {
    anularSeleccionSiCambio();
    const suc = document.getElementById('selSucursal').value;
    const q   = document.getElementById('busqProd').value.trim();
    if (!suc) return;
    const miSeq = ++_busqSeq;
    fetch(`promociones.php?buscar_prods=1&sucursal_id=${suc}&q=${encodeURIComponent(q)}`)
        .then(r => r.json())
        .then(prods => {
            if (miSeq !== _busqSeq) return;   // llego una busqueda mas nueva: se ignora esta
            const div = document.getElementById('sugProd');
            if (!prods.length) { div.style.display = 'none'; return; }
            div.innerHTML = prods.map(p => `
                <div class="sug-item" onclick="selProd(${p.producto_id},'${escAtribJs(p.nombre_producto)}','${escAtribJs(p.codigo)}',${p.precio_venta},'${p.tipo_venta}')">
                    <strong>${esc(p.nombre_producto)}</strong>
                    <span style="color:#aaa;font-size:11px;margin-left:6px;">${esc(p.codigo)}</span>
                    <span style="float:right;color:#1565c0;font-size:12px;">$${parseFloat(p.precio_venta).toFixed(2)}</span>
                </div>
            `).join('');
            div.style.display = 'block';
        });
}

function selProd(id, nombre, codigo, precio, tipo) {
    document.getElementById('inputProductoId').value = id;
    document.getElementById('busqProd').value = nombre;
    document.getElementById('sugProd').style.display = 'none';
    prodSelPrecio = parseFloat(precio);
    prodSelNombreTxt = nombre;
    _busqSeq++;   // descarta busquedas en vuelo

    document.getElementById('prodSelNombre').textContent = nombre;
    document.getElementById('prodSelInfo').textContent   = 'Código: ' + codigo + ' · Precio normal: $' + parseFloat(precio).toFixed(2) + (tipo === 'Suelto' ? ' (granel)' : '');
    document.getElementById('prodSelBox').style.display = 'block';
    actualizarPreview();
    document.getElementById('inputPrecioPromo').focus();
}

function actualizarPreview() {
    const promo = parseFloat(document.getElementById('inputPrecioPromo').value) || 0;
    const div   = document.getElementById('precioPreview');
    if (!prodSelPrecio || !promo) { div.textContent = ''; return; }
    const ahorro = prodSelPrecio - promo;
    const pct    = ((ahorro / prodSelPrecio) * 100).toFixed(1);
    if (ahorro <= 0) {
        div.style.color = '#c0392b';
        div.innerHTML = ICONS.warn + ' El precio promo debe ser menor al precio normal.';
    } else {
        div.style.color = '#2e7d32';
        div.textContent = `Ahorro: $${ahorro.toFixed(2)} (${pct}% de descuento)`;
    }
}

function validarForm() {
    if (!document.getElementById('selSucursal').value) {
        alert('Selecciona la sucursal.'); return false;
    }
    if (!document.getElementById('inputProductoId').value) {
        alert('Selecciona un producto.'); return false;
    }
    const promo = parseFloat(document.getElementById('inputPrecioPromo').value) || 0;
    if (!promo) { alert('Ingresa el precio promocional.'); return false; }
    if (promo < 0.01) { alert('El precio promocional debe ser de al menos $0.01.'); return false; }
    if (Math.abs(promo * 100 - Math.round(promo * 100)) > 1e-6) { alert('El precio promocional solo puede tener hasta 2 decimales (ej. 45.50).'); return false; }
    if (prodSelPrecio > 0 && promo >= prodSelPrecio) {
        alert('El precio promocional debe ser menor al precio normal ($' + prodSelPrecio.toFixed(2) + ').'); return false;
    }
    const ini = document.getElementById('inputFechaInicio').value;
    const fin = document.getElementById('inputFechaFin').value;
    if (!ini || !fin) { alert('Ingresa las fechas de la promoción.'); return false; }
    if (ini < '2000-01-01' || fin > '2100-12-31') { alert('Las fechas deben estar entre los años 2000 y 2100.'); return false; }
    if (fin < ini) { alert('La fecha de fin no puede ser anterior al inicio.'); return false; }
    const hoy = new Date(); const hoyIso = hoy.getFullYear() + '-' + String(hoy.getMonth() + 1).padStart(2, '0') + '-' + String(hoy.getDate()).padStart(2, '0');
    if (fin < hoyIso) { alert('La fecha de fin ya pasó: la promoción nacería vencida. Elige una fecha de fin de hoy en adelante.'); return false; }
    const desc = document.getElementById('inputDescripcion').value;
    if (desc.length > 255) { alert('La descripción no puede tener más de 255 caracteres (escribiste ' + desc.length + ').'); return false; }
    // Evita crear la promocion dos veces con un doble clic.
    const btn = document.getElementById('btnCrearPromo');
    if (btn.dataset.enviando === '1') return false;
    btn.dataset.enviando = '1';
    btn.textContent = 'Creando...';
    return true;
}

// Si la fecha de inicio queda despues de la de fin, la de fin se corre 7 dias despues del inicio.
function sincronizarFechas() {
    const ini = document.getElementById('inputFechaInicio').value;
    const finEl = document.getElementById('inputFechaFin');
    if (ini && finEl.value && finEl.value < ini) {
        const d = new Date(ini + 'T00:00:00');
        d.setDate(d.getDate() + 7);
        finEl.value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
}

function esc(s) {
    return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/'/g,'&#39;').replace(/"/g,'&quot;');
}
// [FIX-C1] Escapa un valor para insertarlo dentro de un string JS de comillas simples
// que a su vez va dentro de un atributo HTML (onclick="...('...')"). esc() por si solo
// no basta ahi: el navegador decodifica las entidades HTML del atributo ANTES de
// ejecutar el JS, asi que un nombre con comilla podia cerrar el string y ejecutar
// codigo. Mismo criterio que ya usa cajero_nuevaVenta.php.
function escAtribJs(s) {
    return esc(String(s||'').replace(/\\/g,'\\\\').replace(/'/g,"\\'"));
}

document.getElementById('busqProd').addEventListener('blur', function() {
    setTimeout(() => { document.getElementById('sugProd').style.display = 'none'; }, 200);
});
// Al volver con "Atras" el navegador puede restaurar la pagina con el boton en "Creando...": se rehabilita.
window.addEventListener('pageshow', function() {
    const btn = document.getElementById('btnCrearPromo');
    if (btn) { btn.dataset.enviando = '0'; btn.textContent = 'Crear promoción'; }
});
// Enter dentro del buscador no debe enviar el formulario (la lista de resultados maneja Enter para elegir).
document.getElementById('busqProd').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') e.preventDefault();
});

// Si un intento de crear fallo en el servidor, se vuelve a mostrar lo que el usuario habia capturado.
<?php if ($prodRestaurar || $formPromo['sucursal'] !== ''): ?>
(function restaurarFormulario() {
    const suc = <?= json_encode((string)$formPromo['sucursal']) ?>;
    if (suc) {
        const inp = document.getElementById('busqProd');
        inp.disabled = false;
        inp.placeholder = 'Escribe nombre o código...';
        document.getElementById('hintSucursal').style.display = suc === 'ambas' ? 'block' : 'none';
    }
    <?php if ($prodRestaurar): ?>
    selProd(<?= intval($prodRestaurar['producto_id']) ?>, <?= json_encode($prodRestaurar['nombre_producto'], JSON_UNESCAPED_UNICODE) ?>, <?= json_encode($prodRestaurar['codigo'], JSON_UNESCAPED_UNICODE) ?>, <?= floatval($prodRestaurar['precio_venta']) ?>, <?= json_encode($prodRestaurar['tipo_venta']) ?>);
    document.getElementById('sugProd').style.display = 'none';
    <?php endif; ?>
})();
<?php endif; ?>
</script>
<script src="../includes/dropdown_keynav.js"></script>
<script>
// [FEATURE-DROPDOWN-KEYNAV] Navegar los resultados de búsqueda con flechas y Enter.
attachDropdownKeyNav(
    document.getElementById('busqProd'),
    document.getElementById('sugProd'),
    function () { document.getElementById('sugProd').style.display = 'none'; }
);
</script>
<script src="../includes/seleccionar_cantidad.js?v=3"></script>
<script src="../includes/anti_doble_envio.js"></script>
</body>
</html>
