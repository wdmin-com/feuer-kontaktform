/**
 * Externer Spam-Schutz (Turnstile/reCAPTCHA) erst nach Einwilligung in Feuer-Cookie.
 * Die Entscheidung fällt im Browser, damit sie auch auf Seiten aus dem Cache stimmt.
 */
(function () {
  'use strict';

  var PROVIDERS = {
    turnstile: {
      src: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
      api: function () { return window.turnstile; }
    },
    recaptcha: {
      src: 'https://www.google.com/recaptcha/api.js?render=explicit',
      api: function () { return window.grecaptcha; }
    }
  };
  var loading = {};

  function load(name) {
    if (!loading[name]) {
      loading[name] = new Promise(function (resolve, reject) {
        var script = document.createElement('script');
        script.src = PROVIDERS[name].src;
        script.async = true;
        script.onload = function () {
          var api = PROVIDERS[name].api();
          if (!api) reject(new Error(name));
          else if (name === 'recaptcha') api.ready(function () { resolve(api); });
          else resolve(api);
        };
        script.onerror = function () {
          delete loading[name];
          script.remove();
          reject(new Error(name));
        };
        document.head.appendChild(script);
      });
    }
    return loading[name];
  }

  function allowed(box) {
    var consent = window.FeuerCookieConsent;
    return !!consent && consent.allows({ plugin: 'feuer-kontaktform', resource: box.getAttribute('data-resource') }) === true;
  }

  function part(box, name) {
    return box.querySelector('[data-fk-captcha-' + name + ']');
  }

  function unload(box) {
    part(box, 'loaded').value = '';
    part(box, 'widget').textContent = '';
    box.fkWidget = null;
  }

  function update(box) {
    var consent = window.FeuerCookieConsent;
    var name = box.getAttribute('data-provider');
    // Ohne Feuer-Cookie oder vor dessen Antwort: nichts laden, nichts behaupten.
    if (!consent || !PROVIDERS[name] || (consent.isReady && !consent.isReady())) return;

    var ok = allowed(box);
    part(box, 'notice').hidden = ok;
    box.hidden = false;
    if (!ok) {
      unload(box);
      return;
    }
    if (box.fkWidget) return;

    load(name).then(function (api) {
      // Auswahl kann sich während des Ladens geändert haben.
      if (box.fkWidget || !allowed(box)) return;
      var target = document.createElement('div');
      part(box, 'widget').appendChild(target);
      box.fkWidget = { api: api, id: api.render(target, { sitekey: box.getAttribute('data-sitekey') }) };
      part(box, 'loaded').value = 'loaded';
    }).catch(function () {
      // Skript blockiert oder nicht erreichbar: Die eigene Sicherheitsfrage reicht dann aus.
      unload(box);
    });
  }

  function boxes(root) {
    return Array.prototype.slice.call(root.querySelectorAll('[data-fk-captcha]'));
  }

  function updateAll() {
    boxes(document).forEach(update);
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-fk-captcha-settings]') : null;
    if (!button) return;
    // Erst nach diesem Klick öffnen: Feuer-Cookie schließt sein Fenster bei jedem Klick außerhalb.
    window.setTimeout(function () {
      var consent = window.FeuerCookieConsent;
      if (!consent || !consent.openSettings || !consent.openSettings()) {
        button.disabled = true;
        button.textContent = 'Bitte das Cookie-Symbol auf der Seite nutzen';
      }
    }, 0);
  });
  document.addEventListener('feuer-cookie:consent-ready', updateAll);
  document.addEventListener('feuer-cookie:consent-change', updateAll);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', updateAll);
  else updateAll();

  window.fkCaptcha = {
    /** Eine Bestätigung gilt nur einmal: nach einem Fehler neu anfordern. */
    reset: function (form) {
      boxes(form).forEach(function (box) {
        if (box.fkWidget) box.fkWidget.api.reset(box.fkWidget.id);
      });
    }
  };
})();
