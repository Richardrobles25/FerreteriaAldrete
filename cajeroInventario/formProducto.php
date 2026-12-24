<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once '../includes/topbar_info.php';
verificarSesion();
verificarRol(['Administrador', 'Inventario', 'Inventario/Cajero']);

// [FIX-CRIT-04 REVERTIDO 2026-08-26] Regla real confirmada por el usuario: nadie más que
// Administrador CREA productos nuevos ni usa el importador de Excel (ver productos.php),
// pero cualquier rol (Administrador, Inventario, Inventario/Cajero) SÍ puede editar
// precio/nombre/categoría/etc. de un producto que YA tiene en su propia sucursal — este
// archivo es EDIT-ONLY (ver candado de $producto_id abajo) y solo encuentra productos que
// ya tienen fila en stock_sucursal para $_SESSION['sucursal_id'], así que nunca se toca un
// producto que la sucursal no tenga ya.
// [FIX-ACTIVO-NO-REVALIDADO] La afirmación de arriba no distinguía activo de inactivo: la
// fila de stock_sucursal existe aunque el producto ya haya sido dado de baja de esta
// sucursal (activo=0) — antes se podía entrar directo por URL (o con la pestaña ya abierta
// desde antes de la baja) y seguir editando el catálogo global de un producto que ya no
// debería estar disponible aquí. Confirmado en vivo.

$editando  = null;
$errores   = [];
$esEdicion = isset($_GET['id']);

// En cajeroInventario no se pueden crear productos nuevos al catálogo global.
// Solo el administrador puede crear productos; aquí solo se editan los existentes.
if (!$esEdicion) {
    header('Location: productos.php?msg=solo_catalogo');
    exit();
}
$proveedoresProducto = [];

function esValorEnteroValido($valor): bool {
    if ($valor === null || $valor === '') {
        return true;
    }
    return preg_match('/^\d+$/', trim((string) $valor)) === 1;
}

function normalizarNumeroFormulario($valor): string {
    $valor = trim((string) $valor);
    if ($valor === '') {
        return '0';
    }
    return str_replace(',', '.', $valor);
}

