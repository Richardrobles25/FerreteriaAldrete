    -- ============================================
    -- BASE DE DATOS: FERRETERIA
    -- Motor: MySQL (Railway)
    -- ============================================

    -- 1. SUCURSALES
    CREATE TABLE sucursales (
        sucursal_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL,
        rfc VARCHAR(20),
        direccion VARCHAR(255),
        telefono VARCHAR(20),
        datos_ticket TEXT,
        ticket_logo      VARCHAR(255) NULL,
        ticket_font_size TINYINT      NOT NULL DEFAULT 12,
        ticket_ancho_mm  TINYINT      NOT NULL DEFAULT 58,
        ticket_pie       VARCHAR(500) NULL,
        logo_url VARCHAR(255) NULL DEFAULT NULL,
        activo boolean DEFAULT true,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        banco              VARCHAR(100)  NULL DEFAULT NULL,
        titular_cuenta     VARCHAR(150)  NULL DEFAULT NULL,
        numero_cuenta      VARCHAR(30)   NULL DEFAULT NULL,
        clabe_interbancaria CHAR(18)     NULL DEFAULT NULL,
        alias_tarjeta      VARCHAR(60)   NULL DEFAULT NULL,
        -- [FEATURE-DATOS-FACTURACION 2026-09-21] datos bancarios separados para facturacion
        -- (cuenta distinta a la de cobro normal) -- ver migracion_datos_facturacion.sql
        banco_fact              VARCHAR(100) NULL DEFAULT NULL,
        titular_cuenta_fact     VARCHAR(150) NULL DEFAULT NULL,
        numero_cuenta_fact      VARCHAR(30)  NULL DEFAULT NULL,
        clabe_interbancaria_fact CHAR(18)    NULL DEFAULT NULL,
        alias_tarjeta_fact      VARCHAR(60)  NULL DEFAULT NULL,
        comision_terminal_pct DECIMAL(5,2) DEFAULT 0
    );

    -- 2. USUARIOS
    CREATE TABLE usuarios (
        usuario_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        sucursal_id INT UNSIGNED NOT NULL,
        nombre_completo VARCHAR(100) NOT NULL,
        telefono varchar(20),
        domicilio varchar(150),
        nombre_usuario varchar(25) not null unique,
        contrasena VARCHAR(255) NOT NULL,
        rol ENUM('Administrador', 'Inventario', 'Cajero', 'Inventario/Cajero') NOT NULL,
        activo boolean DEFAULT true,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id)
    );

    -- 3. CATEGORIAS Productos
    CREATE TABLE categorias (
    categoria_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(100) NOT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_nombre (nombre)
);

    -- 4. PROVEEDORES
    CREATE TABLE proveedores (
        proveedor_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL,
        telefono VARCHAR(20),
        correo VARCHAR(100),
        direccion VARCHAR(255),
        activo BOOLEAN DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    );

    -- Tabla intermedia proveedor - categorias
    CREATE TABLE proveedor_categorias (
        proveedor_categoria_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        proveedor_id INT UNSIGNED NOT NULL,
        categoria_id INT UNSIGNED NOT NULL,
        FOREIGN KEY (proveedor_id) REFERENCES proveedores(proveedor_id),
        FOREIGN KEY (categoria_id) REFERENCES categorias(categoria_id)
    );

    -- 5. PRODUCTOS
    CREATE TABLE productos (
        producto_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        categoria_id INT UNSIGNED,
        codigo VARCHAR(50) NOT NULL, UNIQUE (sucursal_id, codigo),
        nombre_producto VARCHAR(150) NOT NULL,
        descripcion TEXT,
        precio_compra DECIMAL(10,2) NOT NULL DEFAULT 0,
        precio_venta DECIMAL(10,2) NOT NULL DEFAULT 0,
        precio_mayoreo DECIMAL(10,2) DEFAULT 0, 
        tipo_venta ENUM('Unidad', 'Suelto') DEFAULT 'Unidad',
        unidad_medida VARCHAR(30) NULL DEFAULT NULL,
        activo boolean DEFAULT true,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id),
        FOREIGN KEY (categoria_id) REFERENCES categorias(categoria_id)
    );

    -- 6. PRODUCTO_PROVEEDOR
    CREATE TABLE producto_proveedor (
        producto_proveedor_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        producto_id INT UNSIGNED NOT NULL,
        proveedor_id INT UNSIGNED NOT NULL,
        codigo_proveedor VARCHAR(50),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id),
        FOREIGN KEY (proveedor_id) REFERENCES proveedores(proveedor_id)
    );

    -- 7. PAQUETES
    CREATE TABLE paquetes (
        paquete_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        sucursal_id INT UNSIGNED NOT NULL,
        codigo VARCHAR(50) NOT NULL DEFAULT '',
        nombre VARCHAR(150) NOT NULL,
        descripcion TEXT,
        precio_paquete DECIMAL(10,2) NOT NULL DEFAULT 0,
        activo boolean DEFAULT true,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id)
    );

    -- Quitar sucursal_id de paquetes (ahora son globales)
    ALTER TABLE paquetes DROP FOREIGN KEY paquetes_ibfk_1;
    ALTER TABLE paquetes DROP COLUMN sucursal_id;

    -- Agregar código único al paquete
    ALTER TABLE paquetes ADD COLUMN codigo VARCHAR(50) NOT NULL DEFAULT '' AFTER paquete_id;
    ALTER TABLE paquetes ADD UNIQUE KEY uk_paquete_codigo (codigo);

    -- 8. PAQUETE_PRODUCTOS
    CREATE TABLE paquete_productos (
        paquete_productos_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        paquete_id INT UNSIGNED NOT NULL,
        producto_id INT UNSIGNED NOT NULL,
        cantidad DECIMAL(10,3) NOT NULL DEFAULT 1,
        FOREIGN KEY (paquete_id) REFERENCES paquetes(paquete_id),
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id)
    );

    -- 9. CLIENTES
    CREATE TABLE clientes (
        cliente_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nombre_completo VARCHAR(100) NOT NULL,
        telefono VARCHAR(20),
        direccion VARCHAR(255),
        correo VARCHAR(100),
        descuento_fijo DECIMAL(5,2) DEFAULT 0,
        notas varchar(255),
        activo boolean DEFAULT true,
        credito_autorizado boolean default false,
        -- [FEATURE-IMPORTAR-CLIENTES 2026-09-22] Si es 0, este cliente nunca acumula mora en
        -- ninguno de sus creditos, sin importar cuanto se atrase -- independiente del boton
        -- "Cancelar mora" (que solo cancela la ya acumulada de un credito puntual). Los
        -- clientes importados desde el sistema anterior nacen en 0 (no se les cobra recargo
        -- retroactivo por una deuda heredada); un cliente nuevo capturado a mano nace en 1.
        cobrar_mora boolean NOT NULL DEFAULT true,
        limite_credito DECIMAL(10,2) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    );

    -- 10. CAJAS
    CREATE TABLE cajas (
        caja_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        sucursal_id INT UNSIGNED NOT NULL,
        usuario_id INT UNSIGNED NOT NULL,
        monto_apertura DECIMAL(10,2) NOT NULL DEFAULT 0,
        monto_cierre DECIMAL(10,2) DEFAULT NULL,
        monto_esperado DECIMAL(10,2) DEFAULT NULL,
        diferencia DECIMAL(10,2) DEFAULT NULL,
        observaciones TEXT,
        estado ENUM('Abierta', 'Cerrada') DEFAULT 'Abierta',
        abierta_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        cerrada_en TIMESTAMP NULL,
        numero_turno INT UNSIGNED DEFAULT 1,
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id),
        FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id)
    );

    -- 11. VENTAS
    CREATE TABLE ventas (
        venta_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        folio VARCHAR(20) DEFAULT NULL,
        caja_id INT UNSIGNED NOT NULL,
        cliente_id INT UNSIGNED,
        usuario_id INT UNSIGNED NOT NULL,
        subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
        descuento DECIMAL(10,2) DEFAULT 0,
        comision_terminal DECIMAL(10,2) DEFAULT 0,
        total DECIMAL(10,2) NOT NULL DEFAULT 0,
        metodo_pago ENUM('Efectivo', 'Terminal', 'Credito', 'Mixto', 'Transferencia') NOT NULL,
        referencia_transferencia VARCHAR(100) NULL DEFAULT NULL,
        folio_terminal VARCHAR(100) NULL DEFAULT NULL,
        monto_efectivo DECIMAL(10,2) DEFAULT 0,
        monto_terminal DECIMAL(10,2) DEFAULT 0,
        mixto_recibido DECIMAL(10,2) NULL DEFAULT NULL,
        cambio DECIMAL(10,2) DEFAULT 0,
        estado ENUM('Pendiente','Completada','Cancelada','Devuelto','Modificado') NOT NULL DEFAULT 'Pendiente',
        notas TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_folio (folio),
        INDEX idx_ventas_mes (created_at),
        FOREIGN KEY (caja_id) REFERENCES cajas(caja_id),
        FOREIGN KEY (cliente_id) REFERENCES clientes(cliente_id),
        FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id)
    );

    -- 12. VENTA_PRODUCTOS
    CREATE TABLE venta_productos (
        venta_productos_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        venta_id INT UNSIGNED NOT NULL,
        producto_id INT UNSIGNED NOT NULL,
        paquete_id INT NULL DEFAULT NULL,
        cantidad DECIMAL(10,3) NOT NULL,
        precio_unitario DECIMAL(10,2) NOT NULL,
        precio_final DECIMAL(10,2) NULL DEFAULT NULL,
        precio_final DECIMAL(10,2) NULL DEFAULT NULL,
        descuento DECIMAL(10,2) DEFAULT 0,
        subtotal DECIMAL(10,2) NOT NULL,
        nota_ajuste VARCHAR(255) NULL DEFAULT NULL,
        FOREIGN KEY (venta_id) REFERENCES ventas(venta_id),
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id)
    );

    -- 13. CREDITOS
    -- [FEATURE-IMPORTAR-CLIENTES 2026-09-22] venta_id ahora acepta NULL: un credito importado
    -- desde el sistema anterior (saldo heredado del cliente) no tiene una venta real detras --
    -- crear una venta falsa solo para satisfacer la FK contaminaria los reportes de
    -- Ventas/Corte de Caja con dinero que nunca fue una venta nueva en este sistema.
    CREATE TABLE creditos (
        credito_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        cliente_id INT UNSIGNED NOT NULL,
        venta_id INT UNSIGNED NULL,
        monto_total DECIMAL(10,2) NOT NULL,
        saldo_pendiente DECIMAL(10,2) NOT NULL,
        estado ENUM('Activo', 'Liquidado', 'Vencido') DEFAULT 'Activo',
        fecha_limite DATE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (cliente_id) REFERENCES clientes(cliente_id),
        FOREIGN KEY (venta_id) REFERENCES ventas(venta_id)
    );

    -- 14. ABONOS
    -- [FEATURE-TICKET-ABONO 2026-09-11] folio/caja_id/sucursal_id/monto_efectivo/
    -- monto_terminal/referencia_transferencia/saldo_despues: soportan el comprobante impreso
    -- de un pago. Un solo pago puede tocar varios creditos por FIFO -- todas las filas que ese
    -- pago genere comparten el mismo folio, para reconstruir el comprobante completo.
    CREATE TABLE abonos (
        abono_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        folio VARCHAR(20) DEFAULT NULL,
        credito_id INT UNSIGNED NOT NULL,
        caja_id INT UNSIGNED DEFAULT NULL,
        sucursal_id INT UNSIGNED DEFAULT NULL,
        usuario_id INT UNSIGNED NOT NULL,
        monto DECIMAL(10,2) NOT NULL,
        saldo_despues DECIMAL(10,2) DEFAULT NULL,
        comision_terminal DECIMAL(10,2) DEFAULT 0,
        metodo_pago ENUM('Efectivo','Terminal','Credito','Mixto','Transferencia') NOT NULL,
        monto_efectivo DECIMAL(10,2) DEFAULT 0.00,
        monto_terminal DECIMAL(10,2) DEFAULT 0.00,
        referencia_transferencia VARCHAR(100) DEFAULT NULL,
        monto_recibido DECIMAL(10,2) DEFAULT NULL,
        folio_terminal VARCHAR(100) DEFAULT NULL,
        notas TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        -- [FEATURE-CANCELAR-ABONO] Un pago se puede cancelar dentro de sus primeras 24 horas. No se borra:
        -- se marca aqui (cuando, quien y por que) y deja de contar en lo abonado. Ver
        -- includes/abonos_cancelacion.php y migracion_cancelar_abonos.sql.
        cancelado_en DATETIME NULL,
        cancelado_por INT UNSIGNED NULL,
        motivo_cancelacion VARCHAR(255) NULL,
        KEY idx_abonos_folio (folio),
        KEY idx_abonos_caja (caja_id),
        FOREIGN KEY (credito_id) REFERENCES creditos(credito_id),
        FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id),
        FOREIGN KEY (caja_id) REFERENCES cajas(caja_id),
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id)
    );

    -- 15. MOVIMIENTOS_INVENTARIO
    -- [FIX-DEVOLUCION-LINEA-DUPLICADA 2026-09-19] venta_productos_id: identifica a que renglon
    -- especifico de venta_productos apunto una devolucion, para distinguir dos lineas sueltas
    -- del mismo producto en una misma venta (p.ej. una "sana" y otra con ajuste por daño). NULL
    -- en movimientos anteriores a este fix -- ver obtenerTotalesDevueltos() en devoluciones.php.
    CREATE TABLE movimientos_inventario (
        movimientos_inventario_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        producto_id   INT UNSIGNED NOT NULL,
        usuario_id    INT UNSIGNED NOT NULL,
        sucursal_id   INT UNSIGNED NULL DEFAULT NULL,
        tipo ENUM('Entrada', 'Salida', 'Ajuste', 'Transferencia') NOT NULL,
        cantidad      DECIMAL(10,3) NOT NULL,
        stock_anterior DECIMAL(10,3) NOT NULL,
        stock_nuevo   DECIMAL(10,3) NOT NULL,
        paquete_id INT NULL,
        venta_productos_id INT UNSIGNED NULL DEFAULT NULL,
        motivo        VARCHAR(255),
        proveedor_id  INT NULL DEFAULT NULL,
        created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        devolucion_id INT UNSIGNED NULL DEFAULT NULL,
        KEY idx_mi_sucursal (sucursal_id),
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id),
        FOREIGN KEY (usuario_id)  REFERENCES usuarios(usuario_id),
        CONSTRAINT chk_movimientos_inv_cantidad CHECK (cantidad > 0)
    );

    -- 16. TRANSFERENCIAS
    CREATE TABLE transferencias (
        transferencias_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        producto_id INT UNSIGNED NOT NULL,
        sucursal_origen_id INT UNSIGNED NOT NULL,
        sucursal_destino_id INT UNSIGNED NOT NULL,
        usuario_solicita_id INT UNSIGNED NOT NULL,
        usuario_aprueba_id INT UNSIGNED,
        cantidad DECIMAL(10,3) NOT NULL,
        estado ENUM('Pendiente','Aprobada','Modificada','En tránsito','Entregada','Rechazada') DEFAULT 'Pendiente',
        notas TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id),
        FOREIGN KEY (sucursal_origen_id) REFERENCES sucursales(sucursal_id),
        FOREIGN KEY (sucursal_destino_id) REFERENCES sucursales(sucursal_id),
        FOREIGN KEY (usuario_solicita_id) REFERENCES usuarios(usuario_id),
        FOREIGN KEY (usuario_aprueba_id) REFERENCES usuarios(usuario_id)
    );

    -- 17. COMPRAS_PROVEEDOR
    CREATE TABLE compras_proveedor (
        compras_proveedor_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        proveedor_id INT UNSIGNED NOT NULL,
        usuario_id INT UNSIGNED NOT NULL,
        sucursal_id INT UNSIGNED NOT NULL,
        total DECIMAL(10,2) NOT NULL DEFAULT 0,
        notas TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (proveedor_id) REFERENCES proveedores(proveedor_id),
        FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id),
        FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id)
    );

    -- 19. COMPRA_PRODUCTOS
    CREATE TABLE compra_productos (
        compra_producto_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        compra_id INT UNSIGNED NOT NULL,
        producto_id INT UNSIGNED NOT NULL,
        cantidad DECIMAL(10,3) NOT NULL,
        precio_unitario DECIMAL(10,2) NOT NULL,
        subtotal DECIMAL(10,2) NOT NULL,
        FOREIGN KEY (compra_id) REFERENCES compras_proveedor(compras_proveedor_id),
        FOREIGN KEY (producto_id) REFERENCES productos(producto_id)
    );

    CREATE TABLE devoluciones (
    devolucion_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    venta_id        INT UNSIGNED NOT NULL,
    usuario_id      INT UNSIGNED NOT NULL,
    procesada_en    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelada_en    DATETIME NULL DEFAULT NULL,
    cancelada_por   INT UNSIGNED NULL DEFAULT NULL,
    nota_cancelacion TEXT NULL DEFAULT NULL,
    total_devuelto DECIMAL(10,2) NOT NULL DEFAULT 0,
    subtotal_bruto_devuelto DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    subtotal_final_devuelto DECIMAL(10,2) NOT NULL DEFAULT 0,
    comision_devuelta       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    FOREIGN KEY (venta_id)   REFERENCES ventas(venta_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id)
);




    -- ============================================
    -- UNIDADES DE MEDIDA
    -- ============================================
    -- [CAMBIO-UNIDAD-GLOBAL 2026-09-09] Catalogo global (igual que categorias/proveedores/
    -- paquetes), no por sucursal -- confirmado con el usuario tras notar la inconsistencia:
    -- era la unica entidad de catalogo aislada por sucursal, obligando a elegir sucursal
    -- especifica al crear una unidad en vez de compartirla entre todas.

    CREATE TABLE unidades_medida (
    unidad_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre      VARCHAR(50) NOT NULL,
    UNIQUE KEY uq_nombre (nombre)
);

    -- ============================================
    -- DATOS INICIALES
    -- ============================================

