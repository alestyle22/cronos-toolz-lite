<?php
/**
 * xlsx_read_lib.php — Lector chico de planillas .xlsx con ZipArchive (sin librerías): la primera hoja como filas de texto.
 * Lo usa el importador (importar/parsers/monday.php y csv.php). El escritor es ev_xlsx (eventos/).
 * Lee xl/sharedStrings.xml y la primera hoja del libro (por xl/workbook.xml; si no, xl/worksheets/sheet1.xml).
 * Las celdas vacías del medio se completan con '' para que cada valor quede en su columna.
 * Los números quedan como texto ("45000", "3.5"); las fechas de Excel llegan como número de serie: xlsx_date() las convierte.
 */

const XLSX_MAX_XML = 80 * 1048576;   // una hoja más grande que esto (descomprimida) no se lee: protege de los zip bomb

/** Filas de la primera hoja (o la $sheet, contando desde 1). Lanza RuntimeException si no es un .xlsx válido. */
function xlsx_read(string $path, int $sheet = 1, int $maxRows = 50000): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('El servidor no tiene ZipArchive para leer planillas.');
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new RuntimeException('No se pudo abrir la planilla: ¿es un .xlsx?');
    try {
        $strings = xlsx__strings($z);
        $sheetPath = xlsx__sheet_path($z, $sheet);
        $st = $z->statName($sheetPath);
        if (!$st) throw new RuntimeException('La planilla no tiene hojas.');
        if ((int)$st['size'] > XLSX_MAX_XML) throw new RuntimeException('La planilla es demasiado grande.');
        $xml = $z->getFromName($sheetPath);
        if ($xml === false) throw new RuntimeException('No se pudo leer la hoja.');
    } finally { $z->close(); }
    return xlsx__rows($xml, $strings, $maxRows);
}

/** Número de serie de Excel (días desde 1899-12-30) a 'Y-m-d' o 'Y-m-d H:i:s'; null si no parece una fecha. */
function xlsx_date($v): ?string {
    if (!is_numeric($v)) return null;
    $f = (float)$v;
    if ($f < 20000 || $f > 80000) return null;   // 1954 … 2119: fuera de eso es un número cualquiera
    $ts = (int)round(($f - 25569) * 86400);
    return fmod($f, 1.0) > 0.00001 ? gmdate('Y-m-d H:i:s', $ts) : gmdate('Y-m-d', $ts);
}

function xlsx__xml(string $s): ?SimpleXMLElement {
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    return $x ?: null;
}

function xlsx__strings(ZipArchive $z): array {
    $st = $z->statName('xl/sharedStrings.xml');
    if (!$st) return [];
    if ((int)$st['size'] > XLSX_MAX_XML) throw new RuntimeException('La planilla es demasiado grande.');
    $x = xlsx__xml((string)$z->getFromName('xl/sharedStrings.xml'));
    if (!$x) return [];
    $out = [];
    foreach ($x->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $si) $out[] = xlsx__si_text($si);
    return $out;
}

/** Texto de un <si> o <is>: <t> directo o la suma de los <r><t> (texto con formato). */
function xlsx__si_text(SimpleXMLElement $si): string {
    $m = $si->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    if (isset($m->t)) return (string)$m->t;
    $s = '';
    foreach ($m->r as $r) $s .= (string)$r->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->t;
    return $s;
}

function xlsx__sheet_path(ZipArchive $z, int $n): string {
    $wb = $z->getFromName('xl/workbook.xml'); $rels = $z->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false && ($w = xlsx__xml($wb)) && ($r = xlsx__xml($rels))) {
        $sheets = $w->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->sheets;
        $i = 0; $rid = null;
        if ($sheets) foreach ($sheets->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main') as $s) {
            if (++$i === $n) { $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id']; break; }
        }
        if ($rid) foreach ($r->children('http://schemas.openxmlformats.org/package/2006/relationships') as $rel) {
            if ((string)$rel['Id'] !== $rid) continue;
            $t = ltrim(str_replace('\\', '/', (string)$rel['Target']), '/');
            $t = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
            if (strpos($t, '..') === false && $z->statName($t)) return $t;
        }
    }
    return 'xl/worksheets/sheet' . $n . '.xml';
}

/** Índice de columna (0 = A) de una referencia como "AB12". */
function xlsx_col(string $ref): int {
    $n = 0;
    for ($i = 0, $l = strlen($ref); $i < $l && ctype_alpha($ref[$i]); $i++) $n = $n * 26 + (ord(strtoupper($ref[$i])) - 64);
    return max(0, $n - 1);
}

function xlsx__rows(string $xml, array $strings, int $maxRows): array {
    $r = new XMLReader();
    if (!$r->XML($xml, null, LIBXML_NONET)) throw new RuntimeException('No se pudo leer la hoja.');
    $rows = []; $row = null; $rowNum = 0; $dom = new DOMDocument();
    while (@$r->read()) {
        if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row') {
            $num = (int)$r->getAttribute('r') ?: $rowNum + 1;
            while ($rowNum + 1 < $num && count($rows) < $maxRows) { $rows[] = []; $rowNum++; }   // filas vacías salteadas en el XML
            if (count($rows) >= $maxRows) break;
            $row = []; $rowNum = $num;
            if ($r->isEmptyElement) { $rows[] = []; $row = null; }
            continue;
        }
        if ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'row' && $row !== null) {
            $rows[] = $row; $row = null; continue;
        }
        if ($row !== null && $r->nodeType === XMLReader::ELEMENT && $r->localName === 'c') {
            $col = ($ref = $r->getAttribute('r')) ? xlsx_col($ref) : count($row);
            $type = (string)$r->getAttribute('t');
            $val = '';
            if (!$r->isEmptyElement) {
                $node = @$r->expand($dom);
                if ($node) {
                    $sx = simplexml_import_dom($node);
                    $m = $sx->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                    if ($type === 'inlineStr' && isset($m->is)) $val = xlsx__si_text($m->is);
                    elseif (isset($m->v)) {
                        $v = (string)$m->v;
                        $val = $type === 's' ? ($strings[(int)$v] ?? '') : ($type === 'b' ? ($v === '1' ? 'TRUE' : 'FALSE') : $v);
                    }
                }
                // expand() no avanza: el contenido de la celda se sigue leyendo, pero no tiene <c> ni <row>
            }
            while (count($row) < $col) $row[] = '';
            $row[$col] = $val;
        }
    }
    $r->close();
    // Sin las filas vacías del final
    while ($rows && !array_filter(end($rows), fn($v) => trim((string)$v) !== '')) array_pop($rows);
    return $rows;
}
