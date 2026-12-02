/* social/anuncios.js — Social Studio › Anuncios (anuncios.php): cuentas de Meta Ads y Google Ads, a quién pertenecen y la
   publicidad de los últimos 30 días. Habla con api.php (ads_list, ads_discover, ads_update, ads_sync, ads_kpis). Doc: toolz/INFORMES.md */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const NET = { meta: ['Meta Ads', 'fa-brands fa-meta', '#0866ff'], google: ['Google Ads', 'fa-brands fa-google', '#4285f4'] };
  const S = { d: null, scope: '', kpis: null, busy: false };

  async function api(action, data = {}) {
    const r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-SS': '1' }, body: JSON.stringify({ action, ...data }) });
    let j = {}; try { j = await r.json(); } catch (e) { /* respuesta vacía */ }
    if (!r.ok || j.error) throw new Error(j.error || 'No se pudo completar.');
    return j;
  }
  let tt;
  function toast(msg, bad) { const t = $('#ad-toast'); t.textContent = msg; t.className = 'ad-toast on' + (bad ? ' bad' : ''); clearTimeout(tt); tt = setTimeout(() => t.className = 'ad-toast', 3800); }
  async function run(btn, fn) {
    if (S.busy) return; S.busy = true; if (btn) btn.disabled = true;
    try { await fn(); } catch (e) { toast(e.message, true); } finally { S.busy = false; if (btn) btn.disabled = false; }
  }
  const nf = (v, d = 0) => v === null || v === undefined ? '—' : Number(v).toLocaleString('es-AR', { minimumFractionDigits: d, maximumFractionDigits: d });
  const money = (c, v) => v === null || v === undefined ? '—' : c + ' ' + nf(v, 2);
  const when = s => s ? new Date(s.replace(' ', 'T')).toLocaleString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : 'nunca';
  // inv: en los costos, subir es malo (mismo número, color al revés)
  const delta = (d, inv) => d === null || d === undefined ? '' : `<span class="ad-d ${(inv ? -d : d) > 0 ? 'up' : (inv ? -d : d) < 0 ? 'down' : ''}">${d > 0 ? '+' : ''}${String(d).replace('.', ',')}%</span>`;

  function acts() {
    const d = S.d, a = $('#ad-acts');
    if (!d.can_edit) { a.innerHTML = ''; return; }
    const any = d.ready.meta || d.ready.google;
    a.innerHTML = `<button type="button" class="ss-btn ss-btn-ghost" data-a="discover" ${any ? '' : 'disabled'}><i class="fa-solid fa-magnifying-glass"></i><span>Buscar cuentas</span></button>
      <button type="button" class="ss-btn" data-a="syncall" ${any && d.items.some(x => x.active) ? '' : 'disabled'}><i class="fa-solid fa-rotate"></i><span>Actualizar ahora</span></button>`;
  }
  function status() {
    const d = S.d;
    return `<div class="ad-nets">${Object.entries(NET).map(([k, n]) => `<div class="ad-net" style="--c:${n[2]}"><i class="${n[1]}"></i><div><b>${n[0]}</b>
      <small>${d.ready[k] ? 'Conectado' : 'Sin conectar'}${!d.ready[k] && d.admin ? ` · <a href="/toolz/admin.php#integraciones">configurar en Admin › Integraciones</a>` : ''}</small></div>
      <span class="ss-pill" style="--c:${d.ready[k] ? '#22c55e' : '#94a3b8'}">${d.ready[k] ? 'Listo' : 'Apagado'}</span></div>`).join('')}</div>`;
  }
  function kpis() {
    const d = S.d;
    const opts = [['', 'Elegí un cliente o una marca…'], ...d.clients.map(c => ['client:' + c.id, c.name]), ...d.brands.map(b => ['brand:' + b.id, 'Marca · ' + b.name])];
    let body = '';
    if (S.scope && S.kpis) {
      const k = S.kpis;
      if (!k.accounts.length) body = '<p class="ss-empty sm">No hay cuentas activas atadas a esta selección.</p>';
      else body = Object.entries(k.currencies).map(([c, t]) => `<div class="ad-kpis">
        ${[['Inversión', money(c, t.spend), t.delta.spend], ['Impresiones', nf(t.impressions), t.delta.impressions], ['Clics', nf(t.clicks), t.delta.clicks], ['CTR', t.ctr === null ? '—' : nf(t.ctr, 2) + '%', t.delta.ctr],
           ['Resultados', t.results > 0 ? nf(t.results) : '—', t.delta.results], ['Costo por resultado', money(c, t.cpr), t.delta.cpr, true]]
          .map(([l, v, dd, inv]) => `<div class="ad-kpi"><small>${l}</small><b>${esc(v)}</b>${delta(dd, inv)}</div>`).join('')}</div>`).join('')
        + `<p class="ad-note">Últimos 30 días, comparado con los 30 anteriores.${k.last_sync ? ' Datos actualizados el ' + esc(when(k.last_sync)) : ''}</p>`;
    }
    return `<section class="ad-box"><div class="ad-box-h"><h2>Publicidad de los últimos 30 días</h2>
      <select class="ss-in" id="ad-scope" aria-label="Cliente o marca">${opts.map(([v, l]) => `<option value="${esc(v)}"${v === S.scope ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></div>${body}</section>`;
  }
  function table() {
    const d = S.d;
    if (!d.items.length) return `<div class="ss-empty"><div class="art"><i class="fa-solid fa-bullhorn"></i></div><h3>Todavía no hay cuentas de anuncios</h3>
      <p>${d.ready.meta || d.ready.google ? 'Tocá "Buscar cuentas" para traer las cuentas publicitarias que ve la conexión.' : 'Primero un administrador conecta Meta Ads o Google Ads en Admin › Integraciones.'}</p></div>`;
    const cl = c => `<option value="0">Sin cliente</option>${d.clients.map(x => `<option value="${x.id}"${x.id == c ? ' selected' : ''}>${esc(x.name)}</option>`).join('')}`;
    const br = b => `<option value="0">Sin marca</option>${d.brands.map(x => `<option value="${x.id}"${x.id == b ? ' selected' : ''}>${esc(x.name)}</option>`).join('')}`;
    const ed = d.can_edit ? '' : 'disabled';
    return `<section class="ad-box"><div class="ad-box-h"><h2>Cuentas</h2><small>Solo las activas se sincronizan y salen en los informes.</small></div>
      <div class="ad-list">${d.items.map(a => { const n = NET[a.network] || [a.network, 'fa-solid fa-bullhorn', '#888']; return `<article class="ad-row${a.active ? '' : ' off'}" data-id="${a.id}">
        <div class="ad-ic" style="--c:${n[2]}"><i class="${n[1]}"></i></div>
        <div class="ad-nm"><b>${esc(a.name)}</b><small>${esc(n[0])} · ${esc(a.ext_id)} · ${esc(a.currency)}</small>
          <small class="${a.last_error ? 'err' : ''}">${a.last_error ? '<i class="fa-solid fa-triangle-exclamation"></i> ' + esc(a.last_error) : 'Sincronizada: ' + esc(when(a.last_sync))}</small></div>
        <label class="ss-f"><span>Cliente</span><select class="ss-in" data-f="client_id" ${ed}>${cl(a.client_id)}</select></label>
        <label class="ss-f"><span>Marca</span><select class="ss-in" data-f="brand_id" ${ed}>${br(a.brand_id)}</select></label>
        <label class="ad-sw"><input type="checkbox" data-f="active" ${a.active ? 'checked' : ''} ${ed}><span>Activa</span></label>
        ${d.can_edit && a.active ? `<button type="button" class="ss-btn ss-btn-ghost ss-btn-sm" data-a="sync" title="Traer los datos de esta cuenta"><i class="fa-solid fa-rotate"></i></button>` : '<span></span>'}
      </article>`; }).join('')}</div></section>`;
  }
  function render() {
    acts();
    $('#ad-main').innerHTML = status() + kpis() + table();
  }
  async function loadKpis() {
    if (!S.scope) { S.kpis = null; render(); return; }
    const [scope, id] = S.scope.split(':');
    S.kpis = await api('ads_kpis', { scope, scope_id: +id }); render();
  }
  async function load() { S.d = await api('ads_list'); render(); if (S.scope) await loadKpis(); }

  document.addEventListener('click', e => {
    const b = e.target.closest('[data-a]'); if (!b) return;
    const a = b.dataset.a, row = b.closest('[data-id]');
    if (a === 'discover') run(b, async () => { const r = await api('ads_discover'); S.d.items = r.items; render();
      const errs = Object.values(r.errors || {}); toast(errs.length ? errs.join(' · ') : r.new ? `${r.new} cuenta${r.new > 1 ? 's' : ''} nueva${r.new > 1 ? 's' : ''}. Activá las de cada cliente.` : 'No hay cuentas nuevas.', errs.length > 0); });
    if (a === 'syncall') run(b, async () => { const r = await api('ads_sync'); S.d.items = r.items; await loadKpis(); render(); toast(`${r.ok} cuenta${r.ok === 1 ? '' : 's'} actualizada${r.ok === 1 ? '' : 's'}${r.errors ? `, ${r.errors} con error` : ''}.`, r.errors > 0); });
    if (a === 'sync' && row) run(b, async () => { const r = await api('ads_sync', { id: +row.dataset.id }); S.d.items = r.items; render(); if (S.scope) await loadKpis(); toast(`Listo: ${r.days} día${r.days === 1 ? '' : 's'} con datos.`); });
  });
  document.addEventListener('change', e => {
    if (e.target.id === 'ad-scope') { S.scope = e.target.value; run(null, loadKpis); return; }
    const f = e.target.closest('[data-f]'), row = e.target.closest('[data-id]'); if (!f || !row) return;
    const v = f.type === 'checkbox' ? f.checked : +f.value;
    run(null, async () => {
      const r = await api('ads_update', { id: +row.dataset.id, [f.dataset.f]: v }); S.d.items = r.items; render();
      toast(f.dataset.f === 'active' ? (v ? 'Cuenta activada: ya trae sus datos.' : 'Cuenta apagada.') : 'Guardado.');
      if (S.scope) await loadKpis();
    }).catch(() => {});
  });
  load().catch(e => { $('#ad-main').innerHTML = `<p class="ss-empty">${esc(e.message)}</p>`; });
})();