CREATE TABLE promociones (
    promocion_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    producto_id        INT UNSIGNED NOT NULL,
    precio_promocional DECIMAL(10,2) NOT NULL,
    fecha_inicio       DATE NOT NULL,
    fecha_fin          DATE NOT NULL,
    descripcion        VARCHAR(255) NULL,
    activo             TINYINT(1) NOT NULL DEFAULT 1,
    usuario_id         INT UNSIGNED NOT NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (producto_id) REFERENCES productos(producto_id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id)  REFERENCES usuarios(usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE movimientos_caja (
  movimiento_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  caja_id       INT UNSIGNED NOT NULL,
  usuario_id    INT UNSIGNED NOT NULL,
  sucursal_id   INT UNSIGNED NOT NULL,
  tipo          ENUM('Retiro','Ingreso') NOT NULL,
  monto         DECIMAL(10,2) NOT NULL,
  nota          TEXT NOT NULL,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  devolucion_id INT UNSIGNED NULL DEFAULT NULL,
  KEY idx_caja (caja_id),
  KEY idx_suc  (sucursal_id),
  KEY idx_fecha (created_at),
  CONSTRAINT fk_movcaja_dev FOREIGN KEY (devolucion_id) REFERENCES devoluciones(devolucion_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE stock_sucursal (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id   INT UNSIGNED NOT NULL,
  sucursal_id   INT UNSIGNED NOT NULL,
  stock_actual  DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  stock_minimo  DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  stock_maximo  DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  activo        TINYINT(1)    NOT NULL DEFAULT 1,
  updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_prod_suc (producto_id, sucursal_id),
  KEY idx_sucursal (sucursal_id),
  KEY idx_producto (producto_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;



CREATE TABLE categorias_gastos (
    categoria_gasto_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre             VARCHAR(100) NOT NULL,
    activo             TINYINT(1)  NOT NULL DEFAULT 1,
    UNIQUE KEY uk_categorias_gastos_nombre (nombre)
);


INSERT INTO categorias_gastos (nombre) VALUES
('Vehiculos'),
('Mantenimiento'),
('Servicios basicos'),
('Herramientas y equipo'),
('Otros');

CREATE TABLE gastos (
    gasto_id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sucursal_id        INT UNSIGNED NOT NULL,
    usuario_id         INT UNSIGNED NOT NULL,
    categoria_gasto_id INT UNSIGNED NOT NULL,
    descripcion        VARCHAR(500) NOT NULL,
    monto              DECIMAL(10,2) NOT NULL,
    fecha              DATE NOT NULL,
    notas              TEXT NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sucursal_id)        REFERENCES sucursales(sucursal_id),
    FOREIGN KEY (usuario_id)         REFERENCES usuarios(usuario_id),
    FOREIGN KEY (categoria_gasto_id) REFERENCES categorias_gastos(categoria_gasto_id)
);

CREATE TABLE movimientos_mora (
    mora_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    credito_id  INT UNSIGNED NOT NULL,
    monto       DECIMAL(10,2) NOT NULL,
    saldo_base  DECIMAL(10,2) NOT NULL,
    porcentaje  DECIMAL(5,2)  NOT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (credito_id) REFERENCES creditos(credito_id)
);

ALTER TABLE sucursales ADD COLUMN porcentaje_mora DECIMAL(5,2) NOT NULL DEFAULT 0;
ALTER TABLE creditos   ADD COLUMN mora_acumulada  DECIMAL(10,2) NOT NULL DEFAULT 0;

-- Marca al Administrador "dueño" del sistema: solo esta cuenta puede desactivar a OTROS
-- Administradores (ver admin/usuarios.php). Se marca a mano, nunca desde el formulario de
-- alta/edición de usuarios.
ALTER TABLE usuarios ADD COLUMN es_principal BOOLEAN NOT NULL DEFAULT 0;
-- UPDATE usuarios SET es_principal = 1 WHERE usuario_id = <id del administrador dueño>;

-- Horario esperado personalizado por empleado (antes era un valor fijo del sistema para
-- todos: 9h entre semana, 6h sabado, 0h domingo, y una tarifa por hora = sueldo/51). Los
-- defaults (51 y 9) reproducen exactamente el comportamiento anterior, asi que un empleado
-- existente sin cambios no ve ninguna diferencia hasta que se le personalice.
-- horas_esperadas_semana: total semanal usado para la tarifa por hora (sueldo/horas_esperadas_semana)
--   y para saber cuando empieza a pagarse al 1.5x (una vez que las horas trabajadas reales de
--   la semana superan este total).
-- horas_por_dia: se usa SOLO como relleno automatico cuando se captura "Asistencia normal" sin
--   horario explicito en Asistencia -- no tiene que sumar horas_esperadas_semana/6, son
--   independientes a proposito (un empleado puede trabajar dias irregulares).
ALTER TABLE empleados ADD COLUMN horas_esperadas_semana DECIMAL(5,2) NOT NULL DEFAULT 51.00;
ALTER TABLE empleados ADD COLUMN horas_por_dia          DECIMAL(4,2) NOT NULL DEFAULT 9.00;

-- [FEATURE-SALDO-INICIAL-VACACIONES] Un empleado que ya trabajaba antes de usar el sistema
-- puede traer dias de vacaciones ya acumulados (o ya gastados) que el sistema nunca vio -- sin
-- esto, calcSaldoVacaciones() simula su linea de tiempo completa desde fecha_ingreso asumiendo
-- 0 dias tomados antes del sistema, dandole hasta 12 dias "de mas" a alguien que en la vida
-- real ya los uso. Si se captura, es el saldo real a la fecha capturada (saldo_vacaciones_ajuste
-- _fecha, normalmente "hoy" al darlo de alta) y la formula solo simula aniversarios/vacaciones
-- POSTERIORES a esa fecha. NULL = comportamiento de siempre (simular desde fecha_ingreso).
ALTER TABLE empleados ADD COLUMN saldo_vacaciones_ajuste       INT  NULL DEFAULT NULL;
ALTER TABLE empleados ADD COLUMN saldo_vacaciones_ajuste_fecha DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS empleados (
    empleado_id    INT AUTO_INCREMENT PRIMARY KEY,
    nombre         VARCHAR(100) NOT NULL,
    fecha_ingreso  DATE NOT NULL,
    sueldo_semanal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    activo         TINYINT(1) DEFAULT 1,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_empleados_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asistencia (
    asistencia_id       INT AUTO_INCREMENT PRIMARY KEY,
    empleado_id         INT NOT NULL,
    fecha               DATE NOT NULL,
    tipo                ENUM('Asistencia normal','Tardanza','Falta','Salida temprana','Tiempo fuera','Horas extra') NOT NULL,
    hora_entrada        TIME NULL,
    hora_salida         TIME NULL,
    horas_no_trabajadas DECIMAL(5,2) DEFAULT 0.00,
    horas_extra         DECIMAL(5,2) DEFAULT 0.00,
    razon               TEXT,
    resolucion          ENUM('Pendiente','Deducido','Compensado','Justificado','Pagado integro') DEFAULT 'Pendiente',
    notas               TEXT,
    created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empleado_id) REFERENCES empleados(empleado_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS asistencia_tiempos_fuera (
    tiempo_id     INT AUTO_INCREMENT PRIMARY KEY,
    asistencia_id INT NOT NULL,
    hora_salida   TIME NOT NULL,
    hora_regreso  TIME NOT NULL,
    FOREIGN KEY (asistencia_id) REFERENCES asistencia(asistencia_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vacaciones (
    vacacion_id  INT AUTO_INCREMENT PRIMARY KEY,
    empleado_id  INT NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin    DATE NOT NULL,
    dias_tomados INT NOT NULL DEFAULT 0,
    anio         INT NOT NULL,
    estado       ENUM('Solicitado','Aprobado','Rechazado') DEFAULT 'Solicitado',
    notas        TEXT,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empleado_id) REFERENCES empleados(empleado_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE sucursales
  ADD COLUMN ticket_pie_efectivo TEXT NULL AFTER ticket_pie,
  ADD COLUMN ticket_pie_credito  TEXT NULL AFTER ticket_pie_efectivo,
  ADD COLUMN ticket_pie_terminal TEXT NULL AFTER ticket_pie_credito,
  ADD COLUMN ticket_nota_credito TEXT NULL AFTER ticket_pie_terminal;

CREATE TABLE IF NOT EXISTS adelantos_sueldo (
    adelanto_id  INT AUTO_INCREMENT PRIMARY KEY,
    empleado_id  INT NOT NULL,
    monto        DECIMAL(10,2) NOT NULL,
    fecha        DATE NOT NULL,
    motivo       VARCHAR(255),
    estado       ENUM('Pendiente','Liquidado') DEFAULT 'Pendiente',
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empleado_id) REFERENCES empleados(empleado_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro de pagos de nomina semanal (un pago por empleado por semana)
CREATE TABLE IF NOT EXISTS pagos_nomina (
    pago_id             INT AUTO_INCREMENT PRIMARY KEY,
    empleado_id         INT NOT NULL,
    semana_inicio       DATE NOT NULL,                        -- lunes de la semana pagada
    sueldo_base         DECIMAL(10,2) NOT NULL,
    deduccion           DECIMAL(10,2) NOT NULL DEFAULT 0,
    bono                DECIMAL(10,2) NOT NULL DEFAULT 0,
    adelanto_descontado DECIMAL(10,2) NOT NULL DEFAULT 0,
    monto_pagado        DECIMAL(10,2) NOT NULL,
    pagado_en           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pago_empleado_semana (empleado_id, semana_inicio),
    FOREIGN KEY (empleado_id) REFERENCES empleados(empleado_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;




-- MODIFICACIONES A BASE DE DATOS
-- Migración idempotente para el servidor de producción.
-- Segura de correr las veces que sea: si algo ya existe, lo detecta y lo salta
-- (verás el mensaje "ya existe, se omite" en vez de un error). No borra ni
-- modifica ninguna fila existente, solo agrega tabla/columnas/índices si faltan.
-- Probada en local: 1) con todo ya aplicado (detecta y omite los 4 pasos),
-- 2) revirtiendo los 3 cambios y corriendo de nuevo (los vuelve a crear bien).

-- 1) Tabla intentos_login (rate limiting del login, hallazgo A-07)
CREATE TABLE IF NOT EXISTS intentos_login (
  intento_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre_usuario VARCHAR(50) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  exitoso TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_usuario_fecha (nombre_usuario, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2) promociones.sucursal_id (promociones por sucursal, hallazgo B-09)
SET @dbname = DATABASE();

SET @stmt = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'promociones' AND COLUMN_NAME = 'sucursal_id') > 0,
  'SELECT ''promociones.sucursal_id ya existe, se omite'' AS resultado',
  'ALTER TABLE promociones ADD COLUMN sucursal_id INT UNSIGNED NULL AFTER producto_id'
));
PREPARE s1 FROM @stmt; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @stmt = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'promociones' AND CONSTRAINT_NAME = 'fk_promociones_sucursal') > 0,
  'SELECT ''fk_promociones_sucursal ya existe, se omite'' AS resultado',
  'ALTER TABLE promociones ADD CONSTRAINT fk_promociones_sucursal FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id)'
));
PREPARE s2 FROM @stmt; EXECUTE s2; DEALLOCATE PREPARE s2;

-- 3) cajas.abierta_flag + índice único (una caja abierta por usuario/sucursal, hallazgo D3-02)
SET @stmt = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'cajas' AND COLUMN_NAME = 'abierta_flag') > 0,
  'SELECT ''cajas.abierta_flag ya existe, se omite'' AS resultado',
  "ALTER TABLE cajas ADD COLUMN abierta_flag TINYINT GENERATED ALWAYS AS (IF(estado='Abierta',1,NULL)) STORED"
));
PREPARE s3 FROM @stmt; EXECUTE s3; DEALLOCATE PREPARE s3;

SET @stmt = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'cajas' AND INDEX_NAME = 'uk_caja_abierta_suc_usr') > 0,
  'SELECT ''uk_caja_abierta_suc_usr ya existe, se omite'' AS resultado',
  'ALTER TABLE cajas ADD UNIQUE KEY uk_caja_abierta_suc_usr (sucursal_id, usuario_id, abierta_flag)'
));
PREPARE s4 FROM @stmt; EXECUTE s4; DEALLOCATE PREPARE s4;


