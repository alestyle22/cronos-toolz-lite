<?php
/**
 * importar/parsers/trello.php — JSON del tablero de Trello (Menú › Imprimir, exportar y compartir › Exportar como JSON).
 * Va directo al formato común: listas → estados, tarjetas → tareas, checklists → pasos, comentarios (actions commentCard),
 * etiquetas, miembros, fechas (due/start/dueComplete) y adjuntos (los links se copian; los archivos subidos solo se nombran).
 * Las tarjetas y listas archivadas no se importan (quedan en "salteadas"). Prioridad: un campo personalizado "Prioridad"/"Priority".
 */

const IMP_TRELLO_COLORS = ['green' => '#22c55e', 'yellow' => '#eab308', 'orange' => '#f97316', 'red' => '#ef4444', 'purple' => '#a855f7', 'blue' => '#3b82f6',
    'sky' => '#0ea5e9', 'lime' => '#84cc16', 'pink' => '#ec4899', 'black' => '#475569'];
const IMP_TRELLO_NAMES = ['green' => 'Verde', 'yellow' => 'Amarilla', 'orange' => 'Naranja', 'red' => 'Roja', 'purple' => 'Violeta', 'blue' => 'Azul',
    'sky' => 'Celeste', 'lime' => 'Lima', 'pink' => 'Rosa', 'black' => 'Negra'];

