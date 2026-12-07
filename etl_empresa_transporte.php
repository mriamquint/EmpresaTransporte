<?php
declare(strict_types=1);

/**
 * ETL académico: empresaTransporte XML -> JSON -> (opcional) MySQL.
 *
 * Modo seguro por defecto:
 *   $persistirMySQL = false;
 *
 * En false, el programa valida el XML contra el XSD, normaliza los datos,
 * guarda el JSON de inspección e imprime ese JSON. No abre conexión PDO.
 * En true, además sincroniza por clave primaria los registros en MySQL dentro
 * de una única transacción.
 *
 * Requisitos PHP: 8.0+, ext-dom, ext-libxml y, cuando se persista, ext-pdo_mysql.
 * La base de datos y sus tablas deben existir previamente (ejecutar Esquema_SQL.sql).
 */

// ============================================================================
// 1. CONFIGURACIÓN
// ============================================================================

// Interruptor principal: cambiar a true únicamente cuando se quiera cargar SQL.
$persistirMySQL = false;

// Las rutas y credenciales pueden sobrescribirse mediante variables de entorno.
// Se admiten también los nombres con sufijo (1) usados por las cargas de prueba.
$xmlPorDefecto = __DIR__ . '/Esquema_XML.xml';
if (!is_file($xmlPorDefecto) && is_file(__DIR__ . '/Esquema_XML(1).xml')) {
    $xmlPorDefecto = __DIR__ . '/Esquema_XML(1).xml';
}
$xsdPorDefecto = __DIR__ . '/Esquema_XSD.xsd';
if (!is_file($xsdPorDefecto) && is_file(__DIR__ . '/Esquema_XSD(1).xsd')) {
    $xsdPorDefecto = __DIR__ . '/Esquema_XSD(1).xsd';
}

$config = [
    'xml'      => getenv('XML_PATH') ?: $xmlPorDefecto,
    'xsd'      => getenv('XSD_PATH') ?: $xsdPorDefecto,
    // Usa "-" para desactivar la escritura del archivo y conservar solo stdout.
    'json'     => getenv('JSON_OUTPUT_PATH') ?: (__DIR__ . '/salida_empresaTransporte.json'),
    'db_host'  => getenv('DB_HOST') ?: '127.0.0.1',
    'db_port'  => getenv('DB_PORT') ?: '3306',
    'db_name'  => getenv('DB_NAME') ?: 'empresaTransporte_db',
    'db_user'  => getenv('DB_USER') ?: 'root',
    'db_pass'  => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
    'db_charset' => 'utf8mb4',
    // Los DATETIME sin zona horaria se interpretan en esta zona.
    'timezone' => getenv('APP_TIMEZONE') ?: 'America/Caracas',
];

// ============================================================================
// 2. ERRORES DE LIBXML Y VALIDACIÓN XML/XSD
// ============================================================================

/** @param LibXMLError[] $errores */
function formatearErroresLibxml(array $errores): string
{
    if ($errores === []) {
        return 'libxml no proporcionó detalles adicionales.';
    }

    $mensajes = [];
    foreach ($errores as $error) {
        $nivel = match ($error->level) {
            LIBXML_ERR_WARNING => 'Advertencia',
            LIBXML_ERR_ERROR   => 'Error',
            LIBXML_ERR_FATAL   => 'Fatal',
            default            => 'Aviso',
        };
        $archivo = $error->file !== '' ? basename($error->file) . ': ' : '';
        $columna = $error->column > 0 ? ', columna ' . $error->column : '';
        $mensajes[] = sprintf(
            '  - %s%s línea %d%s: %s',
            $archivo,
            $nivel,
            $error->line,
            $columna,
            trim($error->message)
        );
    }

    return implode(PHP_EOL, $mensajes);
}

/** Recupera y limpia los errores internos de libxml. @return LibXMLError[] */
function consumirErroresLibxml(): array
{
    $errores = libxml_get_errors();
    libxml_clear_errors();
    return $errores;
}

/**
 * Carga XML y XSD con DOMDocument y valida el XML mediante schemaValidate().
 * No se procesan DTD ni entidades externas y se bloquea el acceso de red.
 *
 * @throws RuntimeException si los archivos no se pueden cargar o validar.
 */
