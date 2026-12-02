<?php
/**
 * automatizaciones/lib.php — Motor de Automatizaciones de toda la plataforma (2026-12-02). Doc: toolz/AUTOMATIZACIONES.md
 * "Cuando pasa X (evento), si se cumple Y (condiciones), hacer Z (acciones)". Sin código.
 *  - Los módulos avisan con g7_emit() (emit_lib.php); los eventos por tiempo los revisa au_time_sweep() (barrido de agencias_sweep.php).
 *  - Lo que cumple una regla queda en la cola g7_au_jobs y se ejecuta al terminar el pedido (o en el barrido): nunca demora la pantalla.
 *  - "Esperar" reprograma el paso; un error reintenta con espera creciente (5 min, 30 min, 2 h) y después queda con error.
 *  - Sin vueltas infinitas: contador de vueltas global (G7_AUTO_DEPTH) compartido con las reglas de Trabajo y del Portal,
 *    tope AU_MAX_DEPTH, y un máximo de corridas por regla por hora.
 * Las reglas de los tableros de Trabajo (g7_wk_automations) siguen aparte; la pantalla las enlaza.
 */
require_once dirname(__DIR__) . '/auth.php';

const AU_MAX_DEPTH = 3;          // una acción puede disparar otra regla, hasta 3 vueltas
const AU_MAX_PER_HOUR = 200;     // corridas por regla por hora (si se pasa, se saltea y queda en el historial)
const AU_RETRY = [300, 1800, 7200];

// ── Campos de los datos de un evento (claves en castellano, se usan en condiciones y en {{variables}}) ──
const AU_FIELDS = [
    'titulo' => ['Título', 'text'], 'cliente_id' => ['Cliente', 'client'], 'cliente' => ['Nombre del cliente', 'text'], 'estado' => ['Estado', 'text'],
    'estado_anterior' => ['Estado anterior', 'text'], 'prioridad' => ['Prioridad', 'text'], 'responsables' => ['Responsable', 'users'], 'monto' => ['Monto', 'number'],
    'moneda' => ['Moneda', 'text'], 'etapa' => ['Etapa', 'text'], 'tablero_id' => ['Tablero', 'number'], 'departamento_id' => ['Departamento', 'number'],
    'categoria' => ['Categoría', 'text'], 'numero' => ['Número', 'text'], 'calificacion' => ['Calificación (1 a 5)', 'number'], 'origen' => ['Origen', 'text'],
    'red' => ['Red social', 'text'], 'texto' => ['Texto', 'text'], 'email' => ['Email', 'text'], 'dias' => ['Días', 'number'], 'autor' => ['Quién lo hizo', 'user'],
];
// Campos comunes a todos (siempre se pueden usar como variables)
const AU_COMMON = ['titulo', 'cliente_id', 'cliente', 'link', 'autor'];

/** Eventos: clave => [etiqueta, área, módulo que tiene que estar prendido (null = siempre), campos para condiciones, por tiempo (opciones)] */
const AU_EVENTS = [
    'task.created'     => ['Se crea una tarea', 'Tareas', 'tareas', ['estado', 'prioridad', 'responsables', 'tablero_id']],
    'task.status'      => ['Una tarea cambia de estado', 'Tareas', 'tareas', ['estado', 'estado_anterior', 'prioridad', 'responsables', 'tablero_id']],
    'task.done'        => ['Se termina una tarea', 'Tareas', 'tareas', ['prioridad', 'responsables', 'tablero_id']],
    'task.assigned'    => ['Se asigna una tarea', 'Tareas', 'tareas', ['estado', 'prioridad', 'responsables', 'tablero_id']],
    'task.comment'     => ['Comentan en una tarea', 'Tareas', 'tareas', ['texto', 'responsables', 'tablero_id']],
    'task.due_soon'    => ['Una tarea vence pronto', 'Tareas', 'tareas', ['estado', 'prioridad', 'responsables', 'tablero_id'], ['days']],
    'task.overdue'     => ['Una tarea se vence', 'Tareas', 'tareas', ['estado', 'prioridad', 'responsables', 'tablero_id'], []],
    'ticket.created'   => ['Llega un ticket o pedido', 'Tickets', 'tareas', ['prioridad', 'departamento_id', 'categoria', 'origen']],
    'ticket.status'    => ['Un ticket cambia de estado', 'Tickets', 'tareas', ['estado', 'estado_anterior', 'prioridad', 'departamento_id', 'categoria']],
    'ticket.assigned'  => ['Se asigna un ticket', 'Tickets', 'tareas', ['responsables', 'prioridad', 'departamento_id']],
    'ticket.replied'   => ['Responden un ticket', 'Tickets', 'tareas', ['texto', 'estado', 'prioridad', 'departamento_id']],
    'ticket.rated'     => ['Califican un pedido', 'Tickets', 'tareas', ['calificacion', 'departamento_id']],
    'client.created'   => ['Se carga un cliente', 'Clientes', 'clientes', ['estado']],
    'client.status'    => ['Un cliente cambia de estado', 'Clientes', 'clientes', ['estado', 'estado_anterior']],
    'client.inactive'  => ['Un cliente sin movimiento', 'Clientes', 'clientes', ['estado'], ['days']],
    'invoice.created'  => ['Se crea una factura', 'Facturas', 'facturacion', ['monto', 'moneda']],
    'invoice.issued'   => ['Se emite una factura', 'Facturas', 'facturacion', ['monto', 'moneda', 'numero']],
    'invoice.payment'  => ['Se registra un pago', 'Facturas', 'facturacion', ['monto', 'moneda', 'numero']],
    'invoice.paid'     => ['Una factura queda pagada', 'Facturas', 'facturacion', ['monto', 'moneda', 'numero']],
    'invoice.overdue'  => ['Una factura impaga después del vencimiento', 'Facturas', 'facturacion', ['monto', 'moneda', 'numero'], ['days']],
    'proposal.sent'    => ['Se manda una propuesta', 'Propuestas', 'propuestas', ['monto', 'moneda', 'numero']],
    'proposal.viewed'  => ['El cliente abre una propuesta', 'Propuestas', 'propuestas', ['monto', 'moneda', 'numero']],
    'proposal.accepted'=> ['El cliente acepta una propuesta', 'Propuestas', 'propuestas', ['monto', 'moneda', 'numero']],
    'proposal.rejected'=> ['El cliente rechaza una propuesta', 'Propuestas', 'propuestas', ['monto', 'moneda', 'numero', 'texto']],
    'approval.version' => ['Se sube una versión para aprobar', 'Aprobaciones', 'aprobaciones', []],
    'approval.approved'=> ['El cliente aprueba una pieza', 'Aprobaciones', 'aprobaciones', ['texto']],
    'approval.changes' => ['El cliente pide cambios', 'Aprobaciones', 'aprobaciones', ['texto']],
    'approval.pending' => ['Una pieza sin respuesta del cliente', 'Aprobaciones', 'aprobaciones', [], ['days']],
    'lead.created'     => ['Entra un contacto nuevo', 'Ventas', null, ['origen', 'email']],
    'lead.stage'       => ['Una oportunidad cambia de etapa', 'Ventas', 'ventas', ['etapa', 'monto', 'moneda', 'responsables']],
    'lead.won'         => ['Se gana una oportunidad', 'Ventas', 'ventas', ['monto', 'moneda', 'responsables']],
    'lead.lost'        => ['Se pierde una oportunidad', 'Ventas', 'ventas', ['monto', 'moneda', 'responsables', 'texto']],
    'lead.stale'       => ['Una oportunidad sin seguimiento', 'Ventas', 'ventas', ['etapa', 'monto', 'responsables'], ['days']],
    'content.created'  => ['Se carga un contenido', 'Contenido', 'promos', ['categoria', 'origen']],
    'order.paid'       => ['Se paga un pedido de la tienda', 'Tienda', 'tienda', ['monto', 'moneda']],
    'event_order.paid' => ['Se venden entradas', 'Eventos', 'eventos', ['monto', 'moneda']],
    'social.approved'  => ['Se aprueba una publicación', 'Social', 'social', ['red']],
    'social.published' => ['Sale una publicación', 'Social', 'social', ['red']],
    'user.created'     => ['Se suma una persona al equipo', 'Equipo', null, []],
    'schedule.daily'   => ['Todos los días', 'Calendario', null, [], ['hour']],
    'schedule.weekly'  => ['Todas las semanas', 'Calendario', null, [], ['weekday', 'hour']],
];
const AU_OPS = ['is' => 'es', 'is_not' => 'no es', 'contains' => 'contiene', 'gt' => 'mayor que', 'lt' => 'menor que', 'empty' => 'está vacío', 'not_empty' => 'no está vacío'];

