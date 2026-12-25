<?php
// [FEATURE-CANCELAR-ABONO] Cancelar un pago de credito (abono) dentro de sus primeras 24 horas.
//
// Para que sirve: si un pago se capturo mal (cliente equivocado, monto equivocado, metodo equivocado...) se puede
// deshacer sin tocar nada mas. Lo usan las 4 pantallas que registran pagos: cajeroInventario/creditos.php,
// cajero/creditos.php, admin/cajero_creditos.php y admin/abonos.php. Toda la logica vive AQUI (una sola copia)
// para que las 4 pantallas hagan exactamente lo mismo.
//
// Que hace al cancelar un pago (todo dentro de una sola transaccion):
//   1. Regresa a cada credito lo que ese pago le habia abonado (un pago puede tocar varios creditos; todas sus
//      filas comparten folio + mes). Un credito que habia quedado Liquidado vuelve a deber.
//   2. NO borra el pago: lo marca como cancelado (cuando, quien y por que). Deja de contar en "Abonado".
//   3. Registra en la caja abierta de quien cancela un Retiro por lo mismo que habia entrado, con el mismo
//      metodo: efectivo sale del cajon; terminal/transferencia llevan su sufijo y no tocan el efectivo
//      (igual que el Ingreso original no lo toco).
//
// Reglas:
//   - Solo dentro de las primeras 24 horas del pago (lo decide la hora de la base de datos).
//   - Solo desde la sucursal donde se cobro, con caja abierta, y con un motivo obligatorio.
//   - Un pago ya cancelado no se puede volver a cancelar.
//   - Si despues del pago se hizo una devolucion de esa venta, primero hay que cancelar la devolucion.
//
// Requiere las columnas abonos.cancelado_en / cancelado_por / motivo_cancelacion (migracion_cancelar_abonos.sql).
// Si todavia no existen, el sistema sigue funcionando igual que antes y solo no aparece la opcion de cancelar.

const ABONO_CANCEL_HORAS    = 24;
const ABONO_CANCEL_SEGUNDOS = 86400;
// Con este texto empieza la nota del Retiro en movimientos_caja. historialVentas lo usa para restarlo del
// total de "Abonos de credito", y nuevaVenta lo tiene como prefijo reservado (una nota manual no puede imitarlo).
const ABONO_CANCEL_PREFIJO  = 'Cancelación pago crédito';

/** true si la base ya tiene las columnas de cancelacion (se revisa una vez por peticion). */
function abonosCancelacionDisponible(PDO $pdo): bool {
    static $disponible = null;
    if ($disponible === null) {
        try {
            $disponible = count($pdo->query("SHOW COLUMNS FROM abonos WHERE Field IN ('cancelado_en','cancelado_por','motivo_cancelacion')")->fetchAll()) === 3;
        } catch (\Throwable $e) {
            $disponible = false;
        }
    }
    return $disponible;
}

/** Fragmento SQL para que una suma/listado de abonos ignore los cancelados. */
function abonoSqlVigente(PDO $pdo, string $alias = 'a'): string {
    return abonosCancelacionDisponible($pdo) ? " AND {$alias}.cancelado_en IS NULL" : '';
}

/**
 * Columnas extra para el historial de pagos de un cliente: si el pago esta cancelado (y por quien/por que) y si
 * todavia se puede cancelar desde la sucursal indicada. $sucursalId se incrusta como entero (no viene del usuario).
 */
function abonoSqlColsHistorial(PDO $pdo, int $sucursalId, string $alias = 'a'): string {
    if (!abonosCancelacionDisponible($pdo)) {
        return "NULL AS cancelado_en, NULL AS motivo_cancelacion, NULL AS cancelado_por_nombre, 0 AS cancelable";
    }
    $suc = intval($sucursalId);
    return "{$alias}.cancelado_en, {$alias}.motivo_cancelacion,
               (SELECT uc.nombre_completo FROM usuarios uc WHERE uc.usuario_id = {$alias}.cancelado_por) AS cancelado_por_nombre,
               ({$alias}.cancelado_en IS NULL AND {$alias}.sucursal_id = {$suc}
                AND TIMESTAMPDIFF(SECOND, {$alias}.created_at, NOW()) < " . ABONO_CANCEL_SEGUNDOS . ") AS cancelable";
}

/**
 * Saldo que quedo despues de un pago, para reimprimir su comprobante. La foto guardada (saldo_despues) contaba tambien los pagos
 * anteriores que despues se cancelaron: sin sumarlos de nuevo, el comprobante decia LIQUIDADO con el credito todavia debiendo.
 */
function abonoSqlSaldoDespues(PDO $pdo, string $alias = 'a'): string {
    if (!abonosCancelacionDisponible($pdo)) return "{$alias}.saldo_despues";
    return "({$alias}.saldo_despues + (SELECT COALESCE(SUM(ax.monto), 0) FROM abonos ax WHERE ax.credito_id = {$alias}.credito_id
                    AND ax.abono_id < {$alias}.abono_id AND ax.cancelado_en >= {$alias}.created_at)) AS saldo_despues";
}

