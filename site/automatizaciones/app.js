/* automatizaciones/app.js — Mis reglas (con interruptor), editor Cuando → Si → Entonces, recetas listas, historial y "Probar"
 * sin ejecutar nada. Habla con api.php (X-AU). Doc: toolz/AUTOMATIZACIONES.md */
'use strict';
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const S = { b: null, sec: '', r: null, dirty: false, lastField: null, runRule: 0 };
const ago = s => { if (!s) return 'nunca'; const m = (Date.now() - new Date(s.replace(' ', 'T')).getTime()) / 6e4; return m < 1 ? 'recién' : m < 60 ? 'hace ' + Math.floor(m) + ' min' : m < 1440 ? 'hace ' + Math.floor(m / 60) + ' h' : m < 2880 ? 'ayer' : 'hace ' + Math.floor(m / 1440) + ' días'; };
async function api(action, data = {}) {
  const r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-AU': '1' }, body: JSON.stringify({ action, ...data }), credentials: 'same-origin' });
  let j = {}; try { j = await r.json(); } catch (e) { j = { error: 'El servidor no respondió bien.' }; }
  if (!r.ok || j.error) throw new Error(j.error || 'No se pudo completar.');
  return j;
}
function toast(m, bad) { const t = $('#pr-toast'); t.textContent = m; t.className = 'pr-toast on' + (bad ? ' bad' : ''); clearTimeout(t._t); t._t = setTimeout(() => t.className = 'pr-toast', 3200); }
const run = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message, true); } };
const can = () => S.b.can.edit;
const opt = (v, label, sel) => `<option value="${esc(v)}"${String(v) === String(sel ?? '') ? ' selected' : ''}>${esc(label)}</option>`;
function drawer(on, html) {
  const d = $('#pr-drawer'); if (html !== undefined) $('#pr-drawer-p').innerHTML = html;
  d.classList.toggle('on', on); d.setAttribute('aria-hidden', on ? 'false' : 'true'); document.body.style.overflow = on ? 'hidden' : '';
  $$('[data-close]', d).forEach(b => b.onclick = closeDrawer);
}
function closeDrawer() {
  if (S.dirty && !confirm('Hay cambios sin guardar. ¿Cerrar igual?')) return;
  S.dirty = false; S.r = null; drawer(false);
  if (location.hash.startsWith('#r/') || location.hash === '#nueva') history.replaceState(null, '', '#' + (S.sec || 'reglas'));
}
document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('#pr-drawer').classList.contains('on')) closeDrawer(); });
window.addEventListener('beforeunload', e => { if (S.dirty) { e.preventDefault(); e.returnValue = ''; } });

// ── Navegación ──
function go() {
  const h = location.hash.slice(1) || 'reglas';
  if (h.startsWith('r/')) { if (!S.sec) show('reglas'); const r = S.b.rules.find(x => x.id === +h.slice(2)); if (r) openRule(r); return; }
  if (h === 'nueva') { if (!S.sec) show('reglas'); openRule(null); return; }
  show(['reglas', 'recetas', 'historial'].includes(h) ? h : 'reglas');
}
function show(sec) {
  S.sec = sec;
  $$('#pr-nav a[data-sec]').forEach(a => a.classList.toggle('on', a.dataset.sec === sec));
  ({ reglas: drawRules, recetas: drawRecipes, historial: drawRuns })[sec]();
}
window.addEventListener('hashchange', go);

// ── Textos ──
const evLabel = k => S.b.events[k]?.label || k;
const actLabel = a => S.b.actions[a.type]?.label || a.type;
const actIcon = t => { const i = S.b.actions[t]?.icon || 'fa-bolt'; return i.includes('fa-brands') ? i : 'fa-solid ' + i; };
const evOptsText = r => {
  const o = r.opts || {}, ev = r.event;
  if (ev === 'schedule.daily') return ' · a las ' + (o.hour ?? 9) + ' h';
  if (ev === 'schedule.weekly') return ' · los ' + ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'][o.weekday || 1] + ' a las ' + (o.hour ?? 9) + ' h';
  if (o.days !== undefined) return ev === 'task.due_soon' ? ` · ${o.days} día(s) antes` : ` · ${o.days} día(s)`;
  return '';
};