/** Acciones: clave => [etiqueta, ícono, parámetros] */
const AU_ACTIONS = [
    'notify'      => ['Avisar en Cronos', 'fa-bell', ['to', 'text']],
    'email'       => ['Mandar un email', 'fa-envelope', ['to', 'email', 'subject', 'body']],
    'whatsapp'    => ['Mandar un WhatsApp', 'fa-brands fa-whatsapp', ['to', 'phone', 'template', 'lang', 'params']],
    'chat'        => ['Escribir en un canal del chat', 'fa-comments', ['conv', 'text']],
    'task'        => ['Crear una tarea', 'fa-list-check', ['title', 'board', 'assignee', 'due_days', 'priority', 'body']],
    'task_status' => ['Cambiar el estado de la tarea', 'fa-arrows-rotate', ['status']],
    'comment'     => ['Comentar en la tarea', 'fa-comment', ['text']],
    'ticket'      => ['Crear un ticket', 'fa-ticket', ['category', 'priority', 'title', 'body']],
    'lead_stage'  => ['Mover la oportunidad de etapa', 'fa-filter-circle-dollar', ['stage']],
    'webhook'     => ['Mandar a otra app (webhook)', 'fa-plug', ['url', 'secret']],
    'wait'        => ['Esperar', 'fa-hourglass-half', ['amount', 'unit']],
];

/** Recetas listas para prender con un clic. */
function au_recipes(): array {
    $r = fn($k, $name, $desc, $ev, $acts, $conds = [], $opts = []) => ['key' => $k, 'name' => $name, 'desc' => $desc, 'event' => $ev, 'opts' => $opts,
        'conditions' => ['join' => 'all', 'items' => $conds], 'actions' => $acts];
    return [
        $r('apr_done', 'Pieza aprobada → avisar al responsable', 'Cuando el cliente aprueba una pieza, avisa a quien la subió.', 'approval.approved',
            [['type' => 'notify', 'to' => 'owner', 'text' => '{{cliente}} aprobó «{{titulo}}» ✅']]),
        $r('apr_changes', 'Cambios pedidos → tarea de corrección', 'Cuando el cliente pide cambios, crea una tarea para el responsable con lo que pidió.', 'approval.changes',
            [['type' => 'task', 'title' => 'Corregir «{{titulo}}»', 'assignee' => 'owner', 'due_days' => 1, 'priority' => '', 'board' => 0, 'body' => "Pedido del cliente:\n{{texto}}\n\n{{link}}"]]),
        $r('inv_overdue', 'Factura vencida 3 días → email al cliente', 'Recuerda el pago por email cuando una factura lleva 3 días vencida.', 'invoice.overdue',
            [['type' => 'email', 'to' => 'client', 'email' => '', 'subject' => 'Recordatorio de pago · {{numero}}', 'body' => "Hola {{cliente}}:\n\nTe recordamos que la factura {{numero}} por {{moneda}} {{monto}} venció hace {{dias}} días.\n\nGracias."]], [], ['days' => 3]),
        $r('inv_paid', 'Factura pagada → aviso a administración', 'Avisa a los admins cuando una factura queda pagada.', 'invoice.paid',
            [['type' => 'notify', 'to' => 'admins', 'text' => '💰 {{cliente}} pagó la factura {{numero}} ({{moneda}} {{monto}})']]),
        $r('prop_ok', 'Propuesta aceptada → aviso a administración', 'Avisa a los admins cuando un cliente acepta una propuesta.', 'proposal.accepted',
            [['type' => 'notify', 'to' => 'admins', 'text' => '🎉 {{cliente}} aceptó la propuesta {{numero}} ({{moneda}} {{monto}})']]),
        $r('prop_seen', 'Propuesta abierta → tarea de seguimiento', 'Cuando el cliente abre la propuesta, crea una tarea para llamarlo al día siguiente.', 'proposal.viewed',
            [['type' => 'task', 'title' => 'Llamar a {{cliente}} por la propuesta {{numero}}', 'assignee' => 'actor', 'due_days' => 1, 'priority' => '', 'board' => 0, 'body' => '{{link}}']]),
        $r('lead_new', 'Contacto nuevo → tarea de llamar en 24 h', 'Cada contacto que entra por una landing genera una tarea para contactarlo.', 'lead.created',
            [['type' => 'task', 'title' => 'Contactar a {{titulo}}', 'assignee' => '', 'due_days' => 1, 'priority' => '', 'board' => 0, 'body' => "{{email}}\n{{link}}"]]),
        $r('lead_won', 'Oportunidad ganada → aviso a todo el equipo comercial', 'Avisa a los admins cuando se gana una oportunidad.', 'lead.won',
            [['type' => 'notify', 'to' => 'admins', 'text' => '🏆 Ganamos «{{titulo}}» ({{moneda}} {{monto}})']]),
        $r('lead_stale', 'Oportunidad quieta 7 días → recordar al responsable', 'Si una oportunidad no se movió en una semana, avisa al responsable.', 'lead.stale',
            [['type' => 'notify', 'to' => 'owner', 'text' => '«{{titulo}}» lleva {{dias}} días sin movimiento']], [], ['days' => 7]),
        $r('tk_urgent', 'Ticket urgente → avisar a los admins', 'Cuando llega un ticket urgente o crítico, avisa a los admins.', 'ticket.created',
            [['type' => 'notify', 'to' => 'admins', 'text' => '🚨 Ticket urgente: {{titulo}}']], [['field' => 'prioridad', 'op' => 'is', 'value' => 'urgente']]),
        $r('tk_rate_low', 'Calificación baja → avisar a los admins', 'Si un pedido recibe 2 estrellas o menos, avisa para revisarlo.', 'ticket.rated',
            [['type' => 'notify', 'to' => 'admins', 'text' => '⚠️ «{{titulo}}» recibió {{calificacion}} estrellas']], [['field' => 'calificacion', 'op' => 'lt', 'value' => '3']]),
        $r('task_overdue', 'Tarea vencida → avisar al responsable', 'Avisa al responsable cuando se le vence una tarea.', 'task.overdue',
            [['type' => 'notify', 'to' => 'owner', 'text' => '⏰ Se venció «{{titulo}}»']]),
        $r('task_done_client', 'Tarea de cliente terminada → comentario automático', 'Deja constancia en la tarea cuando se termina una tarea con cliente.', 'task.done',
            [['type' => 'comment', 'text' => 'Terminada. Avisar a {{cliente}} si corresponde.']], [['field' => 'cliente_id', 'op' => 'not_empty', 'value' => '']]),
        $r('client_new', 'Cliente nuevo → tarea de bienvenida', 'Cuando se carga un cliente, crea la tarea de armar su bienvenida.', 'client.created',
            [['type' => 'task', 'title' => 'Bienvenida para {{cliente}}', 'assignee' => 'actor', 'due_days' => 2, 'priority' => '', 'board' => 0, 'body' => 'Presentación, accesos y primera reunión.']]),
        $r('weekly', 'Todos los lunes → recordatorio de planificación', 'Cada lunes a las 9 avisa a los admins para planificar la semana.', 'schedule.weekly',
            [['type' => 'notify', 'to' => 'admins', 'text' => '📅 Lunes: hora de planificar la semana']], [], ['weekday' => 1, 'hour' => 9]),
        $r('new_user', 'Persona nueva → mensaje de bienvenida', 'Avisa a los admins cuando se suma alguien al equipo.', 'user.created',
            [['type' => 'notify', 'to' => 'admins', 'text' => '👋 Se sumó {{titulo}} al equipo']]),
    ];
}

