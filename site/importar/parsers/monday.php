<?php
/**
 * importar/parsers/monday.php — Excel de un tablero de Monday (⋯ › Más acciones › Exportar tablero a Excel).
 * Forma de la hoja: A1 = nombre del tablero (a veces una fila de descripción abajo); después, por cada grupo, una fila con el
 * nombre del grupo, una fila de encabezados ("Name", "Person", "Status", "Date"…) y una fila por elemento. Debajo de un elemento,
 * una fila que empieza con "Subitems" trae los encabezados de sus subelementos (desde la columna B) y las filas que siguen,
 * con la columna A vacía, son los subelementos. Una fila vacía cierra el grupo.
 * Cada grupo suma la columna "Grupo"; los subelementos van como subtareas. Las fechas pueden venir como número de serie de Excel.
 */
const IMP_MONDAY_NAME = '/^(name|nombre|item|elemento|elementos|items|tarea|task)$/i';
const IMP_MONDAY_SUB = '/^(subitems|subelementos|sub-?items|subtareas)$/i';

function imp_parse_monday(string $path, string $name): array {
    $sheet = xlsx_read($path, 1, IMP_MAX_ROWS + 2000);
    if (!$sheet) throw new ImpError('La planilla está vacía.');
    $first = fn(array $r) => trim((string)($r[0] ?? ''));
    $nonEmpty = fn(array $r) => count(array_filter($r, fn($v) => trim((string)$v) !== ''));
    $board = imp_str($first($sheet[0]), 80);
    $head = null; $headIdx = []; $rows = []; $extra = []; $group = ''; $subHead = null; $last = null; $prevSingle = '';
    $allCols = [];   // encabezados de todos los grupos, en orden (cada grupo puede traer columnas distintas)
    foreach ($sheet as $n => $r) {
        $r = array_map(fn($v) => trim((string)$v), $r);
        $cnt = $nonEmpty($r);
        if ($cnt === 0) { $head = null; $subHead = null; $last = null; $prevSingle = ''; continue; }
        if ($head === null) {
            if (preg_match(IMP_MONDAY_NAME, $first($r)) && $cnt >= 2) {   // encabezados de un grupo
                $head = $r; $group = $prevSingle;
                foreach ($r as $h) if ($h !== '' && !preg_match(IMP_MONDAY_SUB, $h) && !in_array($h, $allCols, true)) $allCols[] = $h;
                continue;
            }
            if ($cnt === 1 && $n > 0) $prevSingle = $first($r) ?: (string)array_values(array_filter($r))[0];   // nombre del grupo
            continue;
        }
        if (preg_match(IMP_MONDAY_SUB, $first($r)) && $cnt >= 2) { $subHead = array_slice($r, 1); continue; }   // encabezados de subelementos
        if ($first($r) === '' && $subHead !== null && $last !== null) {   // un subelemento
            $vals = array_slice($r, 1); $s = [];
            foreach ($subHead as $i => $h) $s[mb_strtolower($h)] = $vals[$i] ?? '';
            $pick = function (string $rx) use ($s) { foreach ($s as $k => $v) if (preg_match($rx, $k)) return $v; return ''; };
            $extra[$last]['subtasks'][] = ['title' => $pick(IMP_MONDAY_NAME), 'status' => $pick('/^(status|estado)$/i'), 'assignees' => $pick('/^(owner|person|people|persona|personas|responsable)$/i'),
                'due' => imp_monday_date($pick('/^(date|fecha|due date|timeline|vencimiento)$/i'))];
            continue;
        }
        $subHead = null;
        $item = ['Grupo' => $group];
        foreach ($head as $i => $h) if ($h !== '' && !preg_match(IMP_MONDAY_SUB, $h)) $item[$h] = $r[$i] ?? '';
        $rows[] = $item; $last = count($rows) - 1;
        if (count($rows) > IMP_MAX_ROWS) throw new ImpError('El tablero tiene más de ' . number_format(IMP_MAX_ROWS, 0, ',', '.') . ' elementos: exportalo en partes.');
    }
    if (!$rows) throw new ImpError('No se encontraron elementos: ¿es el Excel que exporta Monday? Tiene que tener una fila de encabezados que empiece con "Name".');
    $cols = array_merge(['Grupo'], $allCols);
    $table = [];
    foreach ($rows as $it) {
        $row = [];
        foreach ($cols as $c) { $v = (string)($it[$c] ?? ''); $row[] = preg_match('/^(date|fecha|timeline|due|vencimiento|created|creaci)/i', $c) ? imp_monday_date($v) : $v; }
        $table[] = $row;
    }
    foreach ($extra as $i => $x) $extra[$i]['group'] = $rows[$i]['Grupo'];
    $p = ['kind' => 'table', 'board' => $board ?: imp_board_from_file($name), 'head' => $cols, 'rows' => $table, 'extra' => $extra];
    $p['guess'] = imp_guess_map($cols);
    return $p;
}

/** Fecha de una celda de Monday: número de serie de Excel o texto ("2024-03-12", "Mar 12, 2024"); un rango "A - B" deja la última. */
function imp_monday_date(string $v): string {
    $v = trim($v);
    if ($v === '') return '';
    if ($x = xlsx_date($v)) return $x;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+-\s+(\d{4}-\d{2}-\d{2})$/', $v, $m)) return $m[1] . ' → ' . $m[2];
    return $v;
}