/** Columna extra para el comprobante: fecha de cancelacion (NULL si el pago sigue vigente). */
function abonoSqlColCancelado(PDO $pdo, string $alias = 'a'): string {
    return abonosCancelacionDisponible($pdo) ? "{$alias}.cancelado_en" : "NULL AS cancelado_en";
}

/**
 * Todas las filas del pago al que pertenece $abonoId. Un pago que toco varios creditos guarda una fila por
 * credito, todas con el mismo folio y del mismo mes (el folio se reinicia cada mes). Un pago antiguo sin folio
 * es una sola fila. Devuelve null si el abono no existe.
 */
function abonoCancelGrupo(PDO $pdo, int $abonoId): ?array {
    $st = $pdo->prepare("
        SELECT a.abono_id, a.folio, DATE_FORMAT(a.created_at, '%Y%m') AS periodo, cr.cliente_id, cl.nombre_completo AS cliente
        FROM abonos a
        JOIN creditos cr ON cr.credito_id = a.credito_id
        JOIN clientes cl ON cl.cliente_id = cr.cliente_id
        WHERE a.abono_id = ?
    ");
    $st->execute([$abonoId]);
    $ancla = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ancla) return null;

    $ids = [intval($ancla['abono_id'])];
    if ($ancla['folio'] !== null && $ancla['folio'] !== '') {
        $sg = $pdo->prepare("SELECT abono_id FROM abonos WHERE folio = ? AND DATE_FORMAT(created_at, '%Y%m') = ? ORDER BY abono_id ASC");
        $sg->execute([$ancla['folio'], $ancla['periodo']]);
        $ids = array_map('intval', $sg->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) $ids = [intval($ancla['abono_id'])];
    }
    return ['ancla' => $ancla, 'ids' => $ids];
}

