<?php
// [FIX-CORTE-SIMULTANEO] Dos equipos con la misma cuenta: si uno hacia el corte y el otro cobraba en ese mismo instante,
// el cobro quedaba en la caja pero el corte ya habia sumado sin el (el esperado salia mal y nadie lo notaba).
// Ahora el corte aparta la caja antes de sumar, y todo lo que mueve dinero confirma, dentro de su transaccion, que la
// caja siga abierta: o entra completo en el corte, o se rechaza porque la caja ya se cerro.

const CAJA_YA_CERRADA = 'La caja se cerró en este momento. Abre la caja e intenta de nuevo.';

// Dentro de una transaccion. No estorba a otras ventas o pagos de la misma caja: solo espera (o hace esperar) al corte.
function cajaSigueAbierta(PDO $pdo, $cajaId): bool {
    $s = $pdo->prepare("SELECT caja_id FROM cajas WHERE caja_id = ? AND estado = 'Abierta' LOCK IN SHARE MODE");
    $s->execute([intval($cajaId)]);
    return (bool)$s->fetchColumn();
}

// Para el corte: aparta la caja hasta que termine de cerrarse.
function apartarCajaParaCorte(PDO $pdo, $cajaId): void {
    $pdo->beginTransaction();
    $pdo->prepare("SELECT caja_id FROM cajas WHERE caja_id = ? FOR UPDATE")->execute([intval($cajaId)]);
}

// [FIX-CORTE-DEVOLUCION-OTRA-CAJA] Una devolucion de una venta en EFECTIVO baja el total de la venta, y con eso baja el esperado de
// la caja que VENDIO. Es correcto si el dinero salio de esa misma caja; pero si la hizo otro cajero, el dinero salio de la otra
// (que ya tiene su Retiro) y se descontaba dos veces. Al cancelar pasaba al reves: el total vuelve a subir en la caja que vendio
// aunque el cliente le haya regresado el dinero a otra (que ya tiene su Ingreso) y se sumaba dos veces.
// Regresa [lo que hay que sumar, lo que hay que restar] al efectivo esperado de esa caja.
function ajusteDevolucionesOtraCaja(PDO $pdo, $cajaId): array {
    $s = $pdo->prepare("
        SELECT d.devolucion_id, d.cancelada_en,
               SUM(CASE WHEN m.tipo = 'Retiro' THEN m.monto ELSE 0 END)                                AS retiros,
               SUM(CASE WHEN m.tipo = 'Retiro'  AND m.caja_id <> v.caja_id THEN m.monto ELSE 0 END)    AS pagado_en_otra,
               SUM(CASE WHEN m.tipo = 'Ingreso' AND m.caja_id <> v.caja_id THEN m.monto ELSE 0 END)    AS cobrado_en_otra
        FROM ventas v
        JOIN devoluciones d     ON d.venta_id = v.venta_id
        JOIN movimientos_caja m ON m.devolucion_id = d.devolucion_id
        WHERE v.caja_id = ? AND v.metodo_pago = 'Efectivo'
        GROUP BY d.devolucion_id, d.cancelada_en
    ");
    $s->execute([intval($cajaId)]);
    $sumar = 0.0; $restar = 0.0;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if ($d['cancelada_en'] === null)            $sumar  += floatval($d['pagado_en_otra']);   // sigue vigente y la pago otra caja
        elseif (floatval($d['retiros']) <= 0.001)   $restar += floatval($d['cobrado_en_otra']);  // la pago esta caja, pero al cancelar el dinero entro a otra
    }
    return [round($sumar, 2), round($restar, 2)];
}