// ── Mis reglas ──
function drawRules() {
  const rules = S.b.rules;
  const head = `<div class="pr-h"><div><h1>Automatizaciones</h1><p>Reglas para que Cronos trabaje solo: <b>cuando</b> pasa algo, <b>si</b> se cumple lo que pedís, <b>hace</b> lo que elijas. Funcionan en toda la plataforma.</p></div>
    <div class="pr-h-a">${can() ? `<a class="btn" href="#recetas"><i class="fa-solid fa-book-open"></i> Usar una receta</a><a class="btn pri" href="#nueva"><i class="fa-solid fa-plus"></i> Nueva regla</a>` : ''}</div></div>`;
  if (!rules.length) {
    $('#pr-main').innerHTML = head + `<div class="au-empty"><i class="fa-solid fa-wand-magic-sparkles"></i><h2>Todavía no hay reglas</h2><p>Empezá con una receta lista: se prende con un clic y después la podés ajustar.</p>
      <div class="au-recipes">${S.b.recipes.slice(0, 6).map(recipeCard).join('')}</div></div>`;
    bindRecipes(); return;
  }
  $('#pr-main').innerHTML = head + `<div class="au-list">${rules.map(r => `
    <div class="au-rule${r.active ? '' : ' off'}${r.available ? '' : ' na'}" data-open="${r.id}" tabindex="0" role="button" aria-label="Editar ${esc(r.name)}">
      <div class="au-rule-i"><i class="fa-solid fa-bolt"></i></div>
      <div class="au-rule-b"><b>${esc(r.name)}</b>
        <div class="au-flow"><span class="au-when">${esc(evLabel(r.event))}${esc(evOptsText(r))}</span>${r.conditions?.items?.length ? `<span class="au-if">${r.conditions.items.length} condición${r.conditions.items.length > 1 ? 'es' : ''}</span>` : ''}<i class="fa-solid fa-arrow-right"></i>${r.actions.map(a => `<span class="au-do" title="${esc(actLabel(a))}"><i class="${actIcon(a.type)}"></i></span>`).join('')}</div>
        <small>${r.runs ? `Corrió ${r.runs} ${r.runs === 1 ? 'vez' : 'veces'} · última ${ago(r.last_run_at)}` : 'Todavía no corrió'}${r.errors7 ? ` · <span class="au-err"><i class="fa-solid fa-triangle-exclamation"></i> ${r.errors7} error${r.errors7 > 1 ? 'es' : ''} esta semana</span>` : ''}${r.available ? '' : ' · <span class="au-err">el módulo de este evento está apagado</span>'}</small>
      </div>
      ${can() ? `<label class="au-sw" title="${r.active ? 'Apagar' : 'Prender'}"><input type="checkbox" data-toggle="${r.id}"${r.active ? ' checked' : ''} aria-label="Prendida"><span></span></label>` : `<span class="pl">${r.active ? 'Prendida' : 'Apagada'}</span>`}
    </div>`).join('')}</div>`;
  $$('[data-open]').forEach(el => { const o = () => { location.hash = 'r/' + el.dataset.open; }; el.onclick = e => { if (!e.target.closest('.au-sw')) o(); }; el.onkeydown = e => { if (e.key === 'Enter') o(); }; });
  $$('[data-toggle]').forEach(c => c.onchange = run(async () => {
    await api('toggle', { id: +c.dataset.toggle, on: c.checked });
    const r = S.b.rules.find(x => x.id === +c.dataset.toggle); r.active = c.checked; toast(c.checked ? 'Regla prendida' : 'Regla apagada'); drawRules();
  }));
}

