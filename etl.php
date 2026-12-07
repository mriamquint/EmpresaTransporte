<?php
declare(strict_types=1);

// Interruptor de seguridad: en false valida y genera JSON sin conectar a MySQL.
$persistirMySQL = false;

// Configuración de rutas, credenciales MySQL y zona horaria.
$config = [
    'xml'        => getenv('XML_PATH') ?: (__DIR__ . '/Esquema_XML.xml'),
    'xsd'        => getenv('XSD_PATH') ?: (__DIR__ . '/Esquema_XSD.xsd'),
    // Con "-" se omite el archivo y solo se imprime por stdout.
    'json'       => getenv('JSON_OUTPUT_PATH') ?: (__DIR__ . '/salida_empresaTransporte.json'),
    'db_host'    => getenv('DB_HOST') ?: '127.0.0.1',
    'db_port'    => getenv('DB_PORT') ?: '3306',
    'db_name'    => getenv('DB_NAME') ?: 'empresaTransporte_db',
    'db_user'    => getenv('DB_USER') ?: 'root',
    'db_pass'    => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
    'db_charset' => 'utf8mb4',
    'timezone'   => getenv('APP_TIMEZONE') ?: 'America/Caracas',
];

// --- Validación XML/XSD ---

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

/** @return LibXMLError[] */
function consumirErroresLibxml(): array
{
    $errores = libxml_get_errors();
    libxml_clear_errors();
    return $errores;
}

// Carga XML y XSD bloqueando red, DTD y entidades externas.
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

        // Validamos que el XSD cargue limpio antes de usarlo.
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

        // Se valida contra la ruta configurada, no contra la que declare el XML.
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

// --- Utilidades para leer nodos y atributos del DOM ---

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

/** @return string[] Separa un atributo IDREFS en una lista de códigos. */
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

// --- Extracción XML -> arreglos PHP normalizados ---

// Recorremos cada colección de forma explícita para conservar arreglos incluso con 1 elemento.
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

    // Clientes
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

    // Rutas
    $contenedorRutas = obtenerHijo($raiz, 'rutas');
    foreach (obtenerHijos($contenedorRutas, 'ruta') as $rutaXml) {
        $datos['rutas'][] = [
            'codigo'  => atributoObligatorio($rutaXml, 'codigo'),
            'origen'  => textoHijo($rutaXml, 'origen'),
            'destino' => textoHijo($rutaXml, 'destino'),
        ];
    }

    // Envíos, paquetes y eventos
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

    // Operadores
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

// Verifica que cada IDREF apunte al tipo de entidad y al envío que corresponde.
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

// --- Exportación a JSON ---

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

// --- Validación y normalización de tipos para MySQL ---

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

// Valida formato DECIMAL(10,2) y devuelve cadena para evitar imprecisión de float.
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

// Convierte ISO-8601 a DATETIME en la zona configurada, rechazando microsegundos.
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
    // Cuenta caracteres UTF-8 sin depender de mbstring.
    $cantidad = preg_match_all('/./us', $valor, $coincidencias);
    if ($cantidad === false) {
        throw new RuntimeException("El campo {$campo} contiene texto que no es UTF-8 válido.");
    }
    if ($cantidad > $maximo) {
        throw new RuntimeException("El campo {$campo} supera el máximo de {$maximo} caracteres definido en SQL.");
    }
}

// Verifica longitudes, pesos y fechas antes de iniciar la carga en MySQL.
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

// --- Conexión PDO y utilidades de persistencia ---

// Consulta por PK antes de decidir entre INSERT o UPDATE para evitar conflictos con otras UNIQUE.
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

// --- Ejecución ---

try {
    date_default_timezone_set($config['timezone']);

    $documento = validarXmlXsd($config['xml'], $config['xsd']);
    $datos = extraerDatosNormalizados($documento);

    $json = exportarJson($datos, $config['json']);
    echo $json . PHP_EOL;

    // Verificamos compatibilidad con las columnas SQL antes de activar la carga.
    validarCompatibilidadSql($datos, $config['timezone']);

    if ($persistirMySQL === true) {
        crearConexionPDO($config);
        error_log('Conexión PDO verificada; carga de tablas pendiente.');
    } else {
        error_log('Modo de prueba: JSON generado y compatibilidad SQL verificada; MySQL no fue contactado.');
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