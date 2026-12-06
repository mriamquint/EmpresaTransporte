<?php
declare(strict_types=1);

// Prototipo inicial
//Carga y validación del XML contra el XSD

$config = [
    'xml'      => getenv('XML_PATH') ?: (__DIR__ . '/Esquema_XML.xml'),
    'xsd'      => getenv('XSD_PATH') ?: (__DIR__ . '/Esquema_XSD.xsd'),
    'timezone' => getenv('APP_TIMEZONE') ?: 'America/Caracas',
];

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

        // También validamos que el XSD cargue limpio antes de usarlo.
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

        // Validamos contra la ruta del XSD configurada, no la del atributo del XML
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

try {
    date_default_timezone_set($config['timezone']);

    $documento = validarXmlXsd($config['xml'], $config['xsd']);

    // Salida temporal mientras solo probamos la validación.
    echo 'XML válido contra el XSD (' . $documento->documentElement->tagName . ').' . PHP_EOL;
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