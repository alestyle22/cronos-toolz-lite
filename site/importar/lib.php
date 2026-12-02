<?php
/**
 * importar/lib.php — Importador de Cronos (Admin › Importar): trae tableros, tareas, subtareas, pasos, comentarios, etiquetas,
 * proyectos, hitos y clientes desde Trello, Asana, ClickUp, Jira, Monday, Notion o una planilla cualquiera. Doc: toolz/IMPORTAR.md
 *
 * Cómo va:
 *   1. imp_parse(): cada origen (parsers/*.php) devuelve "native" (ya en el formato común, como Trello) o "table" (encabezados
 *      y filas, con columnas adivinadas que la persona corrige). imp_common() arma el formato común con el mapa de columnas.
 *   2. imp_analyze(): estados, personas, clientes y proyectos que trae, con la equivalencia adivinada.
 *   3. imp_plan(): la prueba (no escribe nada). imp_start() guarda las decisiones; imp_step() importa de a IMP_CHUNK tareas.
 *   4. imp_undo(): borra solo lo que creó esa tanda (g7_imp_map).
 * Se inserta directo y en silencio: sin tk_notify ni wk_task_events (nada de avisos ni automatizaciones); la actividad queda
 * como 'imported' y se marcan los recordatorios de vencimiento para que tk_run_reminders no mande "se venció" por tareas viejas.
 * Volver a importar el mismo archivo no duplica: cada cosa creada queda en g7_imp_map con su id de origen.
 */
require_once __DIR__ . '/../trabajo/lib.php';
require_once __DIR__ . '/../xlsx_read_lib.php';
foreach (['trello', 'asana', 'clickup', 'jira', 'monday', 'notion', 'csv'] as $_imp_p) require_once __DIR__ . '/parsers/' . $_imp_p . '.php';
unset($_imp_p);

const IMP_CHUNK = 200;                       // tareas por pedido
const IMP_MAX_BYTES = 25 * 1048576;          // archivo subido
const IMP_MAX_ROWS = 20000;                  // filas / tareas por importación
if (!defined('IMP_DIR')) define('IMP_DIR', __DIR__ . '/../_private/importar');   // archivo ya leído, entre un paso y otro

class ImpError extends RuntimeException {}

const IMP_SOURCES = [
    'trello'  => ['name' => 'Trello',  'ext' => ['json'], 'icon' => 'fa-brands fa-trello', 'color' => '#0079bf', 'kind' => 'JSON del tablero',
        'help' => 'Abrí el tablero en Trello › menú (⋯) › Imprimir, exportar y compartir › Exportar como JSON. Guardá la página que se abre como archivo .json y subilo acá.'],
    'asana'   => ['name' => 'Asana',   'ext' => ['csv'], 'icon' => 'fa-solid fa-circle-nodes', 'color' => '#f06a6a', 'kind' => 'CSV del proyecto',
        'help' => 'En el proyecto de Asana, tocá la flecha al lado del nombre › Exportar o sincronizar › CSV. Trae tareas, subtareas, secciones, responsables, fechas y etiquetas.'],
    'clickup' => ['name' => 'ClickUp', 'ext' => ['csv'], 'icon' => 'fa-solid fa-arrow-up-right-dots', 'color' => '#7b68ee', 'kind' => 'CSV',
        'help' => 'En la lista o el espacio: ⋯ › Exportar › CSV, con "Todas las columnas" y las tareas cerradas. Trae estados, subtareas, checklists y comentarios.'],
    'jira'    => ['name' => 'Jira',    'ext' => ['csv'], 'icon' => 'fa-brands fa-jira', 'color' => '#2684ff', 'kind' => 'CSV (todos los campos)',
        'help' => 'En Jira: Filtros › Ver todas las incidencias, filtrá el proyecto y usá Exportar › Exportar Excel CSV (todos los campos). Trae subtareas, etiquetas, comentarios y adjuntos como links.'],
    'monday'  => ['name' => 'Monday',  'ext' => ['xlsx'], 'icon' => 'fa-solid fa-table-cells-large', 'color' => '#ff3d57', 'kind' => 'Excel (.xlsx)',
        'help' => 'En el tablero de Monday: menú (⋯) › Más acciones › Exportar tablero a Excel. Subí el .xlsx tal cual: trae grupos, elementos y subelementos.'],
    'notion'  => ['name' => 'Notion',  'ext' => ['zip'], 'icon' => 'fa-solid fa-n', 'color' => '#37352f', 'kind' => 'ZIP con los CSV',
        'help' => 'En la base de datos de Notion: ⋯ › Exportar › formato "Markdown y CSV", con "Incluir subpáginas". Subí el .zip tal como lo baja Notion (sin descomprimir).'],
    'csv'     => ['name' => 'Excel o CSV', 'ext' => ['xlsx', 'csv'], 'icon' => 'fa-solid fa-file-csv', 'color' => '#16a34a', 'kind' => 'Excel o CSV',
        'help' => 'Cualquier planilla con una fila de encabezados y una tarea por fila (Excel .xlsx o CSV). En el paso siguiente elegís qué columna es cada cosa.'],
];

/** Campos a los que se puede llevar una columna de planilla. */
const IMP_FIELDS = [
    'title' => 'Título', 'description' => 'Descripción', 'status' => 'Estado', 'assignees' => 'Responsables', 'assignee_email' => 'Email del responsable',
    'due' => 'Vencimiento', 'start' => 'Inicio', 'priority' => 'Prioridad', 'labels' => 'Etiquetas', 'client' => 'Cliente', 'project' => 'Proyecto',
    'milestone' => 'Hito', 'parent' => 'Es subtarea de', 'ext_id' => 'ID en el origen', 'created' => 'Fecha de creación', 'completed' => 'Fecha en que se terminó',
    'links' => 'Links',
];
const IMP_GUESS = [
    'ext_id' => '/^(task id|issue id|item id( \(auto generated\))?|id|id de (la )?tarea|id del elemento)$/iu',
    'title' => '/^(name|task name|summary|t[ií]tulo|nombre|tarea|task|item|elemento|title|resumen|asunto)$/iu',
    'description' => '/^(notes|description|descripci[oó]n|task content|content|notas|detalle|detalles|details)$/iu',
    'status' => '/^(status|estado|section\/column|secci[oó]n\/columna|section|column|etapa|stage)$/iu',
    'assignees' => '/^(assignee|assignees|assigned to|responsable|responsables|person|people|owner|persona|personas|asignad[oa]s?|asignad[oa] a)$/iu',
    'assignee_email' => '/^(assignee email|email del responsable|email|e-mail|correo)$/iu',
    'due' => '/^(due date|due|deadline|fecha l[ií]mite|vencimiento|vence|date|fecha|fecha de entrega|entrega|timeline|end date)$/iu',
    'start' => '/^(start date|start|inicio|fecha de inicio|custom field \(start date\))$/iu',
    'priority' => '/^(priority|prioridad)$/iu',
    'labels' => '/^(tags|labels|etiquetas|tag|label|etiqueta)$/iu',
    'client' => '/^(client|cliente|customer|cuenta|account|marca|brand)$/iu',
    'project' => '/^(projects|project|project name|proyecto|proyectos)$/iu',
    'milestone' => '/^(milestone|hito|sprint|fix versions?|fix version\/s)$/iu',
    'parent' => '/^(parent task|parent id|parent|tarea principal|tarea padre|parent item|subtarea de|es subtarea de)$/iu',
    'created' => '/^(created at|created|date created|fecha de creaci[oó]n|creado|creada|creaci[oó]n|created time)$/iu',
    'completed' => '/^(completed at|completed|resolved|date closed|done date|fecha de cierre|terminad[oa] el|completad[oa]|fecha de finalizaci[oó]n)$/iu',
    'links' => '/^(links?|urls?|enlaces?|attachments?|adjuntos?)$/iu',
];
const IMP_DONE_RX = '/\b(done|complete|completed|completad[oa]s?|closed|cerrad[oa]s?|resuelt[oa]s?|resolved|finalizad[oa]s?|terminad[oa]s?|hech[oa]s?|list[oa]s?|entregad[oa]s?|archivad[oa]s?|aprobad[oa]s?)\b/iu';
const IMP_PALETTE = ['#8b8b94', '#3b82f6', '#f59e0b', '#a855f7', '#06b6d4', '#ec4899', '#84cc16', '#f97316', '#22c55e', '#ef4444'];

// ── Tablas ──────────────────────────────────────────────

function imp_install(PDO $db): void {
    static $done = false; if ($done) return; $done = true;
    wk_install($db);
    if ($db->query("SELECT cfg_value FROM g7_config WHERE cfg_key = 'import_schema'")->fetchColumn() === '1') return;
    $db->exec("CREATE TABLE IF NOT EXISTS g7_imp_batches (
        id INT AUTO_INCREMENT PRIMARY KEY, source VARCHAR(20) NOT NULL, file_name VARCHAR(200) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL DEFAULT 'preview', board_id INT NULL, total INT NOT NULL DEFAULT 0, done_n INT NOT NULL DEFAULT 0,
        opts LONGTEXT NULL, stats LONGTEXT NULL, error VARCHAR(500) NOT NULL DEFAULT '',
        created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, finished_at DATETIME NULL, undone_at DATETIME NULL,
        KEY status (status)
    ) DEFAULT CHARSET=utf8mb4");
    // Lo que creó cada tanda: así no se duplica al volver a importar y "Deshacer" borra solo eso
    $db->exec("CREATE TABLE IF NOT EXISTS g7_imp_map (
        id INT AUTO_INCREMENT PRIMARY KEY, batch_id INT NOT NULL, source VARCHAR(20) NOT NULL, ext_type VARCHAR(20) NOT NULL, ext_id VARCHAR(190) NOT NULL,
        local_type VARCHAR(20) NOT NULL, local_id VARCHAR(64) NOT NULL,
        KEY batch_id (batch_id), KEY ext (source, ext_type, ext_id), KEY local (local_type, local_id)
    ) DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT INTO g7_config (cfg_key, cfg_value) VALUES ('import_schema', '1') ON DUPLICATE KEY UPDATE cfg_value = '1'");
}

// ── Utilidades ──────────────────────────────────────────

