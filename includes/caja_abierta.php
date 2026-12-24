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