if ($esEdicion) {
    $stmt = $pdo->prepare("
        SELECT p.*, ss.stock_actual, ss.stock_minimo, ss.stock_maximo
        FROM productos p
        INNER JOIN stock_sucursal ss ON ss.producto_id = p.producto_id AND ss.sucursal_id = ? AND ss.activo = 1
        WHERE p.producto_id = ?
    ");
    $stmt->execute([$_SESSION['sucursal_id'], intval(is_scalar($_GET['id'] ?? null) ? $_GET['id'] : 0)]);
    $editando = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$editando) { header('Location: productos.php?msg=producto_no_disponible'); exit(); }

    $stmtPP = $pdo->prepare("
        SELECT pp.proveedor_id, pp.codigo_proveedor, p.nombre AS nombre_proveedor
        FROM producto_proveedor pp
        JOIN proveedores p ON pp.proveedor_id = p.proveedor_id
        WHERE pp.producto_id = ?
    ");
    $stmtPP->execute([$editando['producto_id']]);
    $proveedoresProducto = $stmtPP->fetchAll(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // [FIX-NC3] Verificar CSRF: este formulario no tenia ninguna validacion de token,
    // a diferencia de proveedores.php/categorias.php/unidades.php que ya la tienen.
    requerirCSRF($_POST['_token'] ?? '', 'formProducto.php');
    $codigo           = strtoupper(trim(is_scalar($_POST['codigo'] ?? null) ? (string)$_POST['codigo'] : ''));
    $nombre_producto  = trim(is_scalar($_POST['nombre_producto'] ?? null) ? (string)$_POST['nombre_producto'] : '');
    $descripcion      = trim(is_scalar($_POST['descripcion'] ?? null) ? (string)$_POST['descripcion'] : '');
    $categoria_id     = intval(is_scalar($_POST['categoria_id'] ?? null) ? $_POST['categoria_id'] : 0) ?: null;
    $precio_compra    = floatval(normalizarNumeroFormulario(is_scalar($_POST['precio_compra'] ?? null) ? $_POST['precio_compra'] : 0));
    $precio_venta     = floatval(normalizarNumeroFormulario(is_scalar($_POST['precio_venta'] ?? null) ? $_POST['precio_venta'] : 0));
    $precio_mayoreo   = floatval(normalizarNumeroFormulario(is_scalar($_POST['precio_mayoreo'] ?? null) ? $_POST['precio_mayoreo'] : 0));
    $stock_minimo_raw = is_scalar($_POST['stock_minimo'] ?? null) ? $_POST['stock_minimo'] : 0;
    $stock_maximo_raw = is_scalar($_POST['stock_maximo'] ?? null) ? $_POST['stock_maximo'] : 0;
    $stock_minimo     = floatval(normalizarNumeroFormulario($stock_minimo_raw));
    $stock_maximo     = floatval(normalizarNumeroFormulario($stock_maximo_raw));
    $tipo_venta       = is_scalar($_POST['tipo_venta'] ?? null) ? $_POST['tipo_venta'] : 'Unidad';
    $unidad_medida    = trim(is_scalar($_POST['unidad_medida'] ?? null) ? (string)$_POST['unidad_medida'] : '');
    $cantidad_inicial_raw = is_scalar($_POST['cantidad_inicial'] ?? null) ? $_POST['cantidad_inicial'] : 0;
    $cantidad_inicial = floatval(normalizarNumeroFormulario($cantidad_inicial_raw));
    $proveedores_sel  = is_array($_POST['proveedores'] ?? null) ? $_POST['proveedores'] : [];
    $codigos_prov     = is_array($_POST['codigos_prov'] ?? null) ? $_POST['codigos_prov'] : [];
    // [FIX-CRIT] Este archivo es EDIT-ONLY (ver bloque de arriba: sin ?id= redirige de
    // inmediato) — solo el Administrador puede dar de alta productos nuevos, y esa
    // restriccion se hacia cumplir unicamente en el GET. El POST seguia confiando en
    // producto_id tal cual llegaba del formulario: un POST forjado con producto_id=0 (o
    // apuntando a OTRO producto distinto al validado arriba con stock en la sucursal del
    // usuario) tomaba la rama de "crear producto nuevo" o editaba un producto arbitrario del
    // catalogo global, sin pasar por ningun candado de rol. Ahora el ID real siempre viene
    // de $editando (ya validado contra ?id= + stock_sucursal de ESTE usuario), nunca del
    // valor que mando el navegador.
    $producto_id      = intval($editando['producto_id'] ?? 0);
    if (!$producto_id) {
        header('Location: productos.php?msg=solo_catalogo');
        exit();
    }

    if (!$codigo)           $errores[] = 'El código es obligatorio.';
    if (!$nombre_producto)  $errores[] = 'El nombre del producto es obligatorio.';
    // [FIX-PRODUCTO-LARGO] productos.codigo es VARCHAR(50) y nombre_producto VARCHAR(150) sin
    // ningun tope en el servidor (tampoco maxlength en el HTML) — un valor mas largo se
    // truncaba en silencio y se guardaba como "editado correctamente", sin ningun aviso.
    // Probado en vivo contra un producto real: el codigo/nombre guardado no coincidia con lo
    // capturado. Mismo patron ya corregido en categorias.php/unidades.php/formEmpleado.php.
    if (mb_strlen($codigo) > 50) $errores[] = 'El código no puede tener más de 50 caracteres.';
    if (mb_strlen($nombre_producto) > 150) $errores[] = 'El nombre del producto no puede tener más de 150 caracteres.';
    // [FIX-UNIDAD-PERSONALIZADA-LARGA] La opcion "Escribir otra" del selector de unidad usa el
    // mismo campo unidad_medida (productos.unidad_medida es VARCHAR(30)) sin ningun tope, a
    // diferencia de unidades.php que ya limita a 30 caracteres por la misma razon. Un nombre
    // mas largo (pero que si cabe en unidades_medida.nombre, VARCHAR(50)) tronaba el UPDATE con
    // un error de MySQL en modo estricto ("Data too long"), mostrando solo el generico "No se
    // pudo guardar el producto" sin explicar por que. Probado en vivo contra el servidor.
    if (mb_strlen($unidad_medida) > 30) $errores[] = 'La unidad de medida no puede tener más de 30 caracteres.';
    if ($precio_venta <= 0) $errores[] = 'El precio de venta debe ser mayor a 0.';
    // [FIX-PRECIO-MAX-01] precio_compra/venta/mayoreo son DECIMAL(10,2) (tope tecnico
    // 99,999,999.99), pero ningun producto real de una ferreteria cuesta eso — un tope de
    // $500,000 (igual al que ya usan abrirCaja/corteCaja) atrapa un error de dedo mucho antes
    // y evita la PDOException cruda que antes solo se veia como "No se pudo guardar el
    // producto", sin explicar por que.
    if ($precio_compra > 500000 || $precio_venta > 500000 || $precio_mayoreo > 500000) {
        $errores[] = 'Los precios no pueden ser mayores a $500,000.00. Verifica la cantidad capturada.';
    }
    // [FIX-MAYOREO-MAYOR-VENTA] (portado de admin/inventario_formProducto.php) El precio de
    // mayoreo es un descuento por comprar varias piezas -- no tenia ningun candado que
    // impidiera capturarlo MAS ALTO que el precio de venta normal.
    if ($precio_mayoreo > 0 && $precio_mayoreo > $precio_venta) {
        $errores[] = 'El precio de mayoreo no puede ser mayor al precio de venta normal.';
    }
    if ($tipo_venta !== 'Suelto') {
        if (!esValorEnteroValido($stock_minimo_raw)) $errores[] = 'El stock minimo solo acepta valores enteros cuando el tipo de venta es por unidad.';
        if (!esValorEnteroValido($stock_maximo_raw)) $errores[] = 'El stock maximo solo acepta valores enteros cuando el tipo de venta es por unidad.';
        if (!$producto_id && !esValorEnteroValido($cantidad_inicial_raw)) {
            $errores[] = 'La cantidad inicial solo acepta valores enteros cuando el tipo de venta es por unidad.';
        }
    }
    // [FIX-STOCK-MAX-FORMPRODUCTO] stock_minimo/stock_maximo son DECIMAL(10,3) (tope tecnico
    // 9,999,999.999) sin ningun validador de tope superior — un error de dedo se guardaba
    // truncado en silencio al maximo de la columna. Mismo tope de 999,999 que ya usa
    // entradas.php/compras.php para el mismo campo.
    if ($stock_minimo > 999999 || $stock_maximo > 999999) {
        $errores[] = 'El stock mínimo/máximo no puede ser mayor a 999,999.';
    }

    if ($codigo) {
        $stmtCheck = $pdo->prepare("SELECT producto_id FROM productos WHERE codigo = ? AND producto_id != ?");
        $stmtCheck->execute([$codigo, $producto_id]);
        if ($stmtCheck->fetch()) $errores[] = 'Ya existe un producto con ese código en el catálogo.';
    }

    // [FIX-UNIDAD-DESYNC 2026-09-20] unidad_medida_nueva solo llega en '1' cuando el usuario
    // usó "Escribir otra" (ver JS del submit, mas abajo) -- es la unica ruta legitima para
    // crear una unidad nueva en el catalogo global. Si el valor NO vino de ahi, debe existir
    // YA en el catalogo actual (lectura fresca, no la que trae el <select> desde que se cargo
    // la pagina). Sin este candado, un <select> que quedo con la unidad VIEJA seleccionada
    // (renombrada por otro usuario mientras este formulario seguia abierto) volvia a crear esa
    // unidad vieja como fila nueva y separada del catalogo al guardar -- reproducido en vivo
    // (D1): "pieza" -> "pieza2026" mientras este formulario seguia abierto con "pieza"
    // seleccionada; al guardar, "pieza" reaparecio como unidad nueva con 1 producto, separada
    // de "pieza2026" con los otros 6.
    $unidadEsNueva = ($_POST['unidad_medida_nueva'] ?? '') === '1';
    if ($unidad_medida !== '' && !$unidadEsNueva) {
        $stmtUnidadExiste = $pdo->prepare("SELECT COUNT(*) FROM unidades_medida WHERE nombre = ?");
        $stmtUnidadExiste->execute([$unidad_medida]);
        if (!$stmtUnidadExiste->fetchColumn()) {
            $errores[] = 'La unidad de medida seleccionada ya no existe en el catálogo (probablemente fue renombrada). Recarga la página e inténtalo de nuevo.';
        }
    }

    if (empty($errores)) {
        // [FIX-CONSISTENCIA] Igual que admin/inventario_formProducto.php (FIX-MEDIO-H-07):
        // guardar un producto es una secuencia de varias escrituras (catalogo, stock_sucursal,
        // borrar+re-insertar sus proveedores) que antes corria sin transaccion — una falla a
        // mitad de la secuencia podia dejar, por ejemplo, el catalogo actualizado pero sus
        // proveedores borrados sin el re-insertado que los reemplaza.
        $pdo->beginTransaction();
        try {
            // [CAMBIO-UNIDAD-GLOBAL 2026-09-09] unidades_medida ya es catalogo global.
            // [FIX-UNIDAD-DESYNC 2026-09-20] Solo se crea si de verdad es nueva (ver validacion
            // arriba) -- si no lo es, ya se confirmo que el nombre existe en el catalogo actual.
            if ($unidad_medida !== '' && $unidadEsNueva) {
                $pdo->prepare("INSERT IGNORE INTO unidades_medida (nombre) VALUES (?)")
                    ->execute([$unidad_medida]);
            }

            // Actualizar catálogo (datos compartidos) — este archivo es EDIT-ONLY, nunca crea
            // productos nuevos (ver candado de $producto_id arriba), y solo edita productos
            // que ya existen en la sucursal del usuario. Cualquier rol que llegue aquí puede
            // tocar estos campos (regla confirmada 2026-08-26: solo CREAR está restringido).
            $pdo->prepare("
                UPDATE productos SET codigo=?,nombre_producto=?,descripcion=?,categoria_id=?,
                precio_compra=?,precio_venta=?,precio_mayoreo=?,tipo_venta=?,unidad_medida=?
                WHERE producto_id=?
            ")->execute([$codigo,$nombre_producto,$descripcion,$categoria_id,
                         $precio_compra,$precio_venta,$precio_mayoreo,
                         $tipo_venta,$unidad_medida ?: null,$producto_id]);

            // Actualizar proveedores
            // [FIX-PROVEEDOR-DUPLICADO] producto_proveedor no tiene restriccion UNIQUE sobre
            // (producto_id, proveedor_id) -- elegir el mismo proveedor dos veces (autocomplete
            // + "Agregar otro proveedor") insertaba dos filas para el mismo proveedor con
            // distinto codigo_proveedor cada vez que se guardaba. Probado en vivo. Se
            // deduplica por proveedor_id antes de insertar, quedandose con la ULTIMA
            // aparicion (mismo criterio ya usado para el lote de "agregar del catalogo").
            $proveedoresDedup = [];
            foreach ($proveedores_sel as $idx => $prov_id) {
                $prov_id = intval($prov_id);
                if (!$prov_id) continue;
                $proveedoresDedup[$prov_id] = $codigos_prov[$idx] ?? '';
            }
            $pdo->prepare("DELETE FROM producto_proveedor WHERE producto_id = ?")->execute([$producto_id]);
            foreach ($proveedoresDedup as $prov_id => $cod) {
                $pdo->prepare("INSERT INTO producto_proveedor (producto_id,proveedor_id,codigo_proveedor) VALUES (?,?,?)")
                    ->execute([$producto_id, $prov_id, $cod]);
            }
            // Actualizar stock de esta sucursal
            $pdo->prepare("
                UPDATE stock_sucursal SET stock_minimo=?,stock_maximo=?
                WHERE producto_id=? AND sucursal_id=?
            ")->execute([$stock_minimo,$stock_maximo,$producto_id,$_SESSION['sucursal_id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $errores[] = 'No se pudo guardar el producto. Intenta de nuevo.';
        }

        if (empty($errores)) {
            header('Location: productos.php?msg=editado');
            exit();
        }
    }
}

$categorias  = $pdo->query("SELECT * FROM categorias ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$proveedores = $pdo->query("SELECT proveedor_id, nombre FROM proveedores WHERE activo=1 ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
$unidadesMedida = $pdo->query("SELECT nombre FROM unidades_medida ORDER BY nombre ASC")->fetchAll(PDO::FETCH_COLUMN);

// Categoría actual para pre-llenar el autocomplete
$categoriaNombreActual = '';
if ($editando && $editando['categoria_id']) {
    foreach ($categorias as $cat) {
        if ($cat['categoria_id'] == $editando['categoria_id']) {
            $categoriaNombreActual = $cat['nombre'];
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $editando?'Editar':'Nuevo' ?> Producto — Ferretería Aldrete</title>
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
    .content { flex: 1; padding: 24px; overflow-y: auto; display: flex; justify-content: center; }
    .form-card { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 26px; width: 100%; max-width: 680px; height: fit-content; }
    .form-card h1 { font-size: 18px; font-weight: 600; color: #222; margin: 0 0 6px; }
    .form-card > p { font-size: 13px; color: #888; margin: 0 0 22px; }
    .errores { background: #fdecea; color: #c0392b; padding: 12px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 18px; border-left: 3px solid #c0392b; }
    .errores ul { margin: 6px 0 0 16px; }
    .seccion { margin-bottom: 22px; padding-bottom: 22px; border-bottom: 0.5px solid #f0f0f0; }
    .seccion:last-of-type { border-bottom: none; }
    .seccion-titulo { font-size: 12px; font-weight: 700; color: #aaa; text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 14px; }
    .form-group { margin-bottom: 14px; }
    .form-group label { display: block; font-size: 13px; color: #555; margin-bottom: 6px; font-weight: 600; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; color: #333; font-family: Arial, sans-serif; }
    .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #14ace7; }
    .form-group textarea { min-height: 70px; resize: vertical; }
    .form-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; }
    .form-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .hint { font-size: 11px; color: #aaa; margin-top: 3px; }

    /* ── Autocomplete ── */
    .autocomplete-wrap { position: relative; }
    .autocomplete-wrap input { width: 100%; }
    .autocomplete-dropdown { display: none; position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #e0e0e0; border-radius: 6px; box-shadow: 0 4px 14px rgba(0,0,0,0.1); z-index: 200; max-height: 220px; overflow-y: auto; margin-top: 2px; }
    .autocomplete-dropdown.visible { display: block; }
    .ac-item { padding: 10px 14px; cursor: pointer; font-size: 13px; color: #333; border-bottom: 0.5px solid #f5f5f5; transition: background 0.1s; }
    .ac-item:last-child { border-bottom: none; }
    .ac-item:hover, .ac-item.highlighted { background: #eef8ff; color: #14ace7; }
    .ac-item strong { color: #14ace7; }
    .ac-empty { padding: 12px 14px; font-size: 13px; color: #aaa; text-align: center; }
    .ac-tag { display: inline-flex; align-items: center; gap: 6px; background: #e3f2fd; color: #1565c0; font-size: 13px; font-weight: 600; padding: 5px 12px; border-radius: 99px; margin-top: 6px; }
    .ac-tag button { background: none; border: none; color: #1565c0; cursor: pointer; font-size: 16px; line-height: 1; padding: 0; }
    .ac-tag.cat-tag { background: #e3f2fd; color: #1565c0; }
    .ac-tag.cat-tag button { color: #1565c0; }

    /* ── Precios ── */
    .margen-preview { background: #f9f9f9; border-radius: 6px; padding: 10px 12px; font-size: 12px; color: #555; margin-top: 8px; display: none; }
    .margen-preview.positivo { background: #e8f5e9; color: #2e7d32; }
    .margen-preview.negativo { background: #fdecea; color: #c0392b; }

    /* ── Tipo venta ── */
    .tipo-venta-selector { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .tipo-btn { border: 2px solid #eee; border-radius: 8px; padding: 12px; cursor: pointer; text-align: center; transition: all 0.15s; }
    .tipo-btn:hover { border-color: #ffcc80; }
    .tipo-btn.selected { border-color: #14ace7; background: #eef8ff; }
    .tipo-btn input { display: none; }
    .tipo-btn-titulo { font-size: 13px; font-weight: 700; color: #333; }
    .tipo-btn-desc { font-size: 11px; color: #888; margin-top: 2px; }

    /* ── Proveedores ── */
    .prov-entrada { background: #f9f9f9; border-radius: 8px; padding: 14px; margin-bottom: 10px; }
    .prov-entrada-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
    .prov-entrada-titulo { font-size: 12px; font-weight: 600; color: #888; }
    .btn-quitar-prov { background: #fdecea; color: #c0392b; border: none; padding: 5px 10px; border-radius: 5px; cursor: pointer; font-size: 12px; font-weight: 600; }
    .prov-row-campos { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .prov-row-campos input { padding: 9px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; width: 100%; }
    .prov-row-campos input:focus { outline: none; border-color: #14ace7; }
    .prov-tag-nombre { font-size: 13px; font-weight: 600; color: #333; }
    .btn-agregar-prov { background: #f0f0f0; color: #555; border: none; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-agregar-prov:hover { background: #e0e0e0; }

    /* ── Acciones ── */
    .acciones-form { display: flex; gap: 10px; }
    .btn-guardar { flex: 1; background: #14ace7; color: white; border: none; padding: 13px; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer; }
    .btn-guardar:hover { background: #1196cb; }
    .btn-cancelar { background: white; color: #666; border: 1px solid #ddd; padding: 13px 22px; border-radius: 6px; font-size: 14px; cursor: pointer; text-decoration: none; display: flex; align-items: center; }
    .btn-cancelar:hover { background: #f5f5f5; }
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
        <a class="menu-item active" href="productos.php">Productos</a>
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
            <h2><?= $editando?'Editar producto':'Nuevo producto' ?></h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <div class="form-card">
            <h1><?= $editando?'Editar producto':'Registrar nuevo producto' ?></h1>
            <p><?= $editando?'Modifica los datos del producto.':'Completa el formulario para agregar un producto al inventario.' ?></p>

            <?php if (!empty($errores)): ?>
                <div class="errores">
                    <ul><?php foreach($errores as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <form method="POST" id="formProducto">
                <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="producto_id" value="<?= $editando['producto_id'] ?? 0 ?>">
                <input type="hidden" name="categoria_id" id="hiddenCategoriaId" value="<?= $editando['categoria_id'] ?? '' ?>">

                <!-- ── IDENTIFICACIÓN ── -->
                <div class="seccion">
                    <div class="seccion-titulo">Identificación</div>

                    <div class="form-row-2">
                        <div class="form-group">
                            <label>Código *</label>
                            <input type="text" name="codigo"
                                value="<?= htmlspecialchars(is_scalar($_POST['codigo'] ?? null) ? $_POST['codigo'] : ($editando['codigo'] ?? '')) ?>"
                                placeholder="Ej. CEM-050"
                                oninput="this.value=this.value.toUpperCase()"
                                maxlength="50"
                                autocomplete="off">
                            <div class="hint">Único en el catálogo. Puede ser código de barras.</div>
                        </div>

                        <!-- Categoría con autocomplete -->
                        <div class="form-group">
                            <label>Categoría</label>
                            <div class="autocomplete-wrap" id="wrapCategoria">
                                <input type="text" id="inputCategoria"
                                    placeholder="Escribe para buscar..."
                                    autocomplete="off"
                                    value="<?= htmlspecialchars($categoriaNombreActual) ?>"
                                    onfocus="abrirAc('categoria')"
                                    oninput="filtrarAc('categoria', this.value)">
                                <div class="autocomplete-dropdown" id="dropCategoria"></div>
                            </div>
                            <?php if ($categoriaNombreActual): ?>
                                <div class="ac-tag cat-tag" id="tagCategoria">
                                    <?= htmlspecialchars($categoriaNombreActual) ?>
                                    <button type="button" onclick="limpiarCategoria()"><?= icono('x', '', 12) ?></button>
                                </div>
                            <?php else: ?>
                                <div class="ac-tag cat-tag" id="tagCategoria" style="display:none;"></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Nombre del producto *</label>
                        <input type="text" name="nombre_producto"
                            value="<?= htmlspecialchars(is_scalar($_POST['nombre_producto'] ?? null) ? $_POST['nombre_producto'] : ($editando['nombre_producto'] ?? '')) ?>"
                            placeholder="Nombre completo del producto" maxlength="150">
                    </div>

                    <div class="form-group">
                        <label>Descripción</label>
                        <textarea name="descripcion" placeholder="Descripción, especificaciones técnicas..."><?= htmlspecialchars(is_scalar($_POST['descripcion'] ?? null) ? $_POST['descripcion'] : ($editando['descripcion'] ?? '')) ?></textarea>
                    </div>
                </div>

                <!-- ── PRECIOS ── -->
                <div class="seccion">
                    <div class="seccion-titulo">Precios</div>
                    <div class="form-row-3">
                        <div class="form-group">
                            <label>Precio de compra</label>
                            <input type="number" name="precio_compra"
                                value="<?= $_POST['precio_compra'] ?? $editando['precio_compra'] ?? 0 ?>"
                                id="inputPrecioCompra"
                                class="js-zero-default"
                                step="0.01" min="0" placeholder="0.00"
                                oninput="calcularMargen()">
                        </div>
                        <div class="form-group">
                            <label>Precio de venta *</label>
                            <input type="number" name="precio_venta"
                                value="<?= $_POST['precio_venta'] ?? $editando['precio_venta'] ?? '' ?>"
                                id="inputPrecioVenta"
                                class="js-zero-default"
                                step="0.01" min="0.01" placeholder="0.00"
                                oninput="calcularMargen()">
                        </div>
                        <div class="form-group">
                            <label>Precio mayoreo</label>
                            <input type="number" name="precio_mayoreo"
                                value="<?= $_POST['precio_mayoreo'] ?? $editando['precio_mayoreo'] ?? 0 ?>"
                                class="js-zero-default"
                                step="0.01" min="0" placeholder="0.00">
                        </div>
                    </div>
                    <div class="form-row-2">
                        <div class="form-group">
                            <label>Porcentaje de ganancia</label>
                            <input type="number" id="inputPorcentajeGanancia"
                                class="js-zero-default"
                                step="0.01" min="0" placeholder="0.00"
                                oninput="actualizarPrecioDesdeGanancia()">
                            <div class="hint">Al modificarlo se recalcula el precio de venta.</div>
                        </div>
                    </div>
                    <div class="margen-preview" id="margenPreview"></div>
                </div>

                <!-- ── STOCK ── -->
                <div class="seccion">
                    <div class="seccion-titulo">Control de stock</div>
                    <div class="form-row-3">
                        <?php if (!$editando): ?>
                        <div class="form-group">
                            <label>Cantidad inicial</label>
                            <input type="text" name="cantidad_inicial"
                                value="<?= $_POST['cantidad_inicial'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0" inputmode="decimal" lang="en">
                            <div class="hint">Stock con el que arranca.</div>
                        </div>
                        <?php else:
                            // [FIX-STOCK-ACTUAL-INVISIBLE] (espejo de admin/inventario_formProducto.php)
                            // Este archivo es edit-only ($editando siempre viene con datos), asi que
                            // "Cantidad inicial" nunca se mostraba y el stock_actual real de la
                            // sucursal tampoco aparecia en ningun lado — solo minimo/maximo
                            // (editables). Es de solo lectura a proposito: el stock real solo debe
                            // cambiar via Entradas/Salidas o una re-importacion de Excel (que
                            // preserva el stock_actual existente para no pisar un conteo fisico
                            // real), nunca escribiendose aqui. $tipoActual todavia no esta definido
                            // en este punto del archivo (la seccion "Tipo de venta" viene despues),
                            // asi que se calcula el mismo valor de forma local.
                            $tipoActualStock = $_POST['tipo_venta'] ?? $editando['tipo_venta'] ?? 'Unidad';
                            $esSueltoEdit = $tipoActualStock === 'Suelto';
                            $stockActualNum = (float)($editando['stock_actual'] ?? 0);
                            $stockActualFmt = $esSueltoEdit
                                ? rtrim(rtrim(number_format($stockActualNum, 3, '.', ''), '0'), '.')
                                : number_format($stockActualNum, 0);
                        ?>
                        <div class="form-group">
                            <label>Stock actual</label>
                            <input type="text" value="<?= htmlspecialchars($stockActualFmt) ?>" disabled
                                style="background:#f5f5f5;color:#888;cursor:not-allowed;">
                            <div class="hint">Solo cambia con Entradas/Salidas o una nueva importación de Excel.</div>
                        </div>
                        <?php endif; ?>
                        <div class="form-group">
                            <label>Stock mínimo</label>
                            <input type="text" name="stock_minimo"
                                value="<?= $_POST['stock_minimo'] ?? $editando['stock_minimo'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0" inputmode="decimal" lang="en">
                            <div class="hint">Dispara alerta de reabasto.</div>
                        </div>
                        <div class="form-group">
                            <label>Stock máximo</label>
                            <input type="text" name="stock_maximo"
                                value="<?= $_POST['stock_maximo'] ?? $editando['stock_maximo'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0" inputmode="decimal" lang="en">
                            <div class="hint" id="hintStockDecimales">Si eliges Suelto / Granel puedes usar decimales.</div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Tipo de venta</label>
                        <?php $tipoActual = $_POST['tipo_venta'] ?? $editando['tipo_venta'] ?? 'Unidad'; ?>
                        <div class="tipo-venta-selector">
                            <label class="tipo-btn <?= $tipoActual==='Unidad'?'selected':'' ?>" onclick="seleccionarTipo('Unidad')">
                                <input type="radio" name="tipo_venta" value="Unidad" <?= $tipoActual==='Unidad'?'checked':'' ?>>
                                <div class="tipo-btn-titulo">Unidad</div>
                                <div class="tipo-btn-desc">Se vende por piezas enteras</div>
                            </label>
                            <label class="tipo-btn <?= $tipoActual==='Suelto'?'selected':'' ?>" onclick="seleccionarTipo('Suelto')">
                                <input type="radio" name="tipo_venta" value="Suelto" <?= $tipoActual==='Suelto'?'checked':'' ?>>
                                <div class="tipo-btn-titulo">Suelto / Granel</div>
                                <div class="tipo-btn-desc">Se vende por metros, kg, litros...</div>
                            </label>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Unidad de medida</label>
                        <?php
                        $unidadActual = $_POST['unidad_medida'] ?? $editando['unidad_medida'] ?? '';
                        $enLista = in_array($unidadActual, $unidadesMedida, true);
                        ?>
                        <select name="unidad_medida" id="selectUnidadMedida" onchange="toggleUnidadPersonalizada(this.value)">
                            <option value="">— Sin unidad —</option>
                            <?php foreach ($unidadesMedida as $u): ?>
                                <option value="<?= htmlspecialchars($u) ?>" <?= $unidadActual === $u ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($u) ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="__otra__" <?= ($unidadActual && !$enLista) ? 'selected' : '' ?>>— Escribir otra —</option>
                        </select>
                        <input type="text" id="inputUnidadPersonalizada" name="unidad_medida_custom"
                            value="<?= ($unidadActual && !$enLista) ? htmlspecialchars($unidadActual) : '' ?>"
                            placeholder="Escribe la unidad..."
                            style="margin-top:8px;display:<?= ($unidadActual && !$enLista) ? 'block' : 'none' ?>;">
                        <div class="hint">Aparece en el punto de venta junto a la cantidad.
                            <a href="unidades.php" style="color:#14ace7;">Administrar unidades</a>
                        </div>
                    </div>
                </div>

                <!-- ── PROVEEDORES ── -->
                <div class="seccion">
                    <div class="seccion-titulo">Proveedores (opcional)</div>
                    <div id="proveedoresLista">
                        <?php
                        $provsIniciales = !empty($proveedoresProducto)
                            ? $proveedoresProducto
                            : [['proveedor_id'=>'','nombre_proveedor'=>'','codigo_proveedor'=>'']];
                        foreach ($provsIniciales as $idx => $pp):
                        ?>
                        <div class="prov-entrada" id="provEntrada<?= $idx ?>">
                            <div class="prov-entrada-header">
                                <span class="prov-entrada-titulo">Proveedor <?= $idx+1 ?></span>
                                <button type="button" class="btn-quitar-prov" onclick="quitarProv(<?= $idx ?>)">Quitar</button>
                            </div>
                            <!-- Hidden para enviar el id del proveedor -->
                            <input type="hidden" name="proveedores[]" id="hiddenProv<?= $idx ?>" value="<?= $pp['proveedor_id'] ?>">
                            <div class="prov-row-campos">
                                <!-- Autocomplete de proveedor -->
                                <div>
                                    <div class="autocomplete-wrap">
                                        <input type="text"
                                            id="inputProv<?= $idx ?>"
                                            placeholder="Buscar proveedor..."
                                            autocomplete="off"
                                            value="<?= htmlspecialchars($pp['nombre_proveedor']??'') ?>"
                                            onfocus="abrirAcProv(<?= $idx ?>)"
                                            oninput="filtrarAcProv(<?= $idx ?>, this.value)">
                                        <div class="autocomplete-dropdown" id="dropProv<?= $idx ?>"></div>
                                    </div>
                                </div>
                                <!-- Código del proveedor -->
                                <div>
                                    <input type="text" name="codigos_prov[]"
                                        value="<?= htmlspecialchars($pp['codigo_proveedor']??'') ?>"
                                        placeholder="Código del proveedor (opcional)">
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn-agregar-prov" onclick="agregarProv()">+ Agregar otro proveedor</button>
                </div>

                <div class="acciones-form">
                    <a class="btn-cancelar" href="productos.php">Cancelar</a>
                    <button class="btn-guardar" type="submit">
                        <?= $editando?'Guardar cambios':'Registrar producto' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Iconos del paquete (en lugar de emojis) para los textos que arma el JS.
const ICONS = <?= json_encode(['ok' => icono('circle-check-big', '', 14), 'warn' => icono('triangle-alert', '', 14), 'x' => icono('x', '', 12)]) ?>;
// ── Datos para autocomplete ────────────────────────────────────────────────
const CATEGORIAS = <?= json_encode(array_map(fn($c) => [
    'id'     => $c['categoria_id'],
    'nombre' => $c['nombre']
], $categorias)) ?>;

const PROVEEDORES = <?= json_encode(array_map(fn($p) => [
    'id'     => $p['proveedor_id'],
    'nombre' => $p['nombre']
], $proveedores)) ?>;

let provIdx = <?= count($provsIniciales) ?>;

function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }

// ── Utilidades ─────────────────────────────────────────────────────────────
function esc(str) {
    return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}
// [FIX-C1] Escapa un valor para insertarlo dentro de un string JS de comillas simples
// que a su vez va dentro de un atributo HTML (onclick="...('...')"). esc() por si solo
// no basta ahi: el navegador decodifica las entidades HTML del atributo ANTES de
// ejecutar el JS, asi que un nombre con comilla podia cerrar el string y ejecutar
// codigo. Se escapan primero las comillas para el string JS y luego se aplica esc()
// para el atributo — mismo criterio que ya usa nuevaVenta.php.
function escAtribJs(str) {
    return esc(String(str||'').replace(/\\/g,'\\\\').replace(/'/g,"\\'"));
}

function resaltarCoincidencia(texto, busqueda) {
    if (!busqueda) return esc(texto);
    const re = new RegExp(`(${busqueda.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')})`, 'gi');
    return esc(texto).replace(re, '<strong>$1</strong>');
}

// ── Autocomplete CATEGORÍA ─────────────────────────────────────────────────
function abrirAc(tipo) {
    if (tipo === 'categoria') filtrarAc('categoria', document.getElementById('inputCategoria').value);
}

function filtrarAc(tipo, valor) {
    const drop = document.getElementById('dropCategoria');
    const lista = CATEGORIAS.filter(c =>
        c.nombre.toLowerCase().includes(valor.toLowerCase())
    );

    if (!lista.length) {
        drop.innerHTML = `<div class="ac-empty">Sin coincidencias</div>`;
    } else {
        drop.innerHTML = lista.map(c => `
            <div class="ac-item" onclick="seleccionarCategoria(${c.id}, '${escAtribJs(c.nombre)}')">
                ${resaltarCoincidencia(c.nombre, valor)}
            </div>`).join('');
    }
    drop.classList.add('visible');
}

function seleccionarCategoria(id, nombre) {
    document.getElementById('hiddenCategoriaId').value = id;
    document.getElementById('inputCategoria').value    = '';
    document.getElementById('dropCategoria').classList.remove('visible');

    const tag = document.getElementById('tagCategoria');
    tag.innerHTML = `${esc(nombre)} <button type="button" onclick="limpiarCategoria()">${ICONS.x}</button>`;
    tag.className = 'ac-tag cat-tag';
    tag.style.display = 'inline-flex';
}

function limpiarCategoria() {
    document.getElementById('hiddenCategoriaId').value = '';
    document.getElementById('inputCategoria').value    = '';
    const tag = document.getElementById('tagCategoria');
    tag.style.display = 'none';
}

// ── Autocomplete PROVEEDORES ───────────────────────────────────────────────
function abrirAcProv(idx) {
    filtrarAcProv(idx, document.getElementById('inputProv'+idx)?.value || '');
}

function filtrarAcProv(idx, valor) {
    const drop  = document.getElementById('dropProv'+idx);
    if (!drop) return;

    const lista = PROVEEDORES.filter(p =>
        p.nombre.toLowerCase().includes(valor.toLowerCase())
    );

    if (!lista.length) {
        drop.innerHTML = `<div class="ac-empty">Sin coincidencias</div>`;
    } else {
        drop.innerHTML = lista.map(p => `
            <div class="ac-item" onclick="seleccionarProv(${idx}, ${p.id}, '${escAtribJs(p.nombre)}')">
                ${resaltarCoincidencia(p.nombre, valor)}
            </div>`).join('');
    }
    drop.classList.add('visible');
}

function seleccionarProv(idx, id, nombre) {
    const hidden = document.getElementById('hiddenProv'+idx);
    const input  = document.getElementById('inputProv'+idx);
    const drop   = document.getElementById('dropProv'+idx);
    if (hidden) hidden.value = id;
    if (input)  input.value  = nombre;
    if (drop)   drop.classList.remove('visible');
}

// ── Agregar / quitar proveedor ─────────────────────────────────────────────
function agregarProv() {
    const lista = document.getElementById('proveedoresLista');
    const idx   = provIdx;
    const div   = document.createElement('div');
    div.className = 'prov-entrada';
    div.id        = 'provEntrada' + idx;
    div.innerHTML = `
        <div class="prov-entrada-header">
            <span class="prov-entrada-titulo">Proveedor ${lista.children.length + 1}</span>
            <button type="button" class="btn-quitar-prov" onclick="quitarProv(${idx})">Quitar</button>
        </div>
        <input type="hidden" name="proveedores[]" id="hiddenProv${idx}" value="">
        <div class="prov-row-campos">
            <div>
                <div class="autocomplete-wrap">
                    <input type="text" id="inputProv${idx}"
                        placeholder="Buscar proveedor..."
                        autocomplete="off"
                        onfocus="abrirAcProv(${idx})"
                        oninput="filtrarAcProv(${idx}, this.value)">
                    <div class="autocomplete-dropdown" id="dropProv${idx}"></div>
                </div>
            </div>
            <div>
                <input type="text" name="codigos_prov[]" placeholder="Código del proveedor (opcional)">
            </div>
        </div>`;
    lista.appendChild(div);
    // [FEATURE-DROPDOWN-KEYNAV] Esta fila se crea despues de que dropdown_keynav.js ya cargo
    // (el script esta al final del body) -- se conecta aqui mismo, no en el bloque de abajo
    // (ese solo alcanza a las filas que ya existian al cargar la pagina).
    attachDropdownKeyNav(
        document.getElementById('inputProv' + idx),
        document.getElementById('dropProv' + idx),
        function () { document.getElementById('dropProv' + idx).classList.remove('visible'); }
    );
    provIdx++;
}

function quitarProv(idx) {
    const el = document.getElementById('provEntrada' + idx);
    if (el) el.remove();
}

// ── Cerrar dropdowns al hacer click fuera ─────────────────────────────────
document.addEventListener('click', function(e) {
    if (!e.target.closest('.autocomplete-wrap')) {
        document.querySelectorAll('.autocomplete-dropdown').forEach(d => d.classList.remove('visible'));
    }
});

// ── Margen de ganancia ─────────────────────────────────────────────────────
function calcularMargen() {
    const compra  = parseFloat(document.getElementById('inputPrecioCompra').value) || 0;
    const venta   = parseFloat(document.getElementById('inputPrecioVenta').value) || 0;
    const preview = document.getElementById('margenPreview');
    const inputGanancia = document.getElementById('inputPorcentajeGanancia');

    if (compra > 0 && venta > 0) {
        const utilidad = venta - compra;
        const margen   = ((utilidad / compra) * 100).toFixed(1);
        if (document.activeElement !== inputGanancia) {
            inputGanancia.value = margen;
        }
        preview.style.display = 'block';
        preview.className = `margen-preview ${utilidad >= 0 ? 'positivo' : 'negativo'}`;
        preview.innerHTML = utilidad >= 0
            ? `${ICONS.ok} Utilidad: $${utilidad.toFixed(2)} · Margen: ${margen}%`
            : `${ICONS.warn} Precio de venta menor al costo · Pérdida: $${Math.abs(utilidad).toFixed(2)}`;
    } else {
        preview.style.display = 'none';
        if (inputGanancia && document.activeElement !== inputGanancia) {
            inputGanancia.value = '';
        }
    }
}

// ── Tipo de venta ──────────────────────────────────────────────────────────
function actualizarPrecioDesdeGanancia() {
    const compra = parseFloat(document.getElementById('inputPrecioCompra').value) || 0;
    const porcentaje = parseFloat(document.getElementById('inputPorcentajeGanancia').value) || 0;
    if (compra <= 0) {
        calcularMargen();
        return;
    }
    document.getElementById('inputPrecioVenta').value = (compra * (1 + (porcentaje / 100))).toFixed(2);
    calcularMargen();
}

function seleccionarTipo(valor) {
    document.querySelectorAll('.tipo-btn').forEach(b => b.classList.remove('selected'));
    const radio = document.querySelector(`input[name="tipo_venta"][value="${valor}"]`);
    if (radio) { radio.checked = true; radio.closest('.tipo-btn').classList.add('selected'); }
    actualizarModoCantidades();
}

function actualizarModoCantidades() {
    const tipoVenta = document.querySelector('input[name="tipo_venta"]:checked')?.value || 'Unidad';
    const permiteDecimal = tipoVenta === 'Suelto';
    document.querySelectorAll('.js-stock-control').forEach((input) => {
        input.step = permiteDecimal ? '0.001' : '1';
        input.setAttribute('inputmode', permiteDecimal ? 'decimal' : 'numeric');
        input.dataset.decimales = permiteDecimal ? 'si' : 'no';
        if (!permiteDecimal && String(input.value).includes('.')) {
            const entero = Math.floor(parseFloat(input.value) || 0);
            input.value = String(entero);
        }
    });
    const hint = document.getElementById('hintStockDecimales');
    if (hint) {
        hint.textContent = permiteDecimal
            ? 'Modo Suelto / Granel activo: puedes usar decimales como 0.25, 1.5 o 2.75.'
            : 'Modo Unidad activo: aquí solo se aceptan números enteros.';
    }
}

// ── Unidad de medida: toggle campo personalizado ───────────────────────────
function toggleUnidadPersonalizada(val) {
    const inp = document.getElementById('inputUnidadPersonalizada');
    inp.style.display = (val === '__otra__') ? 'block' : 'none';
    if (val !== '__otra__') inp.value = '';
}

document.getElementById('formProducto').addEventListener('submit', function() {
    const sel = document.getElementById('selectUnidadMedida');
    const inp = document.getElementById('inputUnidadPersonalizada');
    if (sel && sel.value === '__otra__') {
        const h = document.createElement('input');
        h.type  = 'hidden';
        h.name  = 'unidad_medida';
        h.value = inp.value.trim();
        this.appendChild(h);
        sel.name = '';
        // [FIX-UNIDAD-DESYNC] marca explicita: solo "Escribir otra" puede crear una unidad
        // nueva en el catalogo -- distingue eso de un <select> con un valor viejo que quedo
        // seleccionado desde antes de que alguien mas renombrara esa unidad.
        const flag = document.createElement('input');
        flag.type  = 'hidden';
        flag.name  = 'unidad_medida_nueva';
        flag.value = '1';
        this.appendChild(flag);
    }
    if (inp) inp.name = '';
});

// ── Inicializar margen al cargar en modo edición ───────────────────────────
calcularMargen();

document.querySelectorAll('.js-zero-default').forEach((input) => {
    input.addEventListener('focus', function() {
        const valor = String(this.value ?? '').trim();
        if (valor === '0' || valor === '0.00' || valor === '0,00') {
            this.value = '';
        }
    });
    input.addEventListener('blur', function() {
        if (String(this.value ?? '').trim() === '') {
            this.value = this.step === '1' ? '0' : '0.00';
            if (typeof this.oninput === 'function') this.oninput();
        }
    });
});

document.querySelectorAll('.js-stock-control').forEach((input) => {
    input.addEventListener('input', function() {
        if (this.dataset.decimales === 'si') {
            this.value = this.value.replace(/[^0-9.,]/g, '');
            this.value = this.value.replace(',', '.');
            const partes = this.value.split('.');
            if (partes.length > 2) {
                this.value = partes.shift() + '.' + partes.join('');
            }
            if (this.value.includes('.')) {
                const [entera, decimal = ''] = this.value.split('.');
                this.value = entera + '.' + decimal.slice(0, 3);
            }
            return;
        }
        this.value = this.value.replace(/[^\d]/g, '');
    });
});

document.querySelectorAll('input[name="tipo_venta"]').forEach((radio) => {
    radio.addEventListener('change', function() {
        seleccionarTipo(this.value);
    });
});

actualizarModoCantidades();
calcularMargen();
</script>
<script src="../includes/dropdown_keynav.js"></script>
<script>
// [FEATURE-DROPDOWN-KEYNAV] Navegar los resultados de búsqueda con flechas y Enter.
attachDropdownKeyNav(
    document.getElementById('inputCategoria'),
    document.getElementById('dropCategoria'),
    function () { document.getElementById('dropCategoria').classList.remove('visible'); }
);
// Filas de proveedor que ya existian al cargar la pagina (producto nuevo: 1 fila vacia:
// producto en edicion con proveedores ya guardados: una fila por cada uno). Las filas que
// se agreguen despues con "+ Agregar otro proveedor" se conectan dentro de agregarProv().
document.querySelectorAll('.prov-entrada').forEach(function (entrada) {
    var inp  = entrada.querySelector('input[id^="inputProv"]');
    var drop = entrada.querySelector('.autocomplete-dropdown[id^="dropProv"]');
    if (inp && drop) {
        attachDropdownKeyNav(inp, drop, function () { drop.classList.remove('visible'); });
    }
});
</script>
<script src="../includes/seleccionar_cantidad.js?v=3"></script>
<script src="../includes/anti_doble_envio.js"></script>
</body>
</html>
