<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once __DIR__ . '/_admin_sidebar.php';
verificarSesion();
// [FIX-CRIT-B-04, ajustado 2026-08-26] Este formulario crea Y edita productos sin separar
// esas dos capacidades por rol — y crear productos nuevos es SOLO Administrador (regla
// confirmada), así que se restringe el archivo completo a Administrador. La edición de un
// producto que Inventario/Inventario-Cajero ya tiene en su sucursal se hace por su propio
// formProducto.php (cajeroInventario/), que sí es edit-only y sí acepta esos roles.
verificarRol(['Administrador']);
require_once '../includes/topbar_info.php';
require_once __DIR__ . '/_admin_sucursal_filtro.php';

$editando  = null;
$errores   = [];
$esEdicion = isset($_GET['id']);
$proveedoresProducto = [];
$esAdmin = $_SESSION['rol'] === 'Administrador';

// [FIX-STOCK-TODAS-SUCURSALES-EDICION] Este archivo es Administrador-only (ver verificarRol
// arriba), y _admin_sucursal_filtro.php ya calcula $sucursalVista respetando ?sucursal= y la
// sesion -- se usa esa misma variable (igual que el resto de Inventario) en vez de la logica
// bespoke que tenia este archivo antes. Esa logica anterior NUNCA reconocia "Todas las
// sucursales": si se entraba a EDITAR un producto sin un ?sucursal= explicito en el link (el
// caso real cuando se navega desde la vista global, ver inventario_productos.php), caia en
// silencio a la sucursal propia del admin -- y GUARDAR terminaba dando de alta/editando stock
// ahi sin que el admin lo pidiera ni lo supiera. Reportado en vivo por el usuario.
// [FIX-STOCK-TODAS-SUCURSALES-CREAR] La misma trampa existia al CREAR: $sucursalVista es 0 por
// default en la sesion del admin (ver _admin_sucursal_filtro.php) hasta que elige una sucursal
// especifica, y antes esta condicion solo activaba $todasSucursales en ese caso durante EDICION
// (via $esEdicion &&) o con un ?todas=1 explicito -- nunca al CREAR sin sucursal elegida. El
// formulario de todos modos mostraba y aceptaba "Cantidad inicial"/stock minimo/maximo, y GUARDAR
// intentaba un INSERT INTO stock_sucursal con sucursal_id=0 (no existe en `sucursales`), lo que
// violaba la llave foranea y el catch generico de mas abajo lo mostraba como "No se pudo guardar
// el producto. Intenta de nuevo." sin ninguna pista de la causa real. Se quita el `$esEdicion &&`
// para que CREAR y EDITAR compartan la misma regla: viendo "Todas las sucursales" (sucursalVista
// === 0), el producto solo se da de alta en el catalogo global y el control de stock se oculta
// (ver mas abajo) en vez de intentar escribir un stock_sucursal invalido.
$todasSucursales = $esAdmin && (isset($_GET['todas']) || $sucursalVista === 0);
$sucursalEdit = $sucursalVista;
$stockEdicion = ['stock_actual' => 0, 'stock_minimo' => 0, 'stock_maximo' => 0];
$nombreSucursalEdit = $nombreSucursalVista;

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
    $stmt = $pdo->prepare("SELECT * FROM productos WHERE producto_id = ?");
    $stmt->execute([intval(is_scalar($_GET['id'] ?? null) ? $_GET['id'] : 0)]);
    $editando = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$editando) { header('Location: inventario_productos.php'); exit(); }

    // Cargar stock de la sucursal de contexto
    $stmtSS = $pdo->prepare("SELECT stock_actual, stock_minimo, stock_maximo FROM stock_sucursal WHERE producto_id = ? AND sucursal_id = ?");
    $stmtSS->execute([$editando['producto_id'], $sucursalEdit]);
    $ssData = $stmtSS->fetch(PDO::FETCH_ASSOC);
    if ($ssData) $stockEdicion = $ssData;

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
    // [FIX-CRIT-B-03] CSRF ausente antes — documentado desde la primera auditoría de
    // cajeroInventario/ (SEC-24 allá) pero nunca corregido en esta copia de admin/.
    requerirCSRF($_POST['_token'] ?? '', 'inventario_formProducto.php');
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
    // [FIX-PRODUCTO-ID-DESINCRONIZADO] Igual que clientes.php/formSucursal.php: el ID real de
    // edicion se ancla al que ya vino validado por la URL (?id=), no al <input hidden> del
    // POST -- ese hidden se puede alterar para que la edicion del producto mostrado en
    // pantalla termine sobrescribiendo el catalogo/stock de OTRO producto.
    $producto_id      = ($esEdicion && $editando) ? intval($editando['producto_id']) : 0;

    if (!$codigo)           $errores[] = 'El código es obligatorio.';
    if (!$nombre_producto)  $errores[] = 'El nombre del producto es obligatorio.';
    // [FIX-PRODUCTO-LARGO] (espejo de cajeroInventario/formProducto.php) productos.codigo es
    // VARCHAR(50) y nombre_producto VARCHAR(150) sin ningun tope en el servidor — un valor mas
    // largo se truncaba en silencio y se guardaba como "editado correctamente".
    if (mb_strlen($codigo) > 50) $errores[] = 'El código no puede tener más de 50 caracteres.';
    if (mb_strlen($nombre_producto) > 150) $errores[] = 'El nombre del producto no puede tener más de 150 caracteres.';
    // [FIX-UNIDAD-PERSONALIZADA-LARGA] (espejo de cajeroInventario/formProducto.php) la opcion
    // "Escribir otra" usa el mismo campo unidad_medida (VARCHAR(30)) sin ningun tope, a
    // diferencia de inventario_unidades.php que ya limita a 30 caracteres por la misma razon —
    // un nombre mas largo tronaba el UPDATE con un error de MySQL en modo estricto.
    if (mb_strlen($unidad_medida) > 30) $errores[] = 'La unidad de medida no puede tener más de 30 caracteres.';
    if ($precio_venta <= 0) $errores[] = 'El precio de venta debe ser mayor a 0.';
    // [FIX-PRECIO-MAX-01] precio_compra/venta/mayoreo son DECIMAL(10,2) (tope tecnico
    // 99,999,999.99), pero ningun producto real de una ferreteria cuesta eso — un tope de
    // $500,000 (igual al que ya usan abrirCaja/corteCaja) atrapa un error de dedo mucho antes.
    if ($precio_compra > 500000 || $precio_venta > 500000 || $precio_mayoreo > 500000) {
        $errores[] = 'Los precios no pueden ser mayores a $500,000.00. Verifica la cantidad capturada.';
    }
    // [FIX-MAYOREO-MAYOR-VENTA] El precio de mayoreo es un descuento por comprar varias
    // piezas -- no tenia ningun candado que impidiera capturarlo MAS ALTO que el precio de
    // venta normal, lo que en el punto de venta terminaria cobrandole de mas a un cliente
    // que compra por mayoreo en vez de darle un descuento.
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
    // [FIX-STOCK-MAX-FORMPRODUCTO] stock_minimo/stock_maximo/cantidad_inicial son
    // DECIMAL(10,3) (tope tecnico 9,999,999.999) sin ningun validador de tope superior — un
    // error de dedo se guardaba truncado en silencio al maximo de la columna. Mismo tope de
    // 999,999 que ya usa entradas.php/compras.php para el mismo campo.
    if ($stock_minimo > 999999 || $stock_maximo > 999999 || $cantidad_inicial > 999999) {
        $errores[] = 'El stock mínimo/máximo/inicial no puede ser mayor a 999,999.';
    }

    // Código único en el catálogo global
    if ($codigo) {
        $stmtCheck = $pdo->prepare("SELECT producto_id FROM productos WHERE codigo = ? AND producto_id != ?");
        $stmtCheck->execute([$codigo, $producto_id]);
        if ($stmtCheck->fetch()) $errores[] = 'Ya existe un producto con ese código en el catálogo.';
    }

    // [FIX-UNIDAD-DESYNC 2026-09-20] (portado de cajeroInventario/formProducto.php)
    // unidad_medida_nueva solo llega en '1' cuando el usuario usó "Escribir otra" (ver JS del
    // submit, mas abajo) -- es la unica ruta legitima para crear una unidad nueva en el
    // catalogo global. Si el valor NO vino de ahi, debe existir YA en el catalogo actual
    // (lectura fresca, no la que trae el <select> desde que se cargo la pagina). Sin este
    // candado, un <select> que quedo con la unidad VIEJA seleccionada (renombrada por otro
    // usuario mientras este formulario seguia abierto) volvia a crear esa unidad vieja como
    // fila nueva y separada del catalogo al guardar -- reproducido en vivo (D1, rol
    // cajeroInventario): "pieza" -> "pieza2026" mientras un formulario seguia abierto con
    // "pieza" seleccionada; al guardar, "pieza" reaparecio como unidad nueva con 1 producto,
    // separada de "pieza2026" con los otros 6. Este archivo comparte el mismo <select>/INSERT
    // IGNORE, asi que le aplica igual.
    $unidadEsNueva = ($_POST['unidad_medida_nueva'] ?? '') === '1';
    if ($unidad_medida !== '' && !$unidadEsNueva) {
        $stmtUnidadExiste = $pdo->prepare("SELECT COUNT(*) FROM unidades_medida WHERE nombre = ?");
        $stmtUnidadExiste->execute([$unidad_medida]);
        if (!$stmtUnidadExiste->fetchColumn()) {
            $errores[] = 'La unidad de medida seleccionada ya no existe en el catálogo (probablemente fue renombrada). Recarga la página e inténtalo de nuevo.';
        }
    }

    // [FIX-MEDIO-H-07] Guardar un producto es una secuencia de varias escrituras (catalogo,
    // stock_sucursal, movimiento de inventario inicial, y borrar+re-insertar sus proveedores)
    // que antes corria sin transaccion: una falla a mitad de la secuencia podia dejar, por
    // ejemplo, un producto nuevo en el catalogo SIN fila de stock_sucursal (invisible/
    // invendible en la sucursal aunque "exista"), o sus proveedores borrados sin el
    // re-insertado que los reemplaza.
    if (empty($errores)) {
        $pdo->beginTransaction();
        try {
        // [CAMBIO-UNIDAD-GLOBAL 2026-09-09] unidades_medida ya es catalogo global.
        // [FIX-UNIDAD-DESYNC 2026-09-20] Solo se crea si de verdad es nueva (ver validacion
        // arriba) -- si no lo es, ya se confirmo que el nombre existe en el catalogo actual.
        if ($unidad_medida !== '' && $unidadEsNueva) {
            $pdo->prepare("INSERT IGNORE INTO unidades_medida (nombre) VALUES (?)")->execute([$unidad_medida]);
        }

        if ($producto_id) {
            // Actualizar catálogo global (sin stock ni sucursal_id)
            $pdo->prepare("
                UPDATE productos SET codigo=?,nombre_producto=?,descripcion=?,categoria_id=?,
                precio_compra=?,precio_venta=?,precio_mayoreo=?,tipo_venta=?,unidad_medida=?
                WHERE producto_id=?
            ")->execute([$codigo,$nombre_producto,$descripcion,$categoria_id,
                         $precio_compra,$precio_venta,$precio_mayoreo,
                         $tipo_venta,$unidad_medida ?: null,$producto_id]);
            // [FIX-EDICION-FANTASMA-STOCK] Antes era un UPDATE simple: si el producto no tenía
            // fila de stock_sucursal para $sucursalEdit (ej. un producto del catálogo global
            // que nunca se agregó a esa sucursal, o el admin editando mientras ve una sucursal
            // distinta a la que realmente lo tiene), el UPDATE afectaba 0 filas y la pantalla
            // igual redirigía a "Producto actualizado correctamente" — el admin creía haber
            // guardado un stock mínimo/máximo que en realidad nunca se escribió. Probado en
            // vivo. Se usa upsert (mismo patrón que ya usa "Agregar del catálogo" en este mismo
            // archivo/inventario_productos.php): si la fila no existe se crea con stock_actual
            // en 0 (este formulario de edición nunca captura cantidad inicial), y si ya existe
            // solo se actualizan los límites sin tocar su stock_actual real.
            // [FIX-STOCK-TODAS-SUCURSALES-EDICION] Con la vista "Todas las sucursales" activa
            // ($todasSucursales true tambien al editar, ver arriba) no hay una sucursal real a
            // la cual asociar este stock -- se omite por completo el upsert, igual que ya hacia
            // la rama de CREAR de mas abajo. Antes esta rama de EDITAR no tenia este candado y
            // siempre escribia en $sucursalEdit (que caia en silencio a la sucursal propia del
            // admin), dando de alta/editando stock ahi sin que el admin lo pidiera.
            if (!$todasSucursales) {
                $pdo->prepare("
                    INSERT INTO stock_sucursal (producto_id, sucursal_id, stock_actual, stock_minimo, stock_maximo, activo)
                    VALUES (?, ?, 0, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE stock_minimo = VALUES(stock_minimo), stock_maximo = VALUES(stock_maximo)
                ")->execute([$producto_id,$sucursalEdit,$stock_minimo,$stock_maximo]);
            }
        } else {
            // Insertar en catálogo global (sin sucursal_id, sin stock)
            $pdo->prepare("
                INSERT INTO productos
                (categoria_id,codigo,nombre_producto,descripcion,
                 precio_compra,precio_venta,precio_mayoreo,tipo_venta,unidad_medida,activo)
                VALUES (?,?,?,?,?,?,?,?,?,1)
            ")->execute([$categoria_id,$codigo,$nombre_producto,$descripcion,
                         $precio_compra,$precio_venta,$precio_mayoreo,
                         $tipo_venta,$unidad_medida ?: null]);
            $producto_id = (int)$pdo->lastInsertId();

            // Solo insertar stock si es para una sucursal específica (no catálogo global)
            if (!$todasSucursales) {
                $pdo->prepare("INSERT INTO stock_sucursal (producto_id,sucursal_id,stock_actual,stock_minimo,stock_maximo,activo) VALUES (?,?,?,?,?,1)")
                    ->execute([$producto_id,$sucursalEdit,$cantidad_inicial,$stock_minimo,$stock_maximo]);
                if ($cantidad_inicial > 0) {
                    // [FIX-MEDIO-B-16] Antes se guardaba sin sucursal_id: el inventario inicial
                    // quedaba invisible en cualquier historial de movimientos filtrado por sucursal.
                    $pdo->prepare("INSERT INTO movimientos_inventario (producto_id,usuario_id,sucursal_id,tipo,cantidad,stock_anterior,stock_nuevo,motivo) VALUES (?,?,?,'Entrada',?,0,?,'Inventario inicial')")
                        ->execute([$producto_id,$_SESSION['usuario_id'],$sucursalEdit,$cantidad_inicial,$cantidad_inicial]);
                }
            }
        }

        // Actualizar proveedores
        // [FIX-PROVEEDOR-DUPLICADO] (espejo de cajeroInventario/formProducto.php)
        // producto_proveedor no tiene restriccion UNIQUE sobre (producto_id, proveedor_id) --
        // elegir el mismo proveedor dos veces insertaba dos filas duplicadas. Se deduplica por
        // proveedor_id antes de insertar, quedandose con la ultima aparicion.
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

        $pdo->commit();
        header('Location: inventario_productos.php?msg='.($esEdicion?'editado':'creado'));
        exit();
        } catch (\PDOException $e) {
            $pdo->rollBack();
            $errores[] = 'No se pudo guardar el producto. Intenta de nuevo.';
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

<?php renderAdminSidebar('inventario_form_producto'); ?>

<div class="main">
    <div class="topbar">
        <div class="topbar-left">
            <button class="toggle-btn" onclick="toggleSidebar()"><?= icono('menu') ?></button>
            <h2><?= $editando ? 'Editar producto' : ($todasSucursales ? 'Nuevo producto (global)' : 'Nuevo producto') ?></h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php"><button class="logout-btn" type="submit">Cerrar sesión</button></form>
        </div>
    </div>

    <div class="content">
        <div class="form-card">
            <h1><?= $editando ? 'Editar producto' : ($todasSucursales ? 'Nuevo producto — Todas las sucursales' : 'Registrar nuevo producto') ?></h1>
            <p><?= $editando ? 'Modifica los datos del producto.' : 'Completa el formulario para agregar un producto al inventario.' ?></p>
            <?php if ($todasSucursales): ?>
            <div style="background:#e3f2fd;color:#1565c0;border-left:3px solid #1565c0;padding:10px 14px;border-radius:6px;font-size:13px;margin-bottom:18px;">
                <?= icono('info', '', 16) ?> El producto se agregará al <strong>catálogo global</strong>. Para agregarlo a una sucursal específica, usa el botón <em>"Agregar del catálogo"</em> desde el inventario de esa sucursal.
            </div>
            <?php endif; ?>

            <?php if (($_GET['msg'] ?? '') === 'error_token'): ?>
                <div class="errores"><ul><li>La sesión expiró o el formulario no es válido. Recarga la página e intenta de nuevo.</li></ul></div>
            <?php endif; ?>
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
                            <div style="display:flex;gap:8px;align-items:center;">
                                <input type="text" name="codigo" id="inputCodigo"
                                    value="<?= htmlspecialchars(is_scalar($_POST['codigo'] ?? null) ? $_POST['codigo'] : ($editando['codigo'] ?? '')) ?>"
                                    placeholder="Ej. CEM-050"
                                    oninput="this.value=this.value.toUpperCase()"
                                    autocomplete="off"
                                    maxlength="50"
                                    style="flex:1;">
                                <button type="button" id="btnScanear" onclick="activarScaneo()"
                                    title="Escanear código de barras"
                                    style="padding:10px 12px;border:1px solid #ddd;border-radius:6px;background:#f5f5f5;cursor:pointer;font-size:16px;white-space:nowrap;flex-shrink:0;">
                                    &#x2398;
                                </button>
                            </div>
                            <div class="hint" id="hintCodigo">Único en el catálogo. Puedes escanear el código de barras con el lector.</div>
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
                            <input type="number" name="precio_compra" id="inputPrecioCompra"
                                value="<?= $_POST['precio_compra'] ?? $editando['precio_compra'] ?? 0 ?>"
                                class="js-zero-default"
                                step="0.01" min="0" placeholder="0.00"
                                oninput="calcularMargen()">
                        </div>
                        <div class="form-group">
                            <label>Precio de venta *</label>
                            <input type="number" name="precio_venta" id="inputPrecioVenta"
                                value="<?= $_POST['precio_venta'] ?? $editando['precio_venta'] ?? '' ?>"
                                class="js-zero-default"
                                step="0.01" min="0.01" placeholder="0.00"
                                oninput="calcularMargen()">
                        </div>
                        <div class="form-group">
                            <label>Precio de mayoreo</label>
                            <input type="number" name="precio_mayoreo" id="inputPrecioMayoreo"
                                value="<?= $_POST['precio_mayoreo'] ?? $editando['precio_mayoreo'] ?? 0 ?>"
                                class="js-zero-default"
                                step="0.01" min="0" placeholder="0.00">
                            <div class="hint">Precio para venta al por mayor.</div>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 2fr;gap:12px;align-items:start;margin-top:4px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Margen ganancia (%)</label>
                            <input type="number" name="margen_ganancia" id="inputMargenGanancia"
                                value=""
                                step="0.1" min="0" placeholder="0.0"
                                oninput="calcularPrecioDesdeMargen()">
                            <div class="hint">Cambia el % y se actualiza el precio de venta, o viceversa.</div>
                        </div>
                        <div>
                            <div class="margen-preview" id="margenPreview" style="margin-top:22px;"></div>
                        </div>
                    </div>
                </div>

                <!-- ── TIPO DE VENTA Y UNIDAD (siempre visible) ── -->
                <div class="seccion">
                    <div class="seccion-titulo">Tipo de venta</div>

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
                        <div style="font-size:11px;color:#aaa;margin-top:4px;">
                            Se muestra en el punto de venta junto a la cantidad. Administra unidades en
                            <a href="inventario_unidades.php" style="color:#14ace7;">Unidades de medida</a>.
                        </div>
                    </div>
                </div>

                <!-- ── STOCK (oculto en modo todas las sucursales) ── -->
                <?php if ($todasSucursales): ?>
                <div class="seccion" style="display:none;">
                <?php else: ?>
                <div class="seccion">
                <?php endif; ?>
                    <div class="seccion-titulo">
                        Control de stock
                        <?php if ($esAdmin): ?>
                            <span style="font-weight:400;color:#888;font-size:12px;"> — <?= htmlspecialchars($nombreSucursalEdit) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="form-row-3">
                        <?php if (!$editando): ?>
                        <div class="form-group">
                            <label>Cantidad inicial</label>
                            <input type="number" name="cantidad_inicial"
                                value="<?= $_POST['cantidad_inicial'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0">
                            <div class="hint">Stock con el que arranca.</div>
                        </div>
                        <?php else:
                            // [FIX-STOCK-ACTUAL-INVISIBLE] Al editar, este formulario nunca
                            // mostraba el stock_actual real de la sucursal en ningun lado — solo
                            // minimo/maximo (editables) y "Cantidad inicial" (solo aparece al
                            // CREAR). Reportado en vivo por el usuario tras una importacion:
                            // no habia forma de verificar desde aqui si el stock realmente
                            // quedo como se esperaba. Es de solo lectura a proposito: el stock
                            // real solo debe cambiar via Entradas/Salidas o una re-importacion
                            // de Excel (que preserva el stock_actual existente para no pisar un
                            // conteo fisico real), nunca escribiendose aqui.
                            $esSueltoEdit = $tipoActual === 'Suelto';
                            $stockActualNum = (float)($stockEdicion['stock_actual'] ?? 0);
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
                            <input type="number" name="stock_minimo"
                                value="<?= $_POST['stock_minimo'] ?? $stockEdicion['stock_minimo'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0">
                            <div class="hint">Dispara alerta de reabasto.</div>
                        </div>
                        <div class="form-group">
                            <label>Stock máximo</label>
                            <input type="number" name="stock_maximo"
                                value="<?= $_POST['stock_maximo'] ?? $stockEdicion['stock_maximo'] ?? 0 ?>"
                                class="js-zero-default js-stock-control"
                                step="1" min="0" placeholder="0">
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
                    <a class="btn-cancelar" href="inventario_productos.php">Cancelar</a>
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
// para el atributo — mismo criterio que ya usa cajero_nuevaVenta.php.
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
    const compra      = parseFloat(document.getElementById('inputPrecioCompra').value) || 0;
    const venta       = parseFloat(document.getElementById('inputPrecioVenta').value) || 0;
    const preview     = document.getElementById('margenPreview');
    const margenInput = document.getElementById('inputMargenGanancia');

    if (compra > 0 && venta > 0) {
        const utilidad = venta - compra;
        const margen   = ((utilidad / compra) * 100).toFixed(1);
        preview.style.display = 'block';
        preview.className = `margen-preview ${utilidad >= 0 ? 'positivo' : 'negativo'}`;
        preview.innerHTML = utilidad >= 0
            ? `${ICONS.ok} Utilidad: $${utilidad.toFixed(2)} · Margen: ${margen}%`
            : `${ICONS.warn} Precio de venta menor al costo · Pérdida: $${Math.abs(utilidad).toFixed(2)}`;
        // Actualizar el campo % solo si el usuario no lo está editando en este momento
        if (document.activeElement !== margenInput) {
            margenInput.value = margen;
        }
    } else {
        preview.style.display = 'none';
        if (document.activeElement !== margenInput) margenInput.value = '';
    }
}

function calcularPrecioDesdeMargen() {
    const margenInput = document.getElementById('inputMargenGanancia');
    const margenPct   = parseFloat(margenInput.value) || 0;
    const compra      = parseFloat(document.getElementById('inputPrecioCompra').value) || 0;

    if (margenPct > 0 && compra > 0) {
        const precioVentaNuevo = (compra * (1 + margenPct / 100)).toFixed(2);
        document.getElementById('inputPrecioVenta').value = precioVentaNuevo;
        calcularMargen();
    } else if (!margenInput.value) {
        document.getElementById('margenPreview').style.display = 'none';
    }
}

// ── Tipo de venta ──────────────────────────────────────────────────────────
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
        input.setAttribute('step', permiteDecimal ? '0.001' : '1');
        input.dataset.decimales = permiteDecimal ? 'si' : 'no';
        if (!permiteDecimal && String(input.value).includes('.')) {
            input.value = String(Math.floor(parseFloat(input.value) || 0));
        }
    });
}

