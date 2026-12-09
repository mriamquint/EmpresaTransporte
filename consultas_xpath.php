<?php
libxml_use_internal_errors(true);

$xml = new DOMDocument();
$xml->resolveExternals = false;
$xml->substituteEntities = false;
$xml->load('Esquema_XML.xml', LIBXML_NONET);

$xpath = new DOMXPath($xml);

echo "=== RESULTADOS DE LAS CONSULTAS XPATH ===\n\n";

echo "1. Envios con un solo evento (caso del reto):\n";
$query1 = $xpath->query("//envio[count(eventos/evento) = 1]/@id");
foreach ($query1 as $nodo) {
    echo "- " . $nodo->nodeValue . "\n";
}

echo "\n2. Paquetes con estado ENTREGADO:\n";
$query2 = $xpath->query("//paquete[@estado='ENTREGADO']");
foreach ($query2 as $nodo) {
    echo "- " . $nodo->getAttribute('codigoSeguimiento') . "\n";
}

echo "\n3. Eventos que afectaron al paquete PQT_04:\n";
$query3 = $xpath->query("//evento[contains(concat(' ', normalize-space(@paquetes), ' '), ' PQT_04 ')]/@id");
foreach ($query3 as $nodo) {
    echo "- Evento: " . $nodo->nodeValue . "\n";
}