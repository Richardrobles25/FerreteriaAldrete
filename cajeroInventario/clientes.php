<?php
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once '../includes/auth.php';
require_once '../includes/icons.php';
require_once '../config/database.php';
require_once '../includes/topbar_info.php';
verificarSesion();
verificarRol(['Administrador', 'Cajero', 'Inventario/Cajero']);

// Eliminar cliente
if (isset($_GET['eliminar'])) {
    // [AUTOFIX] SEC-01: Verificar CSRF token antes de accion destructiva por GET
    requerirCSRF($_GET['_token'] ?? '', 'clientes.php');
    // [FIX-TIPO-ARRAY-ID] intval() sobre un array se coacciona a 1/0 en vez de fallar.
    $id = intval(is_scalar($_GET['eliminar'] ?? null) ? $_GET['eliminar'] : 0);

    // Nota: si el cliente debe un crédito, el frontend ya advirtió el monto antes de llegar aquí.
    // No se bloquea la eliminación ni se toca la tabla creditos — la deuda queda registrada igual.

    // [AUTOFIX] BUG-03: Verificar que el cliente no tenga ventas pendientes antes de eliminar
    $stmtPend = $pdo->prepare("SELECT COUNT(*) FROM ventas WHERE cliente_id = ? AND estado = 'Pendiente'");
    $stmtPend->execute([$id]);
    if ($stmtPend->fetchColumn() > 0) {
        header('Location: clientes.php?msg=error_tiene_pendientes');
        exit();
    }

    // [FIX-ALTO-E-08] (portado de admin/cajero_clientes.php): bloquear tambien si el
    // cliente tiene un credito Activo/Vencido; sin esto se podia desactivar a un deudor
    // y perderle el rastro en reportes que filtran por cliente activo.
    $stmtCredPend = $pdo->prepare("SELECT COUNT(*) FROM creditos WHERE cliente_id = ? AND estado IN ('Activo','Vencido')");
    $stmtCredPend->execute([$id]);
    if ($stmtCredPend->fetchColumn() > 0) {
        header('Location: clientes.php?msg=error_credito_pendiente');
        exit();
    }

    $pdo->prepare("UPDATE clientes SET activo = 0 WHERE cliente_id = ?")->execute([$id]);
    header('Location: clientes.php?msg=eliminado');
    exit();
}

// Toggle activo
if (isset($_GET['toggle'])) {
    // [AUTOFIX] SEC-01: Verificar CSRF token antes de accion destructiva por GET
    requerirCSRF($_GET['_token'] ?? '', 'clientes.php');
    $id = intval(is_scalar($_GET['toggle'] ?? null) ? $_GET['toggle'] : 0);

    // [FIX-ALTO-E-08] (portado de admin/cajero_clientes.php): mismo candado que en
    // eliminar — el toggle no pasaba por ninguna validacion y podia desactivar a un
    // cliente con deuda viva en un solo clic.
    $actualToggle = $pdo->prepare("SELECT activo FROM clientes WHERE cliente_id = ?");
    $actualToggle->execute([$id]);
    if ($actualToggle->fetchColumn()) {
        $stmtCredPend2 = $pdo->prepare("SELECT COUNT(*) FROM creditos WHERE cliente_id = ? AND estado IN ('Activo','Vencido')");
        $stmtCredPend2->execute([$id]);
        if ($stmtCredPend2->fetchColumn() > 0) {
            header('Location: clientes.php?msg=error_credito_pendiente');
            exit();
        }
        // [FIX-TOGGLE-VENTA-PENDIENTE] "eliminar" (arriba) SI revisaba ventas a domicilio
        // pendientes antes de desactivar, pero "toggle" (alcanzable directo por URL, no solo
        // desde "Reactivar") nunca lo revisaba -- un cliente con un pedido en curso se podia
        // desactivar igual por esta ruta. Confirmado en vivo.
        $stmtPendToggle = $pdo->prepare("SELECT COUNT(*) FROM ventas WHERE cliente_id = ? AND estado = 'Pendiente'");
        $stmtPendToggle->execute([$id]);
        if ($stmtPendToggle->fetchColumn() > 0) {
            header('Location: clientes.php?msg=error_tiene_pendientes');
            exit();
        }
    }

    $pdo->prepare("UPDATE clientes SET activo = NOT activo WHERE cliente_id = ?")->execute([$id]);
    header('Location: clientes.php');
    exit();
}

$errores   = [];
$editando  = null;
$esEdicion = isset($_GET['editar']);