// ── Unidad de medida: toggle campo personalizado ───────────────────────────
function toggleUnidadPersonalizada(val) {
    const inp = document.getElementById('inputUnidadPersonalizada');
    inp.style.display = (val === '__otra__') ? 'block' : 'none';
    if (val !== '__otra__') inp.value = '';
}

// Al enviar el form, si eligió "Escribir otra", copiar el valor al select
document.getElementById('formProducto').addEventListener('submit', function() {
    const sel = document.getElementById('selectUnidadMedida');
    const inp = document.getElementById('inputUnidadPersonalizada');
    if (sel.value === '__otra__') {
        // Crear un input hidden con name="unidad_medida" para sobreescribir
        const h = document.createElement('input');
        h.type  = 'hidden';
        h.name  = 'unidad_medida';
        h.value = inp.value.trim();
        this.appendChild(h);
        sel.name = ''; // Deshabilitar el select para que no envíe "__otra__"
        // [FIX-UNIDAD-DESYNC] marca explicita: solo "Escribir otra" puede crear una unidad
        // nueva en el catalogo -- distingue eso de un <select> con un valor viejo que quedo
        // seleccionado desde antes de que alguien mas renombrara esa unidad.
        const flag = document.createElement('input');
        flag.type  = 'hidden';
        flag.name  = 'unidad_medida_nueva';
        flag.value = '1';
        this.appendChild(flag);
    }
    inp.name = ''; // Evitar duplicar
});

