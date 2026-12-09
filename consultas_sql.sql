--Ejecutar después de cargar los datos con etl.php

USE empresaTransporte_db;

-- Consulta 1: clientes con más de un teléfono (filtra la columna JSON)
-- Resultado esperado: Cliente_02, 2 teléfonos

SELECT id, nombre,
       JSON_LENGTH(telefonos)  AS cantidad,
       telefonos->>'$[0]'      AS telefono_principal
FROM clientes
WHERE JSON_LENGTH(telefonos) > 1;

-- Consulta 2: coherencia entre el estado del paquete y su último evento
-- (INCIDENCIA no cambia el estado, por eso se excluye)
-- Resultado esperado: los 4 paquetes coinciden

SELECT p.codigoSeguimiento, p.estado,
       (SELECT e.tipo
        FROM evento_paquete ep
        JOIN eventos e ON e.id = ep.idEvento
        WHERE ep.codigoPaquete = p.codigoSeguimiento
          AND e.tipo <> 'INCIDENCIA'
        ORDER BY e.fechaHora DESC
        LIMIT 1) AS ultimo_evento
FROM paquetes p;