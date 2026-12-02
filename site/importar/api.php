<?php
/**
 * importar/api.php — API del importador (importar/app.js). Solo admins. Doc: toolz/IMPORTAR.md
 * POST con cabecera X-IMP: 1. "upload" llega como multipart (campos action, source y file); el resto como JSON {action, ...}.
 *   sources · upload · analyze {id, map} · plan {id, map, board, statuses, people, clients} · start {…lo mismo} · step {id} · status {id}
 *   undo {id} · history
 * Cada "step" importa IMP_CHUNK tareas: la pantalla lo llama en bucle y muestra la barra de progreso.
 */
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
$out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; };
$me = getCurrentUser();
if (!$me) $out(['error' => 'Tu sesión venció: volvé a entrar.'], 401);
if (($me['role'] ?? '') !== 'admin') $out(['error' => 'Solo un administrador puede importar.'], 403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_IMP'] ?? '') !== '1') $out(['error' => 'Pedido inválido.'], 400);
// Nada de acá escribe la sesión: se suelta ya, así un pedido largo no traba el resto de Cronos (ver reference_toolz_pedidos_largos_sesion)
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
@set_time_limit(180);
$uid = (int)$me['id'];
$db = getDB();
imp_install($db);
$isUpload = isset($_POST['action']) && $_POST['action'] === 'upload';
$in = $isUpload ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
$act = (string)($in['action'] ?? '');
$bid = (int)($in['id'] ?? 0);
$audit = function (string $what, string $target, array $detail = []) use ($uid) { if (function_exists('g7_audit')) g7_audit($what, $target, $detail, $uid); };

/** Lo que muestra el paso 3 para una tanda: análisis y, si es planilla, sus columnas. */
$preview = function (int $id, ?array $map) use ($db) {
    $b = imp_batch($db, $id);
    if ($b['status'] !== 'preview') throw new ImpError('Esta importación ya empezó.');
    $p = imp_payload($id)['parsed'];
    $c = imp_common($p, $map);
    $r = ['id' => $id, 'kind' => $p['kind'], 'file_name' => $b['file_name'], 'analysis' => imp_analyze($db, $c)];
    if ($p['kind'] === 'table') $r['table'] = ['head' => $p['head'], 'rows' => array_slice($p['rows'], 0, 6), 'total' => count($p['rows']), 'map' => array_replace($p['guess'], array_intersect_key((array)$map, IMP_FIELDS)), 'fields' => IMP_FIELDS];
    return $r;
};

try {
    switch ($act) {
        case 'sources':
            $out(['sources' => IMP_SOURCES, 'max_mb' => (int)(IMP_MAX_BYTES / 1048576), 'history' => imp_history($db)]);

        case 'upload':
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                $e = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
                throw new ImpError(in_array($e, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'El archivo es más grande de lo que acepta el servidor.' : 'No llegó el archivo.');
            }
            $p = imp_parse((string)($in['source'] ?? ''), $f['tmp_name'], (string)$f['name']);
            $id = imp_batch_create($db, $uid, $p);
            $out($preview($id, null));

        case 'analyze':
            $out($preview($bid, is_array($in['map'] ?? null) ? $in['map'] : null));

        case 'plan':
            $b = imp_batch($db, $bid);
            if ($b['status'] !== 'preview') throw new ImpError('Esta importación ya empezó.');
            $c = imp_common(imp_payload($bid)['parsed'], is_array($in['map'] ?? null) ? $in['map'] : null);
            $out(['plan' => imp_plan($db, $c, imp_decisions($db, $c, $in))]);

        case 'start':
            $r = imp_start($db, $bid, $in);
            $b = imp_batch($db, $bid);
            $audit('import_start', 'importación #' . $bid, ['source' => $b['source'], 'file' => $b['file_name'], 'tasks' => $b['total']]);
            $out(['progress' => $r]);

        case 'step':
            $out(['progress' => imp_step($db, $bid)]);

        case 'status':
            $b = imp_batch($db, $bid);
            $out(['progress' => imp_progress($b), 'source_name' => IMP_SOURCES[$b['source']]['name'] ?? $b['source'], 'file_name' => $b['file_name'],
                  'board' => $b['board_id'] ? ['id' => $b['board_id'], 'name' => (string)(wk_board($db, $b['board_id'])['name'] ?? ''), 'url' => '/toolz/tareas.php?b=' . $b['board_id']] : null]);

        case 'undo':
            $r = imp_undo($db, $bid);
            $audit('import_undo', 'importación #' . $bid, ['tasks' => $r['tasks']]);
            $out($r + ['history' => imp_history($db)]);

        case 'history':
            $out(['history' => imp_history($db)]);
    }
    $out(['error' => 'Acción desconocida.'], 400);
} catch (ImpError $e) {
    $out(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('importar: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $out(['error' => 'No se pudo completar: ' . $e->getMessage()], 500);
}