if ($esEdicion) {
    $stmt = $pdo->prepare("SELECT * FROM clientes WHERE cliente_id = ?");
    $stmt->execute([intval(is_scalar($_GET['editar'] ?? null) ? $_GET['editar'] : 0)]);
    $editando = $stmt->fetch(PDO::FETCH_ASSOC);
    // [AUTOFIX] BUG-05: Si el ID no existe redirigir con error en lugar de mostrar form vacío
    if ($editando === false) {
        header('Location: clientes.php?msg=no_encontrado');
        exit();
    }
}

// [FEATURE-DEUDA-ANTERIOR] Credito pendiente que ya tiene el cliente que se esta editando. La
// deuda anterior (del sistema viejo) solo se puede capturar mientras el cliente NO tenga ya un
// credito Activo/Vencido: mismo criterio que admin/clientes.php y el importador de clientes
// (columna "Saldo actual"), para no duplicar la deuda de un cliente que ya tiene su credito real.
$tieneCredPendienteEditando = false;
$credPendienteEditando      = 0.0;
if ($editando) {
    $stmtCredPend = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(saldo_pendiente), 0) FROM creditos WHERE cliente_id = ? AND estado IN ('Activo','Vencido')");
    $stmtCredPend->execute([$editando['cliente_id']]);
    [$nCredPend, $credPendienteEditando] = $stmtCredPend->fetch(PDO::FETCH_NUM);
    $tieneCredPendienteEditando = intval($nCredPend) > 0;
    $credPendienteEditando      = floatval($credPendienteEditando);
}