function imp_parse_trello(string $path, string $name): array {
    $j = json_decode(imp_utf8((string)file_get_contents($path)), true);
    if (!is_array($j) || !isset($j['cards']) || !isset($j['lists'])) throw new ImpError('Este archivo no es un tablero de Trello exportado como JSON.');
    $skipped = [];
    // Listas → estados (en el orden del tablero)
    $lists = array_values(array_filter((array)$j['lists'], 'is_array'));
    usort($lists, fn($a, $b) => (float)($a['pos'] ?? 0) <=> (float)($b['pos'] ?? 0));
    $listName = []; $statuses = []; $closedList = [];
    foreach ($lists as $l) {
        $lid = (string)($l['id'] ?? ''); $ln = imp_str($l['name'] ?? '', 60) ?: 'Lista';
        $listName[$lid] = $ln;
        if (!empty($l['closed'])) { $closedList[$lid] = true; continue; }
        if (!isset(array_column($statuses, null, 'key')[$ln])) $statuses[] = ['key' => $ln, 'name' => $ln, 'done' => (bool)preg_match(IMP_DONE_RX, $ln), 'color' => ''];
    }
    // Etiquetas, miembros, checklists y comentarios
    $labels = []; $labelColors = [];
    foreach ((array)($j['labels'] ?? []) as $l) {
        $n = imp_str($l['name'] ?? '', 40) ?: (IMP_TRELLO_NAMES[$l['color'] ?? ''] ?? '');
        if ($n === '') continue;
        $labels[(string)$l['id']] = $n;
        $labelColors[$n] = IMP_TRELLO_COLORS[$l['color'] ?? ''] ?? '#8b8b94';
    }
    $members = [];
    foreach ((array)($j['members'] ?? []) as $m) $members[(string)$m['id']] = ['name' => imp_str($m['fullName'] ?? $m['username'] ?? '', 100), 'email' => imp_str($m['email'] ?? '', 160)];
    $checks = [];
    foreach ((array)($j['checklists'] ?? []) as $cl) $checks[(string)($cl['idCard'] ?? '')][] = $cl;
    $comments = [];
    foreach ((array)($j['actions'] ?? []) as $a) {
        if (($a['type'] ?? '') !== 'commentCard') continue;
        $cid = (string)($a['data']['card']['id'] ?? ''); $mc = $a['memberCreator'] ?? [];
        $who = $members[(string)($a['idMemberCreator'] ?? '')] ?? ['name' => imp_str($mc['fullName'] ?? $mc['username'] ?? '', 100), 'email' => ''];
        $comments[$cid][] = ['name' => $who['name'], 'email' => $who['email'], 'body' => (string)($a['data']['text'] ?? ''), 'at' => (string)($a['date'] ?? '')];
    }
    // Prioridad: campo personalizado de lista llamado "Prioridad" o "Priority"
    $prioField = null; $prioOpts = [];
    foreach ((array)($j['customFields'] ?? []) as $f) if (preg_match('/^(prioridad|priority)$/i', trim((string)($f['name'] ?? '')))) {
        $prioField = (string)$f['id'];
        foreach ((array)($f['options'] ?? []) as $o) $prioOpts[(string)$o['id']] = (string)($o['value']['text'] ?? '');
    }
    $cards = array_values(array_filter((array)$j['cards'], 'is_array'));
    usort($cards, fn($a, $b) => [(string)($a['idList'] ?? ''), (float)($a['pos'] ?? 0)] <=> [(string)($b['idList'] ?? ''), (float)($b['pos'] ?? 0)]);
    $tasks = [];
    foreach ($cards as $c) {
        $cid = (string)($c['id'] ?? ''); $title = imp_str($c['name'] ?? '', 250);
        if ($cid === '' || $title === '') continue;
        if (!empty($c['closed'])) { $skipped[] = ['what' => $title, 'why' => 'Está archivada en Trello']; continue; }
        if (isset($closedList[(string)($c['idList'] ?? '')])) { $skipped[] = ['what' => $title, 'why' => 'Su lista está archivada en Trello']; continue; }
        $ck = [];
        $cls = $checks[$cid] ?? [];
        usort($cls, fn($a, $b) => (float)($a['pos'] ?? 0) <=> (float)($b['pos'] ?? 0));
        foreach ($cls as $cl) {
            $items = (array)($cl['checkItems'] ?? []);
            usort($items, fn($a, $b) => (float)($a['pos'] ?? 0) <=> (float)($b['pos'] ?? 0));
            foreach ($items as $it) $ck[] = ['body' => (count($cls) > 1 ? imp_str($cl['name'] ?? '', 60) . ': ' : '') . (string)($it['name'] ?? ''), 'done' => ($it['state'] ?? '') === 'complete'];
        }
        $links = []; $files = [];
        foreach ((array)($c['attachments'] ?? []) as $at) {
            $url = (string)($at['url'] ?? '');
            if (!empty($at['isUpload'])) $files[] = imp_str($at['name'] ?? basename($url), 120);
            elseif (preg_match('#^https?://#i', $url)) $links[] = ['name' => imp_str($at['name'] ?? '', 120), 'url' => $url];
        }
        $prio = '';
        if ($prioField) foreach ((array)($c['customFieldItems'] ?? []) as $fi) if ((string)($fi['idCustomField'] ?? '') === $prioField) $prio = $prioOpts[(string)($fi['idValue'] ?? '')] ?? (string)($fi['value']['text'] ?? '');
        $cm = $comments[$cid] ?? [];
        usort($cm, fn($a, $b) => strcmp($a['at'], $b['at']));
        $tasks[] = [
            'ext' => $cid, 'title' => $title, 'description' => (string)($c['desc'] ?? ''), 'status' => $listName[(string)($c['idList'] ?? '')] ?? '',
            'done' => null, 'due' => imp_day($c['due'] ?? ''), 'start' => imp_day($c['start'] ?? ''), 'priority' => $prio,
            'labels' => array_values(array_unique(array_filter(array_map(fn($id) => $labels[(string)$id] ?? '', (array)($c['idLabels'] ?? []))))),
            'assignees' => array_values(array_filter(array_map(fn($id) => $members[(string)$id] ?? null, (array)($c['idMembers'] ?? [])))),
            'client' => '', 'project' => '', 'milestone' => '', 'parent' => '', 'checks' => $ck, 'comments' => $cm, 'links' => $links, 'files' => $files,
            // El id de Trello empieza con la fecha de creación (segundos, en hexadecimal)
            'created' => preg_match('/^[0-9a-f]{8}/i', $cid) ? date('Y-m-d H:i:s', hexdec(substr($cid, 0, 8))) : null,
            'completed' => !empty($c['dueComplete']) && !empty($c['dateLastActivity']) ? imp_date($c['dateLastActivity']) : null,
        ];
    }
    return ['kind' => 'native', 'common' => [
        'source' => 'trello', 'board' => ['ext' => 'trello:' . (string)($j['id'] ?? ''), 'name' => imp_str($j['name'] ?? '', 80)],
        'statuses' => $statuses, 'tasks' => $tasks, 'skipped' => $skipped, 'warnings' => [], 'label_colors' => $labelColors,
    ]];
}