// ── Recetas ──
const recipeCard = r => {
  const used = S.b.rules.some(x => x.recipe === r.key);
  return `<div class="au-rc"><div class="au-rc-h"><span class="au-when">${esc(evLabel(r.event))}</span></div><b>${esc(r.name)}</b><p>${esc(r.desc)}</p>
    <div class="au-rc-a">${r.actions.map(a => `<i class="${actIcon(a.type)}" title="${esc(actLabel(a))}"></i>`).join('')}<span></span>
    ${can() ? `<button class="btn" type="button" data-adjust="${esc(r.key)}">Ajustar</button><button class="btn pri" type="button" data-use="${esc(r.key)}"${used ? ' disabled' : ''}>${used ? '<i class="fa-solid fa-check"></i> Ya la usás' : 'Prender'}</button>` : ''}</div></div>`;
};
function drawRecipes() {
  $('#pr-main').innerHTML = `<div class="pr-h"><div><h1>Recetas</h1><p>Automatizaciones listas para las situaciones de todos los días. Prendela tal cual o tocá <b>Ajustar</b> para cambiar lo que haga falta antes de guardarla.</p></div></div>
    <div class="au-recipes">${S.b.recipes.map(recipeCard).join('') || '<p class="mut">No hay recetas para los módulos de este sitio.</p>'}</div>`;
  bindRecipes();
}
function bindRecipes() {
  $$('[data-use]').forEach(b => b.onclick = run(async () => {
    b.disabled = true; const j = await api('recipe', { key: b.dataset.use });
    S.b.rules.unshift(j.rule); toast('Listo: «' + j.rule.name + '» quedó prendida'); show(S.sec);
  }));
  $$('[data-adjust]').forEach(b => b.onclick = () => {
    const r = S.b.recipes.find(x => x.key === b.dataset.adjust);
    openRule({ id: 0, name: r.name, event: r.event, opts: { ...r.opts }, conditions: JSON.parse(JSON.stringify(r.conditions)), actions: JSON.parse(JSON.stringify(r.actions)), active: true, recipe: r.key });
  });
}

// ── Historial ──
async function drawRuns() {
  const j = await api('runs', { rule_id: S.runRule });
  const st = { done: ['Hecho', '#22c55e'], waiting: ['Esperando', '#a855f7'], retry: ['Reintenta', '#f59e0b'], error: ['Con error', '#ef4444'], running: ['En curso', '#3b82f6'], skipped: ['No corrió', '#8b8b94'] };
  $('#pr-main').innerHTML = `<div class="pr-h"><div><h1>Historial</h1><p>Cada vez que una regla se cumplió: qué la disparó y qué hizo (las últimas 100).</p></div>
    <div class="pr-h-a"><select class="in" id="au-rf" aria-label="Filtrar por regla" style="width:auto">${opt(0, 'Todas las reglas', S.runRule)}${S.b.rules.map(r => opt(r.id, r.name, S.runRule)).join('')}</select></div></div>
    ${j.runs.length ? `<div class="au-runs">${j.runs.map(x => { const s = st[x.status] || st.done; return `<div class="au-run">
      <span class="pl" style="--c:${s[1]}"><i class="dot"></i>${s[0]}</span>
      <div><b>${esc(x.rule_name || 'Regla borrada')}</b>${x.subject ? ` · ${x.link ? `<a href="go.php?run=${x.id}">${esc(x.subject)}</a>` : esc(x.subject)}` : ''}<small>${esc(evLabel(x.event))} · ${ago(x.created_at)}</small>
      ${x.summary ? `<pre>${esc(x.summary)}</pre>` : ''}</div></div>`; }).join('')}</div>`
    : '<div class="au-empty"><i class="fa-solid fa-clock-rotate-left"></i><h2>Nada por ahora</h2><p>Cuando una regla se cumpla vas a ver acá qué hizo.</p></div>'}`;
  $('#au-rf').onchange = e => { S.runRule = +e.target.value; drawRuns(); };
}