// ── Tablas ───────────────────────────────────────────────────
function au_install(PDO $db): void {
    static $done = false; if ($done) return;
    if ((int)g7_cfg('au_schema', 0) >= 1) { $done = true; return; }
    $db->exec("CREATE TABLE IF NOT EXISTS g7_au_rules (
        id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, event VARCHAR(40) NOT NULL, opts VARCHAR(500) NOT NULL DEFAULT '{}',
        conditions TEXT NOT NULL, actions TEXT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, recipe VARCHAR(40) NOT NULL DEFAULT '',
        runs INT NOT NULL DEFAULT 0, last_run_at DATETIME NULL, last_error VARCHAR(300) NOT NULL DEFAULT '',
        created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, KEY event (event, active)
    ) DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS g7_au_jobs (
        id INT AUTO_INCREMENT PRIMARY KEY, rule_id INT NOT NULL, event VARCHAR(40) NOT NULL, data MEDIUMTEXT NOT NULL, step SMALLINT NOT NULL DEFAULT 0,
        depth TINYINT NOT NULL DEFAULT 1, run_at DATETIME NOT NULL, tries TINYINT NOT NULL DEFAULT 0, status VARCHAR(8) NOT NULL DEFAULT 'wait',
        last_error VARCHAR(300) NOT NULL DEFAULT '', run_id INT NULL, created_at DATETIME NOT NULL, KEY due (status, run_at), KEY rule (rule_id)
    ) DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS g7_au_runs (
        id INT AUTO_INCREMENT PRIMARY KEY, rule_id INT NOT NULL, job_id INT NULL, event VARCHAR(40) NOT NULL, subject VARCHAR(200) NOT NULL DEFAULT '',
        link VARCHAR(300) NOT NULL DEFAULT '', ok TINYINT(1) NOT NULL DEFAULT 1, status VARCHAR(10) NOT NULL DEFAULT 'running', summary VARCHAR(2000) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, KEY rule (rule_id, id)
    ) DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS g7_au_fired (
        rule_id INT NOT NULL, fire_key VARCHAR(80) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (rule_id, fire_key)
    ) DEFAULT CHARSET=utf8mb4");
    g7_cfg_set('au_schema', '1');
    $done = true;
}