function imp_str($v, int $max): string { return mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v) ?? ''), 0, $max); }
function imp_norm(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'ç' => 'c', 'ã' => 'a', 'õ' => 'o', 'â' => 'a', 'ê' => 'e', 'ô' => 'o']);
    return trim(preg_replace('/\s+/', ' ', $s));
}
/** Texto a UTF-8 (las planillas de Excel en español suelen venir en Windows-1252). */
function imp_utf8(string $s): string {
    $s = preg_replace('/^\xEF\xBB\xBF/', '', $s);
    if (str_starts_with($s, "\xFF\xFE") || str_starts_with($s, "\xFE\xFF")) return (string)mb_convert_encoding(substr($s, 2), 'UTF-8', str_starts_with($s, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
    return mb_check_encoding($s, 'UTF-8') ? $s : (string)mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}
/** Lista de nombres en una celda: "[Ana, Juan]", "Ana; Juan", "Ana | Juan" o uno por línea. */
function imp_list(string $v): array {
    $v = trim($v);
    if ($v === '') return [];
    if ($v[0] === '[' && is_array($j = json_decode($v, true))) $parts = array_map(fn($x) => is_array($x) ? (string)($x['name'] ?? $x['username'] ?? $x['email'] ?? '') : (string)$x, $j);
    else $parts = preg_split('/\s*[,;|\n]\s*/', trim($v, '[]'));
    return array_values(array_unique(array_filter(array_map(fn($x) => imp_str(trim((string)$x, " \t\"'"), 120), $parts), fn($x) => $x !== '')));
}

const IMP_MONTHS = ['jan' => 1, 'ene' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'ago' => 8,
    'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12, 'dic' => 12];

/**
 * Fecha en cualquiera de los formatos de los orígenes → 'Y-m-d H:i:s' (null si no se entiende).
 * ISO, d/m/Y (por defecto día/mes, como en Argentina; mes/día si el segundo número pasa de 12), milisegundos de ClickUp,
 * serie de Excel, "12/Mar/24 10:15 AM" de Jira, "March 12, 2024" de Notion y rangos "A → B" (toma el último con $last).
 */
function imp_date($v, bool $last = false): ?string {
    $s = trim((string)$v);
    if ($s === '' || $s === '-' || strcasecmp($s, 'null') === 0) return null;
    if (preg_match('/\s(→|->)\s/u', $s)) { $p = preg_split('/\s(?:→|->)\s/u', $s); $s = trim($last ? end($p) : $p[0]); }
    $ok = function (int $y, int $m, int $d, int $h = 0, int $i = 0, int $sec = 0): ?string {
        if ($y < 100) $y += 2000;
        if ($y < 1970 || $y > 2100 || !checkdate($m, $d, $y)) return null;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $m, $d, min($h, 23), min($i, 59), min($sec, 59));
    };
    $hm = function (string $rest): array {
        if (!preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([ap]\.?\s?m\.?)?/i', $rest, $m)) return [0, 0, 0];
        $h = (int)$m[1]; $ap = strtolower(str_replace(['.', ' '], '', $m[4] ?? ''));
        if ($ap === 'pm' && $h < 12) $h += 12; if ($ap === 'am' && $h === 12) $h = 0;
        return [$h, (int)$m[2], (int)($m[3] ?? 0)];
    };
    if (preg_match('/^\d{12,13}$/', $s)) return date('Y-m-d H:i:s', (int)floor((int)$s / 1000));    // ClickUp: milisegundos
    if (preg_match('/^\d{9,10}$/', $s)) return date('Y-m-d H:i:s', (int)$s);
    if (preg_match('/^\d{5}(\.\d+)?$/', $s) && ($x = xlsx_date($s))) return strlen($x) === 10 ? $x . ' 00:00:00' : $x;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ](.*))?$/', $s, $m)) {
        if (!empty($m[4]) && preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $m[4]) && ($ts = strtotime($s)) !== false) return date('Y-m-d H:i:s', $ts);
        return $ok((int)$m[1], (int)$m[2], (int)$m[3], ...$hm($m[4] ?? ''));
    }
    if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})(.*)$/', $s, $m)) {
        [$a, $b] = [(int)$m[1], (int)$m[2]];
        [$d, $mo] = $b > 12 ? [$b, $a] : [$a, $b];
        return $ok((int)$m[3], $mo, $d, ...$hm($m[4]));
    }
    if (preg_match('/^(\d{1,2})[\/ -]([a-zA-Z]{3})[a-zA-Z]*\.?[\/ -](\d{2,4})(.*)$/u', $s, $m) && isset(IMP_MONTHS[strtolower($m[2])]))
        return $ok((int)$m[3], IMP_MONTHS[strtolower($m[2])], (int)$m[1], ...$hm($m[4]));
    if (preg_match('/^([a-zA-Z]{3})[a-zA-Z]*\.?\s+(\d{1,2}),?\s+(\d{4})(.*)$/u', $s, $m) && isset(IMP_MONTHS[strtolower($m[1])]))
        return $ok((int)$m[3], IMP_MONTHS[strtolower($m[1])], (int)$m[2], ...$hm($m[4]));
    if (preg_match('/^(\d{1,2})\s+de\s+([a-záéíóú]+)\s+de\s+(\d{4})/iu', $s, $m) && isset(IMP_MONTHS[mb_substr(imp_norm($m[2]), 0, 3)]))
        return $ok((int)$m[3], IMP_MONTHS[mb_substr(imp_norm($m[2]), 0, 3)], (int)$m[1]);
    $ts = strtotime($s);
    return $ts !== false && $ts > 0 ? date('Y-m-d H:i:s', $ts) : null;
}
function imp_day($v, bool $last = false): ?string { $d = imp_date($v, $last); return $d ? substr($d, 0, 10) : null; }

/** CSV a [encabezados, filas]. Adaptado de lk_csv_parse (linkstats/lib.php), que no se usa para no depender de linkstats. */
function imp_csv_parse(string $text, int $maxRows = IMP_MAX_ROWS): array {
    $text = imp_utf8($text);
    $first = '';
    // La primera línea "de verdad": un encabezado puede tener saltos de línea entre comillas
    $q = false; for ($i = 0, $l = min(strlen($text), 20000); $i < $l; $i++) { $ch = $text[$i]; if ($ch === '"') $q = !$q; elseif (!$q && ($ch === "\n" || $ch === "\r")) break; $first .= $ch; }
    $sep = ','; $best = -1; foreach ([',', ';', "\t"] as $s) if (($c = substr_count($first, $s)) > $best) { $best = $c; $sep = $s; }
    $fh = fopen('php://temp', 'w+'); fwrite($fh, $text); rewind($fh);
    $head = null; $rows = [];
    while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
        if ($r === [null] || !array_filter($r, fn($x) => trim((string)$x) !== '')) continue;
        if ($head === null) { $head = array_map(fn($h) => imp_str($h, 120), $r); continue; }
        if (count($rows) >= $maxRows) throw new ImpError('El archivo tiene más de ' . number_format($maxRows, 0, ',', '.') . ' filas: partilo en partes.');
        $rows[] = array_map('strval', array_pad(array_slice($r, 0, count($head)), count($head), ''));
    }
    fclose($fh);
    if (!$head) throw new ImpError('El archivo está vacío.');
    return [$head, $rows];
}

/** Columna → campo, por el nombre del encabezado. $over: lo que el parser ya sabe de su formato (campo => nombre exacto de columna). */
function imp_guess_map(array $head, array $over = []): array {
    $m = array_fill_keys(array_keys(IMP_FIELDS), '');
    $used = [];
    foreach ($over as $f => $name) { $i = array_search($name, $head, true); if ($i !== false) { $m[$f] = (string)$i; $used[$i] = true; } }
    foreach (IMP_GUESS as $f => $rx) {
        if ($m[$f] !== '') continue;
        foreach ($head as $i => $h) if (!isset($used[$i]) && preg_match($rx, trim($h))) { $m[$f] = (string)$i; $used[$i] = true; break; }
    }
    return $m;
}

/** Encabezados sin repetir: "Labels", "Labels (2)"… (Jira repite columnas). */
function imp_unique_head(array $head): array {
    $seen = []; $out = [];
    foreach ($head as $h) { $k = mb_strtolower($h); $seen[$k] = ($seen[$k] ?? 0) + 1; $out[] = $seen[$k] > 1 ? $h . ' (' . $seen[$k] . ')' : $h; }
    return $out;
}

// ── Leer el archivo ─────────────────────────────────────

/** Lee el archivo subido con el parser del origen. Devuelve 'native' (formato común) o 'table'. */
function imp_parse(string $source, string $path, string $name): array {
    if (!isset(IMP_SOURCES[$source])) throw new ImpError('Elegí de dónde viene el archivo.');
    if (!is_file($path)) throw new ImpError('No llegó el archivo.');
    $size = (int)filesize($path);
    if ($size === 0) throw new ImpError('El archivo está vacío.');
    if ($size > IMP_MAX_BYTES) throw new ImpError('El archivo pesa más de 25 MB: exportá menos cosas por vez (por ejemplo, un tablero o proyecto por archivo).');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = IMP_SOURCES[$source]['ext'];
    if (!in_array($ext, $allowed, true)) throw new ImpError('Para ' . IMP_SOURCES[$source]['name'] . ' subí un archivo ' . implode(' o ', array_map(fn($e) => '.' . $e, $allowed)) . '.');
    $fn = 'imp_parse_' . $source;
    $p = $fn($path, $name);
    $p['source'] = $source;
    $p['file_name'] = imp_str(basename($name), 200);
    if (($p['kind'] ?? '') === 'table') {
        if (!$p['rows']) throw new ImpError('El archivo no tiene filas con tareas.');
        $p['guess'] = $p['guess'] ?? imp_guess_map($p['head']);
    } elseif (!($p['common']['tasks'] ?? [])) throw new ImpError('El archivo no tiene tareas para importar.');
    return $p;
}

