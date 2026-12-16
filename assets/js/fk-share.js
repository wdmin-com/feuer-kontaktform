/*
 * Feuer-Kontaktform – Vorschauseite: geteilten Link kopieren oder weitergeben.
 * Ohne Skript bleibt das Feld zum Markieren und „Per E-Mail senden“.
 */
(function () {
  'use strict';

  var field = document.getElementById('fk-share-url');
  if (!field) { return; }
  var copy = document.querySelector('[data-fk-copy]');
  var share = document.querySelector('[data-fk-share]');
  field.addEventListener('focus', function () { field.select(); });

  if (copy) {
    copy.hidden = false;
    copy.addEventListener('click', function () {
      var label = copy.querySelector('span:last-child');
      var done = function () { label.textContent = copy.getAttribute('data-fk-copy'); };
      var fallback = function () {
        field.focus();
        field.select();
        if (document.execCommand('copy')) { done(); }
      };
      if (navigator.clipboard) { navigator.clipboard.writeText(field.value).then(done, fallback); } else { fallback(); }
    });
  }

  if (share && navigator.share) {
    share.hidden = false;
    share.addEventListener('click', function () {
      navigator.share({ title: document.title, url: field.value }).catch(function () {});
    });
  }
})();
