<?php
/**
 * trabajo/portal_file.php — Entrega los archivos del Portal de Solicitudes, siempre después de mirar el permiso.
 *   ?f=ID   adjunto de una solicitud (quien la pidió, quien la atiende o un colaborador; los internos solo quien atiende)
 *   ?img=X  banner de un departamento o imagen de una categoría (cualquier persona con sesión)
 * Los archivos viven en _private/solicitudes/ (Require all denied): nunca se sirven directo.
 */
require_once __DIR__ . '/../auth.php';
$me = getCurrentUser();
if (!$me) { http_response_code(401); exit('Sesión vencida'); }
$db = getDB();
require_once __DIR__ . '/lib.php';
session_write_close();
$dir = defined('G7_PT_DIR') ? G7_PT_DIR : __DIR__ . '/../_private/solicitudes';
header('X-Content-Type-Options: nosniff');

if (isset($_GET['img'])) {
    $n = (string)$_GET['img'];
    if (!preg_match('/^[a-f0-9]{32}\.(png|jpg|jpeg|webp)$/', $n) || !is_file("$dir/img/$n")) { http_response_code(404); exit; }
    header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($n, PATHINFO_EXTENSION)]);
    header('Cache-Control: private, max-age=86400');
    readfile("$dir/img/$n"); exit;
}

$id = (int)($_GET['f'] ?? 0);
$q = $db->prepare('SELECT * FROM g7_wk_tk_files WHERE id = ? AND ticket_id IS NOT NULL'); $q->execute([$id]); $f = $q->fetch(PDO::FETCH_ASSOC);
if (!$f) { http_response_code(404); exit('No existe'); }
$t = wk_tk_row($db, (int)$f['ticket_id']);
$ctx = wk_ctx($db, (int)$me['id']);
$agent = $t && (wk_is_agent($ctx, $t['team_id'] ? (int)$t['team_id'] : null) || (int)$t['assignee_id'] === (int)$me['id'] || (int)$t['approver_id'] === (int)$me['id']);
$req = $t && (int)$t['requester_id'] === (int)$me['id'];
$collab = $t && !$agent && function_exists('wk_tkc_is') && wk_tkc_is($db, (int)$t['id'], (int)$me['id']);
if (!$t || (!$agent && !$req && !$collab) || ((int)$f['internal'] && !$agent)) { http_response_code(404); exit('No existe'); }
$path = "$dir/" . (int)$f['ticket_id'] . '/' . $f['token'] . '.' . $f['ext'];
if (!is_file($path)) { http_response_code(404); exit('El archivo ya no está'); }
// Imágenes, PDF, video y audio se muestran en la página (el video y el audio con pedidos por rango, para poder adelantar); el resto se descarga
$media = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav'];
$inline = in_array($f['ext'], ['png', 'jpg', 'jpeg', 'webp', 'gif', 'pdf'], true) || isset($media[$f['ext']]);
if (isset($_GET['dl'])) $inline = false;
$mime = (['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf'] + $media)[$f['ext']] ?? 'application/octet-stream';
$size = (int)filesize($path); $start = 0; $end = $size - 1;
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($f['name']));
header('Content-Security-Policy: sandbox; default-src \'none\'; img-src \'self\'; media-src \'self\'; style-src \'unsafe-inline\'');
header('Cache-Control: private, no-store');
header('Accept-Ranges: bytes');
if ($inline && isset($media[$f['ext']]) && preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
    if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); } else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));
if ($start === 0 && $end === $size - 1) { readfile($path); exit; }
$fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
while ($left > 0 && !feof($fh)) { $chunk = fread($fh, (int)min(262144, $left)); echo $chunk; $left -= strlen($chunk); flush(); }
fclose($fh);