function validarXmlXsd(string $rutaXml, string $rutaXsd): DOMDocument
{
    if (!class_exists(DOMDocument::class)) {
        throw new RuntimeException('Falta ext-dom. Habilita DOM y libxml en PHP.');
    }
    foreach (['XML' => $rutaXml, 'XSD' => $rutaXsd] as $tipo => $ruta) {
        if (!is_file($ruta) || !is_readable($ruta)) {
            throw new RuntimeException("No se encuentra el archivo {$tipo} o no se puede leer: {$ruta}");
        }
    }

    $manejoAnterior = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->resolveExternals = false;
        $xml->substituteEntities = false;
        $xml->validateOnParse = false;

        // LIBXML_NONET evita solicitudes de red; no se habilita NOENT ni DTDLOAD.
        $cargadoXml = $xml->load($rutaXml, LIBXML_NONET);
        $erroresXml = consumirErroresLibxml();
        if (!$cargadoXml || $erroresXml !== []) {
            throw new RuntimeException(
                "No se pudo cargar el XML o contiene errores:" . PHP_EOL .
                formatearErroresLibxml($erroresXml)
            );
        }
        if ($xml->doctype !== null) {
            throw new RuntimeException('El XML contiene DOCTYPE; por seguridad se rechazan los DTD.');
        }

        // Se carga también el XSD en DOMDocument para detectar errores del propio esquema.
        $xsd = new DOMDocument('1.0', 'UTF-8');
        $xsd->resolveExternals = false;
        $xsd->substituteEntities = false;
        $xsd->validateOnParse = false;
        $cargadoXsd = $xsd->load($rutaXsd, LIBXML_NONET);
        $erroresXsd = consumirErroresLibxml();
        if (!$cargadoXsd || $erroresXsd !== []) {
            throw new RuntimeException(
                "No se pudo cargar el XSD o contiene errores:" . PHP_EOL .
                formatearErroresLibxml($erroresXsd)
            );
        }
        if ($xsd->doctype !== null) {
            throw new RuntimeException('El XSD contiene DOCTYPE; por seguridad se rechazan los DTD.');
        }

        // Se valida contra la ruta configurada explícitamente, no contra una ruta
        // xsi:noNamespaceSchemaLocation suministrada por el XML de entrada.
        $valido = $xml->schemaValidate($rutaXsd, LIBXML_NONET);
        $erroresValidacion = consumirErroresLibxml();
        if (!$valido || $erroresValidacion !== []) {
            throw new RuntimeException(
                "El XML no cumple el XSD:" . PHP_EOL .
                formatearErroresLibxml($erroresValidacion)
            );
        }

        return $xml;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($manejoAnterior);
    }
}

// ============================================================================
// 3. UTILIDADES PARA RECORRER DOM SIN CONVERSIONES AUTOMÁTICAS
// ============================================================================

/** @return DOMElement[] */
function obtenerHijos(DOMElement $padre, string $nombre): array
{
    $resultado = [];
    foreach ($padre->childNodes as $hijo) {
        if ($hijo instanceof DOMElement && $hijo->tagName === $nombre) {
            $resultado[] = $hijo;
        }
    }
    return $resultado;
}

function obtenerHijo(DOMElement $padre, string $nombre, bool $obligatorio = true): ?DOMElement
{
    $coincidencias = obtenerHijos($padre, $nombre);
    if ($coincidencias === []) {
        if ($obligatorio) {
            throw new RuntimeException("Falta el elemento obligatorio <{$nombre}>.");
        }
        return null;
    }
    if (count($coincidencias) !== 1) {
        throw new RuntimeException("Se esperaba un único elemento <{$nombre}>.");
    }
    return $coincidencias[0];
}

function textoHijo(DOMElement $padre, string $nombre, bool $obligatorio = true): ?string
{
    $elemento = obtenerHijo($padre, $nombre, $obligatorio);
    return $elemento === null ? null : trim($elemento->textContent);
}

function atributoObligatorio(DOMElement $elemento, string $nombre): string
{
    if (!$elemento->hasAttribute($nombre)) {
        throw new RuntimeException("Falta el atributo obligatorio @{$nombre} en <{$elemento->tagName}>.");
    }
    $valor = trim($elemento->getAttribute($nombre));
    if ($valor === '') {
        throw new RuntimeException("El atributo @{$nombre} de <{$elemento->tagName}> está vacío.");
    }
    return $valor;
}

/** @return string[] Convierte un atributo XML IDREFS en una lista explícita. */
function normalizarReferencias(string $referencias): array
{
    $codigos = preg_split('/\s+/', trim($referencias), -1, PREG_SPLIT_NO_EMPTY);
    if ($codigos === false) {
        throw new RuntimeException('No se pudo interpretar la lista IDREFS de un evento.');
    }

    $resultado = [];
    foreach ($codigos as $codigo) {
        $limpio = trim($codigo);
        if ($limpio !== '') {
            $resultado[] = $limpio;
        }
    }
    return array_values($resultado);
}

