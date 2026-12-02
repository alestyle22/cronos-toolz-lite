<?php
/**
 * social/anuncios.php — Social Studio › Anuncios: cuentas de Meta Ads y Google Ads, a qué cliente o marca pertenece cada una,
 * y la publicidad de los últimos días. Lo que se ve acá entra en los informes (sección "Publicidad") y en el portal del cliente.
 * Todo lo dibuja anuncios.js con datos de api.php (ads_*). Sin código en línea (CSP estricta). Doc: toolz/INFORMES.md
 */
require_once __DIR__ . '/../auth.php';
$currentUser = requireLogin();   // módulo 'social' (g7_enforce_access)
require_once dirname(__DIR__) . '/csp_lib.php'; g7_csp_enforce();
$db = getDB();
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/ads_lib.php';
ss_install($db); ads_install($db);
$ctx = ss_ctx($db, (int)$currentUser['id']);
if (!$ctx['can']['accounts'] && !$ctx['can']['reports']) { http_response_code(403); exit('No tenés permiso para ver los anuncios de Social Studio.'); }
try {
    $_p = $db->prepare("SELECT pref_key, pref_value FROM g7_user_prefs WHERE user_id = ? AND pref_key IN ('theme','font_size')");
    $_p->execute([$currentUser['id']]); $_prefs = [];
    foreach ($_p->fetchAll() as $_r) $_prefs[$_r['pref_key']] = json_decode($_r['pref_value'], true);
} catch (Throwable $e) { $_prefs = []; }
$v = fn($f) => @filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="es" class="theme-<?= htmlspecialchars((string)($_prefs['theme'] ?? 'dark')) ?> font-<?= htmlspecialchars((string)($_prefs['font_size'] ?? 'medium')) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Anuncios · Social Studio · <?= htmlspecialchars((string)g7_site('short')) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css" integrity="sha384-h/hnnw1Bi4nbpD6kE7nYfCXzovi622sY5WBxww8ARKwpdLj5kUWjRuyiXaD1U2JT" crossorigin="anonymous" referrerpolicy="no-referrer">
<link rel="stylesheet" href="/toolz/g7-theme.css?v=spc2">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
<link rel="stylesheet" href="anuncios.css?v=<?= $v('anuncios.css') ?>">
<script src="anuncios.js?v=<?= $v('anuncios.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/../topbar.php'; ?>
<main class="ss" id="ss">
  <header class="ss-head">
    <div class="ss-head-txt">
      <p class="ss-kicker"><i class="fa-solid fa-share-nodes"></i> Social Studio</p>
      <h1>Anuncios</h1>
      <p class="ss-sub">Las cuentas de Meta Ads y Google Ads de cada cliente. Lo que invierten y lo que logran entra en los informes y en su portal.</p>
    </div>
    <div class="ss-head-acts" id="ad-acts"></div>
  </header>
  <nav class="ss-sect" aria-label="Secciones de Social Studio">
    <a href="./"><i class="fa-regular fa-calendar"></i> Planner</a>
    <?php if ($ctx['can']['analytics']): ?><a href="./#analytics"><i class="fa-solid fa-chart-line"></i> Analytics</a><?php endif; ?>
    <?php if ($ctx['can']['reports']): ?><a href="./#informes"><i class="fa-solid fa-file-lines"></i> Informes</a><?php endif; ?>
    <a href="anuncios.php" class="on" aria-current="page"><i class="fa-solid fa-bullhorn"></i> Anuncios</a>
    <a href="./#cuentas"><i class="fa-solid fa-plug"></i> Cuentas</a>
  </nav>
  <div id="ad-main"><p class="ss-empty sm"><i class="fa-solid fa-spinner fa-spin"></i> Cargando…</p></div>
</main>
<div class="ad-toast" id="ad-toast" role="status" aria-live="polite"></div>
</body>
</html>
