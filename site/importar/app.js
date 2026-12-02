/* importar/app.js — Asistente de Admin › Importar (importar/index.php). API: importar/api.php. Doc: toolz/IMPORTAR.md
   Sin JS en línea (CSP estricta): todo se engancha con addEventListener y data-*. */
(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const M = $('imp-main');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = n => Number(n || 0).toLocaleString('es-AR');
  const pl = (n, one, many) => num(n) + ' ' + (+n === 1 ? one : many);
  const S = { step: 1, sources: {}, source: '', file: null, batch: null, map: null, dec: null, plan: null, progress: null, history: [], maxMb: 25 };

  function toast(msg, bad) {
    const t = $('imp-toast'); t.textContent = msg; t.className = 'imp-toast on' + (bad ? ' bad' : '');
    clearTimeout(toast.t); toast.t = setTimeout(() => { t.className = 'imp-toast'; }, 4200);
  }
  async function api(action, data, form) {
    const opt = { method: 'POST', headers: { 'X-IMP': '1' }, credentials: 'same-origin' };
    if (form) { form.append('action', action); opt.body = form; }
    else { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(Object.assign({ action }, data || {})); }
    const r = await fetch('/toolz/importar/api.php', opt);
    let j; try { j = await r.json(); } catch (e) { throw new Error('El servidor no respondió bien (' + r.status + ').'); }
    if (!r.ok || j.error) throw new Error(j.error || 'Algo salió mal.');
    return j;
  }
  function setStep(n) {
    S.step = n;
    document.querySelectorAll('#imp-steps li').forEach(li => { const s = +li.dataset.s; li.className = s === n ? 'on' : (s < n ? 'done' : ''); });
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
  const srcName = () => (S.sources[S.source] || {}).name || '';

  // ── Paso 1: origen ───────────────────────────────────
  function step1() {
    setStep(1);
    M.innerHTML = `<div class="imp-card"><h2>¿De dónde traés tus tareas?</h2><p class="imp-mut">Elegí la herramienta que usabas. Si no está, exportá una planilla y usá "Excel o CSV".</p>
      <div class="imp-src">${Object.entries(S.sources).map(([k, s]) => `<button type="button" class="imp-src-b" data-src="${esc(k)}" style="--c:${esc(s.color)}">
        <span><i class="${esc(s.icon)}"></i></span><b>${esc(s.name)}</b><small>${esc(s.kind)}</small></button>`).join('')}</div></div>`;
    M.querySelectorAll('[data-src]').forEach(b => b.addEventListener('click', () => { S.source = b.dataset.src; S.file = null; step2(); }));
    drawHistory();
  }

  // ── Paso 2: archivo ──────────────────────────────────
  function step2() {
    setStep(2);
    const s = S.sources[S.source];
    const accept = s.ext.map(e => '.' + e).join(',');
    M.innerHTML = `<div class="imp-card">
      <div class="imp-chosen" style="--c:${esc(s.color)}"><span><i class="${esc(s.icon)}"></i></span><div><b>${esc(s.name)}</b><small>${esc(s.kind)}</small></div>
        <button type="button" class="imp-btn ghost sm" id="imp-change"><i class="fa-solid fa-arrow-left"></i> Cambiar</button></div>
      <div class="imp-help"><i class="fa-solid fa-circle-info"></i><div><b>Cómo exportarlo</b><p>${esc(s.help)}</p></div></div>
      <label class="imp-drop" id="imp-drop"><input type="file" id="imp-file" accept="${esc(accept)}" hidden>
        <i class="fa-solid fa-cloud-arrow-up"></i><b id="imp-fname">Arrastrá el archivo acá o tocá para elegirlo</b>
        <small>${esc(s.ext.map(e => '.' + e).join(' o '))} · hasta ${num(S.maxMb)} MB</small></label>
      <div class="imp-acts"><button type="button" class="imp-btn" id="imp-up" disabled><i class="fa-solid fa-magnifying-glass"></i> Leer el archivo</button></div></div>`;
    const inp = $('imp-file'), drop = $('imp-drop'), up = $('imp-up');
    const pick = f => { if (!f) return; S.file = f; $('imp-fname').textContent = f.name + ' · ' + (f.size < 1048576 ? Math.max(1, Math.round(f.size / 1024)) + ' KB' : (f.size / 1048576).toFixed(1).replace('.', ',') + ' MB'); up.disabled = false; drop.classList.add('has'); };
    inp.addEventListener('change', () => pick(inp.files[0]));
    ['dragenter', 'dragover'].forEach(e => drop.addEventListener(e, ev => { ev.preventDefault(); drop.classList.add('over'); }));
    ['dragleave', 'drop'].forEach(e => drop.addEventListener(e, ev => { ev.preventDefault(); drop.classList.remove('over'); }));
    drop.addEventListener('drop', ev => pick(ev.dataTransfer.files[0]));
    $('imp-change').addEventListener('click', step1);
    up.addEventListener('click', async () => {
      if (!S.file) return;
      if (S.file.size > S.maxMb * 1048576) { toast('El archivo pesa más de ' + S.maxMb + ' MB.', true); return; }
      up.disabled = true; up.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Leyendo…';
      try {
        const fd = new FormData(); fd.append('source', S.source); fd.append('file', S.file);
        const r = await api('upload', null, fd);
        S.batch = r; S.map = r.table ? Object.assign({}, r.table.map) : null; S.dec = null; S.plan = null;
        step3();
      } catch (e) { toast(e.message, true); up.disabled = false; up.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> Leer el archivo'; }
    });
  }

  // ── Paso 3: vista previa y equivalencias ─────────────
  function initDec(a) {
    const prev = S.dec || {};
    const d = { board: prev.board || (a.board_reuse ? { mode: 'new', name: a.board_name } : { mode: 'new', name: a.board_name, id: a.boards[0]?.id || 0 }), statuses: {}, people: {}, clients: {} };
    if (!d.board.id) d.board.id = a.boards[0]?.id || 0;
    a.statuses.forEach(s => { d.statuses[s.key] = (prev.statuses || {})[s.key] ?? null; });
    a.people.forEach(p => { d.people[p.key] = (prev.people || {})[p.key] || p.guess; });
    a.clients.forEach(c => { d.clients[c.key] = (prev.clients || {})[c.key] || c.guess; });
    S.dec = d;
  }
  function statusTarget(key) {
    const a = S.batch.analysis, d = S.dec;
    if (d.board.mode === 'existing') { const v = d.statuses[key]; const b = a.boards.find(x => x.id === +d.board.id); return (v && b && b.statuses.some(s => s.id === v)) ? v : (a.status_guess[d.board.id] || {})[key]; }
    const v = d.statuses[key]; return v && typeof v === 'object' ? v : { done: !!a.statuses.find(s => s.key === key)?.done };
  }
  function step3() {
    setStep(3);
    const r = S.batch, a = r.analysis;
    initDec(a);
    const c = a.counts, d = S.dec;
    const room = a.clients_room;
    const newCli = Object.values(d.clients).filter(v => v === 'new').length;
    M.innerHTML = `
      <div class="imp-card imp-sum"><div><h2>${esc(r.file_name)}</h2><p class="imp-mut">${esc(a.source_name)} · lo que trae el archivo</p></div>
        <div class="imp-kpis">${kpi('fa-list-check', c.tasks, 'tareas')}${kpi('fa-diagram-project', c.subtasks, 'subtareas')}${kpi('fa-square-check', c.checks, 'pasos')}${kpi('fa-comment', c.comments, 'comentarios')}${kpi('fa-link', c.links, 'links')}</div>
        ${c.already ? `<p class="imp-note warn"><i class="fa-solid fa-clone"></i> ${num(c.already)} tareas ya se importaron antes: se saltean para no duplicarlas.</p>` : ''}
        ${a.skipped_n ? `<details class="imp-det"><summary>${num(a.skipped_n)} cosas no se van a importar</summary><ul>${a.skipped.map(s => `<li><b>${esc(s.what)}</b> — ${esc(s.why)}</li>`).join('')}</ul></details>` : ''}
        ${a.warnings.length ? `<details class="imp-det"><summary>${num(a.warnings.length)} avisos</summary><ul>${a.warnings.map(w => `<li>${esc(w)}</li>`).join('')}</ul></details>` : ''}
      </div>
      ${r.table ? colsCard(r.table) : ''}
      <div class="imp-card"><h3><i class="fa-solid fa-table-columns"></i> Tablero</h3>
        <div class="imp-radio"><label><input type="radio" name="imp-bm" value="new" ${d.board.mode === 'new' ? 'checked' : ''}> Tablero nuevo, con los estados de ${esc(a.source_name)}</label>
          <label><input type="radio" name="imp-bm" value="existing" ${d.board.mode === 'existing' ? 'checked' : ''} ${a.boards.length ? '' : 'disabled'}> Un tablero que ya existe</label></div>
        <div class="imp-row">${d.board.mode === 'new'
          ? `<input class="imp-in" id="imp-bname" maxlength="80" value="${esc(d.board.name)}" placeholder="Nombre del tablero">${a.board_reuse ? '<small class="imp-mut">Ya hay un tablero de una importación anterior de este mismo origen: se usa ese.</small>' : ''}`
          : `<select class="imp-in" id="imp-bsel">${a.boards.map(b => `<option value="${b.id}" ${+d.board.id === b.id ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select>`}</div>
        <h4>Estados</h4>
        <table class="imp-t"><thead><tr><th>En ${esc(a.source_name)}</th><th class="n">Tareas</th><th>${d.board.mode === 'new' ? '¿Es un estado terminado?' : 'Pasa a'}</th></tr></thead><tbody>
        ${a.statuses.map(s => { const t = statusTarget(s.key); const b = a.boards.find(x => x.id === +d.board.id);
          return `<tr><td><span class="imp-dot" style="--c:${esc(s.color || '#8b8b94')}"></span>${esc(s.name)}</td><td class="n">${num(s.count)}</td><td>${d.board.mode === 'new'
            ? `<label class="imp-chk"><input type="checkbox" data-st-done="${esc(s.key)}" ${t.done ? 'checked' : ''}> Terminado</label>`
            : `<select class="imp-in sm" data-st="${esc(s.key)}">${(b ? b.statuses : []).map(o => `<option value="${esc(o.id)}" ${o.id === t ? 'selected' : ''}>${esc(o.name)}${o.done ? ' ✓' : ''}</option>`).join('')}</select>`}</td></tr>`; }).join('')}
        </tbody></table></div>
      ${a.people.length ? `<div class="imp-card"><h3><i class="fa-solid fa-user-group"></i> Personas</h3>
        <p class="imp-mut">Cada persona de ${esc(a.source_name)} queda como un usuario de Cronos, sin asignar, o como un usuario <b>inactivo</b>: no entra a Cronos ni ocupa lugar del plan; queda guardado como responsable y se ve en el tablero si algún día lo activás. Sus comentarios llevan su nombre.</p>
        <table class="imp-t"><thead><tr><th>En ${esc(a.source_name)}</th><th class="n">Tareas</th><th>En Cronos</th></tr></thead><tbody>
        ${a.people.map(p => `<tr><td><b>${esc(p.name)}</b>${p.email && p.email !== p.name ? `<small class="imp-mut"> ${esc(p.email)}</small>` : ''}</td><td class="n">${num(p.count)}</td><td>
          <select class="imp-in sm" data-person="${esc(p.key)}"><option value="none">Sin asignar</option><option value="new" ${d.people[p.key] === 'new' ? 'selected' : ''}>Crear usuario inactivo</option>
          <optgroup label="Usuarios">${a.users.map(u => `<option value="u:${u.id}" ${d.people[p.key] === 'u:' + u.id ? 'selected' : ''}>${esc(u.name)}${u.active ? '' : ' (inactivo)'}${u.email ? ' · ' + esc(u.email) : ''}</option>`).join('')}</optgroup></select></td></tr>`).join('')}
        </tbody></table></div>` : ''}
      ${a.clients.length ? `<div class="imp-card"><h3><i class="fa-solid fa-address-book"></i> Clientes</h3>
        <p class="imp-mut">${room === null ? 'Los clientes nuevos se crean con lo que trae el archivo.' : `Tu plan deja crear ${num(room)} clientes más.`}
          ${room !== null && newCli > room ? `<b class="imp-bad">Elegiste ${num(newCli)} nuevos: ${num(newCli - room)} no entran y esas tareas quedan sin cliente.</b>` : ''}</p>
        <table class="imp-t"><thead><tr><th>En ${esc(a.source_name)}</th><th class="n">Tareas</th><th>En Cronos</th></tr></thead><tbody>
        ${a.clients.map(x => `<tr><td><b>${esc(x.name)}</b></td><td class="n">${num(x.count)}</td><td><select class="imp-in sm" data-client="${esc(x.key)}">
          <option value="new">Crear cliente</option><option value="none" ${d.clients[x.key] === 'none' ? 'selected' : ''}>Sin cliente</option>
          <optgroup label="Clientes">${a.client_list.map(cl => `<option value="c:${cl.id}" ${d.clients[x.key] === 'c:' + cl.id ? 'selected' : ''}>${esc(cl.name)}</option>`).join('')}</optgroup></select></td></tr>`).join('')}
        </tbody></table></div>` : ''}
      ${(a.projects.length || a.labels.length) ? `<div class="imp-card"><h3><i class="fa-solid fa-tags"></i> Proyectos y etiquetas</h3>
        ${a.projects.length ? `<p class="imp-mut">Proyectos: ${a.projects.map(p => `<span class="imp-pill${p.exists ? ' ok' : ''}">${esc(p.name)}${p.milestones.length ? ' · ' + p.milestones.length + ' hitos' : ''}${p.exists ? ' (ya existe)' : ''}</span>`).join(' ')}</p>` : ''}
        ${a.labels.length ? `<p class="imp-mut">Etiquetas: ${a.labels.map(l => `<span class="imp-pill${l.exists ? ' ok' : ''}">${esc(l.name)}</span>`).join(' ')}</p>` : ''}</div>` : ''}
      <div class="imp-card"><h3><i class="fa-solid fa-eye"></i> Primeras tareas</h3><table class="imp-t"><thead><tr><th>Título</th><th>Estado</th><th>Vence</th><th>Responsables</th></tr></thead><tbody>
        ${a.sample.map(t => `<tr><td>${t.parent ? '<i class="fa-solid fa-turn-up fa-rotate-90 imp-mut"></i> ' : ''}${esc(t.title)}</td><td>${esc(t.status)}</td><td>${esc(t.due || '')}</td><td>${esc(t.people)}</td></tr>`).join('')}</tbody></table></div>
      <div class="imp-card imp-go"><div id="imp-plan">${S.plan ? planHtml(S.plan) : '<p class="imp-mut">Primero probá: se revisa todo y se cuenta qué se crea, sin guardar nada.</p>'}</div>
        <div class="imp-acts"><button type="button" class="imp-btn ghost" id="imp-back"><i class="fa-solid fa-arrow-left"></i> Otro archivo</button>
          <button type="button" class="imp-btn ghost" id="imp-test"><i class="fa-solid fa-flask"></i> Probar</button>
          <button type="button" class="imp-btn" id="imp-go" ${S.plan ? '' : 'disabled'}><i class="fa-solid fa-file-import"></i> Importar</button></div></div>`;
    wire3();
  }
  const kpi = (i, n, l) => `<div class="imp-kpi"><i class="fa-solid ${i}"></i><b>${num(n)}</b><small>${l}</small></div>`;
  function colsCard(t) {
    const opts = sel => `<option value="">— no usar —</option>` + t.head.map((h, i) => `<option value="${i}" ${String(sel) === String(i) ? 'selected' : ''}>${esc(h)}</option>`).join('');
    const sample = i => { if (i === '' || i == null) return ''; const v = t.rows.map(r => r[+i]).find(x => String(x || '').trim() !== ''); return v ? esc(String(v).slice(0, 60)) : '<i>vacía</i>'; };
    return `<div class="imp-card"><h3><i class="fa-solid fa-table-list"></i> Columnas</h3>
      <p class="imp-mut">${num(t.total)} filas. Adiviné qué columna es cada cosa: corregí lo que haga falta.</p>
      <div class="imp-cols">${Object.entries(t.fields).map(([f, label]) => `<label class="imp-col${f === 'title' ? ' req' : ''}"><span>${esc(label)}${f === 'title' ? ' *' : ''}</span>
        <select class="imp-in sm" data-map="${esc(f)}">${opts(S.map[f])}</select><small>${sample(S.map[f])}</small></label>`).join('')}</div></div>`;
  }
  function planHtml(p) {
    return `<div class="imp-plan"><b><i class="fa-solid fa-circle-check"></i> Prueba hecha: se pueden importar ${num(p.tasks)} tareas</b>
      <ul><li>Tablero ${esc(p.board)}${p.subtasks ? ` · ${num(p.subtasks)} son subtareas` : ''}</li>
      ${p.checks ? `<li>${num(p.checks)} pasos y ${num(p.comments)} comentarios</li>` : (p.comments ? `<li>${num(p.comments)} comentarios</li>` : '')}
      ${p.users_new ? `<li>${pl(p.users_new, 'usuario inactivo nuevo', 'usuarios inactivos nuevos')}</li>` : ''}${p.clients_new ? `<li>${pl(p.clients_new, 'cliente nuevo', 'clientes nuevos')}</li>` : ''}
      ${p.projects_new ? `<li>${pl(p.projects_new, 'proyecto nuevo', 'proyectos nuevos')}</li>` : ''}${p.labels_new ? `<li>${pl(p.labels_new, 'etiqueta nueva', 'etiquetas nuevas')}</li>` : ''}
      ${p.messages.map(m => `<li class="warn">${esc(m)}</li>`).join('')}</ul>
      <small class="imp-mut">No se manda ningún aviso ni mail: las tareas aparecen en silencio. Si algo no te gusta, después la deshacés.</small></div>`;
  }
  function payload() { return Object.assign({ id: S.batch.id, map: S.map }, S.dec, { statuses: Object.fromEntries(S.batch.analysis.statuses.map(s => [s.key, statusTarget(s.key)])) }); }
  let reTimer = null;
  function wire3() {
    const a = S.batch.analysis;
    const dirty = () => { S.plan = null; const g = $('imp-go'); if (g) g.disabled = true; const p = $('imp-plan'); if (p) p.innerHTML = '<p class="imp-mut">Cambiaste algo: volvé a probar.</p>'; };
    M.querySelectorAll('input[name="imp-bm"]').forEach(r => r.addEventListener('change', () => { S.dec.board.mode = r.value; S.dec.statuses = {}; S.plan = null; step3(); }));
    $('imp-bname')?.addEventListener('input', e => { S.dec.board.name = e.target.value; dirty(); });
    $('imp-bsel')?.addEventListener('change', e => { S.dec.board.id = +e.target.value; S.dec.statuses = {}; S.plan = null; step3(); });
    M.querySelectorAll('[data-st]').forEach(s => s.addEventListener('change', () => { S.dec.statuses[s.dataset.st] = s.value; dirty(); }));
    M.querySelectorAll('[data-st-done]').forEach(c => c.addEventListener('change', () => { S.dec.statuses[c.dataset.stDone] = { done: c.checked }; dirty(); }));
    M.querySelectorAll('[data-person]').forEach(s => s.addEventListener('change', () => { S.dec.people[s.dataset.person] = s.value; dirty(); }));
    M.querySelectorAll('[data-client]').forEach(s => s.addEventListener('change', () => { S.dec.clients[s.dataset.client] = s.value; S.plan = null; step3(); }));
    M.querySelectorAll('[data-map]').forEach(s => s.addEventListener('change', () => {
      S.map[s.dataset.map] = s.value; dirty();
      clearTimeout(reTimer); reTimer = setTimeout(async () => {   // con otras columnas cambian los estados, las personas y los clientes
        try { const r = await api('analyze', { id: S.batch.id, map: S.map }); S.batch = r; S.dec.statuses = {}; step3(); } catch (e) { toast(e.message, true); }
      }, 250);
    }));
    $('imp-back').addEventListener('click', step2);
    $('imp-test').addEventListener('click', async ev => {
      const b = ev.currentTarget; b.disabled = true;
      try { const r = await api('plan', payload()); S.plan = r.plan; $('imp-plan').innerHTML = planHtml(r.plan); $('imp-go').disabled = false; }
      catch (e) { toast(e.message, true); }
      b.disabled = false;
    });
    $('imp-go').addEventListener('click', async ev => {
      ev.currentTarget.disabled = true;
      try { const r = await api('start', payload()); S.progress = r.progress; step4(); }
      catch (e) { toast(e.message, true); ev.currentTarget.disabled = false; }
    });
    void a;
  }

  // ── Paso 4: importar en tandas ───────────────────────
  async function step4() {
    setStep(4);
    M.innerHTML = `<div class="imp-card imp-run"><h2><i class="fa-solid fa-file-import"></i> Importando…</h2>
      <p class="imp-mut">Se cargan de a 200 tareas. Podés dejar esta pestaña abierta; si se corta, volvé a entrar y seguí desde el historial.</p>
      <div class="imp-bar"><i id="imp-bar" style="width:0%"></i></div><p class="imp-count" id="imp-count">Preparando el tablero…</p></div>`;
    await runSteps();
  }
  async function runSteps() {
    let p = S.progress, fails = 0;
    while (p && !p.finished) {
      try { p = (await api('step', { id: p.id })).progress; fails = 0; }
      catch (e) { if (++fails >= 3) { toast(e.message, true); break; } await new Promise(r => setTimeout(r, 1500)); continue; }
      S.progress = p;
      const pct = p.total ? Math.round(p.done * 100 / p.total) : 100;
      const bar = $('imp-bar'); if (bar) bar.style.width = pct + '%';
      const cnt = $('imp-count'); if (cnt) cnt.textContent = `${num(p.done)} de ${num(p.total)} tareas (${pct} %)`;
    }
    if (p && p.finished) step5(p.id);
  }

  // ── Paso 5: resumen ──────────────────────────────────
  const CREATED = { boards: 'tableros', tasks: 'tareas', subtasks: 'subtareas', checks: 'pasos', comments: 'comentarios', labels: 'etiquetas', clients: 'clientes', users: 'usuarios inactivos', projects: 'proyectos', milestones: 'hitos' };
  async function step5(id) {
    setStep(5);
    let r; try { r = await api('status', { id }); } catch (e) { toast(e.message, true); return; }
    const p = r.progress, st = p.stats || {}, cr = st.created || {};
    const err = p.status === 'error';
    M.innerHTML = `<div class="imp-card imp-done${err ? ' bad' : ''}"><div class="imp-done-h"><span><i class="fa-solid ${p.status === 'undone' ? 'fa-rotate-left' : (err ? 'fa-triangle-exclamation' : 'fa-circle-check')}"></i></span>
        <div><h2>${p.status === 'undone' ? 'Importación deshecha' : (err ? 'La importación se cortó' : 'Listo: ya está todo en Cronos')}</h2><p class="imp-mut">${esc(r.source_name)} · ${esc(r.file_name)}</p>${err ? `<p class="imp-bad">${esc(p.error)}</p>` : ''}</div></div>
      <div class="imp-kpis">${Object.entries(CREATED).filter(([k]) => cr[k]).map(([k, l]) => `<div class="imp-kpi"><b>${num(cr[k])}</b><small>${l}</small></div>`).join('') || '<p class="imp-mut">No se creó nada nuevo.</p>'}</div>
      ${st.skipped_n ? `<details class="imp-det" open><summary>${num(st.skipped_n)} salteadas</summary><ul>${(st.skipped || []).map(s => `<li><b>${esc(s.what)}</b> — ${esc(s.why)}</li>`).join('')}${st.skipped_n > (st.skipped || []).length ? `<li>…y ${num(st.skipped_n - st.skipped.length)} más</li>` : ''}</ul></details>` : ''}
      ${(st.warnings || []).length ? `<details class="imp-det"><summary>${num(st.warnings.length)} avisos</summary><ul>${st.warnings.map(w => `<li>${esc(w)}</li>`).join('')}</ul></details>` : ''}
      <div class="imp-acts">${r.board && p.status !== 'undone' ? `<a class="imp-btn" href="${esc(r.board.url)}"><i class="fa-solid fa-table-columns"></i> Ver el tablero ${esc(r.board.name)}</a>` : ''}
        ${p.status === 'running' ? `<button type="button" class="imp-btn" id="imp-resume"><i class="fa-solid fa-play"></i> Seguir importando</button>` : ''}
        ${['done', 'error', 'running'].includes(p.status) ? `<button type="button" class="imp-btn ghost danger" id="imp-undo"><i class="fa-solid fa-rotate-left"></i> Deshacer esta importación</button>` : ''}
        <button type="button" class="imp-btn ghost" id="imp-again"><i class="fa-solid fa-plus"></i> Importar otro archivo</button></div></div>`;
    $('imp-again').addEventListener('click', () => { S.batch = null; S.dec = null; S.plan = null; step1(); });
    $('imp-undo')?.addEventListener('click', () => undo(p.id));
    $('imp-resume')?.addEventListener('click', () => { S.progress = p; step4(); });
    loadHistory();
  }
  async function undo(id) {
    if (!confirm('¿Deshacer la importación #' + id + '? Se borra solo lo que creó esa importación (tareas, tablero, etiquetas, clientes y usuarios nuevos). Lo que ya existía no se toca.')) return;
    try { const r = await api('undo', { id }); S.history = r.history; toast(`Listo: se borraron ${num(r.tasks)} tareas.` + (r.kept.length ? ' Quedó ' + r.kept.join(', ') + '.' : '')); if (S.step === 5) step5(id); else drawHistory(); }
    catch (e) { toast(e.message, true); }
  }

  // ── Historial ────────────────────────────────────────
  const ST = { running: ['En curso', '#3b82f6'], done: ['Importada', '#22c55e'], error: ['Con error', '#ef4444'], undone: ['Deshecha', '#8b8b94'] };
  async function loadHistory() { try { S.history = (await api('history')).history; drawHistory(); } catch (e) { /* no es grave */ } }
  function drawHistory() {
    const h = $('imp-hist');
    if (!S.history.length || S.step !== 1 && S.step !== 5) { h.hidden = true; return; }
    h.hidden = false;
    h.innerHTML = `<h3>Importaciones anteriores</h3><div class="imp-tw"><table class="imp-t"><thead><tr><th>#</th><th>Origen</th><th>Archivo</th><th>Tablero</th><th class="n">Tareas</th><th>Estado</th><th>Cuándo</th><th></th></tr></thead><tbody>
      ${S.history.map(x => { const s = ST[x.status] || [x.status, '#8b8b94']; const n = (x.created.tasks || 0) + (x.created.subtasks || 0);
        return `<tr><td>${x.id}</td><td>${esc(x.source_name)}</td><td>${esc(x.file_name)}</td><td>${x.board_id && x.status !== 'undone' ? `<a href="/toolz/tareas.php?b=${x.board_id}">${esc(x.board_name || 'Tablero')}</a>` : '—'}</td>
          <td class="n">${num(n)}</td><td><span class="imp-st" style="--c:${s[1]}">${s[0]}</span></td><td>${esc((x.at || '').slice(0, 16))} · ${esc(x.by || '')}</td>
          <td>${x.status === 'running' ? `<button type="button" class="imp-btn sm" data-h-open="${x.id}">Seguir</button>` : ''}${['done', 'error', 'running'].includes(x.status) ? ` <button type="button" class="imp-btn ghost sm danger" data-h-undo="${x.id}">Deshacer</button>` : ''}</td></tr>`; }).join('')}
      </tbody></table></div>`;
    h.querySelectorAll('[data-h-undo]').forEach(b => b.addEventListener('click', () => undo(+b.dataset.hUndo)));
    h.querySelectorAll('[data-h-open]').forEach(b => b.addEventListener('click', () => step5(+b.dataset.hOpen)));
  }

  (async () => {
    try { const r = await api('sources'); S.sources = r.sources; S.maxMb = r.max_mb; S.history = r.history || []; step1(); }
    catch (e) { M.innerHTML = `<div class="imp-card"><p class="imp-bad">${esc(e.message)}</p></div>`; }
  })();
})();
