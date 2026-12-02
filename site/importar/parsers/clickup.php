<?php
/**
 * importar/parsers/clickup.php — CSV de ClickUp (⋯ › Exportar › CSV, todas las columnas).
 * Columnas: Task ID, Task Name, Task Content, Status, Date Created, Due Date, Start Date (milisegundos), Parent ID, Assignees
 * ("[Ana, Juan]"), Tags, Priority (urgent/high/normal/low o 1-4), List Name, Folder Name, Space Name, Checklists, Comments, Attachments.
 * Checklists, Comments y Attachments vienen como JSON (o texto): se separan en pasos, comentarios y links.
 */
function imp_parse_clickup(string $path, string $name): array {
    [$head, $rows] = imp_csv_parse((string)file_get_contents($path));
    if (!in_array('Task Name', $head, true) || !in_array('Task ID', $head, true)) throw new ImpError('Este CSV no parece de ClickUp (le faltan las columnas "Task ID" y "Task Name").');
    $ci = array_search('Checklists', $head, true); $mi = array_search('Comments', $head, true); $ai = array_search('Attachments', $head, true);
    $pi = array_search('Priority', $head, true);
    $extra = [];
    foreach ($rows as $i => &$r) {
        $x = [];
        if ($ci !== false) $x['checks'] = imp_clickup_checks((string)$r[$ci]);
        if ($mi !== false) $x['comments'] = imp_clickup_comments((string)$r[$mi]);
        if ($ai !== false) foreach (imp_clickup_json_or_list((string)$r[$ai]) as $a) {
            $url = is_array($a) ? (string)($a['url'] ?? '') : (string)$a;
            if (preg_match('#^https?://#i', $url)) $x['links'][] = ['name' => is_array($a) ? (string)($a['title'] ?? $a['name'] ?? '') : '', 'url' => $url];
        }
        if ($pi !== false) $r[$pi] = ['1' => 'Urgente', '2' => 'Alta', '3' => 'Normal', '4' => 'Baja'][trim((string)$r[$pi])] ?? $r[$pi];
        if ($x) $extra[$i] = $x;
    }
    unset($r);
    // Las columnas que ya se separaron no se ofrecen para mapear
    [$head, $rows] = imp_drop_cols($head, $rows, array_filter([$ci, $mi, $ai], fn($v) => $v !== false));
    $li = array_search('List Name', $head, true);
    return ['kind' => 'table', 'board' => $li !== false ? imp_str($rows[0][$li] ?? '', 80) : imp_board_from_file($name), 'head' => $head, 'rows' => $rows, 'extra' => $extra,
        'guess' => imp_guess_map($head, ['ext_id' => 'Task ID', 'title' => 'Task Name', 'description' => 'Task Content', 'status' => 'Status', 'created' => 'Date Created',
            'due' => 'Due Date', 'start' => 'Start Date', 'parent' => 'Parent ID', 'assignees' => 'Assignees', 'labels' => 'Tags', 'priority' => 'Priority'])];
}

function imp_clickup_json_or_list(string $v): array {
    $v = trim($v); if ($v === '') return [];
    $j = json_decode($v, true);
    return is_array($j) ? $j : imp_list($v);
}
/** Checklists: {"Lista": [{"name": "Paso", "resolved": true}]}, [{"name": "Lista", "items": [...]}] o líneas "- [x] Paso". */
function imp_clickup_checks(string $v): array {
    $v = trim($v); if ($v === '') return [];
    $j = json_decode($v, true); $out = [];
    $item = fn($it) => ['body' => (string)(is_array($it) ? ($it['name'] ?? $it['text'] ?? '') : $it), 'done' => is_array($it) && !empty($it['resolved'] ?? $it['done'] ?? $it['checked'] ?? false)];
    if (is_array($j)) {
        $groups = [];
        if ($j && array_keys($j) !== range(0, count($j) - 1)) foreach ($j as $gn => $items) $groups[] = [(string)$gn, (array)$items];
        else foreach ($j as $g) $groups[] = is_array($g) && isset($g['items']) ? [(string)($g['name'] ?? ''), (array)$g['items']] : ['', [$g]];
        $named = count(array_filter($groups, fn($g) => $g[0] !== '')) > 1;
        foreach ($groups as [$gn, $items]) foreach ($items as $it) { $x = $item($it); if ($named && $gn !== '') $x['body'] = $gn . ': ' . $x['body']; $out[] = $x; }
    } else foreach (preg_split('/\r?\n/', $v) as $l) {
        if (!preg_match('/^\s*[-*]?\s*(\[( |x|X)\])?\s*(.+)$/', $l, $m)) continue;
        $out[] = ['body' => trim($m[3]), 'done' => strtolower($m[2] ?? '') === 'x'];
    }
    return array_values(array_filter($out, fn($x) => trim($x['body']) !== ''));
}
/** Comments: [{"text": "...", "by": "Ana", "date": 1710000000000}] o texto (un comentario por línea). */
function imp_clickup_comments(string $v): array {
    $v = trim($v); if ($v === '') return [];
    $j = json_decode($v, true); $out = [];
    if (is_array($j)) foreach ($j as $c) {
        if (!is_array($c)) { $out[] = ['name' => '', 'email' => '', 'body' => (string)$c, 'at' => '']; continue; }
        $by = $c['by'] ?? $c['user'] ?? $c['author'] ?? '';
        $out[] = ['name' => (string)(is_array($by) ? ($by['username'] ?? $by['name'] ?? '') : $by), 'email' => (string)(is_array($by) ? ($by['email'] ?? '') : ''),
                  'body' => (string)($c['text'] ?? $c['comment_text'] ?? $c['comment'] ?? ''), 'at' => (string)($c['date'] ?? $c['created'] ?? '')];
    } else foreach (preg_split('/\r?\n/', $v) as $l) if (trim($l) !== '') $out[] = ['name' => '', 'email' => '', 'body' => trim($l), 'at' => ''];
    return $out;
}
/** Saca columnas de la tabla (por índice) y deja todo alineado. */
function imp_drop_cols(array $head, array $rows, array $drop): array {
    if (!$drop) return [$head, $rows];
    $keep = array_values(array_diff(array_keys($head), $drop));
    $pick = fn(array $r) => array_map(fn($i) => $r[$i] ?? '', $keep);
    return [$pick($head), array_map($pick, $rows)];
}