// ── Editor ──
function blankRule() { return { id: 0, name: '', event: '', opts: {}, conditions: { join: 'all', items: [] }, actions: [{ type: 'notify', to: 'owner', text: '' }], active: true, recipe: '' }; }
function openRule(r) {
  S.r = r ? JSON.parse(JSON.stringify(r)) : blankRule();
  S.r.conditions = S.r.conditions || { join: 'all', items: [] }; S.r.conditions.items = S.r.conditions.items || []; S.r.opts = S.r.opts || {};
  S.dirty = !r || !r.id; S.test = null;
  drawEditor(); drawer(true);
}
const PEOPLE = (extra = []) => [['owner', 'El responsable'], ['actor', 'Quien lo hizo'], ...extra, ['admins', 'Los administradores'],
  ...S.b.teams.map(t => ['team:' + t.id, 'Departamento: ' + t.name]), ...S.b.users.map(u => ['user:' + u.id, u.name])];
function sel(path, list, cur, rr) { return `<select class="in" data-p="${path}"${rr ? ' data-rr' : ''}>${list.map(([v, l]) => opt(v, l, cur)).join('')}</select>`; }
function txt(path, cur, ph, area) {
  return area ? `<textarea class="in" rows="3" data-p="${path}" data-var placeholder="${esc(ph)}">${esc(cur)}</textarea>`
    : `<input class="in" data-p="${path}" data-var value="${esc(cur)}" placeholder="${esc(ph)}">`;
}
function actionFields(a, i) {
  const p = k => `actions.${i}.${k}`, v = k => a[k] ?? '';
  const lab = (t, h) => `<label class="lb">${t}</label>${h}`;
  switch (a.type) {
    case 'notify': return lab('A quién', sel(p('to'), PEOPLE([['requester', 'Quien pidió (tickets)']]), v('to'))) + lab('Mensaje', txt(p('text'), v('text'), 'Ej.: {{cliente}} aprobó «{{titulo}}»', true));
    case 'email': return lab('A quién', sel(p('to'), [['client', 'El cliente'], ...PEOPLE(), ['email', 'Otro email…']], v('to'), true))
      + (a.to === 'email' ? lab('Email', txt(p('email'), v('email'), 'nombre@empresa.com (varios con coma)')) : '')
      + lab('Asunto', txt(p('subject'), v('subject'), 'Ej.: Recordatorio de pago · {{numero}}')) + lab('Texto', txt(p('body'), v('body'), 'Hola {{cliente}}…', true));
    case 'whatsapp': return (S.b.whatsapp ? '' : '<div class="note"><i class="fa-solid fa-circle-info"></i> WhatsApp no está conectado: se configura en Admin › Integraciones.</div>')
      + lab('A quién', sel(p('to'), [['client', 'El cliente'], ['phone', 'Otro número…']], v('to') || 'client', true))
      + (a.to === 'phone' ? lab('Número (con código de país)', txt(p('phone'), v('phone'), '+5491112345678')) : '')
      + `<div class="g2"><div>${lab('Plantilla aprobada', txt(p('template'), v('template'), 'nombre_de_la_plantilla'))}</div><div>${lab('Idioma', txt(p('lang'), v('lang') || 'es_AR', 'es_AR'))}</div></div>`
      + lab('Valores de la plantilla (separados con |)', txt(p('params'), v('params'), '{{cliente}} | {{numero}}'));
    case 'chat': return lab('Canal', S.b.convs.length ? sel(p('conv'), [['', 'Elegí un canal…'], ...S.b.convs.map(c => [c.id, '#' + c.name])], v('conv')) : '<p class="mut">No hay canales en el chat.</p>')
      + lab('Mensaje', txt(p('text'), v('text'), 'Ej.: 🎉 {{cliente}} aceptó la propuesta', true));
    case 'task': return lab('Título', txt(p('title'), v('title'), 'Ej.: Llamar a {{cliente}}'))
      + `<div class="g2"><div>${lab('Tablero', sel(p('board'), [['0', 'General'], ...S.b.boards.map(b => [b.id, b.name])], v('board') || '0'))}</div><div>${lab('Responsable', sel(p('assignee'), [['', 'Sin asignar'], ...PEOPLE()], v('assignee')))}</div></div>`
      + `<div class="g2"><div>${lab('Vence en (días)', `<input class="in" type="number" min="0" max="365" data-p="${p('due_days')}" value="${esc(v('due_days'))}" placeholder="Sin fecha">`)}</div><div>${lab('Prioridad', sel(p('priority'), [['', 'La de siempre'], ...S.b.priorities.map(x => [x.id, x.name])], v('priority')))}</div></div>`
      + lab('Descripción', txt(p('body'), v('body'), 'Opcional', true));
    case 'task_status': return '<p class="mut">Cambia la tarea del evento (o la tarea atada a la pieza o al ticket).</p>' + lab('Nuevo estado', sel(p('status'), [['__done', 'Terminada (el primer estado terminado del tablero)'], ...Object.entries(S.b.statuses)], v('status') || '__done'));
    case 'comment': return '<p class="mut">Deja un comentario en la tarea del evento.</p>' + lab('Comentario', txt(p('text'), v('text'), 'Ej.: Aprobado por {{cliente}}', true));
    case 'ticket': return `<div class="g2"><div>${lab('Categoría', sel(p('category'), [['', 'Elegí…'], ...S.b.categories.map(c => [c.id, c.name])], v('category')))}</div><div>${lab('Prioridad', sel(p('priority'), [['', 'La de siempre'], ...S.b.priorities.map(x => [x.id, x.name])], v('priority')))}</div></div>`
      + lab('Asunto', txt(p('title'), v('title'), 'Ej.: Revisar pago de {{cliente}}')) + lab('Detalle', txt(p('body'), v('body'), '', true));
    case 'lead_stage': return lab('Mover a la etapa', sel(p('stage'), [['', 'Elegí…'], ...S.b.stages.map(s => [s.id, s.name])], v('stage')));
    case 'webhook': return '<p class="mut">Manda los datos del evento (JSON) a otra app: Zapier, Make, n8n o tu sistema. Va firmado con <code>X-Cronos-Signature</code> (HMAC SHA-256 con la clave).</p>'
      + lab('Dirección (https)', txt(p('url'), v('url'), 'https://hooks.zapier.com/…')) + lab('Clave para firmar', `<input class="in" data-p="${p('secret')}" value="${esc(v('secret'))}" placeholder="Opcional" autocomplete="off">`);
    case 'wait': return `<div class="g2"><div>${lab('Cuánto', `<input class="in" type="number" min="1" max="720" data-p="${p('amount')}" value="${esc(v('amount') || 1)}">`)}</div><div>${lab('Unidad', sel(p('unit'), [['minutes', 'Minutos'], ['hours', 'Horas'], ['days', 'Días']], v('unit') || 'hours'))}</div></div>
      <p class="mut">Las acciones que siguen se hacen después de esperar.</p>`;
  }
  return '';
}
function condValue(c, i) {
  const f = S.b.fields[c.field] || {}, path = `conditions.items.${i}.value`;
  if (['empty', 'not_empty'].includes(c.op)) return '<span></span>';
  if (f.type === 'users' || f.type === 'user') return sel(path, [['', 'Elegí…'], ...S.b.users.map(u => [u.id, u.name])], c.value);
  if (f.type === 'client') return sel(path, [['', 'Elegí…'], ...S.b.clients.map(x => [x.id, x.name])], c.value);
  if (c.field === 'prioridad' && S.b.priorities.length) return sel(path, [['', 'Elegí…'], ...S.b.priorities.map(x => [x.id, x.name])], c.value);
  if (c.field === 'tablero_id' && S.b.boards.length) return sel(path, [['', 'Elegí…'], ...S.b.boards.map(x => [x.id, x.name])], c.value);
  if (c.field === 'departamento_id' && S.b.teams.length) return sel(path, [['', 'Elegí…'], ...S.b.teams.map(x => [x.id, x.name])], c.value);
  return `<input class="in" data-p="${path}" value="${esc(c.value)}" placeholder="Valor">`;
}
function drawEditor() {
  const r = S.r, ev = S.b.events[r.event], ro = !can();
  const areas = {}; Object.entries(S.b.events).forEach(([k, e]) => (areas[e.area] = areas[e.area] || []).push([k, e.label]));
  const evSel = `<select class="in" data-p="event" data-rr><option value="">Elegí qué tiene que pasar…</option>${Object.entries(areas).map(([a, l]) => `<optgroup label="${esc(a)}">${l.map(([k, n]) => opt(k, n, r.event)).join('')}</optgroup>`).join('')}</select>`;
  const o = ev?.opts || [];
  const optsHtml = o.length ? `<div class="au-opts">${o.includes('days') ? `<label>${r.event === 'task.due_soon' ? 'Días antes' : 'Después de'} <input class="in" type="number" min="0" max="365" data-p="opts.days" value="${esc(r.opts.days ?? 1)}"> días</label>` : ''}
    ${o.includes('weekday') ? `<label>Día ${sel('opts.weekday', [[1, 'Lunes'], [2, 'Martes'], [3, 'Miércoles'], [4, 'Jueves'], [5, 'Viernes'], [6, 'Sábado'], [7, 'Domingo']], r.opts.weekday ?? 1)}</label>` : ''}
    ${o.includes('hour') ? `<label>Hora ${sel('opts.hour', [...Array(24).keys()].map(h => [h, String(h).padStart(2, '0') + ':00']), r.opts.hour ?? 9)}</label>` : ''}</div>` : '';
  const fields = ev ? ev.fields.filter(f => S.b.fields[f] && f !== 'link') : [];
  const conds = r.conditions.items.map((c, i) => `<div class="au-cond">
      ${sel(`conditions.items.${i}.field`, fields.map(f => [f, S.b.fields[f].label]), c.field, true)}
      ${sel(`conditions.items.${i}.op`, Object.entries(S.b.ops), c.op, true)}
      ${condValue(c, i)}
      <button class="au-x" type="button" data-delc="${i}" aria-label="Sacar condición"><i class="fa-solid fa-xmark"></i></button></div>`).join('');
  const acts = r.actions.map((a, i) => `<div class="au-act">
      <div class="au-act-h"><span class="au-n">${i + 1}</span><i class="${actIcon(a.type)}"></i>
        ${sel(`actions.${i}.type`, Object.entries(S.b.actions).map(([k, x]) => [k, x.label]), a.type, true)}
        <span class="sp"></span>
        <button class="au-x" type="button" data-up="${i}" aria-label="Subir"${i ? '' : ' disabled'}><i class="fa-solid fa-arrow-up"></i></button>
        <button class="au-x" type="button" data-dela="${i}" aria-label="Sacar acción"><i class="fa-solid fa-trash-can"></i></button></div>
      <div class="au-act-b">${actionFields(a, i)}</div></div>`).join('');
  const vars = ev ? ev.fields.concat(['link', 'responsables']).filter((v, i, a) => a.indexOf(v) === i) : [];
  $('#pr-drawer-p').innerHTML = `<div class="dw-h"><input class="in au-name" data-p="name" value="${esc(r.name)}" placeholder="Nombre de la regla (ej.: Factura vencida → recordatorio)" aria-label="Nombre de la regla">
      <button class="btn" type="button" data-close aria-label="Cerrar"><i class="fa-solid fa-xmark"></i></button></div>
    <div class="dw-b au-ed"${ro ? ' inert' : ''}>
      <section class="au-blk"><h3><span class="au-tag w">Cuando</span> pasa esto</h3>${evSel}${optsHtml}</section>
      <section class="au-blk"><h3><span class="au-tag i">Si</span> se cumple <small>(opcional)</small></h3>
        ${r.conditions.items.length > 1 ? `<div class="au-join">${sel('conditions.join', [['all', 'Todas las condiciones'], ['any', 'Alguna de las condiciones']], r.conditions.join)}</div>` : ''}
        ${conds || '<p class="mut">Sin condiciones: corre siempre que pase el evento.</p>'}
        ${ev ? `<button class="btn" type="button" data-addc><i class="fa-solid fa-plus"></i> Condición</button>` : ''}</section>
      <section class="au-blk"><h3><span class="au-tag t">Entonces</span> hacer esto</h3>${acts}
        <button class="btn" type="button" data-adda><i class="fa-solid fa-plus"></i> Acción</button></section>
      ${vars.length ? `<section class="au-vars"><small>Para usar datos del evento en los textos, tocá una variable (se inserta donde está el cursor):</small><div>${vars.map(v => `<button type="button" class="chip" data-ins="{{${v}}}">{{${v}}}</button>`).join('')}</div></section>` : ''}
      <div id="au-test"></div>
    </div>
    <div class="dw-f">${r.id && can() ? '<button class="btn" type="button" data-del><i class="fa-solid fa-trash-can"></i> Borrar</button>' : ''}<span class="sp"></span>
      <button class="btn" type="button" data-test${r.event ? '' : ' disabled'}><i class="fa-solid fa-flask"></i> Probar</button>
      ${can() ? `<button class="btn pri" type="button" data-save><i class="fa-solid fa-check"></i> ${r.id ? 'Guardar' : 'Crear regla'}</button>` : ''}</div>`;
  drawTest();
  bindEditor();
}
function drawTest() {
  const t = S.test, box = $('#au-test'); if (!box) return;
  if (!t) { box.innerHTML = ''; return; }
  box.innerHTML = `<section class="au-blk au-testbox"><h3><i class="fa-solid fa-flask"></i> Prueba con un caso real (no se hace nada)</h3>
    <div class="au-sample">${Object.entries(t.sample).slice(0, 10).map(([k, v]) => `<span><b>${esc(k)}</b> ${esc(v)}</span>`).join('')}</div>
    ${t.conditions.length ? `<ul class="au-checks">${t.conditions.map(c => `<li class="${c.ok ? 'ok' : 'no'}"><i class="fa-solid ${c.ok ? 'fa-check' : 'fa-xmark'}"></i> ${esc(c.label)}</li>`).join('')}</ul>` : ''}
    <p class="${t.match ? 'au-yes' : 'au-no'}">${t.match ? '<i class="fa-solid fa-circle-check"></i> Con este caso, la regla correría y haría:' : '<i class="fa-solid fa-circle-xmark"></i> Con este caso no se cumplen las condiciones: no haría nada.'}</p>
    ${t.match ? `<ol>${t.actions.map(a => `<li>${esc(a)}</li>`).join('')}</ol>` : ''}</section>`;
  box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}