// [FEATURE-DEUDA-ANTERIOR] (espejo de admin/clientes.php) Registra la deuda que un cliente traia
// del sistema anterior como un credito "standalone" (venta_id NULL, fecha_limite NULL): se ve
// como "Credito #N" en Creditos, se liquida con abonos normales (FIFO) y, al no tener fecha
// limite, nunca se marca Vencido ni genera mora. DEBE llamarse dentro de una transaccion abierta
// por quien llama (alta o edicion del cliente). Devuelve true, o un mensaje de error ya listo.
function registrarDeudaAnteriorCliente(PDO $pdo, int $clienteId, float $monto) {
    // Candado de fila sobre el cliente: dos envios simultaneos (doble clic) quedan en fila y el
    // segundo ya ve el credito que creo el primero, en vez de duplicar la deuda.
    $stmtLock = $pdo->prepare("SELECT cliente_id FROM clientes WHERE cliente_id = ? FOR UPDATE");
    $stmtLock->execute([$clienteId]);
    if (!$stmtLock->fetchColumn()) return 'El cliente ya no existe.';
    $stmtYa = $pdo->prepare("SELECT COUNT(*) FROM creditos WHERE cliente_id = ? AND estado IN ('Activo','Vencido')");
    $stmtYa->execute([$clienteId]);
    if (intval($stmtYa->fetchColumn()) > 0) {
        return 'Este cliente ya tiene un crédito pendiente: no se registró la deuda anterior para no duplicarla. Los abonos se registran desde Créditos.';
    }
    $pdo->prepare("INSERT INTO creditos (cliente_id, venta_id, monto_total, saldo_pendiente, estado, fecha_limite) VALUES (?, NULL, ?, ?, 'Activo', NULL)")
        ->execute([$clienteId, $monto, $monto]);
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // [AUTOFIX] BUG-01: Verificar CSRF token en formulario de crear/editar cliente
    requerirCSRF($_POST['_token'] ?? '', 'clientes.php');
    // [FIX-TIPO-ARRAY-ID] (mismo patron ya corregido en admin/clientes.php) un campo
    // mandado como array truena trim()/htmlspecialchars() con un TypeError sin capturar.
    $nombre_completo    = trim(is_scalar($_POST['nombre_completo'] ?? null) ? (string)$_POST['nombre_completo'] : '');
    $telefono           = trim(is_scalar($_POST['telefono'] ?? null) ? (string)$_POST['telefono'] : '');
    $direccion          = trim(is_scalar($_POST['direccion'] ?? null) ? (string)$_POST['direccion'] : '');
    $correo             = trim(is_scalar($_POST['correo'] ?? null) ? (string)$_POST['correo'] : '');
    $descuento_fijo     = floatval(is_scalar($_POST['descuento_fijo'] ?? null) ? $_POST['descuento_fijo'] : 0);
    $notas              = trim(is_scalar($_POST['notas'] ?? null) ? (string)$_POST['notas'] : '');
    $credito_autorizado = isset($_POST['credito_autorizado']) ? 1 : 0;
    $limite_credito     = floatval(is_scalar($_POST['limite_credito'] ?? null) ? $_POST['limite_credito'] : 0);
    // [FIX-LIMITE-FANTASMA] Si el credito no esta autorizado, limite_credito no debia
    // guardarse tal cual llegara del POST — probado en vivo: con la casilla sin marcar,
    // un limite_credito=9999 igual se guardaba en la base, quedando un valor "fantasma"
    // listo para reaparecer si alguien reactiva el credito despues sin volver a capturarlo.
    // admin/clientes.php ya hacia este reset; aqui y en admin/cajero_clientes.php faltaba.
    if (!$credito_autorizado) $limite_credito = 0;
    // [FEATURE-COBRAR-MORA 2026-09-22] (espejo de admin/clientes.php) Si se desmarca, este
    // cliente NUNCA acumula mora en ninguno de sus creditos (permanente, distinto de
    // "Cancelar mora" en creditos.php que solo perdona la ya acumulada de un credito puntual).
    $cobrar_mora        = isset($_POST['cobrar_mora']) ? 1 : 0;
    // [FIX-CLIENTE-ID-DESINCRONIZADO] (mismo patron ya corregido en admin/clientes.php y
    // admin/cajero_clientes.php) Antes $cliente_id salia directo del campo oculto del
    // POST, sin relacion con el "?editar=" de la URL -- un POST manipulado podia editar
    // CUALQUIER otro cliente real. Se ancla al cliente_id de $editando.
    $cliente_id         = ($esEdicion && $editando) ? intval($editando['cliente_id']) : 0;

    if (!$nombre_completo) $errores[] = 'El nombre es obligatorio.';
    // [FIX-CLIENTE-LARGO] nombre_completo (VARCHAR 100), direccion (255), correo (100) y
    // notas (255) no tenian tope de longitud en el servidor — probado en vivo: un nombre de
    // 101 caracteres, direccion de 256, correo de 101 (le cortaba el dominio dejando un
    // correo invalido guardado) y notas de 256 se truncaban en silencio y se guardaban como
    // "creado correctamente". Mismo patron ya corregido en proveedores.php.
    if (mb_strlen($nombre_completo) > 100) $errores[] = 'El nombre no puede tener más de 100 caracteres.';
    if (mb_strlen($direccion) > 255)       $errores[] = 'La dirección no puede tener más de 255 caracteres.';
    if (mb_strlen($correo) > 100)          $errores[] = 'El correo no puede tener más de 100 caracteres.';
    if (mb_strlen($notas) > 255)           $errores[] = 'Las notas no pueden tener más de 255 caracteres.';
    // [FIX-EMOJI-CLIENTE] un emoji en el nombre, la direccion o las notas hacia fallar el guardado (modo estricto) con el aviso generico "No se pudo guardar".
    if (textoConEmoji($nombre_completo) || textoConEmoji($direccion) || textoConEmoji($notas)) $errores[] = 'El nombre, la dirección y las notas no pueden llevar emojis. Quítalos e intenta de nuevo.';
    if ($telefono !== '' && (!ctype_digit($telefono) || strlen($telefono) !== 10)) $errores[] = 'El teléfono debe tener exactamente 10 dígitos numéricos.';
    // [AUTOFIX] V-01: Validar formato de email en backend
    if ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) $errores[] = 'El correo electrónico no tiene un formato válido.';
    // [AUTOFIX] V-02: Validar rangos de descuento y limite de credito
    if ($descuento_fijo < 0 || $descuento_fijo > 100) $errores[] = 'El descuento debe estar entre 0 y 100.';
    if ($limite_credito < 0) $errores[] = 'El límite de crédito no puede ser negativo.';
    // [FIX-PRECIO-MAX-CREDITO] limite_credito es DECIMAL(10,2); sin tope superior, un valor
    // absurdo tronaba con HTTP 500 crudo en vez de un mensaje claro (verificado en vivo,
    // mismo bug replicado en admin/clientes.php y admin/cajero_clientes.php).
    if ($limite_credito > 500000) $errores[] = 'El límite de crédito no puede ser mayor a $500,000.00. Verifica la cantidad capturada.';

    // [FEATURE-DEUDA-ANTERIOR] Deuda que el cliente ya traia del sistema anterior (opcional).
    // Tope = lo que cabe de sobra en creditos.monto_total (DECIMAL(10,2)); sin tope, un valor
    // absurdo tronaria con HTTP 500 crudo.
    $deudaAnterior = round(floatval(str_replace([',', '$', ' '], '', is_scalar($_POST['deuda_anterior'] ?? null) ? (string)$_POST['deuda_anterior'] : '0')), 2);
    if ($deudaAnterior < 0) $errores[] = 'La deuda anterior no puede ser negativa.';
    if ($deudaAnterior > 9999999.99) $errores[] = 'La deuda anterior no puede ser mayor a $9,999,999.99. Verifica la cantidad capturada.';
    if ($deudaAnterior > 0 && $cliente_id > 0 && $tieneCredPendienteEditando) {
        $errores[] = 'Este cliente ya tiene un crédito pendiente de $' . number_format($credPendienteEditando, 2) . ': no se puede capturar una deuda anterior encima. Los abonos se registran desde Créditos.';
    }

    // [FIX-TELEFONO-DUPLICADO] El nombre del cliente no es único (dos personas reales pueden
    // llamarse igual), pero el teléfono sí debería serlo — es lo que realmente distingue a un
    // cliente de otro en el buscador de Nueva Venta. Sin esto, un cajero podía crear un cliente
    // duplicado por error y luego un pago/crédito se registraba en el registro equivocado.
    // [FIX-TELEFONO-RACE] clientes no tiene UNIQUE en telefono -- el check-then-insert de abajo
    // es una condicion de carrera clasica. Mismo candado GET_LOCK ya aplicado en admin/clientes.php.
    $lockTelefono     = null;
    $lockTelAdquirido = true;
    if ($telefono !== '') {
        // [FIX-LOCK-NOMBRE-LARGO] El nombre de un GET_LOCK admite maximo 64 caracteres: con un telefono largo (10,000
        // caracteres capturados) el candado tronaba con un error fatal. Se usa el hash del valor.
        $lockTelefono     = 'cliente_telefono_' . md5($telefono);
        $lockTelAdquirido = (bool) $pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockTelefono) . ", 5)")->fetchColumn();
        if (!$lockTelAdquirido) {
            $errores[] = 'Otro usuario está guardando un cliente con este mismo teléfono en este momento. Intenta de nuevo.';
        }
    }

    if (empty($errores) && $telefono !== '') {
        // [FIX-TEL-INACTIVO 2026-09-25] Un cliente desactivado no debe bloquear su telefono
        // para siempre (pasa seguido: se reasigna a otra persona real despues).
        $stmtDupTel = $pdo->prepare("SELECT nombre_completo FROM clientes WHERE telefono = ? AND cliente_id != ? AND activo = 1");
        $stmtDupTel->execute([$telefono, $cliente_id]);
        $dupTel = $stmtDupTel->fetchColumn();
        if ($dupTel !== false) {
            $errores[] = 'Ya existe un cliente con este teléfono: "' . $dupTel . '". Verifica que no sea la misma persona.';
        }
    }

    if (empty($errores)) {
        // [FEATURE-DEUDA-ANTERIOR] Con deuda anterior capturada, el alta/edicion del cliente y el
        // alta de su credito van en una sola transaccion (o se guarda todo o nada).
        $msgOk = null;
        try {
            if ($deudaAnterior > 0) $pdo->beginTransaction();
            if ($cliente_id) {
                // [FIX-CLIENTE-EDITAR-FANTASMA] rowCount() por si solo no basta (PDO/MySQL reporta
                // filas MODIFICADAS, no encontradas — guardar sin cambios tambien da 0), asi que
                // se verifica existencia por separado en vez de confiar en rowCount().
                $stmtUpdCliente = $pdo->prepare("UPDATE clientes SET nombre_completo=?, telefono=?, direccion=?, correo=?, descuento_fijo=?, notas=?, credito_autorizado=?, limite_credito=?, cobrar_mora=? WHERE cliente_id=?");
                $stmtUpdCliente->execute([$nombre_completo, $telefono, $direccion, $correo, $descuento_fijo, $notas, $credito_autorizado, $limite_credito, $cobrar_mora, $cliente_id]);
                if ($stmtUpdCliente->rowCount() === 0) {
                    $stmtExisteCliente = $pdo->prepare("SELECT 1 FROM clientes WHERE cliente_id = ?");
                    $stmtExisteCliente->execute([$cliente_id]);
                    if (!$stmtExisteCliente->fetchColumn()) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        if ($lockTelefono) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockTelefono) . ")");
                        header('Location: clientes.php?msg=no_encontrado');
                        exit();
                    }
                }
                if ($deudaAnterior > 0) {
                    $errDeuda = registrarDeudaAnteriorCliente($pdo, $cliente_id, $deudaAnterior);
                    if ($errDeuda !== true) throw new DomainException($errDeuda);
                }
                $msgOk = $deudaAnterior > 0 ? 'editado_deuda' : 'editado';
            } else {
                $pdo->prepare("INSERT INTO clientes (nombre_completo, telefono, direccion, correo, descuento_fijo, notas, credito_autorizado, limite_credito, cobrar_mora, activo) VALUES (?,?,?,?,?,?,?,?,?,1)")
                    ->execute([$nombre_completo, $telefono, $direccion, $correo, $descuento_fijo, $notas, $credito_autorizado, $limite_credito, $cobrar_mora]);
                if ($deudaAnterior > 0) {
                    $errDeuda = registrarDeudaAnteriorCliente($pdo, (int)$pdo->lastInsertId(), $deudaAnterior);
                    if ($errDeuda !== true) throw new DomainException($errDeuda);
                }
                $msgOk = $deudaAnterior > 0 ? 'creado_deuda' : 'creado';
            }
            if ($pdo->inTransaction()) $pdo->commit();
        } catch (\Throwable $eCli) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msgOk = null;
            if ($eCli instanceof DomainException) {
                $errores[] = $eCli->getMessage();
            } else {
                error_log('[clientes.php] Error al guardar cliente: ' . $eCli->getMessage());
                $errores[] = 'No se pudo guardar el cliente. Intenta de nuevo.';
            }
        }
        if ($msgOk !== null) {
            if ($lockTelefono) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockTelefono) . ")");
            header('Location: clientes.php?msg=' . $msgOk);
            exit();
        }
    }
    if ($lockTelefono && $lockTelAdquirido) $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($lockTelefono) . ")");
}

