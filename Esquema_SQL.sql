CREATE DATABASE IF NOT EXISTS empresaTransporte_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; USE empresaTransporte_db;

CREATE TABLE clientes(
    id VARCHAR(20) PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    ci VARCHAR(10) NOT NULL UNIQUE,
    calle VARCHAR(150) NOT NULL,
    ciudad VARCHAR(80) NOT NULL,
    telefonos JSON NOT NULL
);

CREATE TABLE rutas(
    codigo VARCHAR(20) PRIMARY KEY,
    origen VARCHAR(80) NOT NULL,
    destino VARCHAR(80) NOT NULL
);

CREATE TABLE envios(
    id VARCHAR(20) PRIMARY KEY,
    codigoRuta VARCHAR(20) NOT NULL,
    fechaSalida DATE NOT NULL,
    fechaLlegada DATE NULL,
    CONSTRAINT chk_envio_fechas CHECK (fechaLlegada IS NULL OR fechaLlegada >= fechaSalida),
    CONSTRAINT fk_envio_ruta FOREIGN KEY (codigoRuta) REFERENCES rutas(codigo)
        ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE TABLE paquetes(
    codigoSeguimiento VARCHAR(20) PRIMARY KEY,
    estado ENUM('REGISTRADO', 'EN_TRANSITO', 'ENTREGADO', 'DEVUELTO') NOT NULL,
    idEnvio VARCHAR(20) NOT NULL,
    idRemitente VARCHAR(20) NOT NULL,
    idDestinatario VARCHAR(20) NOT NULL,
    descripcion VARCHAR(255) NOT NULL,
    peso DECIMAL(10,2) NOT NULL,
    unidad VARCHAR(15) NOT NULL,
    fechaCreacion DATE NOT NULL,
    fechaEntrega DATE NULL,
    CONSTRAINT chk_paquete_peso
        CHECK (peso > 0),
    CONSTRAINT fk_paquete_envio
        FOREIGN KEY (idEnvio) REFERENCES envios(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_paquete_remitente
        FOREIGN KEY(idRemitente) REFERENCES clientes(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_paquete_destinatario
        FOREIGN KEY(idDestinatario) REFERENCES clientes(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
);

CREATE TABLE operadores(
    id VARCHAR(20) PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    ci VARCHAR(10) NOT NULL UNIQUE,
    telefono VARCHAR(20) NOT NULL
);

CREATE TABLE eventos(
    id VARCHAR(20) PRIMARY KEY,
    idEnvio VARCHAR(20) NOT NULL,
    idOperador VARCHAR(20) NOT NULL,
    tipo ENUM('RECEPCION', 'DESPACHO', 'EN_RUTA', 'ENTREGA', 'DEVOLUCION', 'INCIDENCIA') NOT NULL,
    fechaHora DATETIME NOT NULL,
    ubicacion VARCHAR(80) NOT NULL,
    descripcion VARCHAR(255) NULL,
    CONSTRAINT fk_evento_envio
        FOREIGN KEY (idEnvio) REFERENCES envios(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_evento_operador
        FOREIGN KEY (idOperador) REFERENCES operadores(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    INDEX idx_evento_envio_fecha (idEnvio, fechaHora),
    INDEX idx_evento_tipo (tipo)
);

CREATE TABLE evento_paquete(
    idEvento VARCHAR(20) NOT NULL,
    codigoPaquete VARCHAR(20) NOT NULL,
    PRIMARY KEY (idEvento, codigoPaquete),
    CONSTRAINT fk_ep_evento
        FOREIGN KEY (idEvento) REFERENCES eventos(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_ep_paquete
        FOREIGN KEY (codigoPaquete) REFERENCES paquetes(codigoSeguimiento)
        ON UPDATE CASCADE
        ON DELETE CASCADE
);