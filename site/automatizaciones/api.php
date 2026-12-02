<?php
/**
 * automatizaciones/api.php — Acciones de la pantalla de Automatizaciones (JSON {action}, cabecera X-AU: 1).
 * Módulo "automatizaciones": view = ver reglas e historial; edit = crear, editar, prender, apagar y borrar. Doc: toolz/AUTOMATIZACIONES.md
 */
require_once __DIR__ . '/lib.php';
$me = getCurrentUser();
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
$out = function ($v, int $c = 200) { http_response_code($c); echo json_encode($v, JSON_UNESCAPED_UNICODE); exit; };
$fail = fn(string $m, int $c = 400) => $out(['error' => $m], $c);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Pedido inválido.', 405);
if (!$me || !g7_can((int)$me['id'], 'automatizaciones')) $fail('No tienes acceso a Automatizaciones.', 403);
if (($_SERVER['HTTP_X_AU'] ?? '') !== '1') $fail('Pedido inválido.', 403);
$db = getDB(); au_install($db);
$uid = (int)$me['id']; $canEdit = g7_can($uid, 'automatizaciones', 'edit');
$in = json_decode((string)file_get_contents('php://input'), true) ?: []; $act = (string)($in['action'] ?? '');
$write = !in_array($act, ['boot', 'list', 'runs', 'test'], true);
if ($write && !$canEdit) $fail('No tienes permiso para editar automatizaciones.', 403);
if ($write && function_exists('lic_readonly') && lic_readonly()) $fail(lic_readonly_msg(), 423);
session_write_close();

/** Lo que el editor necesita para armar los menús: eventos disponibles, campos, acciones, personas, departamentos, tableros… */
$boot = function () use ($db, $uid, $canEdit): array {
    $events = [];
    foreach (AU_EVENTS as $k => $e) if (au_event_available($k)) $events[$k] = ['label' => $e[0], 'area' => $e[1], 'fields' => array_values(array_unique(array_merge(AU_COMMON, $e[3]))), 'opts' => $e[4] ?? null];
    $safe = function (string $sql) use ($db) { try { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; } };
    $users = array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name']], $safe("SELECT id, COALESCE(NULLIF(display_name, ''), username) AS name FROM g7_users WHERE active = 1 ORDER BY name"));
    $teams = array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name']], $safe('SELECT id, name FROM g7_teams WHERE active = 1 ORDER BY name'));
    $boards = []; $statuses = []; $prios = []; $cats = []; $stages = []; $convs = [];
    if (is_file(dirname(__DIR__) . '/trabajo/lib.php')) {
        try {
            require_once dirname(__DIR__) . '/trabajo/lib.php';
            $cfg = tk_config($db);
            $prios = array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name']], $cfg['priorities']);
            foreach ($safe('SELECT id, name, statuses FROM g7_wk_boards WHERE archived = 0 ORDER BY position, name') as $b) {
                $boards[] = ['id' => (int)$b['id'], 'name' => $b['name']];
                foreach (wk_statuses($db, wk_board($db, (int)$b['id']), $cfg) as $s) $statuses[$s['id']] = $s['name'];
            }
            $cats = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], $safe('SELECT id, name FROM g7_wk_ticket_cats WHERE active = 1 ORDER BY position, name'));
        } catch (Throwable $e) {}
    }
    $stages = array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name']], $safe('SELECT id, name FROM g7_crm_stages WHERE active = 1 ORDER BY position'));
    $convs = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], $safe("SELECT id, name FROM g7_ch_convs WHERE kind = 'channel' AND (archived = 0 OR archived IS NULL) ORDER BY name"));
    $clients = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], $safe("SELECT id, name FROM g7_clients ORDER BY name LIMIT 500"));
    $wa = false; try { if (is_file(dirname(__DIR__) . '/integraciones/lib.php')) { require_once dirname(__DIR__) . '/integraciones/lib.php'; $wa = function_exists('int_ready') && int_ready('whatsapp'); } } catch (Throwable $e) {}
    $boardRules = 0; try { $boardRules = (int)$db->query('SELECT COUNT(*) FROM g7_wk_automations')->fetchColumn(); } catch (Throwable $e) {}
    $fields = []; foreach (AU_FIELDS as $k => $f) $fields[$k] = ['label' => $f[0], 'type' => $f[1]];
    $acts = []; foreach (AU_ACTIONS as $k => $a) $acts[$k] = ['label' => $a[0], 'icon' => $a[1], 'params' => $a[2]];
    return ['events' => $events, 'fields' => $fields + ['link' => ['label' => 'Link', 'type' => 'text']], 'ops' => AU_OPS, 'actions' => $acts, 'recipes' => array_values(array_filter(au_recipes(), fn($r) => isset($events[$r['event']]))),
        'users' => $users, 'teams' => $teams, 'boards' => $boards, 'statuses' => $statuses, 'priorities' => $prios, 'categories' => $cats, 'stages' => $stages, 'convs' => $convs, 'clients' => $clients,
        'whatsapp' => $wa, 'board_rules' => $boardRules, 'can' => ['edit' => $canEdit], 'me' => $uid];
};
$withStats = function (array $rules) use ($db): array {
    foreach ($rules as &$r) {
        $q = $db->prepare("SELECT COUNT(*) FROM g7_au_runs WHERE rule_id = ? AND ok = 0 AND created_at >= ?"); $q->execute([$r['id'], date('Y-m-d H:i:s', time() - 7 * 86400)]);
        $r['errors7'] = (int)$q->fetchColumn();
        $r['event_label'] = AU_EVENTS[$r['event']][0] ?? $r['event'];
        $r['available'] = au_event_available($r['event']);
    }
    return $rules;
};

try {
    switch ($act) {
        case 'boot': $out($boot() + ['rules' => $withStats(au_rules($db))]);
        case 'list': $out(['rules' => $withStats(au_rules($db))]);
        case 'runs': $out(['runs' => au_runs($db, (int)($in['rule_id'] ?? 0), 100)]);
        case 'test': $out(au_test($db, (array)($in['rule'] ?? [])));
        case 'save': $out(['ok' => true, 'rule' => au_save($db, (array)($in['rule'] ?? []), $uid)]);
        case 'toggle': au_toggle($db, (int)($in['id'] ?? 0), !empty($in['on'])); $out(['ok' => true]);
        case 'delete': au_delete($db, (int)($in['id'] ?? 0)); $out(['ok' => true]);
        case 'recipe': {
            $k = (string)($in['key'] ?? ''); $r = array_values(array_filter(au_recipes(), fn($x) => $x['key'] === $k))[0] ?? null;
            if (!$r) $fail('Esa receta no existe.');
            $out(['ok' => true, 'rule' => au_save($db, ['name' => $r['name'], 'event' => $r['event'], 'opts' => $r['opts'], 'conditions' => $r['conditions'], 'actions' => $r['actions'], 'recipe' => $r['key'], 'active' => true], $uid)]);
        }
    }
    $fail('Acción desconocida.');
} catch (RuntimeException $e) { $fail($e->getMessage()); }
catch (Throwable $e) { error_log('[automatizaciones api] ' . $e->getMessage()); $fail('No se pudo completar. Probá de nuevo.', 500); }