// ============================================================================
// 4. EXTRACCIÓN Y NORMALIZACIÓN XML -> ARRAY PHP
// ============================================================================

/**
 * Recorre explícitamente todas las colecciones. Clientes.telefonos, envios,
 * paquetes y eventos siempre quedan como arreglos, incluso con un elemento.
 */
function extraerDatosNormalizados(DOMDocument $documento): array
{
    $raiz = $documento->documentElement;
    if (!$raiz instanceof DOMElement || $raiz->tagName !== 'empresaTransporte') {
        throw new RuntimeException('La raíz del XML debe ser <empresaTransporte>.');
    }

    $datos = [
        'clientes'   => [],
        'rutas'      => [],
        'envios'     => [],
        'operadores' => [],
    ];

    // Clientes: la columna SQL telefonos es JSON; aquí siempre es un array PHP.
    $contenedorClientes = obtenerHijo($raiz, 'clientes');
    foreach (obtenerHijos($contenedorClientes, 'cliente') as $clienteXml) {
        $direccionXml = obtenerHijo($clienteXml, 'direccion');
        $telefonos = [];
        foreach (obtenerHijos($clienteXml, 'telefono') as $telefonoXml) {
            $telefonos[] = trim($telefonoXml->textContent);
        }

        $datos['clientes'][] = [
            'id'        => atributoObligatorio($clienteXml, 'id'),
            'nombre'    => textoHijo($clienteXml, 'nombre'),
            'ci'        => textoHijo($clienteXml, 'ci'),
            'direccion' => [
                'calle'  => textoHijo($direccionXml, 'calle'),
                'ciudad' => textoHijo($direccionXml, 'ciudad'),
            ],
            'telefonos' => array_values($telefonos),
        ];
    }

    // Rutas.
    $contenedorRutas = obtenerHijo($raiz, 'rutas');
    foreach (obtenerHijos($contenedorRutas, 'ruta') as $rutaXml) {
        $datos['rutas'][] = [
            'codigo'  => atributoObligatorio($rutaXml, 'codigo'),
            'origen'  => textoHijo($rutaXml, 'origen'),
            'destino' => textoHijo($rutaXml, 'destino'),
        ];
    }

    // Envíos, paquetes y eventos.
    $contenedorEnvios = obtenerHijo($raiz, 'envios');
    foreach (obtenerHijos($contenedorEnvios, 'envio') as $envioXml) {
        $contenedorPaquetes = obtenerHijo($envioXml, 'paquetes');
        $contenedorEventos = obtenerHijo($envioXml, 'eventos');

        $paquetes = [];
        foreach (obtenerHijos($contenedorPaquetes, 'paquete') as $paqueteXml) {
            $pesoXml = obtenerHijo($paqueteXml, 'peso');
            $paquetes[] = [
                'codigoSeguimiento' => atributoObligatorio($paqueteXml, 'codigoSeguimiento'),
                'estado'            => atributoObligatorio($paqueteXml, 'estado'),
                'remitente'         => atributoObligatorio($paqueteXml, 'remitente'),
                'destinatario'      => atributoObligatorio($paqueteXml, 'destinatario'),
                'descripcion'       => textoHijo($paqueteXml, 'descripcion'),
                // Se conserva el decimal original en el JSON; al persistir se
                // valida y normaliza como cadena decimal para DECIMAL(10,2).
                'peso'              => trim($pesoXml->textContent),
                'unidad'            => atributoObligatorio($pesoXml, 'unidad'),
                'fechaCreacion'     => textoHijo($paqueteXml, 'fechaCreacion'),
                'fechaEntrega'      => textoHijo($paqueteXml, 'fechaEntrega', false),
            ];
        }

        $eventos = [];
        foreach (obtenerHijos($contenedorEventos, 'evento') as $eventoXml) {
            $eventos[] = [
                'id'          => atributoObligatorio($eventoXml, 'id'),
                'tipo'        => atributoObligatorio($eventoXml, 'tipo'),
                'operador'    => atributoObligatorio($eventoXml, 'operador'),
                // En el XSD adjunto, @paquetes es requerido y de tipo IDREFS.
                'paquetes'    => normalizarReferencias(atributoObligatorio($eventoXml, 'paquetes')),
                'fechaHora'   => textoHijo($eventoXml, 'fechaHora'),
                'ubicacion'   => textoHijo($eventoXml, 'ubicacion'),
                'descripcion' => textoHijo($eventoXml, 'descripcion', false),
            ];
        }

        $datos['envios'][] = [
            'id'           => atributoObligatorio($envioXml, 'id'),
            'ruta'         => atributoObligatorio($envioXml, 'ruta'),
            'fechaSalida'  => textoHijo($envioXml, 'fechaSalida'),
            'fechaLlegada' => textoHijo($envioXml, 'fechaLlegada', false),
            'paquetes'     => array_values($paquetes),
            'eventos'      => array_values($eventos),
        ];
    }

    // Operadores.
    $contenedorOperadores = obtenerHijo($raiz, 'operadores');
    foreach (obtenerHijos($contenedorOperadores, 'operador') as $operadorXml) {
        $datos['operadores'][] = [
            'id'       => atributoObligatorio($operadorXml, 'id'),
            'nombre'   => textoHijo($operadorXml, 'nombre'),
            'ci'       => textoHijo($operadorXml, 'ci'),
            'telefono' => textoHijo($operadorXml, 'telefono'),
        ];
    }

    validarReferenciasDeDominio($datos);
    return $datos;
}

