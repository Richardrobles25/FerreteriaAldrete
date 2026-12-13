-- [FEATURE-CANCELAR-ABONO] Cancelar un pago de credito (abono) dentro de las primeras 24 horas.
-- El pago NO se borra: se marca como cancelado (cuando, quien y por que) y deja de contar en lo abonado.
-- Las 3 columnas aceptan vacio: los pagos que ya existen quedan como "no cancelados" sin tocar ningun dato.
-- Correr UNA sola vez, ANTES de subir el codigo (git pull). Si se corre dos veces, la segunda marca
-- "Duplicate column name" y no cambia nada.

ALTER TABLE abonos
    ADD COLUMN cancelado_en       DATETIME     NULL,
    ADD COLUMN cancelado_por      INT UNSIGNED NULL,
    ADD COLUMN motivo_cancelacion VARCHAR(255) NULL;

-- Para comprobar que quedo (deben salir 3 renglones):
-- SHOW COLUMNS FROM abonos LIKE '%cancel%';