// ── Scanner de código de barras ───────────────────────────────────────────
function activarScaneo() {
    const input = document.getElementById('inputCodigo');
    const btn   = document.getElementById('btnScanear');
    const hint  = document.getElementById('hintCodigo');
    input.focus();
    input.style.borderColor = '#14ace7';
    input.style.boxShadow   = '0 0 0 3px rgba(20,172,231,0.2)';
    btn.style.background    = '#eef8ff';
    btn.style.borderColor   = '#14ace7';
    hint.textContent        = 'Listo para escanear — apunta el lector al código de barras...';
    hint.style.color        = '#14ace7';
    input.addEventListener('blur', function desactivar() {
        input.style.borderColor = '';
        input.style.boxShadow   = '';
        btn.style.background    = '';
        btn.style.borderColor   = '';
        hint.textContent        = 'Único en el catálogo. Puedes escanear el código de barras con el lector.';
        hint.style.color        = '';
        input.removeEventListener('blur', desactivar);
    });
}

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
        // En modo decimal, type="number" con step="0.001" lo maneja el navegador.
        // No manipular this.value aquí porque en estados intermedios (ej. "5.")
        // el navegador devuelve "" y se borraría lo que el usuario está escribiendo.
        if (this.dataset.decimales === 'si') return;
        // Modo entero: solo dígitos
        const pos = this.selectionStart;
        const clean = this.value.replace(/[^\d]/g, '');
        if (clean !== this.value) {
            this.value = clean;
            try { this.setSelectionRange(pos - 1, pos - 1); } catch(e) {}
        }
    });
});

actualizarModoCantidades();
</script>
<script src="../includes/dropdown_keynav.js"></script>
<script>
// [FEATURE-DROPDOWN-KEYNAV] Navegar los resultados de búsqueda con flechas y Enter.
attachDropdownKeyNav(
    document.getElementById('inputCategoria'),
    document.getElementById('dropCategoria'),
    function () { document.getElementById('dropCategoria').classList.remove('visible'); }
);
// Filas de proveedor que ya existian al cargar la pagina (producto nuevo: 1 fila vacia;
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