/**
 * IDREF valida existencia, pero esta comprobación adicional asegura que cada
 * referencia corresponda al tipo de entidad y al envío correctos.
 */
function validarReferenciasDeDominio(array $datos): void
{
    $idsClientes = [];
    foreach ($datos['clientes'] as $cliente) {
        $idsClientes[$cliente['id']] = true;
    }
    $codigosRutas = [];
    foreach ($datos['rutas'] as $ruta) {
        $codigosRutas[$ruta['codigo']] = true;
    }
    $idsOperadores = [];
    foreach ($datos['operadores'] as $operador) {
        $idsOperadores[$operador['id']] = true;
    }

    foreach ($datos['envios'] as $envio) {
        if (!isset($codigosRutas[$envio['ruta']])) {
            throw new RuntimeException("El envío {$envio['id']} referencia una ruta inexistente: {$envio['ruta']}.");
        }

        $paquetesDelEnvio = [];
        foreach ($envio['paquetes'] as $paquete) {
            $paquetesDelEnvio[$paquete['codigoSeguimiento']] = true;
            if (!isset($idsClientes[$paquete['remitente']])) {
                throw new RuntimeException("El paquete {$paquete['codigoSeguimiento']} tiene un remitente no válido.");
            }
            if (!isset($idsClientes[$paquete['destinatario']])) {
                throw new RuntimeException("El paquete {$paquete['codigoSeguimiento']} tiene un destinatario no válido.");
            }
        }

        foreach ($envio['eventos'] as $evento) {
            if (!isset($idsOperadores[$evento['operador']])) {
                throw new RuntimeException("El evento {$evento['id']} referencia un operador inexistente: {$evento['operador']}.");
            }
            foreach ($evento['paquetes'] as $codigoPaquete) {
                if (!isset($paquetesDelEnvio[$codigoPaquete])) {
                    throw new RuntimeException(
                        "El evento {$evento['id']} referencia {$codigoPaquete}, " .
                        'pero ese paquete no pertenece al mismo envío.'
                    );
                }
            }
        }
    }
}

// ============================================================================
// 5. JSON DE INSPECCIÓN
// ============================================================================

