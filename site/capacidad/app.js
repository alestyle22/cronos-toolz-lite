/* capacidad/app.js — Mapa de calor de carga por persona y semana, con el detalle de cada semana, y el horario general.
 * Habla con api.php (X-CAP). Doc: toolz/CAPACIDAD.md */
'use strict';
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const S = { from: '', B: null, can: {} };
const hrs = m => (m / 60).toLocaleString('es-AR', { maximumFractionDigits: 1 }) + ' h';
const dm = s => s.slice(8, 10) + '/' + s.slice(5, 7);
const add = (d, n) => { const x = new Date(d + 'T12:00:00'); x.setDate(x.getDate() + n); return x.toISOString().slice(0, 10); };
async function api(action, data = {}) {
  const r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CAP': '1' }, body: JSON.stringify({ action, ...data }), credentials: 'same-origin' });
  let j = {}; try { j = await r.json(); } catch (e) { j = { error: 'El servidor no respondió bien.' }; }
  if (!r.ok || j.error) throw new Error(j.error || 'No se pudo completar.');
  return j;
}
function toast(m, bad) { const t = $('#pr-toast'); t.textContent = m; t.className = 'pr-toast on' + (bad ? ' bad' : ''); clearTimeout(t._t); t._t = setTimeout(() => t.className = 'pr-toast', 3200); }
const run = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message, true); } };
function drawer(on, html) {
  const d = $('#pr-drawer'); if (html !== undefined) $('#pr-drawer-p').innerHTML = html;
  d.classList.toggle('on', on); d.setAttribute('aria-hidden', on ? 'false' : 'true'); document.body.style.overflow = on ? 'hidden' : '';
  $$('[data-close]', d).forEach(b => b.onclick = () => drawer(false));
}
document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('#pr-drawer').classList.contains('on')) drawer(false); });
// Color por % de carga: libre < 50, cómoda < 85, justa ≤ 100, pasada > 100
const color = (c) => c.avail === 0 && c.load === 0 ? ['var(--g7-bg-4)', 'var(--g7-text-4)'] : c.pct > 100 ? ['#dc2626', '#fff'] : c.pct >= 85 ? ['#f59e0b', '#111'] : c.pct >= 50 ? ['#22c55e', '#06260f'] : ['#86efac', '#06260f'];
function go() { const h = location.hash.slice(1) || 'tablero'; $$('#pr-nav a').forEach(a => a.classList.toggle('on', a.dataset.sec === h)); h === 'horario' ? horario() : tablero(); }

