<?php
/**
 * capacidad/lib.php — Capacidad del equipo por persona y semana (2026-12-02). Doc: toolz/CAPACIDAD.md
 * Disponible: el horario de la persona en su departamento (g7_wk_member_cap, % de dedicación) o, si no tiene, el horario general
 * de Capacidad (por defecto 8 h de lunes a viernes); menos feriados y cierres para todos, y sus ausencias (g7_wk_dayoff).
 * Asignado: lo que falta de las tareas abiertas (estimación − horas ya cargadas), repartido en los días hábiles entre el inicio
 * (u hoy) y la fecha límite, en partes iguales entre sus responsables; lo vencido cae hoy. Más la carga planificada de los
 * tickets de las Solicitudes (g7_wk_load). Las tareas sin estimación se cuentan aparte.
 */
require_once __DIR__ . '/../auth.php';

const CAP_WEEKS = 8;
function cap_enabled(): bool { return is_file(__DIR__ . '/../trabajo/lib.php'); }
function cap_has(PDO $db, string $t): bool { static $c = []; if (!isset($c[$t])) { try { $c[$t] = (bool)$db->query('SHOW TABLES LIKE ' . $db->quote($t))->fetchColumn(); } catch (Throwable $e) { $c[$t] = false; } } return $c[$t]; }
/** Horario general (minutos por día de la semana 1-7) para quien no tiene uno en su departamento. */
function cap_default(): array {
    $d = json_decode((string)g7_cfg('cap_default', ''), true);
    return is_array($d) && count($d) === 7 ? array_map('intval', $d) : [1 => 480, 2 => 480, 3 => 480, 4 => 480, 5 => 480, 6 => 0, 7 => 0];
}
function cap_default_save(array $hours): array {
    $d = []; for ($i = 1; $i <= 7; $i++) $d[$i] = max(0, min(1440, (int)round((float)str_replace(',', '.', (string)($hours[$i] ?? $hours[(string)$i] ?? 0)) * 60)));
    g7_cfg_set('cap_default', json_encode($d)); return $d;
}
/** Minutos de un horario por rangos {"1": [["09:00","13:00"], …]} → [1..7 => minutos]. */
function cap_from_ranges(array $h): array {
    $o = []; for ($i = 1; $i <= 7; $i++) { $m = 0; foreach ((array)($h[$i] ?? $h[(string)$i] ?? []) as $r) { if (!is_array($r) || count($r) < 2) continue; [$a, $b] = $r; $m += ((int)substr($b, 0, 2) * 60 + (int)substr($b, 3, 2)) - ((int)substr($a, 0, 2) * 60 + (int)substr($a, 3, 2)); } $o[$i] = max(0, $m); }
    return $o;
}
/** Personas activas con su horario semanal en minutos y su % de dedicación. */
function cap_people(PDO $db): array {
    $def = cap_default(); $out = [];
    $mc = [];
    if (cap_has($db, 'g7_wk_member_cap')) foreach ($db->query('SELECT user_id, hours, cap_pct, works FROM g7_wk_member_cap ORDER BY (hours IS NULL), team_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $mc[(int)$r['user_id']] ??= $r;
    $dept = [];   // horario del departamento principal de cada persona (si no tiene uno propio)
    if (cap_has($db, 'g7_wk_dept')) try { foreach ($db->query('SELECT m.user_id, d.hours FROM g7_team_members m JOIN g7_wk_dept d ON d.team_id = m.team_id ORDER BY m.is_primary DESC')->fetchAll(PDO::FETCH_ASSOC) as $r) $dept[(int)$r['user_id']] ??= $r['hours']; } catch (Throwable $e) {}
    foreach ($db->query("SELECT id, COALESCE(NULLIF(display_name, ''), username) AS name FROM g7_users WHERE active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $id = (int)$u['id']; $m = $mc[$id] ?? null;
        if ($m && !(int)$m['works']) continue;   // no toma trabajo
        $src = $m && $m['hours'] ? json_decode((string)$m['hours'], true) : ($dept[$id] ?? null ? json_decode((string)$dept[$id], true) : null);
        $hours = is_array($src) && array_sum(cap_from_ranges($src)) > 0 ? cap_from_ranges($src) : $def;
        $pct = $m ? max(0, min(100, (int)$m['cap_pct'])) : 100;
        $out[$id] = ['id' => $id, 'name' => $u['name'], 'hours' => array_map(fn($x) => (int)floor($x * $pct / 100), $hours), 'pct' => $pct];
    }
    return $out;
}
function cap_monday(string $day): string { return date('Y-m-d', strtotime($day . ' -' . ((int)date('N', strtotime($day)) - 1) . ' days')); }

/** Capacidad y carga de N semanas desde la semana de $from. */
function cap_board(PDO $db, ?string $from = null, int $weeks = CAP_WEEKS): array {
    $today = date('Y-m-d'); $start = cap_monday($from ?: $today); $weeks = max(1, min(26, $weeks));
    $end = date('Y-m-d', strtotime($start . ' +' . ($weeks * 7 - 1) . ' days'));
    $people = cap_people($db);
    $W = []; for ($i = 0; $i < $weeks; $i++) $W[] = date('Y-m-d', strtotime($start . " +$i weeks"));
    $wk = fn(string $day) => cap_monday($day);
    // Ausencias y cierres
    $offs = cap_has($db, 'g7_wk_dayoff') ? (function () use ($db, $start, $end) { $q = $db->prepare('SELECT team_id, user_id, date_from, date_to, minutes, kind FROM g7_wk_dayoff WHERE date_from <= ? AND date_to >= ?'); $q->execute([$end, $start]); return $q->fetchAll(PDO::FETCH_ASSOC); })() : [];
    $avail = []; $dayMin = [];   // [uid][week] minutos; [uid][day] minutos disponibles (para repartir)
    foreach ($people as $p) {
        foreach ($W as $w) $avail[$p['id']][$w] = 0;
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
            $day = date('Y-m-d', $ts); $min = $p['hours'][(int)date('N', $ts)] ?? 0;
            foreach ($offs as $o) {
                if ($o['date_from'] > $day || $o['date_to'] < $day) continue;
                $mine = (int)$o['user_id'] === $p['id']; $all = $o['user_id'] === null && $o['team_id'] === null;
                if (!$mine && !$all) continue;
                $min = $o['minutes'] === null ? 0 : max(0, $min - (int)$o['minutes']);
            }
            $dayMin[$p['id']][$day] = $min; $avail[$p['id']][$wk($day)] += $min;
        }
    }
    // Carga de las tareas abiertas
    $load = []; $items = []; $noEst = []; $over = [];
    if (cap_has($db, 'g7_tasks') && cap_has($db, 'g7_task_assignees')) {
        $logged = cap_has($db, 'g7_task_time') ? '(SELECT COALESCE(SUM(x.minutes), 0) FROM g7_task_time x WHERE x.task_id = t.id)' : '0';
        $rows = $db->query("SELECT t.id, t.title, t.estimate_min, t.start_date, t.due_date, $logged AS done_min, GROUP_CONCAT(a.user_id) AS who
            FROM g7_tasks t JOIN g7_task_assignees a ON a.task_id = t.id WHERE t.completed_at IS NULL AND t.archived = 0 GROUP BY t.id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $t) {
            $who = array_values(array_filter(array_map('intval', explode(',', (string)$t['who'])), fn($u) => isset($people[$u]))); if (!$who) continue;
            if (!$t['estimate_min']) { foreach ($who as $u) $noEst[$u] = ($noEst[$u] ?? 0) + 1; continue; }
            $left = max(0, (int)$t['estimate_min'] - (int)$t['done_min']); if (!$left) continue;
            $due = $t['due_date'] ?: null;   // sin fecha límite: se reparte en los próximos 5 días
            $from = max($today, (string)($t['start_date'] ?: $today)); $to = $due ? max($today, $due) : date('Y-m-d', strtotime($today . ' +4 days'));
            if ($due && $due < $today) { $from = $to = $today; $over[(int)$t['id']] = true; }
            if ($from > $to) $from = $to;
            $per = $left / count($who);
            foreach ($who as $u) {
                $days = []; for ($ts = strtotime($from); $ts <= strtotime($to); $ts += 86400) { $d = date('Y-m-d', $ts); if (($dayMin[$u][$d] ?? 0) > 0) $days[] = $d; }
                if (!$days) $days = [$to];   // sin días hábiles en el rango: todo el último día
                $each = $per / count($days);
                foreach ($days as $d) { if ($d < $start || $d > $end) continue; $w = $wk($d); $load[$u][$w] = ($load[$u][$w] ?? 0) + $each; $items[$u][$w][(int)$t['id']] = ['id' => (int)$t['id'], 'title' => $t['title'], 'due' => $due, 'late' => isset($over[(int)$t['id']]), 'min' => ($items[$u][$w][(int)$t['id']]['min'] ?? 0) + $each]; }
            }
        }
    }
    // Carga planificada de tickets (Solicitudes)
    if (cap_has($db, 'g7_wk_load')) { $q = $db->prepare('SELECT user_id, day, SUM(minutes) m FROM g7_wk_load WHERE user_id IS NOT NULL AND day BETWEEN ? AND ? GROUP BY user_id, day'); $q->execute([$start, $end]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $u = (int)$r['user_id']; if (!isset($people[$u])) continue; $w = $wk($r['day']); $load[$u][$w] = ($load[$u][$w] ?? 0) + (int)$r['m']; $items[$u][$w]['tk'] = ['id' => 0, 'title' => 'Tickets de Solicitudes', 'min' => round(($items[$u][$w]['tk']['min'] ?? 0) + (int)$r['m'])]; } }
    $rows = [];
    foreach ($people as $p) {
        $cells = [];
        foreach ($W as $w) { $a = $avail[$p['id']][$w] ?? 0; $l = (int)round($load[$p['id']][$w] ?? 0); $cells[] = ['week' => $w, 'avail' => $a, 'load' => $l, 'pct' => $a > 0 ? (int)round($l * 100 / $a) : ($l > 0 ? 999 : 0), 'items' => array_map(fn($i) => ['min' => (int)round($i['min'])] + $i, array_values($items[$p['id']][$w] ?? []))]; }
        $rows[] = ['id' => $p['id'], 'name' => $p['name'], 'pct' => $p['pct'], 'no_estimate' => $noEst[$p['id']] ?? 0, 'cells' => $cells];
    }
    return ['start' => $start, 'weeks' => $W, 'today' => $today, 'people' => $rows, 'default' => cap_default()];
}
