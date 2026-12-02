<?php
/**
 * importar/parsers/asana.php — CSV de un proyecto de Asana (flecha junto al nombre › Exportar › CSV).
 * Columnas de Asana: Task ID, Created At, Completed At, Last Modified, Name, Section/Column, Assignee, Assignee Email,
 * Start Date, Due Date, Tags, Notes, Projects, Parent task (el nombre de la principal) y los campos personalizados (Priority…).
 * Section/Column pasa a ser el estado; "Completed At" con fecha marca la tarea como terminada. Asana no exporta comentarios en el CSV.
 */
function imp_parse_asana(string $path, string $name): array {
    [$head, $rows] = imp_csv_parse((string)file_get_contents($path));
    if (!in_array('Name', $head, true) || !in_array('Task ID', $head, true)) throw new ImpError('Este CSV no parece de Asana (le faltan las columnas "Task ID" y "Name").');
    $proj = array_search('Projects', $head, true);
    $board = $proj !== false ? (imp_list((string)($rows[0][$proj] ?? ''))[0] ?? '') : '';
    return ['kind' => 'table', 'board' => $board ?: imp_board_from_file($name), 'head' => $head, 'rows' => $rows, 'extra' => [],
        'guess' => imp_guess_map($head, ['ext_id' => 'Task ID', 'title' => 'Name', 'status' => 'Section/Column', 'assignees' => 'Assignee', 'assignee_email' => 'Assignee Email',
            'description' => 'Notes', 'project' => 'Projects', 'parent' => 'Parent task', 'created' => 'Created At', 'completed' => 'Completed At', 'labels' => 'Tags'])];
}

/** Nombre de tablero a partir del archivo: "Campaña_verano.csv" → "Campaña verano". */
function imp_board_from_file(string $name): string {
    $b = pathinfo($name, PATHINFO_FILENAME);
    $b = preg_replace('/\s+[0-9a-f]{32}(_all)?$/i', '', $b);   // Notion agrega un hash al final
    $b = preg_replace('/[_]+/', ' ', $b);
    return imp_str($b, 80);
}