/** Formato común a partir de lo leído: las tablas usan el mapa de columnas (el adivinado si no viene). */
function imp_common(array $p, ?array $map = null): array {
    if (($p['kind'] ?? '') === 'native') return imp_finish($p['common']);
    $map = array_intersect_key(array_replace($p['guess'] ?? [], $map ?? []), IMP_FIELDS);
    if (($map['title'] ?? '') === '') throw new ImpError('Elegí qué columna es el título de la tarea.');
    $n = count($p['head']);
    foreach ($map as $f => $i) if ($i !== '' && $i !== null && ((int)$i < 0 || (int)$i >= $n)) $map[$f] = '';
    $col = fn(array $r, string $f) => ($map[$f] ?? '') !== '' && $map[$f] !== null ? trim((string)($r[(int)$map[$f]] ?? '')) : '';
    $c = ['source' => $p['source'], 'board' => ['ext' => 'file:' . imp_norm($p['board'] ?? $p['file_name'] ?? ''), 'name' => $p['board'] ?? ''], 'statuses' => [], 'tasks' => [], 'skipped' => $p['skipped'] ?? [], 'warnings' => $p['warnings'] ?? []];
    $seen = []; $byTitle = [];
    foreach ($p['rows'] as $i => $r) {
        $x = $p['extra'][$i] ?? [];
        $title = imp_str($col($r, 'title'), 250);
        if ($title === '') { if (array_filter($r, fn($v) => trim((string)$v) !== '')) $c['skipped'][] = ['what' => 'Fila ' . ($i + 2), 'why' => 'No tiene título']; continue; }
        $desc = $col($r, 'description');
        $due = imp_day($col($r, 'due'), true); $start = imp_day($col($r, 'start')) ?? (preg_match('/→|->/u', $col($r, 'due')) ? imp_day($col($r, 'due')) : null);
        $created = imp_date($col($r, 'created'));
        $ext = $col($r, 'ext_id');
        if ($ext === '') {   // sin id: una huella de la fila (si se repite idéntica, se numera)
            $h = 'h:' . substr(sha1(imp_norm($title) . '|' . imp_norm($desc) . '|' . $due . '|' . $created . '|' . ($x['group'] ?? '')), 0, 24);
            $seen[$h] = ($seen[$h] ?? 0) + 1; $ext = $seen[$h] > 1 ? $h . '#' . $seen[$h] : $h;
        }
        $names = imp_list($col($r, 'assignees')); $emails = imp_list($col($r, 'assignee_email'));
        $people = [];
        foreach ($names as $k => $nm) $people[] = ['name' => $nm, 'email' => count($names) === count($emails) ? $emails[$k] : (count($names) === 1 ? ($emails[0] ?? '') : '')];
        if (!$names) foreach ($emails as $em) $people[] = ['name' => '', 'email' => $em];
        $links = $x['links'] ?? [];
        foreach (preg_split('/[\s,;|]+/', $col($r, 'links')) as $u) if (preg_match('#^https?://#i', $u)) $links[] = ['name' => '', 'url' => $u];
        $completed = imp_date($col($r, 'completed'));
        $t = [
            'ext' => imp_str($ext, 180), 'title' => $title, 'description' => $desc, 'status' => imp_str($x['status'] ?? $col($r, 'status'), 60),
            'done' => $completed !== null || !empty($x['done']) ? true : null, 'due' => $due, 'start' => $start, 'priority' => imp_str($col($r, 'priority'), 40),
            'labels' => array_values(array_unique(array_merge(imp_list($col($r, 'labels')), $x['labels'] ?? []))), 'assignees' => $people,
            'client' => imp_str(imp_list($col($r, 'client'))[0] ?? '', 160), 'project' => imp_str(imp_list($col($r, 'project'))[0] ?? '', 120),
            'milestone' => imp_str(imp_list($col($r, 'milestone'))[0] ?? $col($r, 'milestone'), 120), 'parent' => $col($r, 'parent'),
            'checks' => $x['checks'] ?? [], 'comments' => $x['comments'] ?? [], 'links' => $links, 'files' => $x['files'] ?? [],
            'created' => $created, 'completed' => $completed,
        ];
        $c['tasks'][] = $t;
        $byTitle[imp_norm($title)] = $byTitle[imp_norm($title)] ?? $t['ext'];
        foreach ($x['subtasks'] ?? [] as $k => $s) {   // subelementos que el parser ya separó (Monday)
            if (imp_str($s['title'] ?? '', 250) === '') continue;
            $c['tasks'][] = ['ext' => $t['ext'] . '/s' . ($s['ext'] ?? ($k + 1)), 'title' => imp_str($s['title'], 250), 'description' => (string)($s['description'] ?? ''), 'status' => imp_str($s['status'] ?? '', 60),
                'done' => null, 'due' => imp_day($s['due'] ?? '', true), 'start' => null, 'priority' => '', 'labels' => [], 'assignees' => array_map(fn($n) => ['name' => $n, 'email' => ''], imp_list($s['assignees'] ?? '')),
                'client' => '', 'project' => '', 'milestone' => '', 'parent' => $t['ext'], 'checks' => [], 'comments' => [], 'links' => [], 'files' => [], 'created' => null, 'completed' => null];
        }
    }
    // "Es subtarea de": el id de otra fila o su título
    $exts = array_flip(array_column($c['tasks'], 'ext'));
    foreach ($c['tasks'] as &$t) {
        if ($t['parent'] === '' || isset($exts[$t['parent']]) && $t['parent'] !== $t['ext']) continue;
        $pv = preg_replace('/\s*\(https?:\/\/[^)]*\)\s*$/', '', $t['parent']);   // Notion: "Nombre (https://www.notion.so/...)"
        $pv = preg_replace('/\s+[0-9a-f]{32}(\.md)?$/i', '', rawurldecode(basename(str_replace('\\', '/', $pv))));
        $t['parent'] = $byTitle[imp_norm($pv)] ?? '';
        if ($t['parent'] === $t['ext']) $t['parent'] = '';
    }
    unset($t);
    return imp_finish($c);
}

/** Completa el formato común: estados en orden, "terminada" adivinada, subtareas después de su principal y un solo nivel. */
function imp_finish(array $c): array {
    $c += ['statuses' => [], 'skipped' => [], 'warnings' => [], 'label_colors' => [], 'projects' => []];
    if (count($c['tasks']) > IMP_MAX_ROWS) throw new ImpError('Son más de ' . number_format(IMP_MAX_ROWS, 0, ',', '.') . ' tareas: importalas en partes.');
    $firstSt = $c['statuses'][0]['key'] ?? '';
    foreach ($c['tasks'] as $t) if ($firstSt === '' && ($t['status'] ?? '') !== '' && !$t['done']) $firstSt = $t['status'];
    $hasStatus = $firstSt !== '' || (bool)array_filter($c['tasks'], fn($t) => ($t['status'] ?? '') !== '');
    $st = [];
    foreach ($c['statuses'] as $s) $st[$s['key']] = $s;
    foreach ($c['tasks'] as &$t) {
        if (($t['status'] ?? '') === '') $t['status'] = $t['done'] ? 'Terminada' : ($hasStatus && $firstSt !== '' ? $firstSt : 'Pendiente');
        if (!isset($st[$t['status']])) $st[$t['status']] = ['key' => $t['status'], 'name' => $t['status'], 'done' => (bool)preg_match(IMP_DONE_RX, $t['status']) || $t['status'] === 'Terminada', 'color' => ''];
        $st[$t['status']]['count'] = ($st[$t['status']]['count'] ?? 0) + 1;
    }
    unset($t);
    $i = 0;
    foreach ($st as &$s) { $s['count'] = $s['count'] ?? 0; if (($s['color'] ?? '') === '') $s['color'] = $s['done'] ? '#22c55e' : IMP_PALETTE[$i % count(IMP_PALETTE)]; $i++; }
    unset($s);
    $c['statuses'] = array_values($st);
    // Un nivel de subtareas: la subtarea de una subtarea cuelga de la principal de arriba
    $byExt = []; foreach ($c['tasks'] as $k => $t) $byExt[$t['ext']] = $k;
    $flat = 0;
    foreach ($c['tasks'] as $k => &$t) {
        $p = $t['parent'] ?? ''; $guard = 0;
        if ($p !== '' && !isset($byExt[$p])) { $c['warnings'][] = '"' . $t['title'] . '": su tarea principal no está en el archivo; queda como tarea suelta.'; $t['parent'] = ''; continue; }
        while ($p !== '' && ($c['tasks'][$byExt[$p]]['parent'] ?? '') !== '' && $guard++ < 20) { $p = $c['tasks'][$byExt[$p]]['parent']; }
        if ($p !== ($t['parent'] ?? '')) { $flat++; $t['parent'] = $p; }
        if ($p === $t['ext']) $t['parent'] = '';
    }
    unset($t);
    if ($flat) $c['warnings'][] = $flat . ' subtareas de subtareas quedan colgando de la tarea principal (Cronos tiene un nivel de subtareas).';
    usort($c['tasks'], fn($a, $b) => (($a['parent'] ?? '') !== '') <=> (($b['parent'] ?? '') !== ''));   // principales primero (usort es estable en PHP 8)
    return $c;
}

// ── Equivalencias ───────────────────────────────────────

