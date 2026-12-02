<?php
/**
 * integraciones/google_ads_oauth.php — Conectar la cuenta de Google que administra los anuncios (Google Ads, para los informes).
 *   ?start=1        (admin con sesión) lleva a Google a pedir permiso (scope adwords).
 *   ?code=…&state=… es la vuelta de Google. La cookie de sesión es Strict y no llega en esta vuelta: la persona sale del
 *                   state firmado, y la cookie de 15 minutos con el nonce asegura que vuelve al mismo navegador.
 * Doc: toolz/INFORMES.md
 */
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__) . '/social/ads_lib.php';
require_once dirname(__DIR__) . '/csp_lib.php'; g7_csp_enforce();
header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
$page = function (string $title, string $msg, bool $ok) {
    $back = '/toolz/admin.php#integraciones';
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . htmlspecialchars($title) . '</title>'
        . '<style>body{font-family:system-ui,sans-serif;background:#0d0d0d;color:#eee;display:grid;place-items:center;min-height:100vh;margin:0}.b{max-width:440px;padding:28px;border:1px solid #2a2a2a;border-radius:14px;background:#141414;text-align:center}'
        . 'h1{font-size:19px;margin:0 0 10px;color:' . ($ok ? '#22c55e' : '#f87171') . '}p{color:#bbb;line-height:1.5;font-size:14px}a{display:inline-block;margin-top:10px;background:#ff6600;color:#fff;padding:9px 16px;border-radius:9px;text-decoration:none;font-weight:600}</style></head>'
        . '<body><div class="b"><h1>' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($msg) . '</p><a id="v" href="' . $back . '"' . ($ok ? ' data-auto="1"' : '') . '>Volver a Integraciones</a></div>'
        . ($ok ? '<script src="/toolz/integraciones/google-oauth.js?v=' . (int)@filemtime(__DIR__ . '/google-oauth.js') . '"></script>' : '') . '</body></html>';
    exit;
};
if (!int_ready('google_ads')) $page('Google Ads no está activo', 'Primero activalo y guardá el ID de cliente, el secreto y el developer token en Admin › Integraciones.', false);

if (isset($_GET['start'])) {
    $me = requireLogin();
    if (($me['role'] ?? '') !== 'admin') $page('Solo administradores', 'La cuenta de Google Ads la conecta un administrador.', false);
    $url = ads_google_auth_url((int)$me['id'], $nonce);
    setcookie('g7_gads_nonce', $nonce, ['expires' => time() + 900, 'path' => '/', 'secure' => g7_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    header('Location: ' . $url); exit;
}
$parts = explode('.', (string)($_GET['state'] ?? ''));
if (count($parts) !== 4 || !hash_equals((string)($_COOKIE['g7_gads_nonce'] ?? ''), $parts[2])) $page('El link venció', 'Abrí el link desde el mismo navegador donde tocaste "Conectar con Google".', false);
setcookie('g7_gads_nonce', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => g7_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
$uid = ads_google_state_uid((string)$_GET['state']);
if (!$uid) $page('El link venció', 'Volvé a Integraciones y tocá "Conectar con Google" otra vez.', false);
$q = getDB()->prepare("SELECT role FROM g7_users WHERE id = ? AND active = 1"); $q->execute([$uid]);
if ($q->fetchColumn() !== 'admin') $page('Solo administradores', 'La cuenta de Google Ads la conecta un administrador.', false);
if (isset($_GET['error'])) { int_log('google_ads', 'connect', false, 'Se canceló en Google (' . substr((string)$_GET['error'], 0, 60) . ')'); $page('No se conectó', 'Se canceló el permiso en Google. Podés intentarlo de nuevo cuando quieras.', false); }
try {
    $c = ads_google_exchange($uid, (string)($_GET['code'] ?? ''));
    try { $db = getDB(); ads_install($db); ads_discover($db); } catch (Throwable $e) { error_log('[google_ads] ' . $e->getMessage()); }
    $page('¡Listo!', 'Google Ads quedó conectado' . ($c['email'] ? ' con ' . $c['email'] : '') . '. Activá las cuentas de cada cliente en Social Studio › Anuncios.', true);
} catch (RuntimeException $e) { $page('No se conectó', $e->getMessage(), false); }
