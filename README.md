# Seguimiento de Envíos y Eventos Logísticos (Equipo 4)

Prototipo de integración de datos semiestructurados (**XML → JSON / MySQL**) desarrollado en PHP para la asignatura **Base de Datos II** (UNEG).

El script `etl.php` valida un documento XML contra su esquema XSD, normaliza sus colecciones a una estructura uniforme en JSON y sincroniza los registros en una base de datos híbrida en MySQL dentro de una única transacción.

## Estructura del proyecto

* `Esquema_XML.xml`: Datos de prueba (clientes, rutas, operadores, envíos, paquetes y eventos).
* `Esquema_XSD.xsd`: Contrato de validación (tipos estrictos, enumeraciones y referencias `ID` / `IDREF` / `IDREFS`).
* `Esquema_SQL.sql`: Script DDL de la base de datos `empresaTransporte_db` (tablas relacionales + columna `JSON` en `clientes.telefonos`).
* `etl.php`: Script ETL principal (validación, extracción DOM, exportación JSON y carga con PDO).
* `salida_empresaTransporte.json`: Salida JSON generada al ejecutar el script.
* `consultas_xpath.php`: Consultas XPath sobre `Esquema_XML.xml` con `DOMXPath`.
* `consultas_sql.sql`: Consultas SQL sobre la base ya cargada (filtro JSON y coherencia de estados).

## Requisitos

* **PHP 8.1 o superior** con las extensiones `dom`, `libxml` y `pdo_mysql`.
* **MySQL 8.0 o superior**.

## Configuración

El script funciona con valores por defecto y permite sobrescribir rutas o credenciales mediante variables de entorno:

| Variable | Valor por defecto | Descripción |
| :--- | :--- | :--- |
| `XML_PATH` | `./Esquema_XML.xml` | Ruta del documento XML de entrada. |
| `XSD_PATH` | `./Esquema_XSD.xsd` | Ruta del esquema XSD. |
| `JSON_OUTPUT_PATH` | `./salida_empresaTransporte.json` | Ruta del JSON de salida (`-` para imprimir solo en consola). |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | Host y puerto de MySQL. |
| `DB_NAME` | `empresaTransporte_db` | Nombre de la base de datos. |
| `DB_USER` / `DB_PASS` | `root` / *(vacío)* | Credenciales de conexión. |
| `APP_TIMEZONE` | `America/Caracas` | Zona horaria para normalizar fechas `DATETIME`. |

> **Modo seguro:** Dentro de `etl.php`, cambiar `$persistirMySQL = false;` permite ejecutar únicamente la validación XML/XSD y la generación del JSON sin conectarse a MySQL.

## Pasos para ejecutar

1. **Crear la base de datos y sus tablas:**
   ```bash
   mysql -u root -p < Esquema_SQL.sql
   ```

2. **Ejecutar el proceso ETL:**
   ```bash
   DB_PASS='tu_clave' php etl.php
   ```
   *(Si tienes Xdebug activo y deseas ocultar el aviso de conexión, antepón `XDEBUG_MODE=off` al comando).*

3. **Ejecutar las consultas XPath** (no requieren MySQL):
   ```bash
   php consultas_xpath.php
   ```

4. **Ejecutar las consultas SQL** (después del paso 2, con los datos ya cargados). En Windows PowerShell, desde la carpeta del proyecto:
   ```powershell
   & "C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe" -u root -p empresaTransporte_db
   ```
   Ingresar la contraseña y, dentro de MySQL:
   ```sql
   source consultas_sql.sql;
   ```

## Datos de prueba y funciones principales

* **Validación y seguridad XML:** Rechaza documentos con `DOCTYPE`/DTD, bloquea accesos de red (`LIBXML_NONET`) y valida siempre contra el XSD configurado. Para probar un **caso inválido**, ejecuta:
  ```bash
  XML_PATH=./ruta_xml_invalido.xml php etl.php
  ```
* **Normalización de colecciones (1 vs. N elementos):** En `Esquema_XML.xml`, `Env_02` tiene un único evento (`EVT_05`) y `Cliente_01` un único teléfono. Al recorrer el DOM de forma explícita, el JSON generado conserva `eventos`, `paquetes` y `telefonos` siempre como arreglos (`[...]`).
* **Carga transaccional e idempotente:** Al ejecutar `etl.php` varias veces con los mismos datos, actualiza por clave primaria y sincroniza la tabla puente `evento_paquete` sin duplicar filas. Con los datos base se cargan: **3** clientes, **3** rutas, **2** operadores, **3** envíos, **4** paquetes, **10** eventos y **12** relaciones en `evento_paquete`.
