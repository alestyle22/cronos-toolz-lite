<?php
/**
 * capacidad/index.php — Capacidad del equipo: horas disponibles contra horas asignadas, por persona y semana.
 * La lógica está en app.js (habla con api.php). Doc: toolz/CAPACIDAD.md
 */
require_once __DIR__ . '/lib.php';
$currentUser = requireLogin();
require_once dirname(__DIR__) . '/csp_lib.php'; g7_csp_enforce();
if (!cap_enabled()) { http_response_code(404); exit('Capacidad no está activo en este sitio.'); }
$db = getDB();   // la barra de arriba (topbar.php) usa la conexión
$v = fn($f) => @filemtime(__DIR__ . '/' . $f);
$pv = @filemtime(__DIR__ . '/../propiedades/app.css');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Capacidad · <?= htmlspecialchars(g7_setting('platform_name') ?: g7_site('name')) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.6.0/css/all.min.css" integrity="sha384-h/hnnw1Bi4nbpD6kE7nYfCXzovi622sY5WBxww8ARKwpdLj5kUWjRuyiXaD1U2JT" crossorigin="anonymous">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../propiedades/app.css?v=<?= $pv ?>">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
<script src="app.js?v=<?= $v('app.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/../topbar.php'; ?>
<div class="pr cp">
  <nav class="pr-nav" id="pr-nav" aria-label="Secciones de Capacidad">
    <div class="pr-nav-h">Capaci<span>dad</span></div>
    <a href="#tablero" data-sec="tablero"><i class="fa-solid fa-table-cells"></i><span>Por semana</span></a>
    <a href="#horario" data-sec="horario" id="nav-horario" hidden><i class="fa-regular fa-clock"></i><span>Horario general</span></a>
  </nav>
  <main class="pr-main" id="pr-main" tabindex="-1"><div class="pr-loading"><i class="fa-solid fa-spinner fa-spin"></i> Cargando…</div></main>
</div>
<div class="pr-drawer" id="pr-drawer" aria-hidden="true"><div class="pr-drawer-bg" data-close></div><div class="pr-drawer-p" id="pr-drawer-p" role="dialog" aria-modal="true" aria-label="Semana"></div></div>
<div class="pr-toast" id="pr-toast" role="status" aria-live="polite"></div>
</body>
</html>