// ── Disponibilidad ───────────────────────────────────────────
/** ¿El módulo del evento está en este sitio? (sin el módulo, el evento no se ofrece) */
function au_event_available(string $ev): bool {
    $def = AU_EVENTS[$ev] ?? null; if (!$def) return false;
    $m = $def[2];
    if ($m === null) return $ev !== 'lead.created' || is_file(dirname(__DIR__) . '/landing-gen-2/leads_lib.php') || is_file(dirname(__DIR__) . '/ventas/lib.php');
    if (!function_exists('g7_modules')) return true;
    $mods = g7_modules();
    return isset($mods[$m]) && (($mods[$m]['mode'] ?? '') !== 'off');
}
/** Recalcula la lista de eventos con reglas prendidas (la mira g7_emit para no cargar nada si no hay reglas). */
function au_refresh_events(PDO $db): array {
    au_install($db);
    $ev = array_values(array_unique(array_map('strval', $db->query('SELECT DISTINCT event FROM g7_au_rules WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN))));
    g7_cfg_set('au_events', json_encode($ev));
    return $ev;
}

// ── Reglas ───────────────────────────────────────────────────
function au_rule_row(array $r): array {
    $r['id'] = (int)$r['id']; $r['active'] = (bool)$r['active']; $r['runs'] = (int)$r['runs'];
    $r['opts'] = json_decode($r['opts'] ?: '{}', true) ?: [];
    $r['conditions'] = json_decode($r['conditions'] ?: '{}', true) ?: ['join' => 'all', 'items' => []];
    $r['actions'] = json_decode($r['actions'] ?: '[]', true) ?: [];
    return $r;
}
function au_rule(PDO $db, int $id): ?array {
    au_install($db);
    $q = $db->prepare('SELECT * FROM g7_au_rules WHERE id = ?'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC);
    return $r ? au_rule_row($r) : null;
}
function au_rules(PDO $db): array {
    au_install($db);
    return array_map('au_rule_row', $db->query('SELECT * FROM g7_au_rules ORDER BY active DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC));
}
/** Limpia y valida lo que manda el editor. */
function au_clean(array $in): array {
    $ev = (string)($in['event'] ?? '');
    if (!isset(AU_EVENTS[$ev])) throw new RuntimeException('Elegí qué tiene que pasar.');
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 160) ?: AU_EVENTS[$ev][0];
    $o = (array)($in['opts'] ?? []); $opts = [];
    foreach (AU_EVENTS[$ev][4] ?? [] as $k) {
        if ($k === 'days') $opts['days'] = max(0, min(365, (int)($o['days'] ?? 1)));
        if ($k === 'hour') $opts['hour'] = max(0, min(23, (int)($o['hour'] ?? 9)));
        if ($k === 'weekday') $opts['weekday'] = max(1, min(7, (int)($o['weekday'] ?? 1)));
    }
    $c = (array)($in['conditions'] ?? []); $items = [];
    foreach (array_slice((array)($c['items'] ?? []), 0, 12) as $it) {
        $f = (string)($it['field'] ?? ''); $op = (string)($it['op'] ?? 'is');
        if (!isset(AU_FIELDS[$f]) || !isset(AU_OPS[$op])) continue;
        $items[] = ['field' => $f, 'op' => $op, 'value' => mb_substr(trim((string)($it['value'] ?? '')), 0, 200)];
    }
    $acts = [];
    foreach (array_slice((array)($in['actions'] ?? []), 0, 12) as $a) {
        $t = (string)($a['type'] ?? '');
        if (!isset(AU_ACTIONS[$t])) continue;
        $x = ['type' => $t];
        foreach (AU_ACTIONS[$t][2] as $p) $x[$p] = is_scalar($a[$p] ?? '') ? mb_substr(trim((string)($a[$p] ?? '')), 0, $p === 'body' || $p === 'text' ? 4000 : 500) : '';
        if ($t === 'webhook') {
            if (!preg_match('#^https://[^\s/]+#i', $x['url'])) throw new RuntimeException('El webhook tiene que ser una dirección https://');
        }
        if ($t === 'wait') { $x['amount'] = (string)max(1, min(720, (int)$x['amount'])); $x['unit'] = in_array($x['unit'], ['minutes', 'hours', 'days'], true) ? $x['unit'] : 'hours'; }
        $acts[] = $x;
    }
    if (!array_filter($acts, fn($a) => $a['type'] !== 'wait')) throw new RuntimeException('Agregá al menos una acción.');
    return ['name' => $name, 'event' => $ev, 'opts' => $opts, 'conditions' => ['join' => ($c['join'] ?? 'all') === 'any' ? 'any' : 'all', 'items' => $items], 'actions' => $acts,
            'active' => !array_key_exists('active', $in) || !empty($in['active']), 'recipe' => preg_replace('/[^a-z0-9_]/', '', (string)($in['recipe'] ?? ''))];
}
function au_save(PDO $db, array $in, int $uid): array {
    au_install($db);
    $r = au_clean($in); $id = (int)($in['id'] ?? 0); $now = date('Y-m-d H:i:s');
    $vals = [$r['name'], $r['event'], json_encode($r['opts']), json_encode($r['conditions'], JSON_UNESCAPED_UNICODE), json_encode($r['actions'], JSON_UNESCAPED_UNICODE), $r['active'] ? 1 : 0, $r['recipe'], $now];
    if ($id) {
        if (!au_rule($db, $id)) throw new RuntimeException('Esa regla ya no existe.');
        $db->prepare('UPDATE g7_au_rules SET name = ?, event = ?, opts = ?, conditions = ?, actions = ?, active = ?, recipe = ?, updated_at = ? WHERE id = ?')->execute([...$vals, $id]);
    } else {
        $db->prepare('INSERT INTO g7_au_rules (name, event, opts, conditions, actions, active, recipe, updated_at, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([...$vals, $uid ?: null, $now]);
        $id = (int)$db->lastInsertId();
    }
    au_refresh_events($db);
    if (function_exists('g7_audit')) try { g7_audit('auto.save', 'regla ' . $id, $r['name'], $uid); } catch (Throwable $e) {}
    return au_rule($db, $id);
}
function au_toggle(PDO $db, int $id, bool $on): void {
    $db->prepare('UPDATE g7_au_rules SET active = ?, updated_at = NOW() WHERE id = ?')->execute([$on ? 1 : 0, $id]);
    au_refresh_events($db);
}
function au_delete(PDO $db, int $id): void {
    $db->prepare('DELETE FROM g7_au_rules WHERE id = ?')->execute([$id]);
    $db->prepare("UPDATE g7_au_jobs SET status = 'done', last_error = 'regla borrada' WHERE rule_id = ? AND status = 'wait'")->execute([$id]);
    $db->prepare('DELETE FROM g7_au_fired WHERE rule_id = ?')->execute([$id]);
    au_refresh_events($db);
}

// ── Datos del evento ─────────────────────────────────────────
function au_origin(): string { return function_exists('g7_site_origin') ? rtrim(g7_site_origin(), '/') : ''; }
/** Tarea como datos de evento. */
function au_task_data(PDO $db, int $id): array {
    $q = $db->prepare('SELECT t.*, (SELECT GROUP_CONCAT(a.user_id) FROM g7_task_assignees a WHERE a.task_id = t.id) AS asg FROM g7_tasks t WHERE t.id = ?'); $q->execute([$id]);
    $t = $q->fetch(PDO::FETCH_ASSOC); if (!$t) return [];
    $board = (int)($t['board_id'] ?: (function_exists('wk_general_id') ? wk_general_id($db) : 0));
    return ['tarea_id' => $id, 'titulo' => (string)$t['title'], 'estado' => (string)$t['status'], 'prioridad' => (string)$t['priority'], 'tablero_id' => $board,
            'responsables' => $t['asg'] ? array_map('intval', explode(',', $t['asg'])) : [], 'cliente_id' => $t['client_id'] ? (int)$t['client_id'] : null,
            'vence' => (string)($t['due_date'] ?? ''), 'link' => '/toolz/tareas.php?b=' . $board . '&t=' . $id];
}
/** Ticket como datos de evento. */
function au_ticket_data(PDO $db, int $id): array {
    $q = $db->prepare('SELECT t.*, c.name AS cat FROM g7_wk_tickets t LEFT JOIN g7_wk_ticket_cats c ON c.id = t.category_id WHERE t.id = ?'); $q->execute([$id]);
    $t = $q->fetch(PDO::FETCH_ASSOC); if (!$t) return [];
    return ['ticket_id' => $id, 'tarea_id' => $t['task_id'] ? (int)$t['task_id'] : null, 'titulo' => (string)$t['subject'], 'estado' => (string)$t['status'], 'prioridad' => (string)$t['priority'],
            'departamento_id' => $t['team_id'] ? (int)$t['team_id'] : null, 'categoria' => (string)($t['cat'] ?? ''), 'origen' => (string)($t['origin'] ?? 'ticket'),
            'responsables' => $t['assignee_id'] ? [(int)$t['assignee_id']] : [], 'solicitante' => (int)$t['requester_id'], 'numero' => 'T-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT),
            'link' => '/toolz/trabajo/#tickets/' . $id];
}
/** Completa los datos: tarea o ticket desde su id, nombre y contacto del cliente, link absoluto. */
function au_enrich(PDO $db, array $d): array {
    try {
        if (!empty($d['ticket_id']) && empty($d['titulo'])) $d = au_ticket_data($db, (int)$d['ticket_id']) + $d;
        elseif (!empty($d['tarea_id']) && empty($d['titulo'])) $d = au_task_data($db, (int)$d['tarea_id']) + $d;
        if (!empty($d['cliente_id']) && empty($d['cliente'])) {
            $q = $db->prepare('SELECT name, email, phone, whatsapp FROM g7_clients WHERE id = ?'); $q->execute([(int)$d['cliente_id']]);
            if ($c = $q->fetch(PDO::FETCH_ASSOC)) $d += ['cliente' => (string)$c['name'], 'cliente_email' => (string)$c['email'], 'cliente_telefono' => (string)($c['whatsapp'] ?: $c['phone'])];
        }
        if (!empty($d['autor']) && empty($d['autor_nombre'])) {
            $q = $db->prepare("SELECT COALESCE(NULLIF(display_name, ''), username) FROM g7_users WHERE id = ?"); $q->execute([(int)$d['autor']]);
            $d['autor_nombre'] = (string)$q->fetchColumn();
        }
    } catch (Throwable $e) {}
    $d['cliente'] = $d['cliente'] ?? '';
    $d['responsables'] = array_values(array_map('intval', (array)($d['responsables'] ?? [])));
    return $d;
}
/** {{campo}} → valor. Las listas se unen con coma; los responsables por nombre. El link sale absoluto. */
function au_render(string $tpl, array $d, ?PDO $db = null): string {
    return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($m) use ($d, $db) {
        $k = $m[1];
        if ($k === 'link') return isset($d['link']) && str_starts_with((string)$d['link'], '/') ? au_origin() . $d['link'] : (string)($d['link'] ?? '');
        if ($k === 'monto' && isset($d['monto'])) return number_format((float)$d['monto'], 2, ',', '.');
        if ($k === 'responsables' && $db && !empty($d['responsables'])) {
            $ids = implode(',', array_map('intval', $d['responsables']));
            return implode(', ', $db->query("SELECT COALESCE(NULLIF(display_name, ''), username) FROM g7_users WHERE id IN ($ids)")->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($k === 'autor' && isset($d['autor_nombre'])) return (string)$d['autor_nombre'];
        $v = $d[$k] ?? '';
        return is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v;
    }, $tpl);
}
/** ¿Se cumplen las condiciones? */
function au_match(array $conds, array $d): bool {
    $items = (array)($conds['items'] ?? []); if (!$items) return true;
    $any = ($conds['join'] ?? 'all') === 'any';
    foreach ($items as $c) {
        $hit = au_cond($c, $d);
        if ($any && $hit) return true;
        if (!$any && !$hit) return false;
    }
    return !$any;
}
function au_cond(array $c, array $d): bool {
    $v = $d[$c['field']] ?? null; $want = (string)($c['value'] ?? ''); $op = $c['op'] ?? 'is';
    $isEmpty = $v === null || $v === '' || $v === [] || $v === 0;
    switch ($op) {
        case 'empty': return $isEmpty;
        case 'not_empty': return !$isEmpty;
        case 'gt': return is_numeric($v) && is_numeric($want) && (float)$v > (float)$want;
        case 'lt': return is_numeric($v) && is_numeric($want) && (float)$v < (float)$want;
        case 'contains': return $want !== '' && mb_stripos(is_array($v) ? implode(' ', $v) : (string)$v, $want) !== false;
    }
    $eq = is_array($v) ? in_array($want, array_map('strval', $v), true) : mb_strtolower((string)$v) === mb_strtolower($want);
    return $op === 'is_not' ? !$eq : $eq;
}

// ── Entrada de eventos ───────────────────────────────────────
function au_depth(): int { return (int)($GLOBALS['G7_AUTO_DEPTH'] ?? 0); }
/** Un módulo avisó un evento (emit_lib.php). Encola una tarea por cada regla prendida que se cumple. */
function au_on_event(string $event, array $data): int {
    if (!isset(AU_EVENTS[$event]) || au_depth() >= AU_MAX_DEPTH) return 0;
    $db = getDB(); au_install($db);
    $q = $db->prepare('SELECT * FROM g7_au_rules WHERE active = 1 AND event = ?'); $q->execute([$event]);
    $rules = $q->fetchAll(PDO::FETCH_ASSOC); if (!$rules) return 0;
    $d = au_enrich($db, $data);
    $n = 0;
    foreach ($rules as $r) if (au_enqueue($db, au_rule_row($r), $event, $d)) $n++;
    if ($n) au_after_request();
    return $n;
}
/** Si la regla se cumple, la deja en la cola. */
function au_enqueue(PDO $db, array $rule, string $event, array $d, ?string $fireKey = null): bool {
    if (!au_match($rule['conditions'], $d)) return false;
    if ($fireKey !== null) {
        $ins = $db->prepare('INSERT IGNORE INTO g7_au_fired (rule_id, fire_key, created_at) VALUES (?, ?, NOW())'); $ins->execute([$rule['id'], mb_substr($fireKey, 0, 80)]);
        if (!$ins->rowCount()) return false;   // ya corrió para esto
    }
    $now = date('Y-m-d H:i:s');
    $hour = $db->prepare('SELECT COUNT(*) FROM g7_au_runs WHERE rule_id = ? AND created_at >= ?'); $hour->execute([$rule['id'], date('Y-m-d H:i:s', time() - 3600)]);
    if ((int)$hour->fetchColumn() >= AU_MAX_PER_HOUR) {
        $db->prepare("UPDATE g7_au_rules SET last_error = ? WHERE id = ?")->execute(['Se salteó: más de ' . AU_MAX_PER_HOUR . ' corridas en una hora', $rule['id']]);
        return false;
    }
    $db->prepare("INSERT INTO g7_au_runs (rule_id, event, subject, link, ok, status, summary, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 'running', '', ?, ?)")
       ->execute([$rule['id'], $event, mb_substr((string)($d['titulo'] ?? ''), 0, 200), mb_substr((string)($d['link'] ?? ''), 0, 300), $now, $now]);
    $runId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO g7_au_jobs (rule_id, event, data, step, depth, run_at, status, run_id, created_at) VALUES (?, ?, ?, 0, ?, ?, 'wait', ?, ?)")
       ->execute([$rule['id'], $event, json_encode($d, JSON_UNESCAPED_UNICODE), au_depth() + 1, $now, $runId, $now]);
    return true;
}
/** Ejecuta la cola al terminar el pedido (después de mandar la respuesta, si se puede). */
function au_after_request(): void {
    static $set = false; if ($set) return; $set = true;
    if (!empty($GLOBALS['AU_SYNC'])) return;   // pruebas: se procesa a mano con au_process()
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') @fastcgi_finish_request();
        try { au_process(getDB(), 25, 8); } catch (Throwable $e) { error_log('[automatizaciones] ' . $e->getMessage()); }
    });
}

// ── Cola ─────────────────────────────────────────────────────
/** Corre lo que está pendiente (hasta $max tareas o $secs segundos). */
function au_process(PDO $db, int $max = 25, int $secs = 20): int {
    au_install($db);
    $lock = (int)$db->query("SELECT GET_LOCK('g7_au_jobs', 0)")->fetchColumn();
    if (!$lock) return 0;
    $n = 0; $t0 = microtime(true);
    try {
        while ($n < $max && microtime(true) - $t0 < $secs) {
            $q = $db->prepare("SELECT * FROM g7_au_jobs WHERE status = 'wait' AND run_at <= ? ORDER BY run_at, id LIMIT 1"); $q->execute([date('Y-m-d H:i:s')]);
            $job = $q->fetch(PDO::FETCH_ASSOC); if (!$job) break;
            au_run_job($db, $job); $n++;
        }
    } finally { $db->query("SELECT RELEASE_LOCK('g7_au_jobs')"); }
    return $n;
}
function au_run_job(PDO $db, array $job): void {
    $rule = au_rule($db, (int)$job['rule_id']);
    $runId = (int)$job['run_id'];
    if (!$rule || !$rule['active']) {
        $db->prepare("UPDATE g7_au_jobs SET status = 'done', last_error = 'regla apagada o borrada' WHERE id = ?")->execute([$job['id']]);
        au_run_end($db, $runId, true, 'No corrió: la regla está apagada', 'skipped'); return;
    }
    $d = json_decode($job['data'], true) ?: [];
    $acts = $rule['actions']; $step = (int)$job['step'];
    $sum = (string)$db->query('SELECT summary FROM g7_au_runs WHERE id = ' . $runId)->fetchColumn();
    $prevDepth = au_depth(); $GLOBALS['G7_AUTO_DEPTH'] = (int)$job['depth'];
    try {
        for ($i = $step; $i < count($acts); $i++) {
            $a = $acts[$i];
            if ($a['type'] === 'wait') {
                $sec = (int)$a['amount'] * ['minutes' => 60, 'hours' => 3600, 'days' => 86400][$a['unit']] ;
                $db->prepare("UPDATE g7_au_jobs SET step = ?, run_at = ?, tries = 0 WHERE id = ?")->execute([$i + 1, date('Y-m-d H:i:s', time() + $sec), $job['id']]);
                au_run_end($db, $runId, true, trim($sum . "\n⏳ Espera " . $a['amount'] . ' ' . ['minutes' => 'min', 'hours' => 'h', 'days' => 'días'][$a['unit']]), 'waiting');
                return;
            }
            $sum = trim($sum . "\n" . au_do($db, $rule, $a, $d, $runId));
            $db->prepare('UPDATE g7_au_jobs SET step = ? WHERE id = ?')->execute([$i + 1, $job['id']]);
        }
        $db->prepare("UPDATE g7_au_jobs SET status = 'done' WHERE id = ?")->execute([$job['id']]);
        au_run_end($db, $runId, true, $sum, 'done');
        $db->prepare("UPDATE g7_au_rules SET runs = runs + 1, last_run_at = NOW(), last_error = '' WHERE id = ?")->execute([$rule['id']]);
    } catch (Throwable $e) {
        $tries = (int)$job['tries'] + 1; $msg = mb_substr($e->getMessage(), 0, 280);
        if ($tries <= count(AU_RETRY)) {
            $db->prepare("UPDATE g7_au_jobs SET step = ?, tries = ?, last_error = ?, run_at = ? WHERE id = ?")->execute([$i ?? $step, $tries, $msg, date('Y-m-d H:i:s', time() + AU_RETRY[$tries - 1]), $job['id']]);
            au_run_end($db, $runId, false, trim($sum . "\n⚠️ " . $msg . ' (reintenta)'), 'retry');
        } else {
            $db->prepare("UPDATE g7_au_jobs SET status = 'error', tries = ?, last_error = ? WHERE id = ?")->execute([$tries, $msg, $job['id']]);
            au_run_end($db, $runId, false, trim($sum . "\n❌ " . $msg), 'error');
        }
        $db->prepare('UPDATE g7_au_rules SET last_error = ? WHERE id = ?')->execute([$msg, $rule['id']]);
    } finally { $GLOBALS['G7_AUTO_DEPTH'] = $prevDepth; }
}
function au_run_end(PDO $db, int $runId, bool $ok, string $summary, string $status): void {
    if ($runId) $db->prepare('UPDATE g7_au_runs SET ok = ?, status = ?, summary = ?, updated_at = NOW() WHERE id = ?')->execute([$ok ? 1 : 0, $status, mb_substr($summary, 0, 2000), $runId]);
}
/** Historial de una regla (o de todas). */
function au_runs(PDO $db, int $ruleId = 0, int $limit = 60): array {
    au_install($db);
    $w = $ruleId ? 'WHERE r.rule_id = ' . $ruleId : '';
    return array_map(fn($x) => ['id' => (int)$x['id'], 'rule_id' => (int)$x['rule_id'], 'ok' => (bool)$x['ok']] + $x,
        $db->query("SELECT r.*, u.name AS rule_name FROM g7_au_runs r LEFT JOIN g7_au_rules u ON u.id = r.rule_id $w ORDER BY r.id DESC LIMIT " . max(1, min(300, $limit)))->fetchAll(PDO::FETCH_ASSOC));
}

// ── Acciones ─────────────────────────────────────────────────
function au_lib(string $rel): bool { $f = dirname(__DIR__) . '/' . $rel; if (!is_file($f)) return false; require_once $f; return true; }
/** Personas de un destino: owner (responsables), actor (quien lo hizo), user:N, team:N, admins, requester (quien pidió el ticket). */
function au_people(PDO $db, string $to, array $d): array {
    if ($to === 'owner') return $d['responsables'] ?: (isset($d['autor']) ? [(int)$d['autor']] : []);
    if ($to === 'actor') return !empty($d['autor']) ? [(int)$d['autor']] : [];
    if ($to === 'requester') return !empty($d['solicitante']) ? [(int)$d['solicitante']] : [];
    if ($to === 'admins') return array_map('intval', $db->query("SELECT id FROM g7_users WHERE active = 1 AND role = 'admin'")->fetchAll(PDO::FETCH_COLUMN));
    if (preg_match('/^user:(\d+)$/', $to, $m)) return [(int)$m[1]];
    if (preg_match('/^team:(\d+)$/', $to, $m)) {
        $q = $db->prepare('SELECT m.user_id FROM g7_team_members m JOIN g7_users u ON u.id = m.user_id AND u.active = 1 WHERE m.team_id = ?'); $q->execute([(int)$m[1]]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
    return [];
}
/** Hace una acción y devuelve una línea de resumen. Si falla, tira una excepción (la cola reintenta). */
function au_do(PDO $db, array $rule, array $a, array $d, int $runId): string {
    if (!empty($GLOBALS['AU_DRY'])) return '[prueba] ' . AU_ACTIONS[$a['type']][0];
    $uid = (int)($rule['created_by'] ?? 0);
    $txt = fn($k) => au_render((string)($a[$k] ?? ''), $d, $db);
    switch ($a['type']) {
        case 'notify': {
            $to = array_values(array_unique(array_filter(au_people($db, (string)$a['to'], $d))));
            if (!$to) return 'Aviso: nadie a quien avisar';
            $ins = $db->prepare("INSERT INTO g7_notifications (user_id, from_id, type, target_id, profile_id, body) VALUES (?, NULL, 'auto_rule', ?, NULL, ?)");
            foreach ($to as $u) $ins->execute([$u, $runId, mb_substr($txt('text') ?: $rule['name'], 0, 280)]);
            return 'Aviso a ' . count($to) . (count($to) === 1 ? ' persona' : ' personas');
        }
        case 'email': {
            $to = (string)$a['to'];
            $emails = [];
            if ($to === 'client') $emails = array_filter([(string)($d['cliente_email'] ?? $d['email'] ?? '')]);
            elseif ($to === 'email') $emails = array_filter(array_map('trim', explode(',', $txt('email'))));
            else { $ids = au_people($db, $to, $d); if ($ids) $emails = $db->query('SELECT email FROM g7_users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ") AND email NOT LIKE '%@sin-email.local'")->fetchAll(PDO::FETCH_COLUMN); }
            $emails = array_values(array_unique(array_filter($emails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
            if (!$emails) return 'Email: no hay a quién mandarlo';
            if (!function_exists('tk_mail_send')) au_lib('tareas_lib.php');
            $html = '<div style="font:15px/1.6 Arial,sans-serif;color:#222">' . nl2br(htmlspecialchars($txt('body'))) . '</div>';
            $ok = 0; foreach ($emails as $e) if (au_mail($e, $txt('subject') ?: $rule['name'], $html)) $ok++;
            if (!$ok) throw new RuntimeException('No se pudo mandar el email');
            return 'Email a ' . implode(', ', $emails);
        }
        case 'whatsapp': {
            if (!au_lib('integraciones/lib.php') || !function_exists('int_ready') || !int_ready('whatsapp')) throw new RuntimeException('WhatsApp no está conectado (Admin › Integraciones)');
            au_lib('integraciones/whatsapp.php');
            $phone = (string)$a['to'] === 'client' ? (string)($d['cliente_telefono'] ?? '') : $txt('phone');
            $phone = preg_replace('/[^\d+]/', '', $phone);
            if ($phone === '') return 'WhatsApp: no hay teléfono';
            $params = array_values(array_filter(array_map('trim', explode('|', $txt('params'))), fn($x) => $x !== ''));
            $r = au_wa($phone, (string)$a['template'], (string)($a['lang'] ?: 'es_AR'), $params);
            if (empty($r['ok'])) throw new RuntimeException('WhatsApp: ' . ($r['error'] ?? 'no se pudo mandar'));
            return 'WhatsApp a ' . $phone;
        }
        case 'chat': {
            if (!au_lib('chat/lib.php') || !function_exists('ch_insert_message')) throw new RuntimeException('El chat no está disponible');
            $conv = (int)$a['conv']; if (!$conv) throw new RuntimeException('Elegí el canal del chat');
            ch_insert_message($conv, $uid ?: 1, $txt('text') ?: $rule['name'], ['kind' => 'system']);
            return 'Mensaje en el chat';
        }
        case 'task': {
            if (!au_lib('trabajo/lib.php')) throw new RuntimeException('Trabajo no está disponible');
            if (function_exists('wk_install')) wk_install($db);
            $board = (int)$a['board'] ?: wk_general_id($db);
            $asg = ($a['assignee'] ?? '') === '' ? [] : au_people($db, (string)$a['assignee'], $d);
            $cfg = tk_config($db);
            $prio = in_array($a['priority'] ?? '', array_column($cfg['priorities'], 'id'), true) ? $a['priority'] : $cfg['default_priority'];
            $due = (string)($a['due_days'] ?? '') !== '' ? date('Y-m-d', strtotime('+' . max(0, (int)$a['due_days']) . ' days')) : null;
            $id = wk_create_task($db, $uid ?: ($asg[0] ?? 1), $board, mb_substr($txt('title') ?: $rule['name'], 0, 250), $txt('body'), $asg, $due, $prio);
            if (!empty($d['cliente_id'])) try { $db->prepare('UPDATE g7_tasks SET client_id = ? WHERE id = ? AND client_id IS NULL')->execute([(int)$d['cliente_id'], $id]); } catch (Throwable $e) {}
            if (function_exists('tk_log')) tk_log($db, $id, null, 'auto', 'Creada por la automatización «' . mb_substr($rule['name'], 0, 120) . '»');
            return 'Tarea creada #' . $id;
        }
        case 'task_status': {
            $tid = (int)($d['tarea_id'] ?? 0); if (!$tid) return 'Cambiar estado: el evento no tiene tarea';
            if (!au_lib('trabajo/lib.php')) throw new RuntimeException('Trabajo no está disponible');
            $old = $db->query('SELECT * FROM g7_tasks WHERE id = ' . $tid)->fetch(PDO::FETCH_ASSOC); if (!$old) return 'Cambiar estado: la tarea ya no existe';
            $b = wk_board($db, (int)($old['board_id'] ?: wk_general_id($db))); $sts = wk_statuses($db, $b, tk_config($db));
            $st = (string)$a['status'];
            if ($st === '__done') $st = array_values(array_filter($sts, fn($s) => !empty($s['done'])))[0]['id'] ?? '';
            if (!in_array($st, array_column($sts, 'id'), true)) throw new RuntimeException('Ese estado no existe en el tablero de la tarea');
            if ($old['status'] === $st) return 'La tarea ya estaba en ese estado';
            $db->prepare('UPDATE g7_tasks SET status = ?, updated_at = ? WHERE id = ?')->execute([$st, date('Y-m-d H:i:s'), $tid]);
            wk_sync_completed($db, $sts, 'id = ' . $tid);
            tk_log($db, $tid, null, 'status', 'Automatización «' . mb_substr($rule['name'], 0, 120) . '»: ' . tk_name_of($sts, $st));
            $new = $db->query('SELECT * FROM g7_tasks WHERE id = ' . $tid)->fetch(PDO::FETCH_ASSOC);
            wk_task_events($db, $old, $new, [], $uid ?: null);
            return 'Tarea → ' . tk_name_of($sts, $st);
        }
        case 'comment': {
            $tid = (int)($d['tarea_id'] ?? 0); if (!$tid) return 'Comentario: el evento no tiene tarea';
            if (!au_lib('tareas_lib.php')) throw new RuntimeException('Tareas no está disponible');
            $db->prepare('INSERT INTO g7_task_comments (task_id, user_id, body, created_at) VALUES (?, ?, ?, ?)')->execute([$tid, $uid ?: 1, mb_substr($txt('text'), 0, 4000), date('Y-m-d H:i:s')]);
            return 'Comentario en la tarea';
        }
        case 'ticket': {
            if (!au_lib('trabajo/lib.php')) throw new RuntimeException('Trabajo no está disponible');
            $id = wk_create_ticket($db, $uid ?: 1, (int)$a['category'], (string)$a['priority'], $txt('title') ?: $rule['name'], $txt('body') ?: ($txt('title') ?: $rule['name']));
            return 'Ticket creado T-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
        }
        case 'lead_stage': {
            $did = (int)($d['oportunidad_id'] ?? 0); if (!$did) return 'Etapa: el evento no tiene oportunidad';
            if (!au_lib('ventas/lib.php')) throw new RuntimeException('Ventas no está disponible');
            crm_move($db, $did, (int)$a['stage'], null, $uid ?: 1, 'Automatización');
            return 'Oportunidad movida de etapa';
        }
        case 'webhook': {
            $code = au_webhook((string)$a['url'], (string)$a['secret'], ['event' => $rule['event'], 'rule' => $rule['name'], 'data' => $d, 'sent_at' => date('c')]);
            return 'Webhook → ' . $code;
        }
    }
    return '';
}
/** Email (lo reemplazan las pruebas). */
function au_mail(string $to, string $subject, string $html): bool {
    if (function_exists('au_mail_mock')) return au_mail_mock($to, $subject, $html);
    return tk_mail_send($to, $subject, $html);
}
function au_wa(string $to, string $tpl, string $lang, array $params): array {
    if (function_exists('au_wa_mock')) return au_wa_mock($to, $tpl, $lang, $params);
    return wa_send_template($to, $tpl, $lang, $params);
}
/**
 * Webhook: POST JSON firmado (X-Cronos-Signature: sha256=HMAC del cuerpo con el secreto). Solo https, nunca a una IP privada o
 * reservada (la IP se resuelve una vez y se fija para la conexión), 8 segundos, sin seguir redirecciones. Devuelve el código HTTP.
 */
function au_webhook(string $url, string $secret, array $payload): int {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $p = parse_url($url);
    if (($p['scheme'] ?? '') !== 'https' || empty($p['host'])) throw new RuntimeException('El webhook tiene que ser https://');
    $host = $p['host']; $port = (int)($p['port'] ?? 443);
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) throw new RuntimeException('No se encontró ' . $host);
    foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new RuntimeException('El webhook apunta a una dirección interna');
    if (function_exists('au_webhook_mock')) return au_webhook_mock($url, $secret, $body);   // pruebas (después de los controles)
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: CronosToolz-Automatizaciones/1.0', 'X-Cronos-Event: ' . ($payload['event'] ?? ''),
            'X-Cronos-Signature: sha256=' . hash_hmac('sha256', $body, $secret !== '' ? $secret : 'cronos')]]);
    $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
    if ($r === false) throw new RuntimeException('Webhook sin respuesta: ' . $err);
    if ($code < 200 || $code >= 300) throw new RuntimeException('El webhook respondió ' . $code);
    return $code;
}

// ── Eventos por tiempo ───────────────────────────────────────
/** Revisa las reglas por tiempo (vence pronto, vencida, impaga, sin respuesta, sin movimiento, todos los días/semanas). */
function au_time_sweep(PDO $db, ?int $now = null): int {
    au_install($db);
    $now = $now ?? time(); $today = date('Y-m-d', $now); $n = 0;
    $rules = array_map('au_rule_row', $db->query("SELECT * FROM g7_au_rules WHERE active = 1 AND event IN ('task.due_soon','task.overdue','invoice.overdue','approval.pending','lead.stale','client.inactive','schedule.daily','schedule.weekly')")->fetchAll(PDO::FETCH_ASSOC));
    foreach ($rules as $r) {
        $days = (int)($r['opts']['days'] ?? 1);
        try {
            switch ($r['event']) {
                case 'task.due_soon': case 'task.overdue':
                    $w = $r['event'] === 'task.overdue' ? "due_date < '$today'" : "due_date BETWEEN '$today' AND '" . date('Y-m-d', strtotime("+$days days", $now)) . "'";
                    foreach ($db->query("SELECT id, due_date FROM g7_tasks WHERE archived = 0 AND completed_at IS NULL AND due_date IS NOT NULL AND $w LIMIT 300") as $t)
                        if (au_enqueue($db, $r, $r['event'], au_enrich($db, au_task_data($db, (int)$t['id']) + ['dias' => $days]), 't' . $t['id'] . ':' . $t['due_date'])) $n++;
                    break;
                case 'invoice.overdue':
                    $lim = date('Y-m-d', strtotime("-$days days", $now));
                    $q = $db->query("SELECT i.id, i.client_id, i.number, i.amount, i.currency, i.due_date FROM g7_client_invoices i WHERE i.state = 'emitida' AND i.due_date IS NOT NULL AND i.due_date <= '$lim'
                        AND i.amount > COALESCE((SELECT SUM(p.amount) FROM g7_client_payments p WHERE p.invoice_id = i.id), 0) + 0.004 LIMIT 300");
                    foreach ($q as $i) if (au_enqueue($db, $r, $r['event'], au_enrich($db, ['factura_id' => (int)$i['id'], 'titulo' => 'Factura ' . $i['number'], 'numero' => (string)$i['number'], 'monto' => (float)$i['amount'],
                        'moneda' => (string)$i['currency'], 'cliente_id' => (int)$i['client_id'], 'dias' => $days, 'vence' => (string)$i['due_date'], 'link' => '/toolz/facturacion/#f/' . $i['id']]), 'i' . $i['id'])) $n++;
                    break;
                case 'approval.pending':
                    if (!(int)g7_cfg('apr_schema', 0)) break;
                    $lim = date('Y-m-d H:i:s', $now - $days * 86400);
                    foreach ($db->query("SELECT id, title, client_id, owner_id, created_by, updated_at FROM g7_apr_reviews WHERE status = 'revision' AND updated_at <= '$lim' LIMIT 300") as $x)
                        if (au_enqueue($db, $r, $r['event'], au_enrich($db, ['aprobacion_id' => (int)$x['id'], 'titulo' => (string)$x['title'], 'cliente_id' => $x['client_id'] ? (int)$x['client_id'] : null,
                            'responsables' => [(int)($x['owner_id'] ?: $x['created_by'])], 'dias' => $days, 'link' => '/toolz/aprobaciones/#r/' . $x['id']]), 'a' . $x['id'] . ':' . $x['updated_at'])) $n++;
                    break;
                case 'lead.stale':
                    if (!(int)g7_cfg('crm_schema', 0) && !$db->query("SHOW TABLES LIKE 'g7_crm_deals'")->fetchColumn()) break;
                    $lim = date('Y-m-d H:i:s', $now - $days * 86400);
                    foreach ($db->query("SELECT d.id, d.title, d.client_id, d.owner_id, d.value, d.currency, d.updated_at, s.name AS stage FROM g7_crm_deals d JOIN g7_crm_stages s ON s.id = d.stage_id
                                         WHERE s.kind = 'open' AND d.updated_at <= '$lim' LIMIT 300") as $x)
                        if (au_enqueue($db, $r, $r['event'], au_enrich($db, ['oportunidad_id' => (int)$x['id'], 'titulo' => (string)$x['title'], 'cliente_id' => $x['client_id'] ? (int)$x['client_id'] : null,
                            'responsables' => $x['owner_id'] ? [(int)$x['owner_id']] : [], 'monto' => (float)$x['value'], 'moneda' => (string)$x['currency'], 'etapa' => (string)$x['stage'], 'dias' => $days,
                            'link' => '/toolz/ventas/#d/' . $x['id']]), 'l' . $x['id'] . ':' . $x['updated_at'])) $n++;
                    break;
                case 'client.inactive':
                    $lim = date('Y-m-d H:i:s', $now - $days * 86400);
                    foreach ($db->query("SELECT c.id, c.name, c.status FROM g7_clients c WHERE c.status <> 'terminado' AND c.updated_at <= '$lim'
                                         AND NOT EXISTS (SELECT 1 FROM g7_tasks t WHERE t.client_id = c.id AND t.updated_at > '$lim') LIMIT 300") as $x)
                        if (au_enqueue($db, $r, $r['event'], au_enrich($db, ['cliente_id' => (int)$x['id'], 'titulo' => (string)$x['name'], 'estado' => (string)$x['status'], 'dias' => $days,
                            'link' => '/toolz/clientes.php?id=' . $x['id']]), 'c' . $x['id'] . ':' . date('Y-W', $now))) $n++;
                    break;
                case 'schedule.daily':
                    if ((int)date('G', $now) >= (int)($r['opts']['hour'] ?? 9) && au_enqueue($db, $r, $r['event'], ['titulo' => $r['name'], 'fecha' => $today], 'd' . $today)) $n++;
                    break;
                case 'schedule.weekly':
                    if ((int)date('N', $now) === (int)($r['opts']['weekday'] ?? 1) && (int)date('G', $now) >= (int)($r['opts']['hour'] ?? 9)
                        && au_enqueue($db, $r, $r['event'], ['titulo' => $r['name'], 'fecha' => $today], 'w' . date('o-W', $now))) $n++;
                    break;
            }
        } catch (Throwable $e) { error_log('[automatizaciones tiempo ' . $r['id'] . '] ' . $e->getMessage()); }
    }
    return $n;
}
/** Barrido (agencias_sweep.php, cada 10 minutos): eventos por tiempo y la cola pendiente (esperas, reintentos). */
function au_sweep(PDO $db): array {
    au_install($db);
    $t = au_time_sweep($db);
    return ['time' => $t, 'jobs' => au_process($db, 50, 20)];
}

// ── Probar sin ejecutar ──────────────────────────────────────
/** Datos de ejemplo para un evento: el último caso real que haya, o uno inventado. */
function au_sample(PDO $db, string $ev): array {
    try {
        if (str_starts_with($ev, 'task.')) { $id = (int)$db->query('SELECT id FROM g7_tasks WHERE archived = 0 ORDER BY updated_at DESC LIMIT 1')->fetchColumn(); if ($id) return au_enrich($db, au_task_data($db, $id) + ['autor' => null, 'estado_anterior' => '', 'texto' => 'Comentario de ejemplo', 'dias' => 1]); }
        if (str_starts_with($ev, 'ticket.')) { $id = (int)$db->query('SELECT id FROM g7_wk_tickets ORDER BY updated_at DESC LIMIT 1')->fetchColumn(); if ($id) return au_enrich($db, au_ticket_data($db, $id) + ['calificacion' => 4, 'texto' => 'Respuesta de ejemplo']); }
        if (str_starts_with($ev, 'client.')) { $c = $db->query('SELECT id, name, status FROM g7_clients ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC); if ($c) return au_enrich($db, ['cliente_id' => (int)$c['id'], 'titulo' => $c['name'], 'estado' => $c['status'], 'estado_anterior' => 'potencial', 'dias' => 30, 'link' => '/toolz/clientes.php?id=' . $c['id']]); }
        if (str_starts_with($ev, 'invoice.')) { $i = $db->query("SELECT id, client_id, number, amount, currency FROM g7_client_invoices ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC); if ($i) return au_enrich($db, ['factura_id' => (int)$i['id'], 'titulo' => 'Factura ' . $i['number'], 'numero' => $i['number'], 'monto' => (float)$i['amount'], 'moneda' => $i['currency'], 'cliente_id' => (int)$i['client_id'], 'dias' => 3, 'link' => '/toolz/facturacion/#f/' . $i['id']]); }
    } catch (Throwable $e) {}
    $c = null; try { $c = $db->query('SELECT id FROM g7_clients ORDER BY id DESC LIMIT 1')->fetchColumn(); } catch (Throwable $e) {}
    return au_enrich($db, ['titulo' => 'Ejemplo: ' . AU_EVENTS[$ev][0], 'cliente_id' => $c ? (int)$c : null, 'estado' => 'en_curso', 'estado_anterior' => 'abierto', 'prioridad' => 'alta',
        'monto' => 150000, 'moneda' => 'ARS', 'numero' => 'PR-0001', 'etapa' => 'Propuesta', 'texto' => 'Texto de ejemplo', 'calificacion' => 4, 'dias' => 3, 'email' => 'ejemplo@cliente.test', 'link' => '/toolz/']);
}
/** Qué haría una regla con un caso de ejemplo, sin hacer nada. */
function au_test(PDO $db, array $in): array {
    $r = au_clean($in);
    $d = au_sample($db, $r['event']);
    $conds = array_map(fn($c) => ['label' => (AU_FIELDS[$c['field']][0] ?? $c['field']) . ' ' . AU_OPS[$c['op']] . ($c['value'] !== '' ? ' «' . $c['value'] . '»' : ''), 'ok' => au_cond($c, $d)], $r['conditions']['items']);
    $match = au_match($r['conditions'], $d);
    $acts = [];
    foreach ($r['actions'] as $a) {
        $line = AU_ACTIONS[$a['type']][0];
        if (in_array($a['type'], ['notify', 'chat', 'comment'], true)) $line .= ': «' . au_render((string)$a['text'], $d, $db) . '»';
        elseif ($a['type'] === 'email') $line .= ': «' . au_render((string)$a['subject'], $d, $db) . '»';
        elseif (in_array($a['type'], ['task', 'ticket'], true)) $line .= ': «' . au_render((string)$a['title'], $d, $db) . '»';
        elseif ($a['type'] === 'wait') $line .= ' ' . $a['amount'] . ' ' . ['minutes' => 'minutos', 'hours' => 'horas', 'days' => 'días'][$a['unit']];
        if (in_array($a['type'], ['notify', 'email', 'task'], true) && in_array($a['to'] ?? $a['assignee'] ?? '', ['owner', 'actor', 'admins', 'requester'], true)) $line .= ' → ' . count(au_people($db, (string)($a['to'] ?? $a['assignee']), $d)) . ' persona(s)';
        $acts[] = $line;
    }
    $vars = []; foreach ($d as $k => $v) if (is_scalar($v) && $v !== '' && !in_array($k, ['cliente_email', 'cliente_telefono'], true)) $vars[$k] = mb_substr((string)$v, 0, 80);
    return ['sample' => $vars, 'conditions' => $conds, 'match' => $match, 'actions' => $acts];
}
