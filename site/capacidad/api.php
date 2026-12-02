<?php
/**
 * capacidad/api.php — Capacidad del equipo (JSON {action}, cabecera X-CAP: 1). Módulo "capacidad": view = ver el tablero;
 * config = el horario general para quien no tiene uno en su departamento.
 */
require_once __DIR__ . '/lib.php';
$me = getCurrentUser();
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
$out = function ($v, int $c = 200) { http_response_code($c); echo json_encode($v, JSON_UNESCAPED_UNICODE); exit; };
$fail = fn(string $m, int $c = 400) => $out(['error' => $m], $c);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Pedido inválido.', 405);
if (!$me || !cap_enabled() || !g7_can((int)$me['id'], 'capacidad')) $fail('No tienes acceso a Capacidad.', 403);
if (($_SERVER['HTTP_X_CAP'] ?? '') !== '1') $fail('Pedido inválido.', 403);
$db = getDB(); require_once dirname(__DIR__) . '/trabajo/lib.php'; wk_install($db);
$uid = (int)$me['id']; $canCfg = g7_can($uid, 'capacidad', 'config');
$in = json_decode((string)file_get_contents('php://input'), true) ?: []; $act = (string)($in['action'] ?? '');
session_write_close();
try {
    switch ($act) {
        case 'board': $from = (string)($in['from'] ?? ''); $out(['board' => cap_board($db, preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : null, (int)($in['weeks'] ?? CAP_WEEKS)), 'can' => ['config' => $canCfg], 'me' => $uid]);
        case 'default_save': if (!$canCfg) $fail('Solo quien configura Capacidad cambia el horario general.', 403); $out(['ok' => true, 'default' => cap_default_save((array)($in['hours'] ?? []))]);
    }
    $fail('Acción desconocida.');
} catch (RuntimeException $e) {
    $fail($e->getMessage());
} catch (Throwable $e) {
    error_log('[capacidad] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $fail('No se pudo completar. Prueba de nuevo.', 500);
}
