<?php
/**
 * agencias_sweep.php — Tareas de fondo de los módulos para agencias. Lo llama topbar.php como mucho cada 10 minutos
 * (no hace falta un cron): cada módulo corre solo si está instalado en este sitio.
 *  - Freelancers: desactiva a quien se le venció el acceso y recorta los módulos nuevos (fl_sweep, FREELANCERS en GASTOS.md).
 *  - Aprobaciones: recuerda al cliente las piezas sin respuesta (apr_remind_sweep, APROBACIONES.md).
 *  - Rentabilidad: avisa cuando un proyecto pasa el 80 % y el 100 % de su presupuesto de horas (rt_budget_sweep, RENTABILIDAD.md).
 *  - Automatizaciones: eventos por tiempo y cola de acciones pendientes (au_sweep, AUTOMATIZACIONES.md).
 */
require_once __DIR__ . '/auth.php';

function ag_sweep(PDO $db, bool $force = false): array {
    if (!$force && time() - (int)g7_cfg('ag_sweep_at', 0) < 600) return [];
    g7_cfg_set('ag_sweep_at', (string)time());
    $out = [];
    $run = function (string $key, string $file, string $schema, callable $fn) use (&$out) {
        if (!is_file(__DIR__ . '/' . $file) || !(int)g7_cfg($schema, 0)) return;
        try { require_once __DIR__ . '/' . $file; $out[$key] = $fn(); } catch (Throwable $e) { error_log("[agencias $key] " . $e->getMessage()); }
    };
    $run('freelancers', 'freelancers/lib.php', 'fl_schema', fn() => fl_sweep($db));
    $run('aprobaciones', 'aprobaciones/lib.php', 'apr_schema', fn() => apr_remind_sweep($db));
    $run('rentabilidad', 'rentabilidad/lib.php', 'rt_schema', fn() => rt_budget_sweep($db));
    // Automatizaciones (AUTOMATIZACIONES.md): eventos por tiempo y la cola pendiente (esperas y reintentos)
    $run('automatizaciones', 'automatizaciones/lib.php', 'au_schema', fn() => au_sweep($db));
    return $out;
}