function imp_person_key(array $p): string {
    $e = mb_strtolower(trim((string)($p['email'] ?? '')));
    return $e !== '' ? $e : 'n:' . imp_norm((string)($p['name'] ?? ''));
}
function imp_users(PDO $db): array {
    return array_map(fn($u) => ['id' => (int)$u['id'], 'name' => (string)($u['display_name'] ?: $u['username']), 'username' => (string)$u['username'], 'email' => (string)$u['email'], 'active' => (int)$u['active']],
        $db->query('SELECT id, username, display_name, email, active FROM g7_users ORDER BY active DESC, display_name, username')->fetchAll(PDO::FETCH_ASSOC));
}
/** Usuario de Cronos que corresponde a una persona del origen: por email y, si no, por nombre. 'u:<id>' o 'none'. */
function imp_guess_person(array $p, array $users): string {
    $e = mb_strtolower(trim((string)($p['email'] ?? '')));
    if ($e !== '') foreach ($users as $u) if ($u['email'] !== '' && mb_strtolower($u['email']) === $e) return 'u:' . $u['id'];
    $n = imp_norm((string)($p['name'] ?? ''));
    if ($n !== '') {
        foreach ($users as $u) if (imp_norm($u['name']) === $n || imp_norm($u['username']) === $n) return 'u:' . $u['id'];
        if ($e === '' && str_contains($n, '@')) foreach ($users as $u) if (mb_strtolower($u['email']) === $n) return 'u:' . $u['id'];
    }
    return 'none';
}
/** Estado de un tablero que corresponde a un estado del origen. */
function imp_guess_status(array $s, array $boardStatuses): string {
    $n = imp_norm($s['name']);
    foreach ($boardStatuses as $b) if (imp_norm($b['name']) === $n || $b['id'] === tk_slug($s['name'])) return $b['id'];
    $done = array_values(array_filter($boardStatuses, fn($b) => !empty($b['done'])));
    $open = array_values(array_filter($boardStatuses, fn($b) => empty($b['done'])));
    if (!empty($s['done']) && $done) return $done[0]['id'];
    foreach ([['/progre|proceso|curso|doing|haciendo|working|desarrollo|trabajando/', '/proceso|curso|progre/'], ['/revis|review|qa|test|aprobaci/', '/revis|review|aprob/']] as [$src, $dst])
        if (preg_match($src, $n)) foreach ($open as $b) if (preg_match($dst, imp_norm($b['name']))) return $b['id'];
    return ($open[0] ?? $boardStatuses[0])['id'];
}
/** Tabla de clientes de este sitio (g7_clients con el módulo Clientes; si no, las marcas). */
function imp_cli_table(PDO $db): ?string { return wk_cli_table($db); }
function imp_clients(PDO $db): array {
    $t = imp_cli_table($db);
    if (!$t) return [];
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $db->query("SELECT id, name FROM $t ORDER BY name")->fetchAll(PDO::FETCH_ASSOC));
}
/** Cuántos clientes nuevos entran en el plan (null = sin tope). */
function imp_clients_room(PDO $db): ?int {
    if (imp_cli_table($db) !== 'g7_clients' || !function_exists('lic_limit')) return null;
    $lim = lic_limit('clients');
    if (function_exists('lic_readonly') && lic_readonly()) return 0;
    return $lim === null ? null : max(0, (int)$lim - lic_count_clients($db));
}
function imp_boards(PDO $db): array {
    $cfg = tk_config($db); $out = [];
    foreach ($db->query('SELECT id FROM g7_wk_boards WHERE archived = 0 ORDER BY is_default DESC, position, name')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $b = wk_board($db, (int)$id);
        $out[] = ['id' => $b['id'], 'name' => $b['name'], 'statuses' => array_values(wk_statuses($db, $b, $cfg))];
    }
    return $out;
}
function imp_map_get(PDO $db, string $source, string $type, string $ext): ?string {
    $q = $db->prepare('SELECT local_id FROM g7_imp_map WHERE source = ? AND ext_type = ? AND ext_id = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$source, $type, mb_substr($ext, 0, 190)]);
    $v = $q->fetchColumn();
    return $v === false ? null : (string)$v;
}
function imp_map_add(PDO $db, int $batch, string $source, string $type, string $ext, string $ltype, $lid): void {
    $db->prepare('INSERT INTO g7_imp_map (batch_id, source, ext_type, ext_id, local_type, local_id) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$batch, $source, $type, mb_substr($ext, 0, 190), $ltype, (string)$lid]);
}

/** Lo que trae el archivo y las equivalencias adivinadas (paso 3). */
function imp_analyze(PDO $db, array $c): array {
    $users = imp_users($db); $boards = imp_boards($db); $clients = imp_clients($db);
    $people = []; $cl = []; $proj = []; $labels = [];
    $n = ['tasks' => 0, 'subtasks' => 0, 'checks' => 0, 'comments' => 0, 'links' => 0, 'files' => 0, 'already' => 0, 'with_due' => 0];
    $done = [];
    foreach ($db->query("SELECT ext_id FROM g7_imp_map WHERE ext_type = 'task' AND source = " . $db->quote($c['source']))->fetchAll(PDO::FETCH_COLUMN) as $e) $done[$e] = true;
    foreach ($c['tasks'] as $t) {
        $n[$t['parent'] !== '' ? 'subtasks' : 'tasks']++;
        $n['checks'] += count($t['checks']); $n['comments'] += count($t['comments']); $n['links'] += count($t['links']); $n['files'] += count($t['files']);
        if (isset($done[mb_substr($t['ext'], 0, 190)])) $n['already']++;
        if ($t['due']) $n['with_due']++;
        foreach (array_merge($t['assignees'], array_map(fn($x) => ['name' => $x['name'] ?? '', 'email' => $x['email'] ?? ''], array_filter($t['comments'], fn($x) => ($x['name'] ?? '') !== '' || ($x['email'] ?? '') !== ''))) as $p) {
            $k = imp_person_key($p); if ($k === 'n:') continue;
            if (!isset($people[$k])) $people[$k] = ['key' => $k, 'name' => $p['name'] ?: $p['email'], 'email' => $p['email'], 'count' => 0];
            if (in_array($p, $t['assignees'], true)) $people[$k]['count']++;
            if ($people[$k]['email'] === '' && $p['email'] !== '') $people[$k]['email'] = $p['email'];
        }
        if ($t['client'] !== '') { $k = imp_norm($t['client']); $cl[$k] = $cl[$k] ?? ['key' => $k, 'name' => $t['client'], 'count' => 0]; $cl[$k]['count']++; }
        if ($t['project'] !== '') { $k = imp_norm($t['project']); $proj[$k] = $proj[$k] ?? ['name' => $t['project'], 'count' => 0, 'milestones' => []]; $proj[$k]['count']++;
            if ($t['milestone'] !== '') $proj[$k]['milestones'][imp_norm($t['milestone'])] = $t['milestone']; }
        foreach ($t['labels'] as $l) { $k = imp_norm($l); $labels[$k] = $labels[$k] ?? ['name' => $l, 'count' => 0]; $labels[$k]['count']++; }
    }
    foreach ($people as &$p) {
        $mapped = imp_map_get($db, $c['source'], 'person', $p['key']);
        $p['guess'] = $mapped && in_array((int)$mapped, array_column($users, 'id'), true) ? 'u:' . $mapped : imp_guess_person($p, $users);
    }
    unset($p);
    $byName = []; foreach ($clients as $x) $byName[imp_norm($x['name'])] = $x['id'];
    foreach ($cl as &$x) $x['guess'] = isset($byName[$x['key']]) ? 'c:' . $byName[$x['key']] : 'new';
    unset($x);
    $cfgLabels = array_map(fn($l) => imp_norm($l['name']), tk_config($db)['labels']);
    $prNames = array_map(fn($x) => imp_norm($x), $db->query('SELECT name FROM g7_wk_projects')->fetchAll(PDO::FETCH_COLUMN));
    $boardGuess = [];
    foreach ($boards as $b) foreach ($c['statuses'] as $s) $boardGuess[$b['id']][$s['key']] = imp_guess_status($s, $b['statuses']);
    $mappedBoard = imp_map_get($db, $c['source'], 'board', $c['board']['ext'] ?? '');
    return [
        'source' => $c['source'], 'source_name' => IMP_SOURCES[$c['source']]['name'], 'board_name' => imp_str($c['board']['name'] ?? '', 80) ?: 'Importado de ' . IMP_SOURCES[$c['source']]['name'],
        'board_reuse' => $mappedBoard && wk_board($db, (int)$mappedBoard) ? (int)$mappedBoard : null,
        'statuses' => $c['statuses'], 'boards' => $boards, 'status_guess' => $boardGuess,
        'people' => array_values($people), 'users' => array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'active' => $u['active']], $users),
        'clients' => array_values($cl), 'client_list' => $clients, 'clients_room' => imp_clients_room($db), 'cli_table' => imp_cli_table($db),
        'projects' => array_values(array_map(fn($p) => $p + ['exists' => in_array(imp_norm($p['name']), $prNames, true), 'milestones' => array_values($p['milestones'])], $proj)),
        'labels' => array_values(array_map(fn($l) => $l + ['exists' => in_array(imp_norm($l['name']), $cfgLabels, true)], $labels)),
        'counts' => $n, 'skipped' => array_slice($c['skipped'], 0, 200), 'skipped_n' => count($c['skipped']), 'warnings' => array_slice($c['warnings'], 0, 50),
        'sample' => array_map(fn($t) => array_intersect_key($t, array_flip(['title', 'status', 'due', 'priority', 'labels', 'client', 'parent'])) + ['people' => implode(', ', array_map(fn($p) => $p['name'] ?: $p['email'], $t['assignees']))], array_slice($c['tasks'], 0, 8)),
    ];
}

/** Decisiones limpias y validadas. Lanza ImpError con lo que falta. */
function imp_decisions(PDO $db, array $c, array $d): array {
    $out = ['board' => [], 'statuses' => [], 'people' => [], 'clients' => []];
    $mode = ($d['board']['mode'] ?? 'new') === 'existing' ? 'existing' : 'new';
    if ($mode === 'existing') {
        $b = wk_board($db, (int)($d['board']['id'] ?? 0));
        if (!$b || $b['archived']) throw new ImpError('Elegí el tablero al que van las tareas.');
        $ids = array_column(wk_statuses($db, $b, tk_config($db)), 'id');
        $out['board'] = ['mode' => 'existing', 'id' => $b['id']];
        foreach ($c['statuses'] as $s) {
            $to = (string)($d['statuses'][$s['key']] ?? '');
            $out['statuses'][$s['key']] = in_array($to, $ids, true) ? $to : imp_guess_status($s, wk_statuses($db, $b));
        }
    } else {
        $name = imp_str($d['board']['name'] ?? '', 80);
        if ($name === '') throw new ImpError('Ponele un nombre al tablero nuevo.');
        $out['board'] = ['mode' => 'new', 'name' => $name];
        foreach ($c['statuses'] as $s) $out['statuses'][$s['key']] = ['done' => array_key_exists($s['key'], (array)($d['statuses'] ?? [])) ? !empty($d['statuses'][$s['key']]['done'] ?? $d['statuses'][$s['key']]) : (bool)$s['done']];
    }
    $uids = array_map('intval', $db->query('SELECT id FROM g7_users')->fetchAll(PDO::FETCH_COLUMN));
    foreach ((array)($d['people'] ?? []) as $k => $v) {
        $v = (string)$v;
        if ($v === 'new' || $v === 'none') $out['people'][$k] = $v;
        elseif (preg_match('/^u:(\d+)$/', $v, $m) && in_array((int)$m[1], $uids, true)) $out['people'][$k] = $v;
    }
    $cids = array_column(imp_clients($db), 'id');
    foreach ((array)($d['clients'] ?? []) as $k => $v) {
        $v = (string)$v;
        if ($v === 'new' || $v === 'none') $out['clients'][$k] = $v;
        elseif (preg_match('/^c:(\d+)$/', $v, $m) && in_array((int)$m[1], $cids, true)) $out['clients'][$k] = $v;
    }
    return $out;
}

