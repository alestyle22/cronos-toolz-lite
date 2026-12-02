/* assets/g7-mood-nudge.js — "¿Cómo estás hoy?" en cualquier página (2026-12-02). Doc: toolz/ANIMO.md
 * topbar.php la carga solo si hace falta preguntar (no respondió en 24 h, no dijo "Ahora no" hoy y el admin no la apagó en
 * Admin › Comunidad). Tarjeta chica abajo a la izquierda: un clic en una carita responde (mood_api.php set), festeja con la
 * racha, la XP y lo que falta para el próximo logro, y ofrece agregar motivos. "Ahora no" la esconde hasta mañana. */
(function () {
  'use strict';
  var box = document.getElementById('g7-mood-nudge'); if (!box) return;
  var S; try { S = JSON.parse(box.dataset.state || '{}'); } catch (e) { return; }
  var L = S.levels || {}, R = S.reasons || {};
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var moving = function () { return document.documentElement.classList.contains('g7-move') && !matchMedia('(prefers-reduced-motion: reduce)').matches; };
  var fx = function () { return (window.G7Juice && window.G7Juice._fx) || null; };
  var picked = [], timer = 0, busy = false;

  function api(body) {
    return fetch('/toolz/mood_api.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function close(anim) {
    clearTimeout(timer);
    if (anim && moving()) { box.classList.add('out'); setTimeout(function () { box.hidden = true; }, 260); } else box.hidden = true;
  }
  var days = function (n) { return n === 1 ? '1 día' : n + ' días'; };

  function ask() {
    var sub = S.streak > 0 ? '<span class="mn-streak"><i class="fa-solid fa-fire"></i> ' + days(S.streak) + ' seguidos: no la cortes</span>' : '<span>Un clic y listo. Es anónimo.</span>';
    box.innerHTML = '<div class="mn-h"><b id="mn-t">¿Cómo llegás hoy' + (S.name ? ', ' + esc(S.name) : '') + '?</b>'
      + '<button type="button" class="mn-x" data-later title="Ahora no" aria-label="Ahora no, preguntame mañana"><i class="fa-solid fa-xmark"></i></button></div>'
      + '<div class="mn-sub">' + sub + '</div>'
      + '<div class="mn-faces" role="radiogroup" aria-labelledby="mn-t">' + Object.keys(L).map(function (k) {
          return '<button type="button" role="radio" aria-checked="false" class="mn-f" data-mood="' + k + '" style="--m:' + esc(L[k].color) + '" title="' + esc(L[k].label) + '" aria-label="' + esc(L[k].label) + '"><i class="fa-solid ' + esc(L[k].icon) + '"></i><span>' + esc(L[k].label) + '</span></button>';
        }).join('') + '</div>'
      + (S.today_n ? '<div class="mn-team"><i class="fa-solid fa-users"></i> Hoy ya respondieron ' + S.today_n + ' del equipo</div>' : '')
      + '<button type="button" class="mn-later" data-later>Ahora no</button>';
  }

  function thanks(d, mood) {
    var w = d.reward || {}, l = L[mood] || {}, lines = [];
    if (w.xp) lines.push('<span class="mn-xp">+' + w.xp + ' XP</span>' + (w.bonus ? ' <span class="mn-bonus">¡Bono por ' + days(w.bonus) + ' seguidos!</span>' : ''));
    if (w.streak > 1) lines.push('<span class="mn-streak"><i class="fa-solid fa-fire"></i> ' + days(w.streak) + ' seguidos. Mañana vas por ' + (w.streak + 1) + '.</span>');
    else lines.push('<span>Volvé mañana para empezar tu racha.</span>');
    if (w.next_ach && w.next_ach.left) lines.push('<span class="mn-ach"><i class="fa-solid fa-medal"></i> ' + (w.next_ach.left === 1 ? 'Te falta 1 día' : 'Te faltan ' + w.next_ach.left + ' días') + ' para ' + esc(w.next_ach.name) + ' nivel ' + w.next_ach.level + '</span>');
    box.innerHTML = '<div class="mn-h"><b>¡Gracias!</b><button type="button" class="mn-x" data-close aria-label="Cerrar"><i class="fa-solid fa-xmark"></i></button></div>'
      + '<div class="mn-done" style="--m:' + esc(l.color || '#22c55e') + '"><i class="fa-solid ' + esc(l.icon || 'fa-face-smile') + ' pop"></i><div>' + lines.join('') + '</div></div>'
      + '<div class="mn-rs"><small>¿Querés contar por qué? <em>(opcional, hasta 3)</em></small><div>' + Object.keys(R).map(function (k) {
          return '<button type="button" class="mn-r" data-reason="' + esc(k) + '" aria-pressed="false"><i class="fa-solid ' + esc(R[k].icon) + '"></i>' + esc(R[k].label) + '</button>';
        }).join('') + '</div><button type="button" class="mn-go" data-save hidden>Listo</button></div>';
    // si no toca nada, se cierra sola
    timer = setTimeout(function () { close(true); }, 9000);
  }

  function send(mood, btn) {
    if (busy) return; busy = true;
    box.querySelectorAll('.mn-f').forEach(function (b) { b.disabled = true; b.classList.toggle('dim', b !== btn); });
    btn.classList.add('on'); btn.setAttribute('aria-checked', 'true');
    api({ action: 'set', mood: mood }).then(function (d) {
      busy = false;
      if (!d || !d.ok) { box.querySelectorAll('.mn-f').forEach(function (b) { b.disabled = false; b.classList.remove('dim', 'on'); }); toast((d && d.error) || 'No se pudo guardar. Probá de nuevo.'); return; }
      var r = btn.getBoundingClientRect(), f = fx();
      if (f) { try { f.play((d.reward && d.reward.bonus) ? 'chord' : 'chime', 0, true); if (moving()) f.confetti((d.reward && d.reward.bonus) ? 40 : 18, { x: r.left + r.width / 2, y: r.top }, null, { power: .7, size: .8, spread: 2 }); } catch (e) {} }
      thanks(d, mood);
      // el logro (si se desbloqueó) aparece enseguida
      try { sessionStorage.removeItem('g7-ach-at'); } catch (e) {}
      if (window.G7Ach && typeof window.G7Ach.check === 'function') window.G7Ach.check(true);
    }).catch(function () { busy = false; box.querySelectorAll('.mn-f').forEach(function (b) { b.disabled = false; b.classList.remove('dim', 'on'); }); toast('No se pudo guardar. Revisá la conexión.'); });
  }
  function toast(msg) { var t = box.querySelector('.mn-err'); if (!t) { t = document.createElement('div'); t.className = 'mn-err'; box.appendChild(t); } t.textContent = msg; }

  box.addEventListener('click', function (e) {
    var f = e.target.closest('[data-mood]'), r = e.target.closest('[data-reason]');
    if (f) { send(+f.dataset.mood, f); return; }
    if (e.target.closest('[data-later]')) { api({ action: 'snooze' }).catch(function () {}); close(true); return; }
    if (e.target.closest('[data-close]')) { close(true); return; }
    if (r) {
      clearTimeout(timer);
      var k = r.dataset.reason, i = picked.indexOf(k);
      if (i >= 0) picked.splice(i, 1); else if (picked.length < 3) picked.push(k); else return;
      box.querySelectorAll('[data-reason]').forEach(function (b) { var on = picked.indexOf(b.dataset.reason) >= 0; b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); });
      box.querySelector('[data-save]').hidden = !picked.length;
      return;
    }
    if (e.target.closest('[data-save]')) { api({ action: 'reasons', reasons: picked }).catch(function () {}); close(true); }
  });
  box.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(false); });

  // Aparece un poco después de cargar la página (no compite con lo primero que se ve)
  ask();
  setTimeout(function () { box.hidden = false; if (moving()) box.classList.add('in'); }, 1200);
})();
