<?php
/**
 * importar/parsers/jira.php — CSV de Jira Cloud (Exportar › Exportar Excel CSV, todos los campos).
 * Jira repite columnas: "Labels" (una por etiqueta), "Comment" ("12/Mar/24 10:15 AM;id-de-cuenta;texto"), "Attachment"
 * ("fecha;id;archivo.png;https://…") y "Sprint". Se juntan: etiquetas en una sola columna, comentarios y adjuntos aparte.
 * Subtareas: "Parent id" (o "Parent") apunta al "Issue id" de la principal. "Resolved" con fecha marca la tarea como terminada.
 */
function imp_parse_jira(string $path, string $name): array {
    [$head, $rows] = imp_csv_parse((string)file_get_contents($path));
    if (!in_array('Summary', $head, true) || !in_array('Issue key', $head, true)) throw new ImpError('Este CSV no parece de Jira (le faltan las columnas "Summary" e "Issue key").');
    $multi = ['labels' => [], 'comment' => [], 'attachment' => [], 'sprint' => [], 'watchers' => []];
    foreach ($head as $i => $h) { $k = strtolower(trim($h)); if (isset($multi[$k])) $multi[$k][] = $i; }
    $extra = [];
    foreach ($rows as $i => $r) {
        $x = ['comments' => [], 'links' => [], 'files' => []];
        foreach ($multi['comment'] as $ci) {
            $v = trim((string)($r[$ci] ?? '')); if ($v === '') continue;
            $p = explode(';', $v, 3);
            if (count($p) === 3 && imp_date($p[0])) $x['comments'][] = ['name' => '', 'email' => '', 'body' => $p[2], 'at' => $p[0]];
            else $x['comments'][] = ['name' => '', 'email' => '', 'body' => $v, 'at' => ''];
        }
        foreach ($multi['attachment'] as $ai) {
            $v = trim((string)($r[$ai] ?? '')); if ($v === '') continue;
            $p = explode(';', $v);
            $url = (string)end($p); $file = count($p) >= 4 ? $p[count($p) - 2] : basename($url);
            if (preg_match('#^https?://#i', $url)) $x['links'][] = ['name' => imp_str($file, 120), 'url' => $url];
            else $x['files'][] = imp_str($file, 120);
        }
        $extra[$i] = array_filter($x);
    }
    // Una columna por cosa: las etiquetas juntas y el último sprint
    $newHead = []; $map = [];
    foreach ($head as $i => $h) {
        $k = strtolower(trim($h));
        if (in_array($i, array_merge($multi['comment'], $multi['attachment'], $multi['watchers']), true)) continue;
        if (in_array($k, ['labels', 'sprint'], true) && $multi[$k][0] !== $i) continue;
        $newHead[] = $h; $map[] = $i;
    }
    $out = [];
    foreach ($rows as $r) {
        $row = [];
        foreach ($map as $i) {
            $k = strtolower(trim($head[$i]));
            if ($k === 'labels') $row[] = implode(', ', array_filter(array_map(fn($j) => trim((string)($r[$j] ?? '')), $multi['labels'])));
            elseif ($k === 'sprint') { $sp = array_values(array_filter(array_map(fn($j) => trim((string)($r[$j] ?? '')), $multi['sprint']))); $row[] = $sp ? end($sp) : ''; }
            else $row[] = (string)($r[$i] ?? '');
        }
        $out[] = $row;
    }
    $head = imp_unique_head($newHead);
    $pn = array_search('Project name', $head, true);
    $parent = in_array('Parent id', $head, true) ? 'Parent id' : (in_array('Parent', $head, true) ? 'Parent' : '');
    return ['kind' => 'table', 'board' => $pn !== false ? imp_str($out[0][$pn] ?? '', 80) : imp_board_from_file($name), 'head' => $head, 'rows' => $out, 'extra' => $extra,
        'guess' => imp_guess_map($head, array_filter(['ext_id' => 'Issue id', 'title' => 'Summary', 'description' => 'Description', 'status' => 'Status', 'assignees' => 'Assignee',
            'priority' => 'Priority', 'labels' => 'Labels', 'due' => 'Due date', 'created' => 'Created', 'completed' => 'Resolved', 'parent' => $parent, 'milestone' => 'Sprint',
            'start' => 'Custom field (Start date)'], fn($v) => $v !== ''))];
}
