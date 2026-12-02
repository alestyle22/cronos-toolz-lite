<?php
/**
 * trabajo/tk_files_lib.php — Adjuntos de los tickets en Trabajo › Tickets (mismos archivos y tabla que el Portal de Solicitudes:
 * g7_wk_tk_files, carpeta _private/solicitudes/<ticket>/, entregados por portal_file.php después de mirar el permiso).
 * Se suben en partes con portal_api.php (upload_start / upload_chunk / upload_done) y se atan a la respuesta acá.
 * Y "Lo que pidió": las respuestas del formulario por secciones, con el tipo de cada campo para mostrarlas lindas (trabajo.js).
 */

function wk_tkf_dir(): string { return defined('G7_PT_DIR') ? G7_PT_DIR : dirname(__DIR__) . '/_private/solicitudes'; }

/** Adjuntos de un ticket que esta persona puede ver (los internos, solo quien atiende). */
function wk_tkf_list(PDO $db, int $ticketId, bool $agent): array {
    try {
        $q = $db->prepare('SELECT id, msg_id, field_id, name, ext, size, internal, user_id, created_at FROM g7_wk_tk_files WHERE ticket_id = ? AND done = 1' . ($agent ? '' : ' AND internal = 0') . ' ORDER BY id');
        $q->execute([$ticketId]);
    } catch (Throwable $e) { return []; }   // sitio sin el Portal todavía: sin tabla, sin adjuntos
    return array_map(fn($f) => ['id' => (int)$f['id'], 'msg_id' => $f['msg_id'] ? (int)$f['msg_id'] : null, 'field_id' => $f['field_id'], 'name' => $f['name'], 'ext' => $f['ext'],
        'size' => (int)$f['size'], 'internal' => (int)$f['internal'], 'user_id' => (int)$f['user_id'], 'created_at' => $f['created_at']], $q->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Ata a un mensaje los archivos que subió esta persona (tokens de upload_done): los pasa de tmp/ a la carpeta del ticket.
 * Hasta 10 por mensaje. Devuelve cuántos quedaron. Lanza RuntimeException si alguno no es de esta persona o no terminó de subir.
 */
function wk_tkf_attach(PDO $db, int $ticketId, array $tokens, int $uid, int $msgId, bool $internal): int {
    $tokens = array_values(array_unique(array_filter(array_map(fn($t) => preg_replace('/[^a-f0-9]/', '', (string)(is_array($t) ? ($t['token'] ?? '') : $t)), $tokens))));
    if (!$tokens) return 0;
    if (count($tokens) > 10) throw new RuntimeException('Hasta 10 archivos por mensaje');
    $dir = wk_tkf_dir(); $n = 0;
    foreach ($tokens as $tok) {
        $q = $db->prepare('SELECT * FROM g7_wk_tk_files WHERE token = ? AND user_id = ? AND done = 1 AND ticket_id IS NULL'); $q->execute([$tok, $uid]); $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Un archivo no terminó de subir: volvé a adjuntarlo');
        if (!is_dir("$dir/$ticketId")) @mkdir("$dir/$ticketId", 0755, true);
        if (!@rename("$dir/tmp/$tok", "$dir/$ticketId/$tok.{$r['ext']}")) throw new RuntimeException('No se pudo guardar ' . $r['name']);
        $db->prepare('UPDATE g7_wk_tk_files SET ticket_id = ?, msg_id = ?, internal = ? WHERE id = ?')->execute([$ticketId, $msgId, $internal ? 1 : 0, (int)$r['id']]);
        $n++;
    }
    return $n;
}

/**
 * "Lo que pidió" por secciones: [{title, icon, rows: [{id, label, type, text, chips?, date?, url?, color?, user?, wide?}]}].
 * Portal de Solicitudes: con la estructura de la versión con la que nació el pedido. Formularios viejos: una sola sección.
 */
function wk_tkf_request(PDO $db, array $t, array $cfg): array {
    $q = $db->prepare('SELECT answers FROM g7_wk_tickets WHERE id = ?'); $q->execute([(int)$t['id']]);   // las respuestas tal cual (ticket_get ya las pasó a texto)
    $raw = json_decode((string)$q->fetchColumn(), true) ?: [];
    if (!$raw) return [];
    $out = [];
    if (!empty($t['form_version_id']) && function_exists('pt_items')) {
        $q = $db->prepare('SELECT schema_json FROM g7_wk_form_versions WHERE id = ?'); $q->execute([(int)$t['form_version_id']]);
        $sch = pt_clean_schema(json_decode((string)$q->fetchColumn(), true) ?: []);
        $cats = []; foreach ($db->query('SELECT id, name, color, icon FROM g7_wk_ticket_cats') as $c) $cats[(int)$c['id']] = $c;
        $prios = array_column($cfg['priorities'] ?? [], null, 'id');
        foreach ($sch['sections'] ?? [] as $sec) {
            $rows = [];
            foreach (pt_items(['sections' => [$sec]]) as $it) {
                $id = $it['id'] ?? ''; $type = $it['type'] ?? '';
                if ($id === '' || !array_key_exists($id, $raw) || in_array($type, ['separator', 'heading', 'paragraph', 'info', 'group'], true)) continue;
                if ($type === 'hidden' && empty($t['agent'])) continue;
                $v = $raw[$id];
                $txt = pt_answer_text($it, $v, fn($u) => wk_user_name($db, $u), fn($c) => (string)($cats[$c]['name'] ?? ''));
                if ($txt === '') continue;
                $row = ['id' => $id, 'label' => ($it['label'] ?? '') ?: (PT_TYPES[$type][0] ?? ''), 'type' => $type, 'text' => $txt];
                if (in_array($type, ['select', 'radio', 'multiselect'], true)) {
                    $sel = (array)$v; $row['chips'] = [];
                    foreach ($it['options'] ?? [] as $o) if (in_array($o['v'], $sel, true)) $row['chips'][] = ['l' => $o['l'], 'icon' => $o['icon'] ?? '', 'color' => $o['color'] ?? ''];
                } elseif ($type === 'catpick' && isset($cats[(int)$v])) $row['chips'] = [['l' => $cats[(int)$v]['name'], 'icon' => (string)$cats[(int)$v]['icon'], 'color' => (string)$cats[(int)$v]['color']]];
                elseif ($type === 'priority' && isset($prios[$v])) $row['chips'] = [['l' => $prios[$v]['name'], 'icon' => 'fa-flag', 'color' => (string)($prios[$v]['color'] ?? '')]];
                elseif ($type === 'date') $row['date'] = (string)$v;
                elseif ($type === 'url') $row['url'] = (string)$v;
                elseif ($type === 'color') $row['color'] = (string)$v;
                elseif (in_array($type, ['person', 'approval'], true)) $row['user'] = (int)$v;
                if (in_array($type, ['textarea', 'file', 'image'], true) || mb_strlen($txt) > 90) $row['wide'] = true;
                $rows[] = $row;
            }
            if ($rows) $out[] = ['title' => (string)($sec['title'] ?? ''), 'icon' => (string)($sec['icon'] ?? ''), 'rows' => $rows];
        }
        return $out;
    }
    // Formulario viejo de Trabajo › Solicitudes: lista de campos con "section" como títulos
    if (!empty($t['form_id'])) {
        $q = $db->prepare('SELECT fields FROM g7_wk_forms WHERE id = ?'); $q->execute([(int)$t['form_id']]);
        $sec = ['title' => '', 'icon' => '', 'rows' => []];
        foreach (json_decode((string)$q->fetchColumn(), true) ?: [] as $f) {
            if (($f['type'] ?? '') === 'section') { if ($sec['rows']) $out[] = $sec; $sec = ['title' => (string)($f['label'] ?? ''), 'icon' => '', 'rows' => []]; continue; }
            $id = $f['id'] ?? ''; if ($id === '' || !isset($raw[$id]) || $raw[$id] === '') continue;
            $v = $raw[$id]; $type = $f['type'] ?? 'text';
            $txt = $type === 'check' ? ($v ? 'Sí' : 'No') : ($type === 'person' ? wk_user_name($db, (int)$v) : (is_array($v) ? implode(', ', $v) : (string)$v));
            $row = ['id' => $id, 'label' => (string)($f['label'] ?? ''), 'type' => $type, 'text' => $txt];
            if ($type === 'date') $row['date'] = (string)$v; if ($type === 'url') $row['url'] = (string)$v; if ($type === 'person') $row['user'] = (int)$v;
            if ($type === 'textarea' || mb_strlen($txt) > 90) $row['wide'] = true;
            $sec['rows'][] = $row;
        }
        if ($sec['rows']) $out[] = $sec;
    }
    return $out;
}
