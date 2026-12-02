<?php
/**
 * automatizaciones/index.php — Reglas "cuando pasa X, si se cumple Y, hacer Z" para toda la plataforma: lista, editor,
 * recetas listas e historial. La lógica está en app.js (habla con api.php). Doc: toolz/AUTOMATIZACIONES.md
 */
require_once __DIR__ . '/lib.php';
$currentUser = requireLogin();
require_once dirname(__DIR__) . '/csp_lib.php'; g7_csp_enforce();
if (!g7_can((int)$currentUser['id'], 'automatizaciones')) { http_response_code(403); exit('No tienes acceso a Automatizaciones.'); }
$db = getDB(); au_install($db);
g7_nav_add_once('nav_automatizaciones_v1', ['href' => '/toolz/automatizaciones/', 'icon' => 'fa-wand-magic-sparkles', 'label' => 'Automatizaciones', 'enabled' => true], '/toolz/trabajo/');
$v = fn($f) => @filemtime(__DIR__ . '/' . $f);
$pv = @filemtime(__DIR__ . '/../propiedades/app.css');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Automatizaciones · <?= htmlspecialchars(g7_setting('platform_name') ?: g7_site('name')) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css" integrity="sha384-h/hnnw1Bi4nbpD6kE7nYfCXzovi622sY5WBxww8ARKwpdLj5kUWjRuyiXaD1U2JT" crossorigin="anonymous">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../propiedades/app.css?v=<?= $pv ?>">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
<script src="app.js?v=<?= $v('app.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/../topbar.php'; ?>
<div class="pr au">
  <nav class="pr-nav" id="pr-nav" aria-label="Secciones de Automatizaciones">
    <div class="pr-nav-h">Automati<span>zaciones</span></div>
    <a href="#reglas" data-sec="reglas"><i class="fa-solid fa-wand-magic-sparkles"></i><span>Mis reglas</span></a>
    <a href="#recetas" data-sec="recetas"><i class="fa-solid fa-book-open"></i><span>Recetas</span></a>
    <a href="#historial" data-sec="historial"><i class="fa-solid fa-clock-rotate-left"></i><span>Historial</span></a>
    <a href="/toolz/trabajo/#procesos/auto"><i class="fa-solid fa-table-columns"></i><span>De los tableros</span></a>
  </nav>
  <main class="pr-main" id="pr-main" tabindex="-1"><div class="pr-loading"><i class="fa-solid fa-spinner fa-spin"></i> Cargando…</div></main>
</div>
<div class="pr-drawer" id="pr-drawer" aria-hidden="true"><div class="pr-drawer-bg" data-close></div><div class="pr-drawer-p au-dw" id="pr-drawer-p" role="dialog" aria-modal="true" aria-label="Regla"></div></div>
<div class="pr-toast" id="pr-toast" role="status" aria-live="polite"></div>
</body>
</html>