/** Filas completas de un pago (por id). Con $bloquear=true toma el candado de esas filas (solo tabla abonos). */
function abonoCancelFilas(PDO $pdo, array $ids, bool $bloquear = false): array {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
    if (!$ids) return [];
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("
        SELECT a.abono_id, a.folio, a.credito_id, a.caja_id, a.sucursal_id, a.usuario_id, a.monto, a.comision_terminal,
               a.metodo_pago, a.monto_efectivo, a.monto_terminal, a.created_at, a.cancelado_en,
               TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS segundos
        FROM abonos a
        WHERE a.abono_id IN ($marcas)
        ORDER BY a.abono_id ASC" . ($bloquear ? " FOR UPDATE" : ""));
    $st->execute($ids);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Segundos transcurridos desde la fila mas antigua del pago (las filas de un pago pueden diferir por 1 segundo). */
function abonoCancelSegundos(array $filas): int {
    $max = 0;
    foreach ($filas as $f) $max = max($max, intval($f['segundos']));
    return $max;
}

/** Por que NO se puede cancelar este pago, o null si las reglas basicas se cumplen. */
function abonoCancelMotivoNo(array $filas, int $sucursalId): ?string {
    if (!$filas) return 'Pago no encontrado.';
    // La sucursal se revisa ANTES que todo lo demas: a alguien de otra sucursal no se le dice nada del pago
    // (ni siquiera si ya se cancelo), solo que no es de su sucursal.
    foreach ($filas as $f) {
        if ($f['sucursal_id'] === null || intval($f['sucursal_id']) !== intval($sucursalId)) {
            return 'Este pago se registró en otra sucursal. Solo se puede cancelar desde la sucursal donde se cobró.';
        }
    }
    foreach ($filas as $f) {
        if ($f['cancelado_en'] !== null) return 'Este pago ya fue cancelado.';
    }
    if (abonoCancelSegundos($filas) >= ABONO_CANCEL_SEGUNDOS) {
        return 'Ya pasaron más de ' . ABONO_CANCEL_HORAS . ' horas desde que se registró este pago; ya no se puede cancelar.';
    }
    return null;
}

/**
 * Retiros de caja que deshacen los Ingresos que el pago registro (mismos montos, mismo metodo).
 * Espejo exacto de registrar_abono: Mixto = dos movimientos (efectivo + terminal); Terminal = monto + comision.
 */
function abonoCancelMovimientos(array $filas): array {
    if (!$filas) return [];
    $metodo   = (string)$filas[0]['metodo_pago'];
    $monto    = round(array_sum(array_map(fn($f) => floatval($f['monto']), $filas)), 2);
    $comision = round(array_sum(array_map(fn($f) => floatval($f['comision_terminal']), $filas)), 2);
    $movs = [];
    if ($metodo === 'Mixto') {
        // monto_efectivo / monto_terminal se guardan iguales en todas las filas del pago (son del pago completo).
        $ef   = round(floatval($filas[0]['monto_efectivo']), 2);
        $term = round(floatval($filas[0]['monto_terminal']), 2);
        if ($ef > 0)   $movs[] = ['monto' => $ef,   'sufijo' => 'Efectivo'];
        if ($term > 0) $movs[] = ['monto' => $term, 'sufijo' => 'Terminal'];
        // Pago mixto sin desglose guardado (no deberia existir): se regresa completo como efectivo.
        if (!$movs && $monto > 0) $movs[] = ['monto' => $monto, 'sufijo' => 'Efectivo'];
    } else {
        $total = $metodo === 'Terminal' ? round($monto + $comision, 2) : $monto;
        if ($total > 0) $movs[] = ['monto' => $total, 'sufijo' => $metodo];
    }
    return $movs;
}

/** true si el dinero de ese movimiento NO esta en el cajon (mismo criterio que corteCaja). */
function abonoCancelEsNoEfectivo(string $sufijo): bool {
    return $sufijo === 'Terminal' || $sufijo === 'Transferencia';
}

/** Hay una devolucion vigente (no cancelada) de esa venta registrada despues del pago? */
function abonoCancelDevolucionPosterior(PDO $pdo, $ventaId, string $desde): bool {
    if (!$ventaId) return false;
    $st = $pdo->prepare("SELECT 1 FROM devoluciones WHERE venta_id = ? AND cancelada_en IS NULL AND procesada_en >= ? LIMIT 1");
    $st->execute([intval($ventaId), $desde]);
    return (bool)$st->fetchColumn();
}

/**
 * Estado que le toca a un credito cuando vuelve a deber. Si no estaba Liquidado conserva el suyo (un abono
 * parcial nunca lo cambia). Si estaba Liquidado: Vencido cuando su fecha limite ya paso o cuando ya se le habia
 * cobrado mora alguna vez (un credito que entra en mora ya no vuelve a Activo hasta liquidarse); si no, Activo.
 */
function abonoCancelEstadoRestaurado(PDO $pdo, array $cred): string {
    if ($cred['estado'] !== 'Liquidado') return (string)$cred['estado'];
    if ($cred['fecha_limite'] !== null && substr((string)$cred['fecha_limite'], 0, 10) < date('Y-m-d')) return 'Vencido';
    $st = $pdo->prepare("SELECT 1 FROM movimientos_mora WHERE credito_id = ? LIMIT 1");
    $st->execute([intval($cred['credito_id'])]);
    return $st->fetchColumn() ? 'Vencido' : 'Activo';
}

/**
 * Valor de "mora actual" (creditos.mora_acumulada = la ultima mora cobrada, solo para mostrar) que debe verse
 * al cancelar un pago. Cada pago la pone en 0; al deshacer el pago debe volver a verse la ultima mora que se
 * habia cobrado, a menos que esa mora este perdonada o que otro pago/devolucion posterior ya la hubiera limpiado.
 * La mora se registra con la fecha de su corte y se aplica al dia siguiente o despues: un pago hecho en una fecha
 * posterior al corte ocurrio despues de la mora (y la limpio); uno del mismo dia del corte ocurrio antes.
 */
function abonoCancelMoraVisible(PDO $pdo, array $cred, array $idsPago, int $sinDevolucion = 0): float {
    $creditoId = intval($cred['credito_id']);
    $st = $pdo->prepare("SELECT mora_id, monto, created_at FROM movimientos_mora WHERE credito_id = ? ORDER BY mora_id DESC LIMIT 1");
    $st->execute([$creditoId]);
    $ultima = $st->fetch(PDO::FETCH_ASSOC);
    if (!$ultima) return 0.0;

    // Mora perdonada por el Administrador (por su id; las cancelaciones antiguas sin id se empatan por monto).
    $sc = $pdo->prepare("SELECT mora_id, monto FROM mora_cancelaciones WHERE credito_id = ?");
    $sc->execute([$creditoId]);
    foreach ($sc->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if ($c['mora_id'] !== null && intval($c['mora_id']) === intval($ultima['mora_id'])) return 0.0;
        if ($c['mora_id'] === null && abs(floatval($c['monto']) - floatval($ultima['monto'])) < 0.005) return 0.0;
    }

    $fechaMora = substr((string)$ultima['created_at'], 0, 10);

    // Otro pago vigente de este credito, posterior a esa mora, ya la habia limpiado.
    $ids    = array_values(array_map('intval', $idsPago));
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $sp = $pdo->prepare("SELECT MAX(created_at) FROM abonos WHERE credito_id = ? AND cancelado_en IS NULL" . ($ids ? " AND abono_id NOT IN ($marcas)" : ""));
    $sp->execute(array_merge([$creditoId], $ids));
    $ultimoPago = $sp->fetchColumn();
    if ($ultimoPago && $fechaMora < substr((string)$ultimoPago, 0, 10)) return 0.0;

    // Una devolucion de esa venta posterior a la mora tambien la limpia (las ya canceladas no cuentan, ni la que se esta
    // cancelando en este momento: $sinDevolucion).
    if (!empty($cred['venta_id'])) {
        $sd = $pdo->prepare("SELECT MAX(procesada_en) FROM devoluciones WHERE venta_id = ? AND cancelada_en IS NULL AND devolucion_id <> ?");
        $sd->execute([intval($cred['venta_id']), $sinDevolucion]);
        $ultimaDev = $sd->fetchColumn();
        if ($ultimaDev && $fechaMora < substr((string)$ultimaDev, 0, 10)) return 0.0;
    }
    return round(floatval($ultima['monto']), 2);
}

/**
 * Mora que el Administrador perdono solo en parte: perdonar descuenta como mucho lo que el credito debia en ese momento, asi
 * que si el cliente ya habia pagado casi todo, el resto de la mora se quedo cobrado dentro de su pago. Al cancelar ese pago la
 * deuda regresa y ese resto tambien debe quedar perdonado. Devuelve [['id' => cancelacion_id, 'falta' => monto], ...].
 */
function abonoCancelMoraPorPerdonar(PDO $pdo, int $creditoId): array {
    $st = $pdo->prepare("
        SELECT MAX(mc.cancelacion_id) AS id, mm.monto - SUM(mc.monto) AS falta
        FROM movimientos_mora mm
        JOIN mora_cancelaciones mc ON mc.mora_id = mm.mora_id AND mc.credito_id = mm.credito_id
        WHERE mm.credito_id = ?
        GROUP BY mm.mora_id, mm.monto
        HAVING falta > 0.004
        ORDER BY mm.mora_id ASC");
    $st->execute([$creditoId]);
    return array_map(fn($r) => ['id' => intval($r['id']), 'falta' => round(floatval($r['falta']), 2)], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Etiqueta de un credito como la muestran las pantallas: "Folio 0123" o "Crédito #45". */
function abonoCancelEtiquetas(PDO $pdo, array $creditoIds): array {
    $creditoIds = array_values(array_unique(array_map('intval', $creditoIds)));
    if (!$creditoIds) return [];
    $marcas = implode(',', array_fill(0, count($creditoIds), '?'));
    $st = $pdo->prepare("SELECT cr.credito_id, v.folio FROM creditos cr LEFT JOIN ventas v ON v.venta_id = cr.venta_id WHERE cr.credito_id IN ($marcas)");
    $st->execute($creditoIds);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[intval($r['credito_id'])] = ($r['folio'] !== null && $r['folio'] !== '') ? 'Folio ' . $r['folio'] : 'Crédito #' . intval($r['credito_id']);
    }
    return $out;
}

/**
 * Resumen de un pago para la ventana de confirmacion (no cambia nada). Dice que pasaria al cancelarlo y,
 * si no se puede, por que.
 */
function abonoCancelInfo(PDO $pdo, int $abonoId, int $sucursalId, $cajaAbiertaId): array {
    $grupo = abonoCancelGrupo($pdo, $abonoId);
    if (!$grupo) return ['ok' => false, 'error' => 'Pago no encontrado.'];
    $filas = abonoCancelFilas($pdo, $grupo['ids']);
    if (!$filas) return ['ok' => false, 'error' => 'Pago no encontrado.'];

    $creditoIds = array_map(fn($f) => intval($f['credito_id']), $filas);
    $marcas = implode(',', array_fill(0, count($creditoIds), '?'));
    $sc = $pdo->prepare("SELECT credito_id, cliente_id, venta_id, saldo_pendiente, estado, fecha_limite FROM creditos WHERE credito_id IN ($marcas)");
    $sc->execute($creditoIds);
    $creditos = [];
    foreach ($sc->fetchAll(PDO::FETCH_ASSOC) as $c) $creditos[intval($c['credito_id'])] = $c;
    $etiquetas = abonoCancelEtiquetas($pdo, $creditoIds);

    $motivoNo = abonoCancelMotivoNo($filas, $sucursalId);
    // A otra sucursal no se le manda ningun dato del pago (cliente, montos, saldos): solo que no es de la suya.
    foreach ($filas as $f) {
        if ($f['sucursal_id'] === null || intval($f['sucursal_id']) !== intval($sucursalId)) return ['ok' => false, 'error' => $motivoNo];
    }
    $detalle  = [];
    $saldos   = [];
    $perdones = [];
    foreach ($filas as $f) {
        // Renglon de $0 (un credito que ya no debia nada cuando se hizo el pago): cancelar no le cambia nada, no se muestra.
        if (round(floatval($f['monto']), 2) <= 0) continue;
        $cid = intval($f['credito_id']);
        $c   = $creditos[$cid] ?? null;
        if (!$c) { $motivoNo = $motivoNo ?? 'No se encontró el crédito de este pago.'; continue; }
        if (intval($c['cliente_id']) !== intval($grupo['ancla']['cliente_id'])) {
            $motivoNo = $motivoNo ?? 'Este pago no se puede cancelar de forma automática (su folio está repetido). Avisa al administrador.';
        }
        if ($motivoNo === null && abonoCancelDevolucionPosterior($pdo, $c['venta_id'], (string)$f['created_at'])) {
            $motivoNo = 'Después de este pago se registró una devolución de esa venta (' . ($etiquetas[$cid] ?? ('Crédito #' . $cid)) . '). Cancela primero la devolución.';
        }
        $antes = $saldos[$cid] ?? round(floatval($c['saldo_pendiente']), 2);
        $nuevo = round($antes + floatval($f['monto']), 2);
        $perdonada = 0.0;
        $perdones[$cid] = $perdones[$cid] ?? abonoCancelMoraPorPerdonar($pdo, $cid);
        foreach ($perdones[$cid] as $k => $p) {
            $ded = min($p['falta'], $nuevo);
            $perdones[$cid][$k]['falta'] = round($p['falta'] - $ded, 2);
            $nuevo     = round($nuevo - $ded, 2);
            $perdonada = round($perdonada + $ded, 2);
        }
        $saldos[$cid] = $nuevo;
        $detalle[] = [
            'credito'       => $etiquetas[$cid] ?? ('Crédito #' . $cid),
            'monto'         => round(floatval($f['monto']), 2),
            'saldo_actual'  => $antes,
            'saldo_nuevo'   => $nuevo,
            'mora_perdonada' => $perdonada,
            'estado_actual' => $c['estado'],
            'estado_nuevo'  => $nuevo <= 0.001 ? 'Liquidado' : abonoCancelEstadoRestaurado($pdo, $c),
        ];
    }
    if (!$detalle) $motivoNo = $motivoNo ?? 'Este pago no tiene monto que cancelar.';

    $movs = abonoCancelMovimientos($filas);
    $retiroEf = 0.0; $retiroNoEf = 0.0;
    foreach ($movs as $m) {
        if (abonoCancelEsNoEfectivo($m['sufijo'])) $retiroNoEf += $m['monto']; else $retiroEf += $m['monto'];
    }
    $su = $pdo->prepare("SELECT nombre_completo FROM usuarios WHERE usuario_id = ?");
    $su->execute([intval($filas[0]['usuario_id'])]);

    return [
        'ok'                 => true,
        'abono_id'           => intval($filas[0]['abono_id']),
        'folio'              => $filas[0]['folio'],
        'cliente'            => $grupo['ancla']['cliente'],
        'cajero'             => (string)$su->fetchColumn(),
        'fecha'              => date('d/m/Y H:i', strtotime((string)$filas[0]['created_at'])),
        'metodo'             => $filas[0]['metodo_pago'],
        'total'              => round(array_sum(array_map(fn($f) => floatval($f['monto']), $filas)), 2),
        'comision'           => round(array_sum(array_map(fn($f) => floatval($f['comision_terminal']), $filas)), 2),
        'detalle'            => $detalle,
        'retiro_efectivo'    => round($retiroEf, 2),
        'retiro_no_efectivo' => round($retiroNoEf, 2),
        'cancelable'         => $motivoNo === null,
        'motivo_no'          => $motivoNo,
        'segundos_restantes' => max(0, ABONO_CANCEL_SEGUNDOS - abonoCancelSegundos($filas)),
        'caja_abierta'       => (bool)$cajaAbiertaId,
    ];
}

/** Pagos registrados en la sucursal en las ultimas 24 horas (uno por pago, del mas reciente al mas antiguo). */
function abonoCancelRecientes(PDO $pdo, int $sucursalId): array {
    $st = $pdo->prepare("
        SELECT a.abono_id, a.folio, DATE_FORMAT(a.created_at, '%Y%m') AS periodo, a.monto, a.comision_terminal, a.metodo_pago,
               a.created_at, a.cancelado_en, a.motivo_cancelacion,
               cl.nombre_completo AS cliente, u.nombre_completo AS cajero, uc.nombre_completo AS cancelado_por_nombre,
               TIMESTAMPDIFF(SECOND, a.created_at, NOW()) AS segundos
        FROM abonos a
        JOIN creditos cr  ON cr.credito_id = a.credito_id
        JOIN clientes cl  ON cl.cliente_id = cr.cliente_id
        JOIN usuarios u   ON u.usuario_id  = a.usuario_id
        LEFT JOIN usuarios uc ON uc.usuario_id = a.cancelado_por
        WHERE a.sucursal_id = ? AND a.created_at > (NOW() - INTERVAL " . (ABONO_CANCEL_HORAS + 1) . " HOUR)
        ORDER BY a.abono_id ASC
    ");
    $st->execute([$sucursalId]);
    $pagos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $clave = ($r['folio'] !== null && $r['folio'] !== '') ? $r['folio'] . '|' . $r['periodo'] : '#' . $r['abono_id'];
        if (!isset($pagos[$clave])) {
            $pagos[$clave] = [
                'abono_id'             => intval($r['abono_id']),
                'folio'                => $r['folio'],
                'periodo'              => $r['periodo'],
                'cliente'              => $r['cliente'],
                'cajero'               => $r['cajero'],
                'metodo'               => $r['metodo_pago'],
                'total'                => 0.0,
                'comision'             => 0.0,
                'creditos'             => 0,
                'fecha'                => date('d/m/Y H:i', strtotime((string)$r['created_at'])),
                'segundos'             => intval($r['segundos']),
                'cancelado'            => false,
                'cancelado_en'         => null,
                'cancelado_por_nombre' => null,
                'motivo_cancelacion'   => null,
            ];
        }
        $p = &$pagos[$clave];
        $p['total']    = round($p['total'] + floatval($r['monto']), 2);
        $p['comision'] = round($p['comision'] + floatval($r['comision_terminal']), 2);
        if (floatval($r['monto']) > 0) $p['creditos']++;
        $p['segundos'] = max($p['segundos'], intval($r['segundos']));
        if ($r['cancelado_en'] !== null) {
            $p['cancelado']            = true;
            $p['cancelado_en']         = date('d/m/Y H:i', strtotime((string)$r['cancelado_en']));
            $p['cancelado_por_nombre'] = $r['cancelado_por_nombre'];
            $p['motivo_cancelacion']   = $r['motivo_cancelacion'];
        }
        unset($p);
    }
    $out = [];
    foreach ($pagos as $p) {
        if ($p['segundos'] >= ABONO_CANCEL_SEGUNDOS) continue;   // ya fuera de las 24 horas
        $p['segundos_restantes'] = ABONO_CANCEL_SEGUNDOS - $p['segundos'];
        $p['cancelable']         = !$p['cancelado'];
        unset($p['segundos']);
        $out[] = $p;
    }
    usort($out, fn($a, $b) => $b['abono_id'] <=> $a['abono_id']);
    return $out;
}

/**
 * Cancela el pago completo al que pertenece $abonoId. Lanza Exception con un mensaje pensado para el cajero
 * cuando una regla no se cumple; un PDOException (error tecnico) lo traduce quien la llama.
 */
function cancelarPagoCredito(PDO $pdo, int $abonoId, string $motivo, int $usuarioId, int $sucursalId, $cajaAbiertaId): array {
    if (!abonosCancelacionDisponible($pdo)) throw new Exception('La cancelación de pagos todavía no está activada en este sistema. Avisa al administrador.');
    if ($sucursalId <= 0) throw new Exception('Selecciona una sucursal específica para cancelar un pago.');
    if ($abonoId <= 0) throw new Exception('Pago no válido.');
    if ($motivo === '') throw new Exception('Escribe el motivo de la cancelación.');
    if (mb_strlen($motivo) > 200) throw new Exception('El motivo no puede pasar de 200 caracteres.');
    if (textoConEmoji($motivo)) throw new Exception('El motivo no puede llevar emojis.');
    if (!$cajaAbiertaId) throw new Exception('No hay caja abierta en esta sucursal. Abre la caja antes de cancelar un pago.');

    // Lectura sin candado para saber de que cliente es y que filas forman el pago. Un pago se guarda completo
    // en una sola transaccion, asi que el grupo que se lee aqui ya esta entero.
    $grupo = abonoCancelGrupo($pdo, $abonoId);
    if (!$grupo) throw new Exception('Pago no encontrado.');
    $clienteId = intval($grupo['ancla']['cliente_id']);

    $pdo->beginTransaction();
    try {
        // Orden de candados: caja -> creditos del cliente -> filas del pago. Los creditos van antes que los
        // abonos (igual que registrar_abono, que bloquea los creditos del cliente y despues inserta abonos)
        // para que un pago y una cancelacion simultaneos del mismo cliente se atiendan uno tras otro.
        // [FIX-CANCELAR-ABONO-CANDADOS] La caja lleva candado COMPARTIDO, no exclusivo: basta para que el corte de caja
        // espere, y no choca con el que toma por su cuenta cada pago o venta al guardar su caja_id (llave foranea). Con
        // el exclusivo, un pago del mismo cliente en esa misma caja y en el mismo instante terminaba en abrazo mortal
        // (error 1213) y la cancelacion se rechazaba con "Intenta de nuevo".
        $sCaja = $pdo->prepare("SELECT caja_id FROM cajas WHERE caja_id = ? AND usuario_id = ? AND sucursal_id = ? AND estado = 'Abierta' LOCK IN SHARE MODE");
        $sCaja->execute([intval($cajaAbiertaId), $usuarioId, $sucursalId]);
        if (!$sCaja->fetchColumn()) throw new Exception('Tu caja ya no está abierta. Abre la caja antes de cancelar un pago.');

        $sCred = $pdo->prepare("SELECT credito_id, cliente_id, venta_id, saldo_pendiente, estado, fecha_limite, mora_acumulada FROM creditos WHERE cliente_id = ? ORDER BY created_at ASC FOR UPDATE");
        $sCred->execute([$clienteId]);
        $creditos = [];
        foreach ($sCred->fetchAll(PDO::FETCH_ASSOC) as $c) $creditos[intval($c['credito_id'])] = $c;

        $filas = abonoCancelFilas($pdo, $grupo['ids'], true);
        if (count($filas) !== count($grupo['ids'])) throw new Exception('Pago no encontrado.');
        $motivoNo = abonoCancelMotivoNo($filas, $sucursalId);
        if ($motivoNo !== null) throw new Exception($motivoNo);

        $etiquetas = abonoCancelEtiquetas($pdo, array_map(fn($f) => intval($f['credito_id']), $filas));
        foreach ($filas as $f) {
            $cid = intval($f['credito_id']);
            if (!isset($creditos[$cid])) {
                throw new Exception('Este pago no se puede cancelar de forma automática (su folio está repetido). Avisa al administrador.');
            }
            if (!in_array($creditos[$cid]['estado'], ['Activo', 'Vencido', 'Liquidado'], true)) {
                throw new Exception('El crédito de este pago tiene un estado que no permite cancelarlo.');
            }
            if (round(floatval($f['monto']), 2) <= 0) continue; // renglon de $0: no hay nada que regresarle a ese credito
            if (abonoCancelDevolucionPosterior($pdo, $creditos[$cid]['venta_id'], (string)$f['created_at'])) {
                throw new Exception('Después de este pago se registró una devolución de esa venta (' . ($etiquetas[$cid] ?? ('Crédito #' . $cid)) . '). Cancela primero la devolución.');
            }
        }

        // 1) Regresar a cada credito lo que este pago le habia abonado.
        $idsPago   = array_map(fn($f) => intval($f['abono_id']), $filas);
        $updCred   = $pdo->prepare("UPDATE creditos SET saldo_pendiente = ?, estado = ?, mora_acumulada = ? WHERE credito_id = ?");
        $devuelto  = 0.0;
        $tocados   = [];
        foreach ($filas as $f) {
            $cid   = intval($f['credito_id']);
            $c     = $creditos[$cid];
            $monto = round(floatval($f['monto']), 2);
            if ($monto <= 0) continue;
            $nuevoSaldo  = round(floatval($c['saldo_pendiente']) + $monto, 2);
            $nuevoEstado = abonoCancelEstadoRestaurado($pdo, $c);
            $moraVisible = round(floatval($c['mora_acumulada']), 2);
            if ($moraVisible <= 0.004) $moraVisible = abonoCancelMoraVisible($pdo, $c, $idsPago);
            // [FIX-CANCELAR-ABONO-MORA-PERDONADA] La mora que ya se le habia perdonado no se le vuelve a cobrar.
            foreach (abonoCancelMoraPorPerdonar($pdo, $cid) as $p) {
                $ded = min($p['falta'], $nuevoSaldo);
                if ($ded <= 0) break;
                $pdo->prepare("UPDATE mora_cancelaciones SET monto = monto + ? WHERE cancelacion_id = ?")->execute([$ded, $p['id']]);
                $nuevoSaldo = round($nuevoSaldo - $ded, 2);
            }
            if ($nuevoSaldo <= 0.001) { $nuevoEstado = 'Liquidado'; $moraVisible = 0.0; }
            $updCred->execute([$nuevoSaldo, $nuevoEstado, $moraVisible, $cid]);
            // Si el mismo credito apareciera en dos filas del pago, la segunda parte del saldo ya actualizado.
            $creditos[$cid]['saldo_pendiente'] = $nuevoSaldo;
            $creditos[$cid]['estado']          = $nuevoEstado;
            $creditos[$cid]['mora_acumulada']  = $moraVisible;
            $devuelto = round($devuelto + $monto, 2);
            $tocados[$cid] = true;
        }
        if ($devuelto <= 0) throw new Exception('Este pago no tiene monto que cancelar.');

        // 2) Marcar el pago como cancelado (no se borra).
        $marcas = implode(',', array_fill(0, count($idsPago), '?'));
        $updAb  = $pdo->prepare("UPDATE abonos SET cancelado_en = NOW(), cancelado_por = ?, motivo_cancelacion = ? WHERE cancelado_en IS NULL AND abono_id IN ($marcas)");
        $updAb->execute(array_merge([$usuarioId, $motivo], $idsPago));
        if ($updAb->rowCount() !== count($idsPago)) throw new Exception('Este pago ya fue cancelado.');

        // 3) Retiro(s) en la caja de quien cancela: deshacen el Ingreso que registro el pago.
        $folio    = $filas[0]['folio'];
        $notaBase = ABONO_CANCEL_PREFIJO . ' — ' . $grupo['ancla']['cliente']
                  . (($folio !== null && $folio !== '') ? ' · folio ' . $folio : '') . ': ' . $motivo;
        $insMov   = $pdo->prepare("INSERT INTO movimientos_caja (caja_id, usuario_id, sucursal_id, tipo, monto, nota) VALUES (?,?,?,'Retiro',?,?)");
        $retiroEf = 0.0; $retiroNoEf = 0.0;
        foreach (abonoCancelMovimientos($filas) as $m) {
            $insMov->execute([intval($cajaAbiertaId), $usuarioId, $sucursalId, $m['monto'], $notaBase . ' [' . $m['sufijo'] . ']']);
            if (abonoCancelEsNoEfectivo($m['sufijo'])) $retiroNoEf += $m['monto']; else $retiroEf += $m['monto'];
        }

        $pdo->commit();
        return [
            'ok'                 => true,
            'folio'              => $folio,
            'cliente'            => $grupo['ancla']['cliente'],
            'devuelto'           => $devuelto,
            'creditos'           => count($tocados),
            'retiro_efectivo'    => round($retiroEf, 2),
            'retiro_no_efectivo' => round($retiroNoEf, 2),
        ];
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Quita del motivo los caracteres que no se ven (espacios especiales, de ancho cero...): si solo habia de esos, queda vacio. */
function abonoCancelLimpiarMotivo(string $motivo): string {
    if (!mb_check_encoding($motivo, 'UTF-8')) return '';
    $motivo = preg_replace('/[\p{Z}\x{2800}\x{3164}\x{115F}\x{1160}\x{FFA0}]/u', ' ', $motivo);
    return trim(preg_replace('/[^\P{C}\r\n\t]/u', '', $motivo));
}

/**
 * Atiende las 3 peticiones AJAX de la cancelacion y termina la peticion si era una de ellas. Cada pantalla la
 * llama con SU sucursal y SU caja abierta, junto a sus demas bloques AJAX (antes del redirect por falta de caja,
 * para responder siempre JSON).
 *   GET  ?pagos_recientes=1          -> pagos de las ultimas 24 horas de la sucursal
 *   GET  ?info_cancelar_abono=<id>   -> resumen del pago para la ventana de confirmacion
 *   POST action=cancelar_abono       -> cancela (abono_id, motivo, _token)
 */
function manejarCancelacionAbonos(PDO $pdo, int $sucursalId, $cajaAbiertaId, string $etiquetaLog = 'creditos'): void {
    $esPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && is_scalar($_POST['action'] ?? null) && (string)$_POST['action'] === 'cancelar_abono';
    $esRecientes = isset($_GET['pagos_recientes']);
    $esInfo      = isset($_GET['info_cancelar_abono']);
    if (!$esPost && !$esRecientes && !$esInfo) return;

    header('Content-Type: application/json');
    // [FIX-CANCELAR-ABONO-CAJA-SUCURSAL] El retiro va a la caja que el usuario tiene abierta EN ESTA sucursal. Las pantallas de
    // cajero buscan la caja solo por usuario: si la tenia abierta en otra, el retiro caia alla y descuadraba ese corte.
    if ($sucursalId > 0) {
        $sc = $pdo->prepare("SELECT caja_id FROM cajas WHERE usuario_id = ? AND sucursal_id = ? AND estado = 'Abierta' LIMIT 1");
        $sc->execute([intval($_SESSION['usuario_id']), $sucursalId]);
        $cajaAbiertaId = $sc->fetchColumn() ?: null;
    }
    $noActiva = 'La cancelación de pagos todavía no está activada en este sistema. Avisa al administrador.';
    try {
        if ($esPost) {
            if (!verificarCSRF($_POST['_token'] ?? '')) {
                echo json_encode(['ok' => false, 'error' => 'Token de seguridad inválido. Recarga la página e intenta de nuevo.']);
                exit();
            }
            $abonoId = (is_scalar($_POST['abono_id'] ?? null) && ctype_digit((string)$_POST['abono_id'])) ? intval($_POST['abono_id']) : 0;
            $motivo  = is_scalar($_POST['motivo'] ?? null) ? abonoCancelLimpiarMotivo((string)$_POST['motivo']) : '';
            // Si MySQL detecta un choque de candados con otra operacion (1213) o una espera demasiado larga (1205), ya
            // deshizo completo este intento: se repite solo, hasta 3 veces, sin molestar al cajero.
            for ($intento = 1; ; $intento++) {
                try {
                    $resultado = cancelarPagoCredito($pdo, $abonoId, $motivo, intval($_SESSION['usuario_id']), $sucursalId, $cajaAbiertaId);
                    break;
                } catch (\PDOException $e) {
                    if ($intento >= 3 || !in_array(intval($e->errorInfo[1] ?? 0), [1205, 1213], true)) throw $e;
                    usleep(60000 * $intento);
                }
            }
            echo json_encode($resultado);
            exit();
        }
        if (!abonosCancelacionDisponible($pdo)) {
            echo json_encode($esRecientes ? ['ok' => false, 'error' => $noActiva, 'pagos' => []] : ['ok' => false, 'error' => $noActiva]);
            exit();
        }
        if ($esRecientes) {
            echo json_encode(['ok' => true, 'pagos' => $sucursalId > 0 ? abonoCancelRecientes($pdo, $sucursalId) : []]);
            exit();
        }
        $rawId   = $_GET['info_cancelar_abono'] ?? null;
        $abonoId = (is_scalar($rawId) && ctype_digit((string)$rawId)) ? intval($rawId) : 0;
        if ($abonoId <= 0) { echo json_encode(['ok' => false, 'error' => 'Pago no válido.']); exit(); }
        echo json_encode(abonoCancelInfo($pdo, $abonoId, $sucursalId, $cajaAbiertaId));
    } catch (\PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[Ferreteria/' . $etiquetaLog . '] Error PDO cancelar abono: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'No se pudo completar la operación. Intenta de nuevo.']);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof \Exception && !($e instanceof \PDOException) && get_class($e) === 'Exception') {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        } else {
            error_log('[Ferreteria/' . $etiquetaLog . '] Error cancelar abono: ' . $e->getMessage());
            echo json_encode(['ok' => false, 'error' => 'No se pudo completar la operación. Intenta de nuevo.']);
        }
    }
    exit();
}