function exportarJson(array $datos, string $rutaSalida): string
{
    try {
        $json = json_encode(
            $datos,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    } catch (JsonException $error) {
        throw new RuntimeException('Error al codificar JSON: ' . $error->getMessage(), 0, $error);
    }

    if ($rutaSalida !== '-') {
        $contenido = $json . PHP_EOL;
        $temporal = tempnam(dirname($rutaSalida), 'etl_json_');
        if ($temporal === false) {
            throw new RuntimeException("No se pudo crear un archivo temporal junto a: {$rutaSalida}");
        }

        try {
            $bytes = file_put_contents($temporal, $contenido, LOCK_EX);
            if ($bytes === false) {
                throw new RuntimeException("No se pudo escribir el JSON temporal: {$temporal}");
            }
            if (!rename($temporal, $rutaSalida)) {
                throw new RuntimeException("No se pudo mover el JSON temporal a: {$rutaSalida}");
            }
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    return $json;
}

// ============================================================================
// 6. CONVERSIÓN Y VALIDACIÓN DE VALORES PARA MYSQL
// ============================================================================

function validarFechaSql(string $fecha, string $campo): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
    $errores = DateTimeImmutable::getLastErrors();
    if ($dt === false || ($errores !== false && ($errores['warning_count'] > 0 || $errores['error_count'] > 0))
        || $dt->format('Y-m-d') !== $fecha) {
        throw new RuntimeException("La fecha de {$campo} no es válida para MySQL DATE: {$fecha}");
    }
    return $fecha;
}

/**
 * DECIMAL(10,2): valida hasta 8 dígitos enteros y 2 decimales.
 * Se devuelve una cadena, no float, para evitar errores binarios de precisión.
 */
function normalizarPesoParaMySQL(string $peso): string
{
    $peso = trim($peso);
    if (!preg_match('/^\+?(\d+)(?:\.(\d{1,2}))?$/D', $peso, $coincidencias)) {
        throw new RuntimeException("El peso '{$peso}' no cabe exactamente en DECIMAL(10,2).");
    }

    $entero = ltrim($coincidencias[1], '0');
    $entero = $entero === '' ? '0' : $entero;
    $decimal = $coincidencias[2] ?? '';
    if (strlen($entero) > 8) {
        throw new RuntimeException("El peso '{$peso}' excede la precisión de DECIMAL(10,2).");
    }

    $digitos = $entero . $decimal;
    if (preg_match('/[1-9]/', $digitos) !== 1) {
        throw new RuntimeException('El peso debe ser mayor que cero.');
    }

    return $entero . '.' . str_pad($decimal, 2, '0');
}

/**
 * MySQL DATETIME no almacena zona horaria ni fracciones en esta tabla.
 * Las fechas sin zona se interpretan en APP_TIMEZONE; las que traen offset
 * se convierten a esa zona. Se rechazan microsegundos para no perder precisión.
 */
function normalizarFechaHoraParaMySQL(string $valor, string $zonaHoraria): string
{
    try {
        $zona = new DateTimeZone($zonaHoraria);
        $partes = date_parse($valor);
        if (($partes['error_count'] ?? 0) > 0 || ($partes['warning_count'] ?? 0) > 0) {
            throw new RuntimeException('La fechaHora contiene componentes inválidos.');
        }
        $fecha = new DateTimeImmutable($valor, $zona);
        $fecha = $fecha->setTimezone($zona);
        if ($fecha->format('u') !== '000000') {
            throw new RuntimeException('La columna SQL DATETIME no contempla microsegundos; se rechaza la pérdida de precisión.');
        }
        return $fecha->format('Y-m-d H:i:s');
    } catch (Throwable $error) {
        throw new RuntimeException("fechaHora '{$valor}' no se puede convertir a MySQL DATETIME: {$error->getMessage()}", 0, $error);
    }
}

function validarLongitudSql(string $valor, int $maximo, string $campo): void
{
    // Cuenta caracteres Unicode sin exigir la extensión opcional mbstring.
    $cantidad = preg_match_all('/./us', $valor, $coincidencias);
    if ($cantidad === false) {
        throw new RuntimeException("El campo {$campo} contiene texto que no es UTF-8 válido.");
    }
    if ($cantidad > $maximo) {
        throw new RuntimeException("El campo {$campo} supera el máximo de {$maximo} caracteres definido en SQL.");
    }
}

/** Comprueba longitudes y fechas antes de abrir la transacción. */
function validarCompatibilidadSql(array $datos, string $zonaHoraria): void
{
    foreach ($datos['clientes'] as $cliente) {
        validarLongitudSql($cliente['id'], 20, 'clientes.id');
        validarLongitudSql($cliente['nombre'], 100, 'clientes.nombre');
        validarLongitudSql($cliente['ci'], 10, 'clientes.ci');
        validarLongitudSql($cliente['direccion']['calle'], 150, 'clientes.calle');
        validarLongitudSql($cliente['direccion']['ciudad'], 80, 'clientes.ciudad');
        foreach ($cliente['telefonos'] as $telefono) {
            validarLongitudSql($telefono, 20, 'clientes.telefonos');
        }
    }

    foreach ($datos['rutas'] as $ruta) {
        validarLongitudSql($ruta['codigo'], 20, 'rutas.codigo');
        validarLongitudSql($ruta['origen'], 80, 'rutas.origen');
        validarLongitudSql($ruta['destino'], 80, 'rutas.destino');
    }

    foreach ($datos['operadores'] as $operador) {
        validarLongitudSql($operador['id'], 20, 'operadores.id');
        validarLongitudSql($operador['nombre'], 100, 'operadores.nombre');
        validarLongitudSql($operador['ci'], 10, 'operadores.ci');
        validarLongitudSql($operador['telefono'], 20, 'operadores.telefono');
    }

    foreach ($datos['envios'] as $envio) {
        validarLongitudSql($envio['id'], 20, 'envios.id');
        validarLongitudSql($envio['ruta'], 20, 'envios.codigoRuta');
        validarFechaSql($envio['fechaSalida'], 'envios.fechaSalida');
        if ($envio['fechaLlegada'] !== null) {
            validarFechaSql($envio['fechaLlegada'], 'envios.fechaLlegada');
            if ($envio['fechaLlegada'] < $envio['fechaSalida']) {
                throw new RuntimeException("La fechaLlegada del envío {$envio['id']} es anterior a fechaSalida.");
            }
        }

        foreach ($envio['paquetes'] as $paquete) {
            validarLongitudSql($paquete['codigoSeguimiento'], 20, 'paquetes.codigoSeguimiento');
            validarLongitudSql($paquete['remitente'], 20, 'paquetes.idRemitente');
            validarLongitudSql($paquete['destinatario'], 20, 'paquetes.idDestinatario');
            validarLongitudSql($paquete['descripcion'], 255, 'paquetes.descripcion');
            validarLongitudSql($paquete['unidad'], 15, 'paquetes.unidad');
            normalizarPesoParaMySQL($paquete['peso']);
            validarFechaSql($paquete['fechaCreacion'], 'paquetes.fechaCreacion');
            if ($paquete['fechaEntrega'] !== null) {
                validarFechaSql($paquete['fechaEntrega'], 'paquetes.fechaEntrega');
                if ($paquete['fechaEntrega'] < $paquete['fechaCreacion']) {
                    throw new RuntimeException("La fechaEntrega del paquete {$paquete['codigoSeguimiento']} es anterior a fechaCreacion.");
                }
            }
        }

        foreach ($envio['eventos'] as $evento) {
            validarLongitudSql($evento['id'], 20, 'eventos.id');
            validarLongitudSql($evento['operador'], 20, 'eventos.idOperador');
            validarLongitudSql($evento['ubicacion'], 80, 'eventos.ubicacion');
            if ($evento['descripcion'] !== null) {
                validarLongitudSql($evento['descripcion'], 255, 'eventos.descripcion');
            }
            normalizarFechaHoraParaMySQL($evento['fechaHora'], $zonaHoraria);
        }
    }
}

// ============================================================================
// 7. PERSISTENCIA SEGURA Y REINTENTABLE EN MYSQL
// ============================================================================

/**
 * Inserta una fila o actualiza únicamente la fila que ya tenga la misma PK.
 * La consulta previa evita que un conflicto con otra UNIQUE (por ejemplo CI)
 * provoque que un ON DUPLICATE KEY UPDATE modifique accidentalmente otra fila.
 */
function guardarPorClavePrimaria(
    PDO $pdo,
    string $sqlExiste,
    string $sqlInsertar,
    string $sqlActualizar,
    array $parametrosClave,
    array $parametrosFila
): void {
    $consulta = $pdo->prepare($sqlExiste);
    $consulta->execute($parametrosClave);

    if ($consulta->fetchColumn() !== false) {
        $sentencia = $pdo->prepare($sqlActualizar);
    } else {
        $sentencia = $pdo->prepare($sqlInsertar);
    }
    $sentencia->execute($parametrosFila);
}

function crearConexionPDO(array $config): PDO
{
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('Falta ext-pdo_mysql. Habilita el controlador PDO de MySQL.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $config['db_host'],
        $config['db_port'],
        $config['db_name'],
        $config['db_charset']
    );

    return new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/**
 * Persiste en orden de dependencias FK: catálogos -> envíos -> paquetes/eventos
 * -> tabla puente. Todo se ejecuta en una única transacción.
 */
function persistirEnMySQL(array $datos, array $config): void
{
    validarCompatibilidadSql($datos, $config['timezone']);
    $pdo = crearConexionPDO($config);

    try {
        $pdo->beginTransaction();

        // 1. CLIENTES: calle/ciudad se separan y telefonos se almacena como JSON.
        foreach ($datos['clientes'] as $cliente) {
            $telefonosJson = json_encode(
                $cliente['telefonos'],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
            $fila = [
                ':id'        => $cliente['id'],
                ':nombre'    => $cliente['nombre'],
                ':ci'        => $cliente['ci'],
                ':calle'     => $cliente['direccion']['calle'],
                ':ciudad'    => $cliente['direccion']['ciudad'],
                ':telefonos' => $telefonosJson,
            ];
            guardarPorClavePrimaria(
                $pdo,
                'SELECT id FROM clientes WHERE id = :id LIMIT 1',
                'INSERT INTO clientes (id, nombre, ci, calle, ciudad, telefonos) VALUES (:id, :nombre, :ci, :calle, :ciudad, :telefonos)',
                'UPDATE clientes SET nombre = :nombre, ci = :ci, calle = :calle, ciudad = :ciudad, telefonos = :telefonos WHERE id = :id',
                [':id' => $cliente['id']],
                $fila
            );
        }

        // 2. RUTAS.
        foreach ($datos['rutas'] as $ruta) {
            $fila = [':codigo' => $ruta['codigo'], ':origen' => $ruta['origen'], ':destino' => $ruta['destino']];
            guardarPorClavePrimaria(
                $pdo,
                'SELECT codigo FROM rutas WHERE codigo = :codigo LIMIT 1',
                'INSERT INTO rutas (codigo, origen, destino) VALUES (:codigo, :origen, :destino)',
                'UPDATE rutas SET origen = :origen, destino = :destino WHERE codigo = :codigo',
                [':codigo' => $ruta['codigo']],
                $fila
            );
        }

        // 3. OPERADORES.
        foreach ($datos['operadores'] as $operador) {
            $fila = [
                ':id' => $operador['id'], ':nombre' => $operador['nombre'],
                ':ci' => $operador['ci'], ':telefono' => $operador['telefono'],
            ];
            guardarPorClavePrimaria(
                $pdo,
                'SELECT id FROM operadores WHERE id = :id LIMIT 1',
                'INSERT INTO operadores (id, nombre, ci, telefono) VALUES (:id, :nombre, :ci, :telefono)',
                'UPDATE operadores SET nombre = :nombre, ci = :ci, telefono = :telefono WHERE id = :id',
                [':id' => $operador['id']],
                $fila
            );
        }

        // 4. ENVIOS: la ruta ya existe.
        foreach ($datos['envios'] as $envio) {
            $fila = [
                ':id'           => $envio['id'],
                ':codigoRuta'   => $envio['ruta'],
                ':fechaSalida'  => validarFechaSql($envio['fechaSalida'], 'envios.fechaSalida'),
                ':fechaLlegada' => $envio['fechaLlegada'] === null
                    ? null : validarFechaSql($envio['fechaLlegada'], 'envios.fechaLlegada'),
            ];
            guardarPorClavePrimaria(
                $pdo,
                'SELECT id FROM envios WHERE id = :id LIMIT 1',
                'INSERT INTO envios (id, codigoRuta, fechaSalida, fechaLlegada) VALUES (:id, :codigoRuta, :fechaSalida, :fechaLlegada)',
                'UPDATE envios SET codigoRuta = :codigoRuta, fechaSalida = :fechaSalida, fechaLlegada = :fechaLlegada WHERE id = :id',
                [':id' => $envio['id']],
                $fila
            );
        }

        // 5. PAQUETES: dependen de envios y clientes.
        foreach ($datos['envios'] as $envio) {
            foreach ($envio['paquetes'] as $paquete) {
                $fila = [
                    ':codigoSeguimiento' => $paquete['codigoSeguimiento'],
                    ':estado'            => $paquete['estado'],
                    ':idEnvio'           => $envio['id'],
                    ':idRemitente'       => $paquete['remitente'],
                    ':idDestinatario'    => $paquete['destinatario'],
                    ':descripcion'       => $paquete['descripcion'],
                    ':peso'              => normalizarPesoParaMySQL($paquete['peso']),
                    ':unidad'            => $paquete['unidad'],
                    ':fechaCreacion'     => validarFechaSql($paquete['fechaCreacion'], 'paquetes.fechaCreacion'),
                    ':fechaEntrega'      => $paquete['fechaEntrega'] === null
                        ? null : validarFechaSql($paquete['fechaEntrega'], 'paquetes.fechaEntrega'),
                ];
                guardarPorClavePrimaria(
                    $pdo,
                    'SELECT codigoSeguimiento FROM paquetes WHERE codigoSeguimiento = :codigoSeguimiento LIMIT 1',
                    'INSERT INTO paquetes (codigoSeguimiento, estado, idEnvio, idRemitente, idDestinatario, descripcion, peso, unidad, fechaCreacion, fechaEntrega) VALUES (:codigoSeguimiento, :estado, :idEnvio, :idRemitente, :idDestinatario, :descripcion, :peso, :unidad, :fechaCreacion, :fechaEntrega)',
                    'UPDATE paquetes SET estado = :estado, idEnvio = :idEnvio, idRemitente = :idRemitente, idDestinatario = :idDestinatario, descripcion = :descripcion, peso = :peso, unidad = :unidad, fechaCreacion = :fechaCreacion, fechaEntrega = :fechaEntrega WHERE codigoSeguimiento = :codigoSeguimiento',
                    [':codigoSeguimiento' => $paquete['codigoSeguimiento']],
                    $fila
                );
            }
        }

        // 6. EVENTOS: dependen de envios y operadores.
        foreach ($datos['envios'] as $envio) {
            foreach ($envio['eventos'] as $evento) {
                $fila = [
                    ':id'          => $evento['id'],
                    ':idEnvio'     => $envio['id'],
                    ':idOperador'  => $evento['operador'],
                    ':tipo'        => $evento['tipo'],
                    ':fechaHora'   => normalizarFechaHoraParaMySQL($evento['fechaHora'], $config['timezone']),
                    ':ubicacion'   => $evento['ubicacion'],
                    ':descripcion' => $evento['descripcion'],
                ];
                guardarPorClavePrimaria(
                    $pdo,
                    'SELECT id FROM eventos WHERE id = :id LIMIT 1',
                    'INSERT INTO eventos (id, idEnvio, idOperador, tipo, fechaHora, ubicacion, descripcion) VALUES (:id, :idEnvio, :idOperador, :tipo, :fechaHora, :ubicacion, :descripcion)',
                    'UPDATE eventos SET idEnvio = :idEnvio, idOperador = :idOperador, tipo = :tipo, fechaHora = :fechaHora, ubicacion = :ubicacion, descripcion = :descripcion WHERE id = :id',
                    [':id' => $evento['id']],
                    $fila
                );
            }
        }

        // 7. TABLA PUENTE. Se reemplazan las relaciones de cada evento presente
        // en el XML para que no queden asociaciones antiguas tras una reejecución.
        $eliminarRelaciones = $pdo->prepare('DELETE FROM evento_paquete WHERE idEvento = :idEvento');
        $insertarRelacion = $pdo->prepare(
            'INSERT INTO evento_paquete (idEvento, codigoPaquete) VALUES (:idEvento, :codigoPaquete)'
        );
        foreach ($datos['envios'] as $envio) {
            foreach ($envio['eventos'] as $evento) {
                $eliminarRelaciones->execute([':idEvento' => $evento['id']]);
                foreach ($evento['paquetes'] as $codigoPaquete) {
                    $insertarRelacion->execute([
                        ':idEvento' => $evento['id'],
                        ':codigoPaquete' => $codigoPaquete,
                    ]);
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException(
            'La persistencia MySQL falló. Si la transacción había comenzado, se revirtió por completo. ' . $error->getMessage(),
            0,
            $error
        );
    }
}

// ============================================================================
// 8. EJECUCIÓN
// ============================================================================

try {
    // Evita que los valores no existentes en el servidor generen conversiones
    // inconsistentes de fecha/hora durante el mismo proceso.
    date_default_timezone_set($config['timezone']);

    // 1. Validar primero; si falla, no se extrae ni se persiste nada.
    $documento = validarXmlXsd($config['xml'], $config['xsd']);

    // 2. Extraer y normalizar.
    $datos = extraerDatosNormalizados($documento);

    // 3. Generar y guardar el JSON de inspección antes de intentar MySQL.
    $json = exportarJson($datos, $config['json']);
    echo $json . PHP_EOL;

    // 4. Persistencia opcional. En false no se instancia PDO ni se conecta.
    if ($persistirMySQL === true) {
        persistirEnMySQL($datos, $config);
        error_log('Persistencia MySQL completada correctamente.');
    } else {
        error_log('Modo de prueba: JSON generado; MySQL no fue contactado.');
    }
} catch (Throwable $error) {
    $mensaje = 'ERROR: ' . $error->getMessage() . PHP_EOL;
    if (PHP_SAPI === 'cli' && defined('STDERR')) {
        fwrite(STDERR, $mensaje);
    } else {
        error_log($mensaje);
        if (!headers_sent()) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo $mensaje;
    }
    exit(1);
}