function setPath(obj, path, val) {
  const ks = path.split('.'); let o = obj;
  for (let i = 0; i < ks.length - 1; i++) o = o[ks[i]] = o[ks[i]] ?? (/^\d+$/.test(ks[i + 1]) ? [] : {});
  o[ks[ks.length - 1]] = val;
}
function bindEditor() {
  const p = $('#pr-drawer-p');
  $$('[data-close]', p).forEach(b => b.onclick = closeDrawer);
  $$('[data-p]', p).forEach(el => {
    const ev = el.tagName === 'SELECT' ? 'change' : 'input';
    el.addEventListener(ev, () => {
      setPath(S.r, el.dataset.p, el.value); S.dirty = true;
      if (el.dataset.p === 'event') { S.r.conditions.items = []; S.r.opts = {}; if (!S.r.name) S.r.name = ''; }
      if (/^conditions\.items\.\d+\.field$/.test(el.dataset.p)) { const i = +el.dataset.p.split('.')[2]; S.r.conditions.items[i].value = ''; }
      if (/^actions\.\d+\.type$/.test(el.dataset.p)) { const i = +el.dataset.p.split('.')[1]; S.r.actions[i] = { type: el.value, to: el.value === 'email' || el.value === 'whatsapp' ? 'client' : el.value === 'notify' ? 'owner' : '' }; }
      if (el.hasAttribute('data-rr')) { S.test = null; drawEditor(); }
    });
    if (el.hasAttribute('data-var')) el.addEventListener('focus', () => S.lastField = el);
  });
  const ins = $$('[data-ins]', p);
  ins.forEach(b => b.onmousedown = e => e.preventDefault());
  ins.forEach(b => b.onclick = () => {
    const f = S.lastField; if (!f || !document.body.contains(f)) { toast('Hacé clic primero en un texto de una acción'); return; }
    const s = f.selectionStart ?? f.value.length, e2 = f.selectionEnd ?? s;
    f.value = f.value.slice(0, s) + b.dataset.ins + f.value.slice(e2); f.focus(); f.selectionStart = f.selectionEnd = s + b.dataset.ins.length;
    f.dispatchEvent(new Event('input'));
  });
  $('[data-addc]', p) && ($('[data-addc]', p).onclick = () => { const f = S.b.events[S.r.event].fields.find(x => S.b.fields[x] && x !== 'link'); S.r.conditions.items.push({ field: f, op: 'is', value: '' }); S.dirty = true; drawEditor(); });
  $$('[data-delc]', p).forEach(b => b.onclick = () => { S.r.conditions.items.splice(+b.dataset.delc, 1); S.dirty = true; drawEditor(); });
  $('[data-adda]', p).onclick = () => { S.r.actions.push({ type: 'notify', to: 'owner', text: '' }); S.dirty = true; drawEditor(); };
  $$('[data-dela]', p).forEach(b => b.onclick = () => { S.r.actions.splice(+b.dataset.dela, 1); S.dirty = true; drawEditor(); });
  $$('[data-up]', p).forEach(b => b.onclick = () => { const i = +b.dataset.up; [S.r.actions[i - 1], S.r.actions[i]] = [S.r.actions[i], S.r.actions[i - 1]]; S.dirty = true; drawEditor(); });
  const t = $('[data-test]', p); if (t) t.onclick = run(async () => { S.test = await api('test', { rule: S.r }); drawTest(); });
  const sv = $('[data-save]', p); if (sv) sv.onclick = run(async () => {
    sv.disabled = true;
    try {
      const j = await api('save', { rule: S.r });
      const i = S.b.rules.findIndex(x => x.id === j.rule.id);
      j.rule.event_label = evLabel(j.rule.event); j.rule.available = true; j.rule.errors7 = i >= 0 ? S.b.rules[i].errors7 : 0;
      if (i >= 0) S.b.rules[i] = j.rule; else S.b.rules.unshift(j.rule);
      S.dirty = false; toast(S.r.id ? 'Regla guardada' : 'Regla creada y prendida'); closeDrawer(); show('reglas');
    } finally { sv.disabled = false; }
  });
  const del = $('[data-del]', p); if (del) del.onclick = run(async () => {
    if (!confirm('¿Borrar la regla «' + S.r.name + '»? El historial queda.')) return;
    await api('delete', { id: S.r.id }); S.b.rules = S.b.rules.filter(x => x.id !== S.r.id); S.dirty = false; toast('Regla borrada'); closeDrawer(); show('reglas');
  });
}

// ── Arranque ──
(async () => {
  try { S.b = await api('boot'); }
  catch (e) { $('#pr-main').innerHTML = `<div class="au-empty"><i class="fa-solid fa-triangle-exclamation"></i><h2>No se pudo cargar</h2><p>${esc(e.message)}</p></div>`; return; }
  go();
})();
