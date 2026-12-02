<?php
/**
 * importar/index.php — Admin › Importar: asistente de 5 pasos para traer tableros y tareas de Trello, Asana, ClickUp, Jira,
 * Monday, Notion o una planilla. Solo admins. Pantalla: importar/app.js + app.css (CSP estricta, sin JS en línea). Doc: toolz/IMPORTAR.md
 */
require_once __DIR__ . '/../auth.php';
$currentUser = requireAdmin();
require_once __DIR__ . '/../csp_lib.php'; g7_csp_enforce();
require_once __DIR__ . '/lib.php';
$db = getDB(); imp_install($db);
$isAdmin = true;
$v = fn($f) => (int)@filemtime(__DIR__ . '/' . $f);
$plat = (string)(g7_setting('platform_name') ?: g7_site('short'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Importar · <?= htmlspecialchars($plat) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" integrity="sha384-blOohCVdhjmtROpu8+CfTnUWham9nkX7P7OZQMst+RUnhtoY/9qemFAkIKOYxDI3" crossorigin="anonymous">
<link rel="stylesheet" href="/toolz/importar/app.css?v=<?= $v('app.css') ?>">
</head>
<body class="imp-page">
<?php include __DIR__ . '/../topbar.php'; ?>
<div class="imp">
  <header class="imp-h">
    <div>
      <a class="imp-back" href="/toolz/admin.php"><i class="fa-solid fa-arrow-left"></i> Administración</a>
      <h1>Importar</h1>
      <p>Traé los tableros y las tareas que ya tenés en otra herramienta. No se pierde nada y, si algo no te convence, lo deshacés con un clic.</p>
    </div>
  </header>
  <ol class="imp-steps" id="imp-steps">
    <li data-s="1"><b>1</b><span>Origen</span></li>
    <li data-s="2"><b>2</b><span>Archivo</span></li>
    <li data-s="3"><b>3</b><span>Equivalencias</span></li>
    <li data-s="4"><b>4</b><span>Importar</span></li>
    <li data-s="5"><b>5</b><span>Resumen</span></li>
  </ol>
  <main id="imp-main" aria-live="polite"><div class="imp-card imp-loading"><div class="imp-sk"></div><div class="imp-sk short"></div></div></main>
  <section class="imp-hist" id="imp-hist" hidden></section>
</div>
<div class="imp-toast" id="imp-toast" role="status" aria-live="polite"></div>
<script src="/toolz/importar/app.js?v=<?= $v('app.js') ?>"></script>
</body>
</html>
