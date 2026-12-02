<?php
/**
 * emit_lib.php — Eventos de toda la plataforma para las Automatizaciones (automatizaciones/lib.php, AUTOMATIZACIONES.md).
 * Cada módulo avisa lo que pasó con una línea:  g7_emit('task.done', ['tarea_id' => 12, 'autor' => $uid]);
 * Si el motor no está instalado (o no hay reglas para ese evento) no hace nada y no cuesta casi nada:
 * la lista de eventos con reglas prendidas está en g7_config 'au_events'. Nunca corta lo que hace el módulo: los errores van al log.
 */
if (!function_exists('g7_emit')) {
    function g7_emit(string $event, array $data = []): void {
        static $busy = false;
        if ($busy || !is_file(__DIR__ . '/automatizaciones/lib.php') || !function_exists('g7_cfg')) return;
        $on = json_decode((string)g7_cfg('au_events', '[]'), true);
        if (!is_array($on) || !in_array($event, $on, true)) return;
        $busy = true;
        try { require_once __DIR__ . '/automatizaciones/lib.php'; au_on_event($event, $data); }
        catch (Throwable $e) { error_log('[automatizaciones ' . $event . '] ' . $e->getMessage()); }
        finally { $busy = false; }
    }
}