const tablero = run(async () => {
  const m = $('#pr-main'); const j = await api('board', { from: S.from }); const B = S.B = j.board; S.can = j.can;
  $('#nav-horario').hidden = !S.can.config;
  const curW = B.weeks.find(w => w <= B.today && add(w, 6) >= B.today);
  m.innerHTML = `<div class="pr-h"><div><h1>Capacidad del equipo</h1><p>Horas asignadas contra horas disponibles de cada persona, por semana. Sale de las estimaciones de las tareas (menos lo ya cargado), los tickets y el horario, las ausencias y los feriados de Trabajo.</p></div></div>
    <div class="nav-w"><button class="btn sm" id="prev" aria-label="Semanas anteriores"><i class="fa-solid fa-chevron-left"></i></button><button class="btn sm" id="hoy">Hoy</button><button class="btn sm" id="next" aria-label="Semanas siguientes"><i class="fa-solid fa-chevron-right"></i></button>
      <span class="mut">${dm(B.weeks[0])} al ${dm(add(B.weeks[B.weeks.length - 1], 6))}</span></div>
    ${B.people.length ? `<div class="hm-w"><table class="hm"><thead><tr><th>Persona</th>${B.weeks.map(w => `<th class="${w === curW ? 'now' : ''}">${w === curW ? 'Esta semana' : 'Sem. ' + dm(w)}</th>`).join('')}</tr></thead><tbody>
      ${B.people.map(p => `<tr><td class="p">${esc(p.name)}${p.pct < 100 ? `<small>${p.pct} % de dedicación</small>` : ''}${p.no_estimate ? `<small>${p.no_estimate} tarea${p.no_estimate > 1 ? 's' : ''} sin estimar</small>` : ''}</td>
        ${p.cells.map((c, i) => { const [bg, tx] = color(c); return `<td><button class="c" data-p="${p.id}" data-i="${i}" style="--c:${bg};--t:${tx}" aria-label="${esc(p.name)}, semana del ${dm(c.week)}: ${hrs(c.load)} de ${hrs(c.avail)}"><b>${c.avail || c.load ? c.pct + ' %' : '—'}</b><small>${hrs(c.load)} / ${hrs(c.avail)}</small></button></td>`; }).join('')}</tr>`).join('')}</tbody></table></div>
      <div class="lg"><span style="--c:#86efac"><i></i>Libre (menos de 50 %)</span><span style="--c:#22c55e"><i></i>Cómoda</span><span style="--c:#f59e0b"><i></i>Justa (85-100 %)</span><span style="--c:#dc2626"><i></i>Pasada</span></div>`
      : '<div class="empty"><i class="fa-solid fa-users"></i><b>No hay personas activas</b></div>'}`;
  $('#prev').onclick = () => { S.from = add(B.start, -28); tablero(); }; $('#next').onclick = () => { S.from = add(B.start, 28); tablero(); }; $('#hoy').onclick = () => { S.from = ''; tablero(); };
  $$('button.c', m).forEach(b => b.onclick = () => {
    const p = B.people.find(x => x.id === +b.dataset.p), c = p.cells[+b.dataset.i];
    drawer(true, `<div class="dw-h"><div class="dw-top"><div><h2>${esc(p.name)}</h2><small>Semana del ${dm(c.week)} al ${dm(add(c.week, 6))} · ${hrs(c.load)} asignadas de ${hrs(c.avail)} disponibles</small></div><button class="btn ic" data-close aria-label="Cerrar"><i class="fa-solid fa-xmark"></i></button></div></div>
      <div class="dw-b">${c.items.length ? `<div class="rows">${c.items.sort((a, b2) => b2.min - a.min).map(t => `<${t.id ? `a href="/toolz/tareas.php?t=${t.id}"` : 'div'} class="row" style="text-decoration:none"><div><b>${esc(t.title)}</b><small>${t.late ? '<span style="color:#ef4444">Vencida</span> · ' : ''}${t.due ? 'Vence ' + dm(t.due) : t.id ? 'Sin fecha límite' : 'Carga planificada'}</small></div><span class="num">${hrs(t.min)}</span></${t.id ? 'a' : 'div'}>`).join('')}</div>` : '<p class="mut">Nada asignado esta semana.</p>'}
        ${c.pct > 100 ? '<div class="note">Está pasada: mové fechas, repartí tareas o ajustá las estimaciones en Trabajo.</div>' : ''}</div>`);
  });
});

const horario = run(async () => {
  if (!S.B) { const j = await api('board', {}); S.B = j.board; S.can = j.can; }
  if (!S.can.config) { location.hash = 'tablero'; return; }
  const m = $('#pr-main'); const d = S.B.default; const N = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
  m.innerHTML = `<div class="pr-h"><div><h1>Horario general</h1><p>Las horas por día para quien no tiene un horario cargado en su departamento (Trabajo › Departamentos). Las ausencias y los feriados se cargan en Trabajo.</p></div></div>
    <div class="card"><div class="card-b"><div class="hd">${N.map((n, i) => `<label>${n}<input class="in num" inputmode="decimal" data-d="${i + 1}" value="${(d[i + 1] || 0) / 60}" aria-label="Horas del ${n}"></label>`).join('')}</div>
      <div><button class="btn pri" id="sv"><i class="fa-solid fa-floppy-disk"></i> Guardar</button></div></div></div>`;
  $('#sv').onclick = run(async () => { const h = {}; $$('[data-d]', m).forEach(i => h[i.dataset.d] = i.value); S.B.default = (await api('default_save', { hours: h })).default; toast('Horario guardado'); });
});

window.addEventListener('hashchange', go); go();
