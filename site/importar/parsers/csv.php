<?php
/**
 * importar/parsers/csv.php — Planilla genérica: Excel (.xlsx) o CSV (coma, punto y coma o tabulación; UTF-8 o Windows-1252).
 * La primera fila con datos son los encabezados; cada fila que sigue es una tarea. Las columnas se adivinan por el nombre
 * (en español o en inglés) y se corrigen en pantalla. Las fechas de Excel (número de serie) se convierten solas.
 */
function imp_parse_csv(string $path, string $name): array {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        $sheet = xlsx_read($path, 1, IMP_MAX_ROWS + 50);
        while ($sheet && !array_filter($sheet[0], fn($v) => trim((string)$v) !== '')) array_shift($sheet);
        if (!$sheet) throw new ImpError('La planilla está vacía.');
        $head = array_map(fn($h) => imp_str($h, 120), array_shift($sheet));
        while ($head && end($head) === '') array_pop($head);
        $rows = [];
        foreach ($sheet as $r) {
            if (!array_filter($r, fn($v) => trim((string)$v) !== '')) continue;
            if (count($rows) >= IMP_MAX_ROWS) throw new ImpError('La planilla tiene más de ' . number_format(IMP_MAX_ROWS, 0, ',', '.') . ' filas: partila en partes.');
            $rows[] = array_map('strval', array_pad(array_slice($r, 0, count($head)), count($head), ''));
        }
    } else [$head, $rows] = imp_csv_parse((string)file_get_contents($path));
    foreach ($head as $i => $h) if ($h === '') $head[$i] = 'Columna ' . ($i + 1);
    $head = imp_unique_head($head);
    return ['kind' => 'table', 'board' => imp_board_from_file($name), 'head' => $head, 'rows' => $rows, 'extra' => [], 'guess' => imp_guess_map($head)];
}
