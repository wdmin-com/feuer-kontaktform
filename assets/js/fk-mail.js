/**
 * Feuer-Kontaktform – Post-Motiv (3.9.1).
 *
 * Kleine Briefbilder für leere Ansichten und die Übersicht sowie die
 * Versand-Animation: Der Brief wird gefaltet und in den Umschlag gesteckt,
 * die Lasche schließt sich, ein Feuerwehrauto fährt vor, der Umschlag fällt
 * darauf und das Auto fährt davon.
 *
 * Reines JavaScript ohne Build-Schritt und ohne Abhängigkeiten, damit es im
 * Ticket-Desk, auf der Statusseite und im Kontaktformular läuft. Bei
 * „Bewegung reduzieren“ entfällt die Animation vollständig.
 *
 * window.fkMail = { art(kind), send(anchor, promise, isOk), reduced() }
 */
(function () {
  'use strict';

  var STROKE = '#8c96a3';

  function reduced() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  /* ---------------------------------------------------------------- */
  /* Bildteile                                                        */
  /* ---------------------------------------------------------------- */

  function truckParts() {
    var rungs = '';
    for (var x = 66; x <= 116; x += 8) {
      rungs += '<rect x="' + x + '" y="22" width="2" height="9" fill="#c3c4c7"/>';
    }
    function wheel(cx) {
      return '<g transform="translate(' + cx + ' 76)"><g class="fk-mail-truck__wheel">'
        + '<circle r="13" fill="#1d2327"/>'
        + '<rect x="-1.5" y="-10" width="3" height="20" fill="#50575e"/><rect x="-10" y="-1.5" width="20" height="3" fill="#50575e"/>'
        + '<circle r="5" fill="#dcdcde"/></g></g>';
    }
    return '<rect x="8" y="34" width="120" height="40" rx="4" fill="#c8102e"/>'
      + '<rect x="16" y="40" width="30" height="15" rx="2" fill="#a50d26"/>'
      + '<rect x="52" y="40" width="30" height="15" rx="2" fill="#a50d26"/>'
      + '<rect x="88" y="40" width="30" height="15" rx="2" fill="#a50d26"/>'
      + '<path d="M128 74V30a6 6 0 0 1 6-6h26a8 8 0 0 1 6.4 3.2L188 52v22z" fill="#d7192f"/>'
      + '<path d="M138 30h22l14 20h-36z" fill="#d6ebff" stroke="#8a0b1f" stroke-width="1.5" stroke-linejoin="round"/>'
      + '<rect x="8" y="60" width="180" height="4" fill="#fff" opacity=".85"/>'
      + '<rect x="182" y="66" width="12" height="8" rx="2" fill="#8c8f94"/>'
      + '<circle cx="185" cy="58" r="3" fill="#ffd65a"/>'
      + '<rect x="62" y="22" width="60" height="2.5" fill="#c3c4c7"/><rect x="62" y="28.5" width="60" height="2.5" fill="#c3c4c7"/>' + rungs
      + '<rect x="64" y="31" width="3" height="3" fill="#8c8f94"/><rect x="116" y="31" width="3" height="3" fill="#8c8f94"/>'
      + '<rect class="fk-mail-truck__light" x="140" y="17" width="18" height="7" rx="3" fill="#2f7bff"/>'
      + wheel(44) + wheel(154);
  }

  /* Umschlag im Raster 64 × 44: Rückseite, Vorderseite (Taschen) und Lasche. */
  var ENV_BACK = '<rect x="1" y="1" width="62" height="42" rx="4" fill="#eef2f6" stroke="' + STROKE + '" stroke-width="1.5"/>';
  var ENV_FRONT = '<path d="M1.75 3 L25 25 L1.75 42Z" fill="#f7f9fb" stroke="' + STROKE + '" stroke-width="1.5" stroke-linejoin="round"/>'
    + '<path d="M62.25 3 L39 25 L62.25 42Z" fill="#f7f9fb" stroke="' + STROKE + '" stroke-width="1.5" stroke-linejoin="round"/>'
    + '<path d="M1.75 42.25 L32 20 L62.25 42.25 Z" fill="#fff" stroke="' + STROKE + '" stroke-width="1.5" stroke-linejoin="round"/>';
  var ENV_FLAP = '<path d="M1.5 1.5 L32 27 L62.5 1.5 Z" fill="#dfe6ee" stroke="' + STROKE + '" stroke-width="1.5" stroke-linejoin="round"/>';
  var LETTER = '<rect x="1" y="1" width="46" height="54" rx="3" fill="#fff" stroke="' + STROKE + '" stroke-width="1.5"/>'
    + '<rect x="8" y="10" width="20" height="3" rx="1.5" fill="#c8102e" opacity=".8"/>'
    + '<rect x="8" y="19" width="32" height="2.5" rx="1.25" fill="#c3c4c7"/><rect x="8" y="26" width="28" height="2.5" rx="1.25" fill="#c3c4c7"/>'
    + '<rect x="8" y="33" width="32" height="2.5" rx="1.25" fill="#c3c4c7"/><rect x="8" y="40" width="22" height="2.5" rx="1.25" fill="#c3c4c7"/>';

  function svg(viewBox, inner, extra) {
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' + viewBox + '" focusable="false" aria-hidden="true"' + (extra || '') + '>' + inner + '</svg>';
  }

  function smallEnvelope() {
    return ENV_BACK + ENV_FRONT + ENV_FLAP;
  }

  /** Dekorative Bilder: inbox (Brief schaut heraus), done (Umschlag mit Haken), truck (Übersicht). */
  function art(kind) {
    if (kind === 'done') {
      return svg('0 0 120 90',
        '<g class="fk-mail-art__float">'
        + '<rect x="14" y="20" width="92" height="60" rx="6" fill="#fff" stroke="' + STROKE + '" stroke-width="2"/>'
        + '<path d="M16 78 L50 50 M104 78 L70 50" stroke="#c9d1db" stroke-width="2" fill="none"/>'
        + '<path d="M15.5 22 L60 55 L104.5 22 Z" fill="#dfe6ee" stroke="' + STROKE + '" stroke-width="2" stroke-linejoin="round"/>'
        + '</g>'
        + '<g class="fk-mail-art__badge"><circle cx="96" cy="72" r="14" fill="#00a32a"/>'
        + '<path d="M89 72.5 l5 5 l9 -10" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></g>',
        ' class="fk-mail-art__svg" width="120" height="90"');
    }
    if (kind === 'truck') {
      return svg('0 0 250 112',
        '<g class="fk-mail-art__fly"><g transform="translate(150 4) scale(.5)">' + smallEnvelope() + '</g></g>'
        + '<g transform="translate(30 14)">' + truckParts()
        + '<g transform="translate(14 4.5) scale(.6875)">' + smallEnvelope() + '</g></g>'
        + '<rect x="18" y="104" width="224" height="3" rx="1.5" fill="#c9d1db" opacity=".6"/>',
        ' class="fk-mail-art__svg" width="250" height="112"');
    }
    return svg('0 0 120 90',
      '<g class="fk-mail-art__float">'
      + '<path d="M15 36 L60 6 L105 36 Z" fill="#dfe6ee" stroke="' + STROKE + '" stroke-width="2" stroke-linejoin="round"/>'
      + '<rect x="14" y="35" width="92" height="50" rx="6" fill="#eef2f6" stroke="' + STROKE + '" stroke-width="2"/>'
      + '<g class="fk-mail-art__letter"><rect x="28" y="18" width="64" height="50" rx="3" fill="#fff" stroke="' + STROKE + '" stroke-width="2"/>'
      + '<rect x="37" y="27" width="24" height="4" rx="2" fill="#c8102e" opacity=".8"/>'
      + '<rect x="37" y="37" width="46" height="3" rx="1.5" fill="#c3c4c7"/><rect x="37" y="45" width="38" height="3" rx="1.5" fill="#c3c4c7"/></g>'
      + '<path d="M15 37 L60 64 L105 37 V79 a6 6 0 0 1 -6 6 H21 a6 6 0 0 1 -6 -6 Z" fill="#fff" stroke="' + STROKE + '" stroke-width="2" stroke-linejoin="round"/>'
      + '</g>',
      ' class="fk-mail-art__svg" width="120" height="90"');
  }

  /* ---------------------------------------------------------------- */
  /* Stile (einmal eingefügt, damit Admin, Statusseite und Formular   */
  /* dieselbe Datei nutzen können)                                    */
  /* ---------------------------------------------------------------- */

  var CSS = ''
    + '.fk-mail-art{display:inline-flex;align-items:center;justify-content:center;line-height:0}'
    + '.fk-mail-art__svg{display:block;max-width:100%;height:auto;overflow:visible}'
    + '.fk-mail-art__float{animation:fk-mail-float 4.8s ease-in-out infinite}'
    + '.fk-mail-art__letter{animation:fk-mail-peek 4.8s ease-in-out infinite}'
    + '.fk-mail-art__badge{transform-box:fill-box;transform-origin:center;animation:fk-mail-pop .5s .2s cubic-bezier(.3,1.6,.5,1) both}'
    + '.fk-mail-art__fly{animation:fk-mail-fly 7s ease-in-out infinite}'
    + '@keyframes fk-mail-float{0%,100%{transform:translateY(0)}50%{transform:translateY(-4px)}}'
    + '@keyframes fk-mail-peek{0%,100%{transform:translateY(4px)}50%{transform:translateY(-6px)}}'
    + '@keyframes fk-mail-pop{from{transform:scale(0)}to{transform:scale(1)}}'
    + '@keyframes fk-mail-fly{0%,55%{transform:translate(0,0);opacity:0}62%{opacity:1}80%{transform:translate(-100px,22px);opacity:1}88%,100%{transform:translate(-106px,24px);opacity:0}}'
    + '.fk-mail-layer{position:fixed;inset:0;z-index:1000000;overflow:hidden;pointer-events:none;background:transparent}'
    + '.fk-mail-layer>*{position:absolute}'
    + '.fk-mail-env{z-index:2}.fk-mail-env>*{position:absolute;display:block}'
    + '.fk-mail-env svg{width:100%;height:100%;overflow:visible}'
    + '.fk-mail-truck svg{display:block;width:100%;height:100%;overflow:visible}'
    + '.fk-mail-truck__wheel{transform-box:fill-box;transform-origin:center}'
    + '.fk-mail-layer .fk-mail-truck__light{animation:fk-mail-blink .5s steps(1) infinite}'
    + '@keyframes fk-mail-blink{0%{fill:#2f7bff}50%{fill:#e0263d}}'
    + '@media (prefers-reduced-motion:reduce){.fk-mail-art__float,.fk-mail-art__letter,.fk-mail-art__badge,.fk-mail-art__fly{animation:none}.fk-mail-art__fly{display:none}}';

  function injectStyles() {
    if (document.getElementById('fk-mail-styles')) { return; }
    var style = document.createElement('style');
    style.id = 'fk-mail-styles';
    style.textContent = CSS;
    (document.head || document.documentElement).appendChild(style);
  }

  /* ---------------------------------------------------------------- */
  /* Versand-Animation                                                */
  /* ---------------------------------------------------------------- */

  function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }
  function finished(animation) { return animation && animation.finished ? animation.finished.catch(function () {}) : Promise.resolve(); }
  function div(className, html) { var n = document.createElement('div'); n.className = className; if (html) { n.innerHTML = html; } return n; }

  /**
   * Spielt den Versand ab und gibt `promise` unverändert zurück; das Ergebnis
   * wird also nicht verzögert. `isOk(result)` entscheidet, ob es geklappt hat
   * (Standard: aufgelöst = gesendet).
   */
  function send(anchor, promise, isOk) {
    promise = Promise.resolve(promise);
    if (reduced() || !anchor || !anchor.getBoundingClientRect || !document.body || !Element.prototype.animate) {
      return promise;
    }
    try {
      lastPlay = play(anchor, promise, isOk || function () { return true; }) || Promise.resolve();
    } catch (e) { /* Dekoration darf den Versand nie stören. */ }
    return promise;
  }

  /** Promise, das endet, sobald die laufende Versand-Animation vorbei ist (sofort, wenn keine läuft). */
  var lastPlay = Promise.resolve();
  function settled() {
    return lastPlay.catch(function () {});
  }

  function play(anchor, promise, isOk) {
    injectStyles();
    var vw = window.innerWidth;
    var vh = window.innerHeight;
    var rect = anchor.getBoundingClientRect();
    if (!rect.width && !rect.height) { rect = { left: 0, top: 0, width: vw, height: vh }; }
    var cx = Math.min(Math.max(rect.left + rect.width / 2, 70), vw - 70);
    var cy = Math.min(Math.max(rect.top + rect.height / 2, 110), vh - 170);

    var es = 1.25;                        // Umschlag 80 × 55
    var ew = 64 * es;
    var eh = 44 * es;
    var layer = div('fk-mail-layer');
    layer.setAttribute('aria-hidden', 'true');

    var env = div('fk-mail-env');
    env.style.cssText = 'left:' + (cx - ew / 2) + 'px;top:' + (cy - eh / 2) + 'px;width:' + ew + 'px;height:' + eh + 'px;transform-origin:50% 100%';
    var back = div('', svg('0 0 64 44', ENV_BACK));
    var flap = div('', svg('0 0 64 44', ENV_FLAP));
    var front = div('', svg('0 0 64 44', ENV_FRONT));
    var letter = div('', svg('0 0 48 56', LETTER));
    [back, flap, front].forEach(function (n) { n.style.cssText = 'inset:0'; });
    back.style.zIndex = 1;
    flap.style.zIndex = 2;
    flap.style.transformOrigin = '50% 0';
    flap.style.transform = 'scaleY(-1)';
    letter.style.cssText = 'z-index:3;left:' + ((ew - 53) / 2) + 'px;top:4px;width:53px;height:62px;transform-origin:50% 0';
    front.style.zIndex = 4;
    env.appendChild(back);
    env.appendChild(flap);
    env.appendChild(letter);
    env.appendChild(front);
    layer.appendChild(env);
    document.body.appendChild(layer);

    var done = false;
    var outcome = promise.then(function (result) { done = true; return !!isOk(result); }, function () { done = true; return false; });

    // 1. Brief erscheint, wird gefaltet und in den Umschlag gesteckt, Lasche zu.
    env.animate([{ opacity: 0, transform: 'translateY(14px) scale(.9)' }, { opacity: 1, transform: 'none' }], { duration: 220, easing: 'ease-out' });
    var fold = letter.animate([
      { transform: 'translateY(-82px) scale(.7)', opacity: 0 },
      { transform: 'translateY(-82px) scale(1)', opacity: 1, offset: 0.28 },
      { transform: 'translateY(-82px) scaleY(.5)', offset: 0.55 },
      { transform: 'translateY(2px) scaleY(.45)' }
    ], { duration: 720, easing: 'ease-in-out', fill: 'forwards' });

    var closed = finished(fold).then(function () {
      return finished(flap.animate([
        { transform: 'scaleY(-1)', zIndex: 2 },
        { transform: 'scaleY(-0.01)', zIndex: 2, offset: 0.5 },
        { transform: 'scaleY(0.01)', zIndex: 5, offset: 0.51 },
        { transform: 'scaleY(1)', zIndex: 5 }
      ], { duration: 260, easing: 'ease-in-out', fill: 'forwards' }));
    });

    var bob = null;
    closed.then(function () {
      if (!done) { bob = env.animate([{ transform: 'translateY(0)' }, { transform: 'translateY(-5px)' }, { transform: 'translateY(0)' }], { duration: 900, iterations: Infinity, easing: 'ease-in-out' }); }
    });

    return Promise.all([closed, outcome]).then(function (values) {
      if (bob) { bob.cancel(); }
      return values[1] ? drive(layer, env, cx, cy, ew, eh, vw, vh) : fail(env, flap);
    }).catch(function () {}).then(function () {
      return finished(layer.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 160, fill: 'forwards' }));
    }).then(function () {
      if (layer.parentNode) { layer.parentNode.removeChild(layer); }
    });
  }

  // 2. Feuerwehrauto fährt vor, der Umschlag fällt darauf, das Auto fährt davon.
  function drive(layer, env, cx, cy, ew, eh, vw, vh) {
    var ts = vw < 560 ? 0.8 : 1;
    var tw = 200 * ts;
    var th = 96 * ts;
    var left = cx - 36 * ts;              // Ladefläche unter dem Umschlag
    var top = Math.max(cy + eh / 2 + 14, Math.min(cy + 70, vh - th - 10));
    var truck = div('fk-mail-truck', svg('0 0 200 96', truckParts()));
    truck.style.cssText = 'left:' + left + 'px;top:' + top + 'px;width:' + tw + 'px;height:' + th + 'px';
    layer.appendChild(truck);
    var wheels = Array.prototype.slice.call(truck.querySelectorAll('.fk-mail-truck__wheel'));
    function spin(duration) {
      return wheels.map(function (w) { return w.animate([{ transform: 'rotate(0)' }, { transform: 'rotate(360deg)' }], { duration: duration, iterations: Infinity }); });
    }
    function stop(spins) { spins.forEach(function (a) { a.cancel(); }); }

    var spins = spin(420);
    var arrive = truck.animate([
      { transform: 'translateX(' + (-(left + tw + 30)) + 'px)' },
      { transform: 'translateX(6px)', offset: 0.86 },
      { transform: 'translateX(0)' }
    ], { duration: 620, easing: 'cubic-bezier(.2,.75,.3,1)', fill: 'forwards' });

    var k = (44 * ts) / ew;                // Umschlag passt auf die Ladefläche
    var dy = (top + 34 * ts) - (cy + eh / 2);
    return finished(arrive).then(function () {
      stop(spins);
      var drop = env.animate([
        { transform: 'translateY(0) scale(1)' },
        { transform: 'translateY(' + dy + 'px) scale(' + k + ')', offset: 0.8, easing: 'ease-out' },
        { transform: 'translateY(' + dy + 'px) scale(' + (k * 1.12) + ',' + (k * 0.85) + ')', offset: 0.9 },
        { transform: 'translateY(' + dy + 'px) scale(' + k + ')' }
      ], { duration: 400, easing: 'cubic-bezier(.5,0,.9,.5)', fill: 'forwards' });
      return finished(drop);
    }).then(function () {
      truck.animate([{ transform: 'translateY(0)' }, { transform: 'translateY(2px)' }, { transform: 'translateY(0)' }], { duration: 160 });
      return wait(170);
    }).then(function () {
      var dx = vw - left + 40;
      spins = spin(300);
      var opts = { duration: 760, easing: 'cubic-bezier(.55,0,.85,.35)', fill: 'forwards' };
      env.animate([
        { transform: 'translate(0,' + dy + 'px) scale(' + k + ')' },
        { transform: 'translate(' + dx + 'px,' + dy + 'px) scale(' + k + ')' }
      ], opts);
      var away = truck.animate([{ transform: 'translateX(0)' }, { transform: 'translateX(' + dx + 'px)' }], opts);
      return finished(away).then(function () { stop(spins); });
    });
  }

  // Fehlgeschlagen: Lasche geht wieder auf, der Umschlag schüttelt sich.
  function fail(env, flap) {
    flap.animate([{ transform: 'scaleY(1)', zIndex: 5 }, { transform: 'scaleY(-1)', zIndex: 2 }], { duration: 220, fill: 'forwards' });
    return finished(env.animate([
      { transform: 'translateX(0)' }, { transform: 'translateX(-8px)' }, { transform: 'translateX(8px)' },
      { transform: 'translateX(-5px)' }, { transform: 'translateX(0)', opacity: 1 }, { transform: 'translateY(10px)', opacity: 0 }
    ], { duration: 620, easing: 'ease-in-out', fill: 'forwards' }));
  }

  /* ---------------------------------------------------------------- */
  /* Statusseite: Antwortformular ohne Neuladen absenden              */
  /* ---------------------------------------------------------------- */

  function bindForms(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('form[data-fk-mail-send]'), function (form) {
      if (form.getAttribute('data-fk-mail-bound')) { return; }
      form.setAttribute('data-fk-mail-bound', '1');
      form.addEventListener('submit', function (event) {
        if (!window.fetch || !window.DOMParser || !form.checkValidity()) { return; }
        event.preventDefault();
        var container = form.closest('.fk-status');
        var button = form.querySelector('[type="submit"]');
        if (button) { button.disabled = true; }
        var request = fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
          .then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.text();
          })
          .then(function (html) {
            var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('.fk-status');
            if (!fresh) { throw new Error('Antwort ohne Statusseite'); }
            return fresh;
          });
        send(form.querySelector('textarea') || form, request, function (fresh) { return !!fresh.querySelector('.fk-status__notice--success'); })
          .then(function (fresh) {
            var copy = document.importNode(fresh, true);
            container.parentNode.replaceChild(copy, container);
            bindForms(copy);
            var notice = copy.querySelector('.fk-status__notice');
            if (notice) { notice.setAttribute('tabindex', '-1'); notice.focus({ preventScroll: true }); notice.scrollIntoView({ block: 'nearest' }); }
          })
          .catch(function () {
            // Nicht erneut automatisch senden: die Nachricht könnte schon angekommen sein.
            if (button) { button.disabled = false; }
            var old = form.querySelector('.fk-status__notice--error[data-fk-mail]');
            if (old) { old.parentNode.removeChild(old); }
            var notice = document.createElement('div');
            notice.className = 'fk-status__notice fk-status__notice--error';
            notice.setAttribute('role', 'alert');
            notice.setAttribute('data-fk-mail', '1');
            notice.textContent = 'Die Nachricht konnte gerade nicht gesendet werden. Bitte laden Sie die Seite neu und prüfen Sie den Verlauf, bevor Sie es noch einmal versuchen.';
            form.insertBefore(notice, form.firstChild);
          });
      });
    });
  }

  /** Fills placeholders like <span data-fk-art="truck"> with the matching picture. */
  function fillArt(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('[data-fk-art]:not([data-fk-art-done])'), function (node) {
      node.setAttribute('data-fk-art-done', '1');
      node.classList.add('fk-mail-art', 'fk-mail-art--' + node.getAttribute('data-fk-art'));
      node.innerHTML = art(node.getAttribute('data-fk-art'));
    });
  }

  injectStyles();
  window.fkMail = { art: art, send: send, settled: settled, reduced: reduced, bindForms: bindForms, fillArt: fillArt };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { bindForms(document); fillArt(document); });
  } else {
    bindForms(document);
    fillArt(document);
  }
})();