ALTER TABLE stock_sucursal ADD CONSTRAINT fk_stock_sucursal_producto FOREIGN KEY (producto_id) REFERENCES productos(producto_id);
ALTER TABLE stock_sucursal ADD CONSTRAINT fk_stock_sucursal_sucursal FOREIGN KEY (sucursal_id) REFERENCES sucursales(sucursal_id);

ALTER TABLE transferencias MODIFY COLUMN estado ENUM('Pendiente','Aprobada','Modificada','En tránsito','Entregada','Rechazada','Cancelada') NOT NULL;

ALTER TABLE ventas ADD COLUMN folio_periodo INT GENERATED ALWAYS AS (YEAR(created_at)*100 + MONTH(created_at)) STORED;
ALTER TABLE ventas ADD UNIQUE KEY uk_ventas_folio_periodo (folio_periodo, folio);

ALTER TABLE cajas ADD COLUMN observaciones_cierre TEXT NULL AFTER observaciones;
-- [FIX-MORA-QUINCENAL] Tabla de auditoria para "Cancelar mora" (admin): registra cuando un
-- administrador perdona la ultima mora cobrada a un credito, con motivo obligatorio.
CREATE TABLE mora_cancelaciones (
    cancelacion_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    credito_id     INT UNSIGNED NOT NULL,
    mora_id        INT UNSIGNED NULL,
    usuario_id     INT UNSIGNED NOT NULL,
    monto          DECIMAL(10,2) NOT NULL,
    motivo         VARCHAR(255) NOT NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (credito_id) REFERENCES creditos(credito_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id),
    KEY idx_mora_canc_mora (mora_id)
);

CREATE TABLE mora_cancelaciones (
    cancelacion_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    credito_id     INT UNSIGNED NOT NULL,
    mora_id        INT UNSIGNED NULL,
    usuario_id     INT UNSIGNED NOT NULL,
    monto          DECIMAL(10,2) NOT NULL,
    motivo         VARCHAR(255) NOT NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (credito_id) REFERENCES creditos(credito_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(usuario_id),
    KEY idx_mora_canc_mora (mora_id)
);