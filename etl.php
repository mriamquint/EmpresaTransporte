<?php
declare(strict_types=1);

// Configuración de rutas y zona horaria.
$config = [
    'xml'      => getenv('XML_PATH') ?: (__DIR__ . '/Esquema_XML.xml'),
    'xsd'      => getenv('XSD_PATH') ?: (__DIR__ . '/Esquema_XSD.xsd'),
    // Con "-" se omite el archivo y solo se imprime por stdout.
    'json'     => getenv('JSON_OUTPUT_PATH') ?: (__DIR__ . '/salida_empresaTransporte.json'),
    'timezone' => getenv('APP_TIMEZONE') ?: 'America/Caracas',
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

// --- Ejecución ---

try {
    date_default_timezone_set($config['timezone']);

    $documento = validarXmlXsd($config['xml'], $config['xsd']);
    $datos = extraerDatosNormalizados($documento);

    $json = exportarJson($datos, $config['json']);
    echo $json . PHP_EOL;
    error_log('Modo de prueba: JSON generado; MySQL no fue contactado.');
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