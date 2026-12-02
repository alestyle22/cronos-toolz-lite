/* assets/g7-fields.js — Campos legibles en cualquier tema y fechas siempre con calendario. Lo carga topbar.php en todas las páginas.
 *
 * 1. Fechas: todo <input type="date|datetime-local|month|week|time"> abre su calendario con un clic en cualquier parte del campo
 *    (no solo en el iconito) y muestra el icono de calendario visible.
 * 2. Legibilidad: los campos (input, select, textarea) toman el modo claro u oscuro del fondo que tienen detrás. Así el texto,
 *    el icono del calendario y la lista desplegable del navegador no quedan negros sobre negro (o blancos sobre blanco) en los
 *    temas donde la página pinta el campo con su propio color. Si el texto del campo queda ilegible contra su fondo, se corrige.
 * Revisa de nuevo cuando la página agrega formularios (ventanas, listas que se dibujan con JS).
 */
(function () {
  'use strict';
  if (window.G7Fields) return;
  var DATE_TYPES = { date: 1, 'datetime-local': 1, month: 1, week: 1, time: 1 };
  var SKIP_TYPES = { hidden: 1, checkbox: 1, radio: 1, range: 1, color: 1, file: 1, button: 1, submit: 1, reset: 1, image: 1 };

  function rgba(c) {
    var m = c && c.match(/rgba?\(([^)]+)\)/); if (!m) return null;
    var a = m[1].split(/[\s,\/]+/).filter(Boolean).map(Number);
    return [a[0], a[1], a[2], a.length > 3 ? a[3] : 1];
  }
  function over(t, b) { var a = t[3]; return [t[0] * a + b[0] * (1 - a), t[1] * a + b[1] * (1 - a), t[2] * a + b[2] * (1 - a), 1]; }
  function lum(c) { function f(x) { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); } return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); }
  function ratio(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }

  /** Fondo real detrás de un elemento, componiendo capas semitransparentes. null si hay imagen o degradado (no se puede saber). */
  function bgOf(el) {
    var layers = [];
    for (var e = el; e && e.nodeType === 1; e = e.parentElement) {
      var s = getComputedStyle(e);
      if (s.backgroundImage && s.backgroundImage !== 'none' && e !== el) return null;
      var c = rgba(s.backgroundColor);
      if (c && c[3] > 0) { layers.push(c); if (c[3] >= 0.98) break; }
    }
    var b = [255, 255, 255, 1];
    if (!layers.length || layers[layers.length - 1][3] < 0.98) {
      var bb = rgba(getComputedStyle(document.body).backgroundColor), hb = rgba(getComputedStyle(document.documentElement).backgroundColor);
      if (bb && bb[3] > 0.5) b = bb; else if (hb && hb[3] > 0.5) b = hb;
    }
    for (var i = layers.length - 1; i >= 0; i--) b = over(layers[i], b);
    return b;
  }

  function fix(el) {
    if (el.dataset.g7f === '1' || el.closest('[data-g7f-off]')) return;
    var t = (el.type || '').toLowerCase();
    if (el.tagName === 'INPUT' && SKIP_TYPES[t]) return;
    if (!el.getClientRects().length) return;            // oculto: se revisa cuando aparezca
    el.dataset.g7f = '1';
    var bg = bgOf(el);
    if (bg) {
      var dark = lum(bg) < 0.4;
      el.style.colorScheme = dark ? 'dark' : 'light';
      var c = rgba(getComputedStyle(el).color);
      if (c) { if (c[3] < 1) c = over(c, bg); if (ratio(c, bg) < 3) el.style.color = dark ? '#f4f4f5' : '#18181b'; }
    }
    if (el.tagName === 'INPUT' && DATE_TYPES[t]) el.classList.add('g7-datefield');
  }

  // ── Guardia de contraste para textos ──
  // Si un texto casi no se lee contra su fondo real (contraste < 2.5), se conserva el tono y se aclara u oscurece hasta 4.5.
  // No toca contenido que arma la persona (editores, vistas previas, colores puestos a mano en el HTML) ni textos con degradé.
  var SKIP_ZONE = '[contenteditable],[data-g7c-off],iframe,svg,canvas,video,.ql-editor,.ProseMirror,.CodeMirror,.monaco-editor,'
    + '[class*="preview"],[class*="canvas"],[class*="Canvas"],[id*="preview"],[id*="canvas"],.pb-stage,.mm-stage,.lg-stage';
  function hsl(c) {
    var r = c[0] / 255, g = c[1] / 255, b = c[2] / 255, mx = Math.max(r, g, b), mn = Math.min(r, g, b), h = 0, s = 0, l = (mx + mn) / 2;
    if (mx !== mn) { var d = mx - mn; s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
      h = mx === r ? (g - b) / d + (g < b ? 6 : 0) : mx === g ? (b - r) / d + 2 : (r - g) / d + 4; h /= 6; }
    return [h, s, l];
  }
  function rgbOf(h, s, l) {
    function f(p, q, t) { if (t < 0) t += 1; if (t > 1) t -= 1; return t < 1 / 6 ? p + (q - p) * 6 * t : t < 1 / 2 ? q : t < 2 / 3 ? p + (q - p) * (2 / 3 - t) * 6 : p; }
    if (!s) return [l * 255, l * 255, l * 255, 1];
    var q = l < 0.5 ? l * (1 + s) : l + s - l * s, p = 2 * l - q;
    return [f(p, q, h + 1 / 3) * 255, f(p, q, h) * 255, f(p, q, h - 1 / 3) * 255, 1];
  }
  /** Mismo tono, más claro u oscuro hasta leerse (4.5) contra el fondo. */
  function readable(c, bg) {
    var x = hsl(c), chroma = (Math.max(c[0], c[1], c[2]) - Math.min(c[0], c[1], c[2])) / 255;
    if (chroma < 0.12) x[1] = 0;                          // casi gris: que siga gris, no que se vuelva de color
    function walk(up) {                                   // aclarar (up) u oscurecer de a poco hasta leerse
      var l = x[2], n = c;
      for (var i = 0; i < 40; i++) {
        l = up ? Math.min(0.97, l + 0.03) : Math.max(0.06, l - 0.03);
        n = rgbOf(x[0], Math.min(x[1], 0.9), l);
        if (ratio(n, bg) >= 4.5 || (up ? l >= 0.97 : l <= 0.06)) break;
      }
      return { n: n, r: ratio(n, bg), steps: i };
    }
    var a = walk(lum(bg) < 0.4), b = walk(lum(bg) >= 0.4);
    if (a.r >= 4.5 && (b.r < 4.5 || a.steps <= b.steps)) return a.n;
    if (b.r >= 4.5) return b.n;
    return a.r >= b.r ? a.n : b.n;
  }
  function guard(el) {
    if (el.dataset.g7c === '1') return;
    el.dataset.g7c = '1';
    if (el.closest(SKIP_ZONE)) return;
    if (el.checkVisibility && !el.checkVisibility({ opacityProperty: true, visibilityProperty: true })) { delete el.dataset.g7c; return; }
    var s = getComputedStyle(el);
    if ((s.backgroundClip || '').indexOf('text') >= 0 || (s.webkitBackgroundClip || '').indexOf('text') >= 0) return;
    var fill = rgba(s.webkitTextFillColor); if (fill && fill[3] === 0) return;
    var bg = bgOf(el); if (!bg) return;
    var c = rgba(s.color); if (!c || c[3] === 0) return;
    var cc = c[3] < 1 ? over(c, bg) : c;
    if (ratio(cc, bg) >= 2.5) return;
    var n = readable(cc, bg);
    el.style.setProperty('color', 'rgb(' + n.slice(0, 3).map(Math.round).join(',') + ')', 'important');   // gana aunque la hoja use !important
    el.dataset.g7cSet = '1';
  }
  function guardScan() {
    if (!document.body) return;
    var tw = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT), n, seen = 0, t0 = Date.now();
    while ((n = tw.nextNode())) {
      var el = n.parentElement;
      if (!el || el.dataset.g7c === '1' || /^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE|OPTION)$/.test(el.tagName)) continue;
      if (n.nodeValue.trim().length < 1) continue;
      if (!el.getClientRects().length) continue;                              // oculto: se revisa cuando aparezca
      try { guard(el); } catch (e) {}
      if (++seen % 300 === 0 && Date.now() - t0 > 40) { queue(); return; }     // en tandas, sin trabar la pantalla
    }
  }

  var queued = false;
  function scan() {
    queued = false;
    var els = document.querySelectorAll('input:not([data-g7f]),select:not([data-g7f]),textarea:not([data-g7f])');
    for (var i = 0; i < els.length; i++) { try { fix(els[i]); } catch (e) {} }
    guardScan();
  }
  function queue() { if (!queued) { queued = true; setTimeout(scan, 120); } }
  /** Un elemento cambió de estado (pestaña activa, fila marcada…): volver a medir él y lo de adentro. */
  function recheck(root) {
    var els = [root].concat([].slice.call(root.querySelectorAll ? root.querySelectorAll('[data-g7c]') : []));
    for (var i = 0; i < els.length; i++) { var e = els[i]; if (!e.dataset) continue;
      if (e.dataset.g7cSet) { e.style.removeProperty('color'); delete e.dataset.g7cSet; }
      delete e.dataset.g7c; }
  }

  /** Un clic en cualquier parte del campo de fecha abre el calendario. */
  function openPicker(ev) {
    var el = ev.target;
    if (!el || el.tagName !== 'INPUT' || !DATE_TYPES[(el.type || '').toLowerCase()] || el.disabled || el.readOnly) return;
    if (ev.type === 'keydown' && ev.key !== 'Enter' && ev.key !== ' ') return;
    if (typeof el.showPicker === 'function') { try { el.showPicker(); if (ev.type === 'keydown') ev.preventDefault(); } catch (e) {} }
  }

  function start() {
    scan();
    document.addEventListener('click', openPicker, true);
    document.addEventListener('keydown', openPicker, true);
    // Fondos que aparecen con animación: medir de nuevo cuando terminan, y dos pasadas más después de cargar
    var settle = function (e) { var pn = e.propertyName || ''; if (e.type === 'animationend' || /background|opacity|filter/.test(pn)) { if (e.target && e.target.nodeType === 1) recheck(e.target); queue(); } };
    document.addEventListener('transitionend', settle, true);
    document.addEventListener('animationend', settle, true);
    var full = function () { if (document.body) { recheck(document.body); queue(); } };
    setTimeout(full, 900); setTimeout(full, 2600); window.addEventListener('load', function () { setTimeout(full, 300); });
    // Formularios nuevos, ventanas que se abren y cambios de tema
    new MutationObserver(function (muts) {
      for (var i = 0; i < muts.length; i++) {
        var m = muts[i];
        if (m.type === 'attributes' && m.target === document.documentElement) { reset(); return; }
        if (m.type === 'attributes' && m.attributeName === 'class' && m.target.nodeType === 1) recheck(m.target);
      }
      queue();
    }).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'open'] });
  }
  /** El tema cambió: volver a mirar todos los campos. */
  function reset() {
    var els = document.querySelectorAll('[data-g7f]');
    for (var i = 0; i < els.length; i++) { delete els[i].dataset.g7f; els[i].style.colorScheme = ''; }
    recheck(document.body);
    queue();
  }

  // ── Calendario para fechas que se escriben como texto ──
  // <input type="text" data-g7-date="formato"> suma un botón de calendario al lado. Se eligen las fechas y el campo se completa
  // con el formato; después se puede seguir editando a mano. Formatos:
  //   dmy "31/12/2026" · iso "2026-12-31" · range-dmy "01/01/2026 – 31/12/2026" · range-short "12/10 al 21/10/2026"
  //   range-text "del 12 al 21 de octubre" · placa "MARTES, 31 DE MARZO · 20:15 HS" (con hora)
  var MES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  var DIA = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
  function p2(n) { return String(n).padStart(2, '0'); }
  function ymd(s) { var a = (s || '').split('-').map(Number); return a.length === 3 && a[0] ? { y: a[0], m: a[1], d: a[2] } : null; }
  function fmtDate(mode, a, b, hm) {
    if (!a) return '';
    var dmy = function (x) { return p2(x.d) + '/' + p2(x.m) + '/' + x.y; };
    switch (mode) {
      case 'iso': return a.y + '-' + p2(a.m) + '-' + p2(a.d);
      case 'range-dmy': return b ? dmy(a) + ' – ' + dmy(b) : dmy(a);
      case 'range-short': return b ? p2(a.d) + '/' + p2(a.m) + (a.y !== b.y ? '/' + a.y : '') + ' al ' + dmy(b) : dmy(a);
      case 'range-text':
        if (!b) return 'el ' + a.d + ' de ' + MES[a.m - 1];
        return a.m === b.m && a.y === b.y ? 'del ' + a.d + ' al ' + b.d + ' de ' + MES[b.m - 1] : 'del ' + a.d + ' de ' + MES[a.m - 1] + ' al ' + b.d + ' de ' + MES[b.m - 1];
      case 'placa': {
        var wd = DIA[new Date(a.y, a.m - 1, a.d).getDay()];
        return (wd + ', ' + a.d + ' de ' + MES[a.m - 1]).toUpperCase() + (hm ? ' · ' + hm + ' HS' : '');
      }
      default: return dmy(a);
    }
  }
  var pop = null;
  function closePop() { if (pop) { pop.remove(); pop = null; document.removeEventListener('mousedown', outside, true); } }
  function outside(e) { if (pop && !pop.contains(e.target) && !e.target.closest('.g7-dbtn')) closePop(); }
  function openPop(inp, btn) {
    closePop();
    var mode = inp.getAttribute('data-g7-date') || 'dmy', range = mode.indexOf('range') === 0, withTime = mode === 'placa';
    var today = new Date(), iso = today.getFullYear() + '-' + p2(today.getMonth() + 1) + '-' + p2(today.getDate());
    pop = document.createElement('div');
    pop.className = 'g7-dpop';
    pop.innerHTML = '<label><span>' + (range ? 'Desde' : 'Fecha') + '</span><input type="date" class="g7-da" value="' + iso + '"></label>'
      + (range ? '<label><span>Hasta</span><input type="date" class="g7-db" value="' + iso + '"></label>' : '')
      + (withTime ? '<label><span>Hora</span><input type="time" class="g7-dt" value="20:00"></label>' : '')
      + '<div class="g7-dact"><button type="button" class="g7-dno">Cancelar</button><button type="button" class="g7-dok">Usar</button></div>';
    document.body.appendChild(pop);
    var r = btn.getBoundingClientRect(), w = pop.offsetWidth, h = pop.offsetHeight;
    var left = Math.min(window.innerWidth - w - 8, Math.max(8, r.right - w)), top = r.bottom + 6;
    if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
    pop.style.left = left + 'px'; pop.style.top = top + 'px';
    var da = pop.querySelector('.g7-da'), db = pop.querySelector('.g7-db');
    if (db) da.addEventListener('change', function () { if (!db.value || db.value < da.value) db.value = da.value; db.min = da.value; });
    pop.querySelector('.g7-dno').onclick = closePop;
    pop.querySelector('.g7-dok').onclick = function () {
      var t = pop.querySelector('.g7-dt');
      inp.value = fmtDate(mode, ymd(da.value), db ? ymd(db.value) : null, t ? t.value : '');
      inp.dispatchEvent(new Event('input', { bubbles: true })); inp.dispatchEvent(new Event('change', { bubbles: true }));
      closePop(); inp.focus();
    };
    setTimeout(function () { document.addEventListener('mousedown', outside, true); try { da.showPicker(); } catch (e) {} }, 0);
    queue();
  }
  function dateButtons() {
    var els = document.querySelectorAll('input[data-g7-date]:not([data-g7d])');
    for (var i = 0; i < els.length; i++) {
      var inp = els[i]; inp.setAttribute('data-g7d', '1');
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'g7-dbtn'; b.title = 'Elegir en el calendario'; b.setAttribute('aria-label', 'Elegir fecha en el calendario');
      b.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M7 2a1 1 0 0 1 1 1v1h8V3a1 1 0 1 1 2 0v1h1a3 3 0 0 1 3 3v12a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h1V3a1 1 0 0 1 1-1Zm13 8H4v9a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-9ZM8 13a1 1 0 1 1 0 2 1 1 0 0 1 0-2Zm4 0a1 1 0 1 1 0 2 1 1 0 0 1 0-2Zm4 0a1 1 0 1 1 0 2 1 1 0 0 1 0-2Z"/></svg>';
      var wrap = document.createElement('span'); wrap.className = 'g7-dwrap';
      inp.parentNode.insertBefore(wrap, inp); wrap.appendChild(inp); wrap.appendChild(b);
      (function (inp, b) { b.addEventListener('click', function () { if (pop) closePop(); else openPop(inp, b); }); })(inp, b);
    }
  }
  var _scan = scan;
  scan = function () { _scan(); dateButtons(); };

  window.G7Fields = { scan: queue, reset: reset, formatDate: fmtDate };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
