# ETL `empresaTransporte` (XML → XSD → JSON / MySQL)

Script en PHP 8+ para validar documentos XML del dominio de transporte y logística contra su esquema XSD, normalizar la estructura jerárquica en un formato JSON limpio y persistir los datos de manera segura e idempotente en MySQL.

---

## Estructura del proyecto

* `Esquema_XML.xml`: Documento fuente con los registros de clientes, rutas, envíos, paquetes, eventos y operadores.
* `Esquema_XSD.xsd`: Esquema de validación estructural, tipos de datos y restricciones de valores.
* `Esquema_SQL.sql`: Definición de la base de datos relacional/híbrida `empresaTransporte_db` en MySQL.
* `etl_empresa_transporte.php`: Script orquestador en PHP (validación, transformación a JSON y carga transaccional vía PDO).
* `salida_empresaTransporte.json`: Archivo generado automáticamente al ejecutar el script para inspección o consumo externo.

---

## Requisitos

* **PHP 8.0 o superior** con las extensiones:
  * `ext-dom` y `ext-libxml` (habilitadas por defecto en la mayoría de instalaciones; en Fedora: `php-xml`).
  * `ext-pdo_mysql` (requerida únicamente cuando se activa la persistencia en MySQL; en Fedora: `php-mysqlnd`).
* **MySQL 8.0+** (opcional, solo necesario para la fase de persistencia en base de datos).

---

## Uso rápido

### 1. Modo seguro (solo validación XSD y generación de JSON)

Por defecto, el script tiene el interruptor `$persistirMySQL = false;`, por lo que **no requiere tener MySQL encendido** ni modifica la base de datos:

```bash
php etl_empresa_transporte.php
```

Esto validará `Esquema_XML.xml` contra `Esquema_XSD.xsd`, mostrará el JSON normalizado en consola y guardará/actualizará `salida_empresaTransporte.json`.

---

### 2. Carga en MySQL (`empresaTransporte_db`)

1. **Crear la base de datos y las tablas** (solo la primera vez):

   ```bash
   mysql -u root -p < Esquema_SQL.sql
   ```

2. **Activar el interruptor** en `etl_empresa_transporte.php`:

   ```php
   $persistirMySQL = true;
   ```

3. **Ejecutar pasando las credenciales por variables de entorno** (evitando guardar contraseñas en el código):

   ```bash
   DB_USER=root DB_PASS='tu_contraseña' php etl_empresa_transporte.php
   ```

> **Nota:** La carga se ejecuta dentro de una única transacción (`beginTransaction` / `commit` / `rollBack`) y sincroniza los registros por clave primaria, por lo que puede reejecutarse de forma segura sin duplicar filas.

---

## Variables de entorno soportadas

Si las rutas o credenciales de tu entorno local difieren de los valores por defecto, puedes sobrescribirlas al ejecutar:

| Variable | Descripción | Valor por defecto |
| :--- | :--- | :--- |
| `XML_PATH` | Ruta al archivo XML de entrada | `./Esquema_XML.xml` |
| `XSD_PATH` | Ruta al esquema XSD de validación | `./Esquema_XSD.xsd` |
| `JSON_OUTPUT_PATH` | Ruta del JSON de salida (`-` para solo consola) | `./salida_empresaTransporte.json` |
| `DB_HOST` | Host del servidor MySQL | `127.0.0.1` |
| `DB_PORT` | Puerto del servidor MySQL | `3306` |
| `DB_NAME` | Nombre de la base de datos | `empresaTransporte_db` |
| `DB_USER` | Usuario de MySQL | `root` |
| `DB_PASS` | Contraseña de MySQL | *(vacía)* |
| `APP_TIMEZONE` | Zona horaria para valores `DATETIME` | `America/Caracas` |