/** La prueba: qué se va a crear y qué no, sin escribir nada (como ev_attendees_import en dos pasos). */
function imp_plan(PDO $db, array $c, array $dec): array {
    $a = imp_analyze($db, $c);
    $newPeople = 0; foreach ($a['people'] as $p) if (($dec['people'][$p['key']] ?? $p['guess']) === 'new' && !imp_map_get($db, $c['source'], 'person', $p['key'])) $newPeople++;
    $newClients = 0; foreach ($a['clients'] as $x) if (($dec['clients'][$x['key']] ?? $x['guess']) === 'new') $newClients++;
    $room = $a['clients_room'];
    $fit = $room === null ? $newClients : min($room, $newClients);
    $msgs = [];
    if ($newClients > $fit) $msgs[] = ($newClients - $fit) . ' de los ' . $newClients . ' clientes nuevos no entran en tu plan: sus tareas se importan igual, sin cliente.';   // "no entran": lo busca el test
    $one = fn(int $n, string $a, string $b) => $n . ' ' . ($n === 1 ? $a : $b);
    if ($a['counts']['already']) $msgs[] = $one($a['counts']['already'], 'tarea ya se importó', 'tareas ya se importaron') . ' antes: se saltean para no duplicarlas.';
    if ($a['counts']['files']) $msgs[] = $one($a['counts']['files'], 'archivo adjunto queda', 'archivos adjuntos quedan') . ' en el origen: en la tarea se anota su nombre (los adjuntos que son links sí se copian).';
    return [
        'tasks' => $a['counts']['tasks'] + $a['counts']['subtasks'] - $a['counts']['already'], 'already' => $a['counts']['already'],
        'subtasks' => $a['counts']['subtasks'], 'checks' => $a['counts']['checks'], 'comments' => $a['counts']['comments'],
        'board' => $dec['board']['mode'] === 'new' ? 'nuevo' : 'existente', 'users_new' => $newPeople, 'clients_new' => $fit, 'clients_out' => $newClients - $fit,
        'projects_new' => count(array_filter($a['projects'], fn($p) => !$p['exists'])), 'labels_new' => count(array_filter($a['labels'], fn($l) => !$l['exists'])),
        'skipped' => $a['skipped_n'], 'messages' => array_merge($msgs, $a['warnings']),
    ];
}

// ── Tandas ──────────────────────────────────────────────

function imp_payload_path(int $id): string { return IMP_DIR . '/' . $id . '.json.gz'; }
function imp_payload_save(int $id, array $data): void {
    if (!is_dir(IMP_DIR)) { @mkdir(IMP_DIR, 0700, true); @file_put_contents(IMP_DIR . '/.htaccess', "Require all denied\nDeny from all\n"); }
    if (file_put_contents(imp_payload_path($id), gzencode(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6)) === false)
        throw new ImpError('No se pudo guardar el archivo leído en el servidor.');
}
function imp_payload(int $id): array {
    $f = imp_payload_path($id);
    $d = is_file($f) ? json_decode((string)gzdecode((string)file_get_contents($f)), true) : null;
    if (!is_array($d)) throw new ImpError('El archivo de esta importación ya no está: volvé a subirlo.');
    return $d;
}
function imp_payload_drop(int $id): void { if (is_file(imp_payload_path($id))) @unlink(imp_payload_path($id)); }
/** Borra los archivos leídos de importaciones que quedaron a medio hacer hace más de 2 días. */
function imp_gc(): void {
    foreach (glob(IMP_DIR . '/*.json.gz') ?: [] as $f) if (filemtime($f) < time() - 172800) @unlink($f);
}

function imp_batch(PDO $db, int $id): array {
    $q = $db->prepare('SELECT * FROM g7_imp_batches WHERE id = ?'); $q->execute([$id]);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b) throw new ImpError('Esa importación no existe.');
    foreach (['id', 'board_id', 'total', 'done_n', 'created_by'] as $k) $b[$k] = $b[$k] === null ? null : (int)$b[$k];
    $b['opts'] = json_decode((string)$b['opts'], true) ?: [];
    $b['stats'] = json_decode((string)$b['stats'], true) ?: [];
    return $b;
}

/** Guarda lo leído del archivo y abre la tanda en "vista previa". */
function imp_batch_create(PDO $db, int $uid, array $parsed): int {
    imp_install($db); imp_gc();
    $now = tk_now();
    $db->prepare("INSERT INTO g7_imp_batches (source, file_name, status, created_by, created_at, updated_at) VALUES (?, ?, 'preview', ?, ?, ?)")
       ->execute([$parsed['source'], $parsed['file_name'] ?? '', $uid, $now, $now]);
    $id = (int)$db->lastInsertId();
    imp_payload_save($id, ['parsed' => $parsed]);
    return $id;
}

/** Arranca la importación con las decisiones del paso 3: deja la tanda lista para imp_step(). */
function imp_start(PDO $db, int $id, array $in): array {
    $b = imp_batch($db, $id);
    if ($b['status'] !== 'preview') throw new ImpError('Esta importación ya empezó.');
    $pl = imp_payload($id);
    $c = imp_common($pl['parsed'], $in['map'] ?? null);
    $dec = imp_decisions($db, $c, $in);
    imp_payload_save($id, ['common' => $c]);   // de acá en más alcanza con el formato común
    $stats = ['created' => array_fill_keys(['boards', 'tasks', 'subtasks', 'checks', 'comments', 'labels', 'clients', 'users', 'projects', 'milestones'], 0),
              'skipped' => array_slice($c['skipped'], 0, 500), 'skipped_n' => count($c['skipped']), 'warnings' => array_slice($c['warnings'], 0, 50)];
    $db->prepare("UPDATE g7_imp_batches SET status = 'running', total = ?, done_n = 0, opts = ?, stats = ?, updated_at = ? WHERE id = ?")
       ->execute([count($c['tasks']), json_encode(['dec' => $dec, 'map' => $in['map'] ?? null], JSON_UNESCAPED_UNICODE), json_encode($stats, JSON_UNESCAPED_UNICODE), tk_now(), $id]);
    return imp_progress(imp_batch($db, $id));
}

function imp_progress(array $b): array {
    return ['id' => $b['id'], 'status' => $b['status'], 'total' => $b['total'], 'done' => $b['done_n'], 'board_id' => $b['board_id'],
            'finished' => in_array($b['status'], ['done', 'error', 'undone'], true), 'error' => $b['error'], 'stats' => $b['stats']];
}

function imp_skip(array &$stats, string $what, string $why): void {
    $stats['skipped_n'] = ($stats['skipped_n'] ?? 0) + 1;
    if (count($stats['skipped'] ?? []) < 500) $stats['skipped'][] = ['what' => mb_substr($what, 0, 200), 'why' => $why];
}