// Búsqueda en tiempo real: se carga toda la lista y el JS filtra mientras se escribe
$verInactivos = isset($_GET['ver_inactivos']) && $_GET['ver_inactivos'] === '1';
$filtroActivo = $verInactivos ? '' : 'AND activo = 1';
$stmt = $pdo->prepare("
    SELECT c.*, COALESCE((
        SELECT SUM(saldo_pendiente) FROM creditos
        WHERE cliente_id = c.cliente_id AND estado IN ('Activo','Vencido')
    ), 0) AS deuda_total
    FROM clientes c WHERE 1=1 $filtroActivo ORDER BY nombre_completo ASC
");
$stmt->execute();
$clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Clientes — Ferretería Aldrete</title>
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
    .content { flex: 1; padding: 24px; overflow-y: auto; display: grid; grid-template-columns: 1fr 360px; gap: 20px; align-items: start; }
    .card { background: white; border-radius: 8px; border: 0.5px solid #e8e8e8; padding: 20px; }
    .card h3 { font-size: 15px; font-weight: 600; color: #333; margin: 0 0 16px; }
    .msg { padding: 12px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 16px; }
    .msg-exito { background: #e8f5e9; color: #2e7d32; border-left: 3px solid #2e7d32; }
    .errores { background: #fdecea; color: #c0392b; padding: 12px 16px; border-radius: 6px; font-size: 13px; margin-bottom: 16px; border-left: 3px solid #c0392b; }
    .errores ul { margin: 6px 0 0 16px; }
    .barra-busqueda { display: flex; gap: 10px; margin-bottom: 14px; }
    .barra-busqueda input { flex: 1; padding: 9px 14px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; }
    .barra-busqueda input:focus { outline: none; border-color: #14ace7; }
    .btn-buscar { background: #14ace7; color: white; border: none; padding: 9px 18px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-limpiar { background: white; color: #666; border: 1px solid #ddd; padding: 9px 18px; border-radius: 6px; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-block; }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f9f9f9; }
    th { padding: 10px 13px; text-align: left; font-size: 12px; color: #888; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; border-bottom: 1px solid #eee; }
    td { padding: 10px 13px; font-size: 13px; color: #444; border-bottom: 0.5px solid #f5f5f5; }
    tr:last-child td { border-bottom: none; }
    tr:hover td { background: #fafafa; }
    .acciones { display: flex; gap: 5px; flex-wrap: wrap; }
    .btn-accion { padding: 4px 10px; border-radius: 5px; font-size: 12px; cursor: pointer; border: none; font-weight: 600; text-decoration: none; display: inline-block; }
    .btn-editar { background: #e3f2fd; color: #1565c0; }
    .btn-editar:hover { background: #bbdefb; }
    .btn-eliminar { background: #fdecea; color: #c0392b; }
    .btn-eliminar:hover { background: #ffcdd2; }
    .badge-credito { background: #e8f5e9; color: #2e7d32; font-size: 11px; padding: 2px 8px; border-radius: 99px; font-weight: 600; }
    .sin-resultados { padding: 30px; text-align: center; color: #aaa; font-size: 13px; }
    .form-group { margin-bottom: 13px; }
    .form-group label { display: block; font-size: 13px; color: #555; margin-bottom: 5px; font-weight: 600; }
    .form-group input, .form-group textarea { width: 100%; padding: 9px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; color: #333; font-family: Arial, sans-serif; }
    .form-group input:focus, .form-group textarea:focus { outline: none; border-color: #14ace7; }
    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-bottom: 13px; font-size: 13px; color: #555; }
    .check-row input { width: auto; }
    .credito-campos { display: none; }
    .credito-campos.visible { display: block; }
    .btn-guardar { background: #14ace7; color: white; border: none; padding: 10px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; width: 100%; }
    .btn-guardar:hover { background: #1196cb; }
    .btn-cancelar-edit { background: white; color: #666; border: 1px solid #ddd; padding: 10px; border-radius: 6px; cursor: pointer; font-size: 13px; width: 100%; margin-top: 8px; text-decoration: none; display: block; text-align: center; }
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
        <a class="menu-item active" href="clientes.php">Clientes</a>
        <a class="menu-item" href="creditos.php">Créditos</a>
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
            <h2>Clientes</h2>
        </div>
        <div class="topbar-right">
            <span><?= htmlspecialchars($_SESSION['nombre_completo']) ?> <span style="opacity:.75;font-size:12px;">— <?= htmlspecialchars($nombreSucursal) ?></span></span>
            <form method="POST" action="/logout.php">
                <button class="logout-btn" type="submit">Cerrar sesión</button>
            </form>
        </div>
    </div>

    <div class="content">
        <!-- Lista -->
        <div>
            <?php if (isset($_GET['msg'])): ?>
                <?php
                // [AUTOFIX] BUG-03/BUG-05: Agregar mensajes de error para bloqueos y cliente no encontrado
                $msgsExito = ['creado' => 'Cliente registrado.', 'editado' => 'Cliente actualizado.', 'eliminado' => 'Cliente eliminado.', 'creado_deuda' => 'Cliente registrado. Su deuda anterior quedó registrada como crédito pendiente (se liquida con abonos desde Créditos).', 'editado_deuda' => 'Cliente actualizado. Su deuda anterior quedó registrada como crédito pendiente (se liquida con abonos desde Créditos).'];
                // [FIX-CLIENTE-EDITAR-FANTASMA] "no_encontrado" es una condicion de error (el
                // cliente ya no existe) — antes vivia en $msgsExito y se pintaba en verde como si
                // fuera un exito, tanto aqui como al editar un cliente_id inexistente por GET.
                $msgsError = ['error_tiene_pendientes' => 'No se puede eliminar: el cliente tiene ventas a domicilio pendientes de entrega.', 'error_credito_pendiente' => 'No se puede desactivar este cliente porque tiene un crédito pendiente de pago.', 'no_encontrado' => 'Cliente no encontrado.'];
                $msgKey = is_scalar($_GET['msg'] ?? null) ? $_GET['msg'] : '';
                if (isset($msgsExito[$msgKey])):
                ?>
                    <div class="msg msg-exito"><?= $msgsExito[$msgKey] ?></div>
                <?php elseif (isset($msgsError[$msgKey])): ?>
                    <div class="msg" style="background:#fdecea;color:#c0392b;border-left:3px solid #c0392b;"><?= $msgsError[$msgKey] ?></div>
                <?php endif; ?>
            <?php endif; ?>

            <div class="barra-busqueda">
                <input type="text" id="inputBusqueda" placeholder="Buscar por nombre, teléfono o correo..." oninput="filtrarTabla(this.value)" autocomplete="off">
                <!-- Botón Ver inactivos / Solo activos sigue siendo un link GET normal -->
                <?php if ($verInactivos): ?>
                    <a class="btn-limpiar" href="clientes.php">Solo activos</a>
                <?php else: ?>
                    <a class="btn-limpiar" href="clientes.php?ver_inactivos=1" style="color:#888;">Ver inactivos</a>
                <?php endif; ?>
            </div>

            <div class="card" style="padding:0;">
                <?php if (count($clientes) > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Nombre</th>
                            <th>Teléfono</th>
                            <th>Descuento</th>
                            <th>Crédito</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody id="tablaFiltrable">
                        <?php foreach ($clientes as $c): ?>
                        <tr <?= !$c['activo'] ? 'style="opacity:0.55;"' : '' ?>>
                            <td>
                                <strong><?= htmlspecialchars($c['nombre_completo']) ?></strong>
                                <?php if (!$c['activo']): ?>
                                    <!-- [AUTOFIX] BUG-04: Indicador visual de cliente inactivo -->
                                    <span style="font-size:10px;background:#f5f5f5;color:#999;padding:1px 6px;border-radius:99px;margin-left:5px;">Inactivo</span>
                                <?php endif; ?>
                                <?php if ($c['correo']): ?>
                                    <div style="font-size:11px;color:#aaa;"><?= htmlspecialchars($c['correo']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($c['telefono'] ?? '—') ?></td>
                            <td><?= $c['descuento_fijo'] > 0 ? $c['descuento_fijo'].'%' : '—' ?></td>
                            <td>
                                <?php if ($c['credito_autorizado']): ?>
                                    <span class="badge-credito">Autorizado</span>
                                    <div style="font-size:11px;color:#aaa;">Límite: $<?= number_format($c['limite_credito'],2) ?></div>
                                    <?php if (!$c['cobrar_mora']): ?><div style="font-size:11px;color:#e65100;font-weight:600;">Sin mora</div><?php endif; ?>
                                <?php else: ?>
                                    <span style="color:#aaa;font-size:12px;">No</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="acciones">
                                    <?php if ($c['activo']): ?>
                                        <a class="btn-accion btn-editar" href="clientes.php?editar=<?= $c['cliente_id'] ?>">Editar</a>
                                        <?php
                                            $mensajeEliminar = $c['deuda_total'] > 0.005
                                                ? 'Este cliente debe $' . number_format($c['deuda_total'], 2) . ' en créditos pendientes. Si lo eliminas, la deuda seguirá registrada y deberás seguir cobrándola por separado. ¿Eliminar de todas formas?'
                                                : '¿Eliminar este cliente?';
                                        ?>
                                        <!-- [AUTOFIX] SEC-01: Token CSRF en link destructivo -->
                                        <a class="btn-accion btn-eliminar" href="clientes.php?eliminar=<?= $c['cliente_id'] ?>&_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>" onclick="return confirm('<?= htmlspecialchars(addslashes($mensajeEliminar), ENT_QUOTES) ?>')">Eliminar</a>
                                    <?php else: ?>
                                        <!-- [AUTOFIX] BUG-04: Botón reactivar para clientes inactivos -->
                                        <a class="btn-accion" style="background:#e8f5e9;color:#2e7d32;" href="clientes.php?toggle=<?= $c['cliente_id'] ?>&_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?><?= $verInactivos ? '&ver_inactivos=1' : '' ?>" onclick="return confirm('¿Reactivar este cliente?')">Reactivar</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                    <div class="sin-resultados">No hay clientes registrados.</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Formulario -->
        <div>
            <div class="card">
                <h3><?= $editando ? 'Editar cliente' : 'Nuevo cliente' ?></h3>

                <?php if (!empty($errores)): ?>
                    <div class="errores"><ul><?php foreach($errores as $e):?><li><?=htmlspecialchars($e)?></li><?php endforeach;?></ul></div>
                <?php endif; ?>

                <?php
                    // [FIX-TIPO-ARRAY-ID] Repoblar el formulario tras un error releyendo
                    // $_POST crudo tenia el mismo hueco ya corregido en admin/formGasto.php.
                    $esPostCliInv = $_SERVER['REQUEST_METHOD'] === 'POST';
                    $vNombreCI    = $esPostCliInv ? $nombre_completo    : ($editando['nombre_completo'] ?? '');
                    $vTelefonoCI  = $esPostCliInv ? $telefono           : ($editando['telefono']        ?? '');
                    $vDireccionCI = $esPostCliInv ? $direccion          : ($editando['direccion']       ?? '');
                    $vCorreoCI    = $esPostCliInv ? $correo             : ($editando['correo']          ?? '');
                    $vDescuentoCI = $esPostCliInv ? $descuento_fijo     : ($editando['descuento_fijo']  ?? '');
                    $vNotasCI     = $esPostCliInv ? $notas              : ($editando['notas']           ?? '');
                    $vCredAutCI   = $esPostCliInv ? $credito_autorizado : ($editando['credito_autorizado'] ?? 0);
                    $vLimiteCI    = $esPostCliInv ? $limite_credito     : ($editando['limite_credito']  ?? '');
                    $vCobrarMoraCI = $esPostCliInv ? $cobrar_mora       : ($editando['cobrar_mora']     ?? 1);
                ?>
                <form method="POST">
                    <!-- [AUTOFIX] BUG-01: Token CSRF para proteger el form de crear/editar -->
                    <input type="hidden" name="_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="cliente_id" value="<?= $editando['cliente_id'] ?? 0 ?>">

                    <div class="form-group">
                        <label>Nombre completo *</label>
                        <!-- [AUTOFIX] BUG-07: Agregar required para validación inmediata en el navegador -->
                        <input type="text" name="nombre_completo" required maxlength="100" value="<?= htmlspecialchars($vNombreCI) ?>" placeholder="Ej. Juan García">
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Teléfono</label>
                            <input type="tel" name="telefono" value="<?= htmlspecialchars($vTelefonoCI) ?>" placeholder="10 dígitos" maxlength="10" pattern="[0-9]{10}" inputmode="numeric" oninput="this.value=this.value.replace(/\D/g,'').slice(0,10)">
                        </div>
                        <div class="form-group">
                            <label>Descuento fijo (%)</label>
                            <!-- [AUTOFIX] BUG-02: Agregar htmlspecialchars() para prevenir XSS en el value -->
                            <input type="number" name="descuento_fijo" value="<?= htmlspecialchars($vDescuentoCI) ?>" step="0.01" min="0" max="100" placeholder="0">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Dirección</label>
                        <input type="text" name="direccion" maxlength="255" value="<?= htmlspecialchars($vDireccionCI) ?>" placeholder="Calle, número, colonia">
                    </div>

                    <div class="form-group">
                        <label>Correo</label>
                        <input type="email" name="correo" maxlength="100" value="<?= htmlspecialchars($vCorreoCI) ?>" placeholder="correo@ejemplo.com">
                    </div>

                    <div class="form-group">
                        <label>Notas</label>
                        <input type="text" name="notas" maxlength="255" value="<?= htmlspecialchars($vNotasCI) ?>" placeholder="Observaciones del cliente">
                    </div>

                    <div class="check-row">
                        <input type="checkbox" name="cobrar_mora" id="chkCobrarMora" <?= $vCobrarMoraCI ? 'checked' : '' ?>>
                        <label for="chkCobrarMora">Cobrar mora a este cliente si se atrasa</label>
                    </div>
                    <div style="font-size:11px;color:#aaa;margin:-8px 0 13px;">Si la desmarcas, nunca se le acumulará recargo por atraso, aunque se pase de su fecha límite.</div>

                    <div class="check-row">
                        <input type="checkbox" name="credito_autorizado" id="chkCredito"
                            <?= $vCredAutCI ? 'checked' : '' ?>
                            onchange="toggleCredito(this.checked)">
                        <label for="chkCredito">Autorizar crédito a este cliente</label>
                    </div>

                    <div class="credito-campos <?= $vCredAutCI ? 'visible' : '' ?>" id="creditoCampos">
                        <div class="form-group">
                            <label>Límite de crédito</label>
                            <!-- [AUTOFIX] BUG-02: Agregar htmlspecialchars() para prevenir XSS en el value -->
                            <input type="number" name="limite_credito" value="<?= htmlspecialchars($vLimiteCI) ?>" step="0.01" min="0" placeholder="0.00">
                        </div>
                    </div>

                    <?php /* [FEATURE-DEUDA-ANTERIOR] Solo mientras el cliente no tenga ya un credito pendiente. */ ?>
                    <?php if (!$tieneCredPendienteEditando): ?>
                    <div class="form-group" style="margin-top:4px;padding-top:12px;border-top:1px solid #f0f0f0;">
                        <label>Deuda anterior (del sistema anterior)</label>
                        <input type="number" name="deuda_anterior" value="<?= htmlspecialchars(($_SERVER['REQUEST_METHOD'] === 'POST' && $deudaAnterior > 0) ? $deudaAnterior : '') ?>" step="0.01" min="0" max="9999999.99" placeholder="0.00">
                        <div style="font-size:11px;color:#aaa;margin-top:4px;">Opcional. Si este cliente ya debía dinero en el sistema anterior, captura aquí cuánto: quedará registrado como un crédito pendiente ("Crédito #N", sin fecha límite, no genera mora) que se va liquidando con abonos desde Créditos. Cuenta para su límite de crédito.</div>
                    </div>
                    <?php else: ?>
                    <div style="font-size:12px;color:#1565c0;background:#e3f2fd;border-radius:6px;padding:9px 12px;margin-bottom:13px;">Este cliente ya tiene <strong>$<?= number_format($credPendienteEditando, 2) ?></strong> pendientes en créditos. Los abonos se registran desde Créditos.</div>
                    <?php endif; ?>

                    <button class="btn-guardar" type="submit">
                        <?= $editando ? 'Guardar cambios' : 'Registrar cliente' ?>
                    </button>
                    <?php if ($editando): ?>
                        <a class="btn-cancelar-edit" href="clientes.php">Cancelar</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function normalizar(str) {
    return String(str || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}
function filtrarTabla(q) {
    q = normalizar(q);
    // Busca en columna 1 (nombre + correo como sub-línea) y columna 2 (teléfono)
    // Se excluyen las demás celdas para no coincidir con "Editar", "Eliminar", "Autorizado", etc.
    document.querySelectorAll('#tablaFiltrable tr').forEach(function(tr) {
        var celdaNombre = tr.querySelector('td:nth-child(1)');
        var celdaTel    = tr.querySelector('td:nth-child(2)');
        var texto = (celdaNombre ? normalizar(celdaNombre.textContent) : '') +
                    (celdaTel   ? normalizar(celdaTel.textContent)    : '');
        tr.style.display = (!q || texto.includes(q)) ? '' : 'none';
    });
}
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('collapsed'); }
function toggleCredito(checked) {
    document.getElementById('creditoCampos').classList.toggle('visible', checked);
}

</script>
<script src="../includes/seleccionar_cantidad.js?v=2"></script>
<script src="../includes/anti_doble_envio.js"></script>
</body>
</html>
