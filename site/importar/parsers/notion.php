<?php
/**
 * importar/parsers/notion.php — ZIP que exporta Notion de una base de datos (⋯ › Exportar › Markdown y CSV, con subpáginas).
 * Adentro: "Tareas <hash>.csv" (y en las exportaciones nuevas "Tareas <hash>_all.csv", con todas las filas) y una carpeta
 * "Tareas <hash>/" con un .md por fila ("Nombre <hash>.md") que tiene el contenido de la página. A veces el .zip trae otro .zip adentro.
 * El ZIP no se descomprime en disco (como lp_import_upload, pero leyendo en memoria): solo .csv y .md, con tope de cantidad y tamaño.
 * El contenido de cada página pasa a la descripción (sin el título ni las propiedades que ya están en columnas).
 * Las relaciones "Parent item" / "Tarea principal" vienen como "Nombre (https://www.notion.so/…)": se resuelven por nombre.
 */
const IMP_ZIP_MAX_FILES = 3000;
const IMP_ZIP_MAX_TOTAL = 150 * 1048576;
const IMP_ZIP_MAX_FILE = 30 * 1048576;

function imp_parse_notion(string $path, string $name): array {
    $files = imp_zip_texts($path, ['csv', 'md'], 1);
    $csvs = array_filter(array_keys($files), fn($f) => str_ends_with(strtolower($f), '.csv'));
    if (!$csvs) throw new ImpError('El .zip no tiene ningún CSV: en Notion elegí exportar como "Markdown y CSV".');
    // La base principal: la menos anidada; entre iguales, la "_all" (trae todas las filas, no solo las de la vista)
    usort($csvs, fn($a, $b) => [substr_count($a, '/'), !str_ends_with(strtolower($a), '_all.csv'), $a] <=> [substr_count($b, '/'), !str_ends_with(strtolower($b), '_all.csv'), $b]);
    $csv = $csvs[0];
    [$head, $rows] = imp_csv_parse($files[$csv]);
    // Páginas: "<carpeta de la base>/<Nombre> <hash>.md" → contenido
    $pages = [];
    foreach ($files as $f => $txt) {
        if (!str_ends_with(strtolower($f), '.md')) continue;
        $base = preg_replace('/\s+[0-9a-f]{32}\.md$/i', '', basename($f));
        $base = preg_replace('/\.md$/i', '', $base);
        $pages[imp_norm($base)] = $pages[imp_norm($base)] ?? imp_notion_body($txt, $head);
    }
    $ti = imp_guess_map($head)['title'];
    if ($ti === '') $ti = '0';   // en Notion la primera columna siempre es el título
    $extra = [];
    foreach ($rows as $i => $r) {
        $page = $pages[imp_norm((string)($r[(int)$ti] ?? ''))] ?? '';
        if ($page !== '') $extra[$i]['page'] = $page;
    }
    // La descripción sale de la página: se suma como columna para poder elegirla
    if ($extra) {
        $head[] = 'Contenido de la página';
        foreach ($rows as $i => &$r) $r[] = $extra[$i]['page'] ?? '';
        unset($r);
    }
    $guess = imp_guess_map($head, ['title' => $head[(int)$ti]] + ($extra ? ['description' => 'Contenido de la página'] : []));
    // Notion: "Parent item", "Tarea principal" o "Sub-item of"
    foreach ($head as $i => $h) if ($guess['parent'] === '' && preg_match('/^(parent item|tarea principal|elemento principal|sub-?item of)$/i', $h)) $guess['parent'] = (string)$i;
    return ['kind' => 'table', 'board' => imp_board_from_file(basename($csv)) ?: imp_board_from_file($name), 'head' => $head, 'rows' => $rows, 'extra' => [], 'guess' => $guess];
}

/** Texto de una página de Notion sin el "# Título" ni el bloque de propiedades de arriba ("Estado: Hecho"). */
function imp_notion_body(string $md, array $head): string {
    $md = imp_utf8($md);
    $lines = preg_split('/\r?\n/', $md);
    if ($lines && preg_match('/^#\s+/', $lines[0])) array_shift($lines);
    $props = array_map('mb_strtolower', $head);
    while ($lines && (trim($lines[0]) === '' || (preg_match('/^([^:]{1,60}):\s/u', $lines[0], $m) && in_array(mb_strtolower(trim($m[1])), $props, true)))) array_shift($lines);
    return trim(implode("\n", $lines));
}

/**
 * Archivos de texto de un .zip, leídos en memoria: [ruta => contenido]. Solo las extensiones pedidas, sin __MACOSX ni rutas con "..".
 * Si adentro hay .zip (Notion parte las exportaciones grandes), se abren hasta $depth niveles.
 */
function imp_zip_texts(string $path, array $exts, int $depth = 0, array &$budget = null): array {
    if (!class_exists('ZipArchive')) throw new ImpError('El servidor no tiene ZipArchive para abrir el .zip.');
    if ($budget === null) $budget = ['files' => 0, 'bytes' => 0];
    $z = new ZipArchive();
    if ($z->open($path) !== true) throw new ImpError('No se pudo abrir el .zip.');
    $out = []; $inner = [];
    try {
        if ($z->numFiles > IMP_ZIP_MAX_FILES) throw new ImpError('El .zip tiene demasiados archivos.');
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            if (!$st || str_ends_with($st['name'], '/')) continue;
            $n = str_replace('\\', '/', $st['name']);
            if (str_starts_with($n, '__MACOSX/') || str_contains('/' . $n . '/', '/../') || str_starts_with($n, '/')) continue;
            $e = strtolower(pathinfo($n, PATHINFO_EXTENSION));
            if (!in_array($e, $exts, true) && !($e === 'zip' && $depth > 0)) continue;
            if ((int)$st['size'] > IMP_ZIP_MAX_FILE) continue;
            if (++$budget['files'] > IMP_ZIP_MAX_FILES || ($budget['bytes'] += (int)$st['size']) > IMP_ZIP_MAX_TOTAL) throw new ImpError('El contenido del .zip es demasiado grande.');
            $data = $z->getFromIndex($i);
            if ($data === false) continue;
            if ($e === 'zip') $inner[$n] = $data; else $out[$n] = $data;
        }
    } finally { $z->close(); }
    foreach ($inner as $n => $data) {
        $tmp = tempnam(sys_get_temp_dir(), 'impz');
        try { file_put_contents($tmp, $data); foreach (imp_zip_texts($tmp, $exts, $depth - 1, $budget) as $k => $v) $out[$n . '/' . $k] = $v; }
        finally { @unlink($tmp); }
    }
    return $out;
}