/** Primer paso: tablero, estados, etiquetas, personas, clientes y proyectos. Devuelve lo resuelto (se guarda en opts.res). */
function imp_setup(PDO $db, array $b, array $c, array &$stats): array {
    $uid = (int)$b['created_by']; $src = $b['source']; $id = $b['id']; $dec = $b['opts']['dec']; $now = tk_now();
    $cfg = tk_config($db);
    $res = ['status' => [], 'people' => [], 'clients' => [], 'projects' => [], 'milestones' => [], 'labels' => [], 'pos' => []];
    // Tablero y estados
    if ($dec['board']['mode'] === 'existing') {
        $board = wk_board($db, (int)$dec['board']['id']);
        $res['status'] = $dec['statuses'];
    } else {
        $reuse = imp_map_get($db, $src, 'board', $c['board']['ext'] ?? '');
        $board = $reuse ? wk_board($db, (int)$reuse) : null;
        $list = []; foreach ($c['statuses'] as $s) $list[] = ['id' => '', 'name' => $s['name'], 'color' => $s['color'], 'done' => $dec['statuses'][$s['key']]['done'] ?? $s['done']];
        $clean = wk_clean_statuses($list);
        if (!$clean) $clean = $cfg['statuses'];
        if (!$board) {
            $pos = (int)$db->query('SELECT COALESCE(MAX(position), 0) + 1 FROM g7_wk_boards')->fetchColumn();
            $db->prepare("INSERT INTO g7_wk_boards (name, description, color, icon, visibility, statuses, position, created_by, created_at, updated_at) VALUES (?, ?, ?, 'fa-file-import', 'public', ?, ?, ?, ?, ?)")
               ->execute([$dec['board']['name'], 'Importado de ' . IMP_SOURCES[$src]['name'] . ' el ' . date('d/m/Y') . '.', IMP_SOURCES[$src]['color'], json_encode($clean, JSON_UNESCAPED_UNICODE), $pos, $uid, $now, $now]);
            $bid = (int)$db->lastInsertId();
            $db->prepare("INSERT IGNORE INTO g7_wk_board_members (board_id, user_id, role, added_at) VALUES (?, ?, 'manager', ?)")->execute([$bid, $uid, $now]);
            imp_map_add($db, $id, $src, 'board', $c['board']['ext'] ?? ('batch:' . $id), 'board', $bid);
            $stats['created']['boards']++;
            $board = wk_board($db, $bid);
        } else {
            // Reimportar: el tablero ya existe; los estados del origen que falten se le suman al final
            $have = wk_statuses($db, $board, $cfg); $names = array_map(fn($s) => imp_norm($s['name']), $have); $add = false;
            foreach ($clean as $s) if (!in_array(imp_norm($s['name']), $names, true)) { $have[] = $s; $add = true; }
            if ($add) { $db->prepare('UPDATE g7_wk_boards SET statuses = ? WHERE id = ?')->execute([json_encode(wk_clean_statuses($have), JSON_UNESCAPED_UNICODE), $board['id']]); $board = wk_board($db, $board['id']); }
        }
        $bst = wk_statuses($db, $board, $cfg);
        foreach ($c['statuses'] as $s) $res['status'][$s['key']] = imp_guess_status(['name' => $s['name'], 'done' => $dec['statuses'][$s['key']]['done'] ?? $s['done']], $bst);
    }
    $res['board_id'] = $board['id'];
    // Etiquetas (globales, en tasks_config.labels)
    $raw = $db->query("SELECT cfg_value FROM g7_config WHERE cfg_key = 'tasks_config'")->fetchColumn();
    $saved = $raw ? (json_decode((string)$raw, true) ?: []) : [];
    $labels = isset($saved['labels']) && is_array($saved['labels']) ? $saved['labels'] : $cfg['labels'];
    $byName = []; foreach ($labels as $l) $byName[imp_norm($l['name'])] = $l['id'];
    $ids = array_column($labels, 'id'); $added = false;
    foreach ($c['tasks'] as $t) foreach ($t['labels'] as $ln) {
        $k = imp_norm($ln); if ($k === '' || isset($byName[$k])) continue;
        if (count($labels) >= 60) { $stats['warnings'][] = 'Hay más de 60 etiquetas: "' . $ln . '" y las que siguen no se crearon.'; $byName[$k] = ''; continue; }
        $lid = tk_slug($ln); $base = $lid; $n = 2; while (in_array($lid, $ids, true)) $lid = $base . '_' . $n++;
        $color = $c['label_colors'][$ln] ?? IMP_PALETTE[count($labels) % count(IMP_PALETTE)];
        $labels[] = ['id' => $lid, 'name' => mb_substr($ln, 0, 40), 'color' => preg_match('/^#[0-9a-f]{6}$/i', $color) ? strtolower($color) : '#8b8b94'];
        $ids[] = $lid; $byName[$k] = $lid; $added = true;
        imp_map_add($db, $id, $src, 'label', $k, 'label', $lid); $stats['created']['labels']++;
    }
    if ($added) {
        $saved['labels'] = $labels;
        $db->prepare("INSERT INTO g7_config (cfg_key, cfg_value) VALUES ('tasks_config', ?) ON DUPLICATE KEY UPDATE cfg_value = VALUES(cfg_value)")->execute([json_encode($saved, JSON_UNESCAPED_UNICODE)]);
    }
    $res['labels'] = array_filter($byName, fn($v) => $v !== '');
    // Personas
    $people = [];
    foreach ($c['tasks'] as $t) foreach (array_merge($t['assignees'], $t['comments']) as $p) { $k = imp_person_key(['name' => $p['name'] ?? '', 'email' => $p['email'] ?? '']); if ($k !== 'n:' && !isset($people[$k])) $people[$k] = $p; }
    $users = imp_users($db);
    foreach ($people as $k => $p) {
        $mapped = imp_map_get($db, $src, 'person', $k);
        $d = $dec['people'][$k] ?? ($mapped ? 'u:' . $mapped : imp_guess_person($p, $users));
        if ($d === 'new' && $mapped) $d = 'u:' . $mapped;
        if ($d === 'new') $d = 'u:' . imp_new_user($db, $id, $src, $k, $p, $stats);
        if (preg_match('/^u:(\d+)$/', $d, $m)) $res['people'][$k] = (int)$m[1];
    }
    // Clientes (con el tope del plan)
    $tbl = imp_cli_table($db);
    $cl = []; foreach ($c['tasks'] as $t) if ($t['client'] !== '') $cl[imp_norm($t['client'])] = $t['client'];
    $existing = []; foreach (imp_clients($db) as $x) $existing[imp_norm($x['name'])] = $x['id'];
    foreach ($cl as $k => $name) {
        $d = $dec['clients'][$k] ?? (isset($existing[$k]) ? 'c:' . $existing[$k] : 'new');
        if ($d === 'new' && isset($existing[$k])) $d = 'c:' . $existing[$k];
        if ($d === 'new' && $tbl) {
            $why = $tbl === 'g7_clients' && function_exists('lic_can_add') ? lic_can_add('clients', $db) : null;
            if ($why) { imp_skip($stats, 'Cliente ' . $name, 'No entra en el plan: ' . $why); continue; }
            if ($tbl === 'g7_clients') $db->prepare("INSERT INTO g7_clients (name, status, notes, created_by, created_at, updated_at) VALUES (?, 'activo', ?, ?, ?, ?)")
                ->execute([mb_substr($name, 0, 160), 'Importado de ' . IMP_SOURCES[$src]['name'] . '.', $uid, $now, $now]);
            else {
                $slug = substr(tk_slug($name), 0, 40) . '-' . bin2hex(random_bytes(2));
                $db->prepare('INSERT INTO g7_brands (slug, name) VALUES (?, ?)')->execute([$slug, mb_substr($name, 0, 100)]);
            }
            $cid = (int)$db->lastInsertId();
            imp_map_add($db, $id, $src, 'client', $k, $tbl === 'g7_clients' ? 'client' : 'brand', $cid); $stats['created']['clients']++;
            $d = 'c:' . $cid; $existing[$k] = $cid;
        }
        if (preg_match('/^c:(\d+)$/', $d, $m)) $res['clients'][$k] = (int)$m[1];
    }
    // Proyectos e hitos (por nombre: si ya existe, se usa ese)
    $pr = []; foreach ($db->query('SELECT id, name FROM g7_wk_projects')->fetchAll(PDO::FETCH_ASSOC) as $r) $pr[imp_norm($r['name'])] = (int)$r['id'];
    $info = $c['projects'] ?? [];
    foreach ($c['tasks'] as $t) {
        if ($t['project'] === '') continue;
        $k = imp_norm($t['project']);
        if (!isset($pr[$k])) {
            $pi = $info[$t['project']] ?? [];
            $db->prepare("INSERT INTO g7_wk_projects (name, description, status, start_date, due_date, color, visibility, created_by, created_at, updated_at, owner_id) VALUES (?, ?, 'en_curso', ?, ?, ?, 'public', ?, ?, ?, ?)")
               ->execute([mb_substr($t['project'], 0, 120), (string)($pi['description'] ?? ('Importado de ' . IMP_SOURCES[$src]['name'] . '.')), imp_day($pi['start'] ?? ''), imp_day($pi['due'] ?? ''), IMP_SOURCES[$src]['color'], $uid, $now, $now, $uid]);
            $pr[$k] = (int)$db->lastInsertId();
            $db->prepare("INSERT IGNORE INTO g7_wk_project_members (project_id, user_id, role, added_at) VALUES (?, ?, 'manager', ?)")->execute([$pr[$k], $uid, $now]);
            imp_map_add($db, $id, $src, 'project', $k, 'project', $pr[$k]); $stats['created']['projects']++;
        }
        $res['projects'][$k] = $pr[$k];
        if ($t['milestone'] !== '') {
            $mk = $k . '|' . imp_norm($t['milestone']);
            if (isset($res['milestones'][$mk])) continue;
            $q = $db->prepare('SELECT id FROM g7_wk_milestones WHERE project_id = ? AND name = ?'); $q->execute([$pr[$k], mb_substr($t['milestone'], 0, 120)]);
            $mid = (int)$q->fetchColumn();
            if (!$mid) {
                $pos = $db->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM g7_wk_milestones WHERE project_id = ?'); $pos->execute([$pr[$k]]);
                $db->prepare('INSERT INTO g7_wk_milestones (project_id, name, description, due_date, position, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                   ->execute([$pr[$k], mb_substr($t['milestone'], 0, 120), '', imp_day($c['milestones'][$t['milestone']]['due'] ?? ''), (int)$pos->fetchColumn(), $now]);
                $mid = (int)$db->lastInsertId();
                imp_map_add($db, $id, $src, 'milestone', $mk, 'milestone', $mid); $stats['created']['milestones']++;
            }
            $res['milestones'][$mk] = $mid;
        }
    }
    return $res;
}

/** Usuario inactivo para una persona del origen: queda como responsable y autor, no entra a Cronos ni ocupa lugar del plan. */
function imp_new_user(PDO $db, int $batch, string $src, string $key, array $p, array &$stats): int {
    $name = imp_str($p['name'] ?: strtok((string)$p['email'], '@'), 100) ?: 'Persona importada';
    $email = mb_strtolower(trim((string)($p['email'] ?? '')));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $q = $db->prepare('SELECT id FROM g7_users WHERE email = ?'); $q->execute([$email]);
        if ($u = $q->fetchColumn()) return (int)$u;
    } else $email = '';
    $base = substr(preg_replace('/_+/', '.', tk_slug($name)), 0, 40) ?: 'persona';
    $user = $base; $n = 2;
    $q = $db->prepare('SELECT 1 FROM g7_users WHERE username = ?');
    while (true) { $q->execute([$user]); if (!$q->fetch()) break; $user = $base . $n++; }
    if ($email === '') $email = $user . '.' . bin2hex(random_bytes(3)) . '@importado.invalid';   // el email es único: sin email real, uno que no existe
    $db->prepare("INSERT INTO g7_users (username, email, display_name, password, role, active) VALUES (?, ?, ?, ?, 'user', 0)")
       ->execute([$user, $email, $name, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $uid = (int)$db->lastInsertId();
    imp_map_add($db, $batch, $src, 'person', $key, 'user', $uid); $stats['created']['users']++;
    return $uid;
}

/** Prioridad del origen → id de tk_config()['priorities']. */
function imp_priority(array $cfg, string $raw): string {
    $ids = array_column($cfg['priorities'], 'id');
    $n = imp_norm(preg_replace('/[^\p{L}\p{N} ]/u', '', $raw));
    if ($n === '') return $cfg['default_priority'];
    foreach ($cfg['priorities'] as $p) if (imp_norm($p['name']) === $n || $p['id'] === tk_slug($n)) return $p['id'];
    $want = null;
    if (preg_match('/^(p0|0|highest|critical|critica|blocker|bloqueante|show ?stopper)$|critic|blocker/', $n)) $want = ['critica', 'urgente', 'alta'];
    elseif (preg_match('/^(p1|1)$|urgent/', $n)) $want = ['urgente', 'critica', 'alta'];
    elseif (preg_match('/^(p2|2)$|high|alta|alto|important/', $n)) $want = ['alta', 'urgente'];
    elseif (preg_match('/^(p3|3)$|medium|normal|media|medio|moderate/', $n)) $want = ['media', 'normal'];
    elseif (preg_match('/^(p4|p5|4|5)$|low|baja|bajo|minor|trivial/', $n)) $want = ['baja'];
    foreach ((array)$want as $w) if (in_array($w, $ids, true)) return $w;
    return $cfg['default_priority'];
}

/**
 * Un pedido: importa las siguientes IMP_CHUNK tareas de la tanda (la primera vez arma tablero, etiquetas, personas y clientes).
 * Devuelve el progreso. Lo llama api.php en un bucle desde la pantalla, con session_write_close() y set_time_limit().
 */
function imp_step(PDO $db, int $id, int $limit = IMP_CHUNK): array {
    $lock = $db->query('SELECT GET_LOCK(' . $db->quote('g7_imp_' . $id) . ', 0)')->fetchColumn();
    if (!(int)$lock) return imp_progress(imp_batch($db, $id));   // ya hay otro pedido trabajando en esta tanda
    try {
        $b = imp_batch($db, $id);
        if ($b['status'] !== 'running') return imp_progress($b);
        $stats = $b['stats'];
        try {
            $c = imp_payload($id)['common'] ?? null;
            if (!$c) throw new ImpError('La importación no tiene datos.');
            if (empty($b['opts']['res'])) {
                $b['opts']['res'] = imp_setup($db, $b, $c, $stats);
                $db->prepare('UPDATE g7_imp_batches SET board_id = ?, opts = ?, stats = ?, updated_at = ? WHERE id = ?')
                   ->execute([$b['opts']['res']['board_id'], json_encode($b['opts'], JSON_UNESCAPED_UNICODE), json_encode($stats, JSON_UNESCAPED_UNICODE), tk_now(), $id]);
            }
            $res = &$b['opts']['res'];
            $slice = array_slice($c['tasks'], $b['done_n'], max(1, $limit));
            imp_tasks($db, $b, $slice, $res, $stats);
            $doneN = $b['done_n'] + count($slice);
            $fin = $doneN >= $b['total'];
            $db->prepare('UPDATE g7_imp_batches SET done_n = ?, opts = ?, stats = ?, status = ?, updated_at = ?, finished_at = ? WHERE id = ?')
               ->execute([$doneN, json_encode($b['opts'], JSON_UNESCAPED_UNICODE), json_encode($stats, JSON_UNESCAPED_UNICODE), $fin ? 'done' : 'running', tk_now(), $fin ? tk_now() : null, $id]);
            if ($fin) imp_payload_drop($id);
        } catch (Throwable $e) {
            $msg = $e instanceof ImpError ? $e->getMessage() : 'Se cortó la importación: ' . $e->getMessage();
            $db->prepare("UPDATE g7_imp_batches SET status = 'error', error = ?, stats = ?, updated_at = ? WHERE id = ?")->execute([mb_substr($msg, 0, 500), json_encode($stats, JSON_UNESCAPED_UNICODE), tk_now(), $id]);
        }
        return imp_progress(imp_batch($db, $id));
    } finally {
        $db->query('SELECT RELEASE_LOCK(' . $db->quote('g7_imp_' . $id) . ')');
    }
}

/** Inserta un grupo de tareas, en silencio. */
function imp_tasks(PDO $db, array $b, array $tasks, array &$res, array &$stats): void {
    $src = $b['source']; $id = $b['id']; $uid = (int)$b['created_by'];
    $cfg = tk_config($db);
    $board = wk_board($db, (int)$res['board_id']);
    $bst = wk_statuses($db, $board, $cfg);
    $doneIds = array_column(array_filter($bst, fn($s) => !empty($s['done'])), 'id');
    $stIds = array_column($bst, 'id');
    $due_lim = date('Y-m-d', strtotime('+' . $cfg['notif']['due_days'] . ' days'));
    $today = date('Y-m-d');
    $srcName = IMP_SOURCES[$src]['name'];
    $insT = $db->prepare('INSERT INTO g7_tasks (board_id, parent_id, project_id, milestone_id, title, description, status, priority, due_date, start_date, client_id, labels, position, archived, created_by, created_at, updated_at, completed_at)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)');
    $insA = $db->prepare('INSERT IGNORE INTO g7_task_assignees (task_id, user_id) VALUES (?, ?)');
    $insC = $db->prepare('INSERT INTO g7_task_checks (task_id, body, done, position, done_by, done_at) VALUES (?, ?, ?, ?, ?, ?)');
    $insM = $db->prepare('INSERT INTO g7_task_comments (task_id, user_id, body, created_at) VALUES (?, ?, ?, ?)');
    $insR = $db->prepare('INSERT IGNORE INTO g7_task_reminders (task_id, user_id, kind, due_date) VALUES (?, ?, ?, ?)');
    $getP = $db->prepare('SELECT id, board_id, parent_id, project_id, milestone_id FROM g7_tasks WHERE id = ?');
    // Los usuarios inactivos no se muestran en el tablero: sus comentarios llevan el nombre adelante para que se sepa quién habló
    $inactive = array_flip(array_map('intval', $db->query('SELECT id FROM g7_users WHERE active = 0')->fetchAll(PDO::FETCH_COLUMN)));
    $now = tk_now();
    $db->beginTransaction();
    try {
        foreach ($tasks as $t) {
            if (($prev = imp_map_get($db, $src, 'task', $t['ext'])) !== null) {
                $q = $db->prepare('SELECT batch_id FROM g7_imp_map WHERE source = ? AND ext_type = ? AND ext_id = ? ORDER BY id DESC LIMIT 1'); $q->execute([$src, 'task', mb_substr($t['ext'], 0, 190)]);
                imp_skip($stats, $t['title'], 'Ya estaba importada (importación #' . (int)$q->fetchColumn() . ')'); continue;
            }
            $parent = null;
            if ($t['parent'] !== '' && ($pid = imp_map_get($db, $src, 'task', $t['parent']))) {
                $getP->execute([(int)$pid]); $parent = $getP->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($parent && $parent['parent_id']) { $getP->execute([(int)$parent['parent_id']]); $parent = $getP->fetch(PDO::FETCH_ASSOC) ?: null; }
            }
            $bid = $parent ? (int)($parent['board_id'] ?: $res['board_id']) : (int)$res['board_id'];
            $st = $res['status'][$t['status']] ?? '';
            if ($bid !== (int)$res['board_id']) {   // subtarea de una tarea de otro tablero (de una importación anterior): el estado de ese tablero
                $pb = wk_board($db, $bid); $pst = $pb ? wk_statuses($db, $pb, $cfg) : $bst;
                $st = imp_guess_status(['name' => $t['status'], 'done' => in_array($st, $doneIds, true) || $t['done']], $pst);
                $isDone = in_array($st, array_column(array_filter($pst, fn($s) => !empty($s['done'])), 'id'), true);
            } else {
                if (!in_array($st, $stIds, true)) $st = $stIds[0];
                if ($t['done'] && !in_array($st, $doneIds, true) && $doneIds) $st = $doneIds[0];   // terminada en el origen aunque su columna no lo diga
                $isDone = in_array($st, $doneIds, true);
            }
            $created = $t['created'] && $t['created'] <= $now ? $t['created'] : $now;
            $completed = $isDone ? ($t['completed'] ?: $created) : null;
            $labels = []; foreach ($t['labels'] as $l) if (isset($res['labels'][imp_norm($l)])) $labels[] = $res['labels'][imp_norm($l)];
            $clientId = $t['client'] !== '' ? ($res['clients'][imp_norm($t['client'])] ?? null) : null;
            $pk = imp_norm($t['project']);
            $projectId = $parent ? ($parent['project_id'] ? (int)$parent['project_id'] : null) : ($pk !== '' ? ($res['projects'][$pk] ?? null) : null);
            $milestoneId = $parent ? ($parent['milestone_id'] ? (int)$parent['milestone_id'] : null) : ($pk !== '' && $t['milestone'] !== '' ? ($res['milestones'][$pk . '|' . imp_norm($t['milestone'])] ?? null) : null);
            // Descripción: el texto, los links (los adjuntos que son links también) y el nombre de los archivos que quedaron en el origen
            $desc = trim((string)$t['description']);
            $links = array_filter($t['links'], fn($l) => preg_match('#^https?://#i', $l['url'] ?? ''));
            if ($links) $desc .= ($desc !== '' ? "\n\n" : '') . "Links:\n" . implode("\n", array_map(fn($l) => '- ' . (($l['name'] ?? '') !== '' && $l['name'] !== $l['url'] ? $l['name'] . ': ' : '') . $l['url'], $links));
            if ($t['files']) $desc .= ($desc !== '' ? "\n\n" : '') . 'Archivos que quedaron en ' . $srcName . ' (no se bajaron): ' . implode(', ', array_slice($t['files'], 0, 30));
            $key = $bid . '|' . $st;
            if (!isset($res['pos'][$key])) { $q = $db->prepare('SELECT COALESCE(MAX(position), 0) FROM g7_tasks WHERE status = ?'); $q->execute([$st]); $res['pos'][$key] = (float)$q->fetchColumn(); }
            $res['pos'][$key] += 1;
            $insT->execute([$bid, $parent ? (int)$parent['id'] : null, $projectId, $milestoneId, mb_substr($t['title'], 0, 250), mb_substr($desc, 0, 20000), $st, imp_priority($cfg, (string)$t['priority']),
                $t['due'], $t['start'], $clientId, json_encode(array_values(array_unique($labels))), $res['pos'][$key], $uid, $created, $now, $completed]);
            $tid = (int)$db->lastInsertId();
            imp_map_add($db, $id, $src, 'task', $t['ext'], 'task', $tid);
            $stats['created'][$parent ? 'subtasks' : 'tasks']++;
            if ($t['parent'] !== '' && !$parent) $stats['warnings'][] = '"' . mb_substr($t['title'], 0, 80) . '": su tarea principal no se importó; quedó como tarea suelta.';
            $who = [];
            foreach ($t['assignees'] as $p) { $u = $res['people'][imp_person_key($p)] ?? null; if ($u) { $insA->execute([$tid, $u]); $who[$u] = true; } }
            foreach (array_values($t['checks']) as $i => $ch) {
                $body = imp_str($ch['body'] ?? '', 300); if ($body === '') continue;
                $insC->execute([$tid, $body, !empty($ch['done']) ? 1 : 0, $i, !empty($ch['done']) ? $uid : null, !empty($ch['done']) ? $now : null]); $stats['created']['checks']++;
            }
            foreach ($t['comments'] as $m) {
                $body = trim((string)($m['body'] ?? '')); if ($body === '') continue;
                $au = $res['people'][imp_person_key(['name' => $m['name'] ?? '', 'email' => $m['email'] ?? ''])] ?? null;
                if (!$au || isset($inactive[$au])) $body = (($m['name'] ?? '') !== '' ? $m['name'] : 'Alguien') . ' (en ' . $srcName . '): ' . $body;
                $at = imp_date($m['at'] ?? '') ?: $created;
                $insM->execute([$tid, $au ?: $uid, mb_substr($body, 0, 20000), $at > $now ? $now : $at]); $stats['created']['comments']++;
            }
            tk_log($db, $tid, $uid, 'imported', $srcName);
            // Recordatorios ya "enviados": una tarea vieja no dispara "se venció" (ni "está por vencer") al importarla
            if ($t['due'] && !$completed && $t['due'] <= $due_lim) {
                $kind = $t['due'] < $today ? 'overdue' : 'due_soon';
                foreach (array_keys($who + [$uid => true]) as $u) { $insR->execute([$tid, $u, $kind, $t['due']]); if ($kind === 'overdue') $insR->execute([$tid, $u, 'due_soon', $t['due']]); }
            }
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

// ── Deshacer ────────────────────────────────────────────

/** Borra todo lo que creó la tanda (y nada más): tareas con sus pasos, comentarios y avisos; después tablero, proyectos, etiquetas, clientes y personas que quedaron sin uso. */
function imp_undo(PDO $db, int $id): array {
    $b = imp_batch($db, $id);
    if (!in_array($b['status'], ['done', 'error', 'running'], true)) throw new ImpError($b['status'] === 'undone' ? 'Esta importación ya se deshizo.' : 'Esta importación no se llegó a hacer.');
    $kept = [];
    $map = []; foreach ($db->query('SELECT local_type, local_id FROM g7_imp_map WHERE batch_id = ' . (int)$id)->fetchAll(PDO::FETCH_ASSOC) as $r) $map[$r['local_type']][] = $r['local_id'];
    $n = ['tasks' => 0];
    $db->beginTransaction();
    try {
        $tasks = array_map('intval', $map['task'] ?? []);
        foreach (array_chunk($tasks, 500) as $ch) {
            $in = implode(',', $ch);
            // Subtareas que alguien sumó a mano a una tarea importada: quedan sueltas (no se borra nada que no sea de la tanda)
            $db->exec("UPDATE g7_tasks SET parent_id = NULL WHERE parent_id IN ($in) AND id NOT IN ($in)");
            $cm = $db->query("SELECT id FROM g7_task_comments WHERE task_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
            if ($cm) foreach (array_chunk(array_map('intval', $cm), 1000) as $cc) $db->exec('DELETE FROM g7_task_comment_reactions WHERE comment_id IN (' . implode(',', $cc) . ')');
            foreach (['g7_task_assignees', 'g7_task_checks', 'g7_task_comments', 'g7_task_activity', 'g7_task_reminders', 'g7_task_content', 'g7_wk_field_values', 'g7_task_time'] as $tb)
                try { $db->exec("DELETE FROM $tb WHERE task_id IN ($in)"); } catch (Throwable $e) {}
            try { $db->exec("DELETE FROM g7_wk_task_deps WHERE task_id IN ($in) OR depends_on IN ($in)"); } catch (Throwable $e) {}
            try { $db->exec("DELETE FROM g7_notifications WHERE type LIKE 'task%' AND target_id IN ($in)"); } catch (Throwable $e) {}
            $n['tasks'] += $db->exec("DELETE FROM g7_tasks WHERE id IN ($in)");
        }
        foreach ($map['milestone'] ?? [] as $mid) {
            $q = $db->prepare('SELECT COUNT(*) FROM g7_tasks WHERE milestone_id = ?'); $q->execute([(int)$mid]);
            if ((int)$q->fetchColumn()) { $kept[] = 'un hito que ya tiene otras tareas'; continue; }
            $db->prepare('DELETE FROM g7_wk_milestones WHERE id = ?')->execute([(int)$mid]);
        }
        foreach ($map['project'] ?? [] as $pid) {
            $q = $db->prepare('SELECT COUNT(*) FROM g7_tasks WHERE project_id = ?'); $q->execute([(int)$pid]);
            if ((int)$q->fetchColumn()) { $kept[] = 'un proyecto que ya tiene otras tareas'; continue; }
            $db->prepare('DELETE FROM g7_wk_milestones WHERE project_id = ?')->execute([(int)$pid]);
            $db->prepare('DELETE FROM g7_wk_project_members WHERE project_id = ?')->execute([(int)$pid]);
            $db->prepare('DELETE FROM g7_wk_projects WHERE id = ?')->execute([(int)$pid]);
        }
        foreach ($map['board'] ?? [] as $bid) {
            $q = $db->prepare('SELECT COUNT(*) FROM g7_tasks WHERE board_id = ?'); $q->execute([(int)$bid]);
            if ((int)$q->fetchColumn()) { $kept[] = 'el tablero, porque ya tiene otras tareas'; continue; }
            foreach (['g7_wk_board_members', 'g7_wk_fields'] as $tb) try { $db->prepare("DELETE FROM $tb WHERE board_id = ?")->execute([(int)$bid]); } catch (Throwable $e) {}
            $db->prepare('DELETE FROM g7_wk_boards WHERE id = ? AND is_default = 0')->execute([(int)$bid]);
        }
        if ($map['label'] ?? []) {
            $raw = $db->query("SELECT cfg_value FROM g7_config WHERE cfg_key = 'tasks_config'")->fetchColumn();
            $saved = $raw ? (json_decode((string)$raw, true) ?: []) : [];
            $gone = [];
            foreach ($map['label'] as $lid) {
                $q = $db->prepare('SELECT COUNT(*) FROM g7_tasks WHERE labels LIKE ?'); $q->execute(['%' . json_encode((string)$lid) . '%']);
                if ((int)$q->fetchColumn()) { $kept[] = 'una etiqueta que ya usan otras tareas'; continue; }
                $gone[] = $lid;
            }
            if ($gone && isset($saved['labels'])) {
                $saved['labels'] = array_values(array_filter($saved['labels'], fn($l) => !in_array($l['id'], $gone, true)));
                $db->prepare("UPDATE g7_config SET cfg_value = ? WHERE cfg_key = 'tasks_config'")->execute([json_encode($saved, JSON_UNESCAPED_UNICODE)]);
            }
        }
        foreach (['client' => 'g7_clients', 'brand' => 'g7_brands'] as $lt => $tb) foreach ($map[$lt] ?? [] as $cid) {
            $q = $db->prepare('SELECT COUNT(*) FROM g7_tasks WHERE client_id = ?'); $q->execute([(int)$cid]);
            if ((int)$q->fetchColumn()) { $kept[] = 'un cliente que ya tiene otras tareas'; continue; }
            $db->prepare("DELETE FROM $tb WHERE id = ?")->execute([(int)$cid]);
        }
        foreach ($map['user'] ?? [] as $u) {
            $u = (int)$u;
            $q = $db->prepare('SELECT active, last_login FROM g7_users WHERE id = ?'); $q->execute([$u]); $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $used = (int)$row['active'] || $row['last_login'];
            foreach (['SELECT COUNT(*) FROM g7_task_assignees WHERE user_id = ?', 'SELECT COUNT(*) FROM g7_task_comments WHERE user_id = ?'] as $sql) { $q = $db->prepare($sql); $q->execute([$u]); if ((int)$q->fetchColumn()) $used = true; }
            if ($used) { $kept[] = 'una persona que ya se usa en otras partes'; continue; }
            $db->prepare('DELETE FROM g7_users WHERE id = ? AND active = 0')->execute([$u]);
        }
        $db->prepare('DELETE FROM g7_imp_map WHERE batch_id = ?')->execute([$id]);
        $db->prepare("UPDATE g7_imp_batches SET status = 'undone', undone_at = ?, updated_at = ? WHERE id = ?")->execute([tk_now(), tk_now(), $id]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    imp_payload_drop($id);
    return ['ok' => true, 'tasks' => $n['tasks'], 'kept' => array_values(array_unique($kept))];
}

/** Importaciones anteriores (para el historial de la pantalla). */
function imp_history(PDO $db, int $limit = 30): array {
    $rows = $db->query('SELECT b.id, b.source, b.file_name, b.status, b.board_id, b.total, b.done_n, b.stats, b.created_at, b.finished_at, b.undone_at, u.display_name, u.username, w.name AS board_name
                        FROM g7_imp_batches b LEFT JOIN g7_users u ON u.id = b.created_by LEFT JOIN g7_wk_boards w ON w.id = b.board_id
                        WHERE b.status <> \'preview\' ORDER BY b.id DESC LIMIT ' . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
    return array_map(function ($r) {
        $s = json_decode((string)$r['stats'], true) ?: [];
        return ['id' => (int)$r['id'], 'source' => $r['source'], 'source_name' => IMP_SOURCES[$r['source']]['name'] ?? $r['source'], 'file_name' => $r['file_name'], 'status' => $r['status'],
                'board_id' => $r['board_id'] ? (int)$r['board_id'] : null, 'board_name' => $r['board_name'], 'total' => (int)$r['total'], 'done' => (int)$r['done_n'],
                'created' => $s['created'] ?? [], 'skipped_n' => (int)($s['skipped_n'] ?? 0), 'by' => $r['display_name'] ?: $r['username'], 'at' => $r['created_at'], 'undone_at' => $r['undone_at']];
    }, $rows);
}
