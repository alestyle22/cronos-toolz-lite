<?php
/**
 * automatizaciones/go.php?run=ID — Abre lo que disparó una regla (el aviso de la campana, tipo auto_rule, apunta acá).
 * Solo sigue rutas internas de Cronos (/toolz/…); si la corrida no tiene una, lleva al historial.
 */
require_once __DIR__ . '/lib.php';
$me = requireLogin();
$db = getDB(); au_install($db);
$id = (int)($_GET['run'] ?? 0);
$link = '';
if ($id) { $q = $db->prepare('SELECT link FROM g7_au_runs WHERE id = ?'); $q->execute([$id]); $link = (string)$q->fetchColumn(); }
// Solo rutas de Cronos: empieza con /toolz/, sin "//" ni barras invertidas ni saltos de línea (nada de redirecciones afuera)
if (!preg_match('#^/toolz/[^\\\\\s]*$#', $link) || str_contains($link, '//')) $link = g7_can((int)$me['id'], 'automatizaciones') ? '/toolz/automatizaciones/#historial' : '/toolz/';
header('Location: ' . $link, true, 302);
exit;
