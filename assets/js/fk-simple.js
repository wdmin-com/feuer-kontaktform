/*
 * Feuer-Kontaktform – einfache Kontaktform ([feuer-kontaktform-einfach] oder Design "Einfaches Formular").
 * Alle Eingabefelder sind sofort sichtbar; der Absender wählt nur Abteilung und Thema.
 * Effekte: Felder blenden gestaffelt ein, schwebende Beschriftungen, Haken bei gültiger Eingabe,
 * mitwachsendes Nachrichtenfeld mit Zeichenzähler, Versandstatus in drei Stufen und die
 * Feuerwehr-Versandanimation aus fk-mail.js. Bei "Bewegung reduzieren" entfallen alle Animationen.
 * Keine Abhängigkeiten außer optional window.fkMail.
 */
(function () {
  'use strict';

  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function qsa(root, selector) {
    return Array.prototype.slice.call(root.querySelectorAll(selector));
  }

  function parse(json, fallback) {
    try { return JSON.parse(json || ''); } catch (e) { return fallback; }
  }

  function wait(ms) {
    return new Promise(function (resolve) { window.setTimeout(resolve, reduced ? 0 : ms); });
  }

  function slug(key) {
    return String(key).replace(/[^a-z0-9_-]/gi, '-');
  }

  var CHECK = '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true" focusable="false"><path d="m4.5 10.5 3.5 3.5 7.5-8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

  function init(form) {
    if (form.getAttribute('data-fk-simple-ready')) return;
    form.setAttribute('data-fk-simple-ready', '1');

    var config = parse(form.getAttribute('data-config'), []);
    var defaults = parse(form.getAttribute('data-default-fields'), []);
    var depSelect = form.querySelector('[data-department-input]');
    var topSelect = form.querySelector('[data-topic-input]');
    var fieldsBox = form.querySelector('[data-fields]');
    var message = form.querySelector('[data-message]');
    var sendButton = form.querySelector('[data-send]');
    var sendLabel = form.querySelector('[data-send-label]');
    var statusList = form.querySelector('[data-send-status]');
    var done = form.querySelector('[data-done]');
    var maxMb = parseInt(form.getAttribute('data-max-file-mb') || '8', 10);
    var busy = false;

    function extensions() {
      var list = [];
      String(form.getAttribute('data-file-types') || '').split(/[\s,;|]+/).forEach(function (item) {
        item = item.replace(/[^a-z0-9]/gi, '').toLowerCase();
        if (item && list.indexOf(item) === -1) list.push(item);
      });
      return list;
    }

    function department() {
      var id = String(depSelect.value || '');
      return config.find(function (d) { return String(d.id) === id; }) || null;
    }

    function topic() {
      var dep = department();
      var id = String(topSelect.value || '');
      if (!dep) return null;
      return (dep.topics || []).find(function (t) { return String(t.id) === id; }) || null;
    }

    function setMessage(text, type) {
      if (!message) return;
      message.textContent = text || '';
      message.className = 'fk-simple__message' + (type ? ' is-' + type : '');
      message.setAttribute('role', type === 'error' ? 'alert' : 'status');
      message.hidden = !text;
    }

    function pulse(node, cls) {
      if (!node || reduced) return;
      node.classList.remove(cls);
      void node.offsetWidth; // Animation neu starten
      node.classList.add(cls);
      window.setTimeout(function () { node.classList.remove(cls); }, 700);
    }

    function setError(wrap, text) {
      if (!wrap) return;
      var err = wrap.querySelector('.fk-f__error');
      var control = wrap.querySelector('input, select, textarea');
      wrap.classList.toggle('has-error', !!text);
      if (err) err.textContent = text || '';
      if (control) {
        if (text) control.setAttribute('aria-invalid', 'true');
        else control.removeAttribute('aria-invalid');
      }
      if (text) pulse(wrap, 'is-shaking');
    }

    function fieldState(wrap) {
      var control = wrap.querySelector('input, select, textarea');
      if (!control) return;
      var value = control.type === 'file' ? (control.files && control.files.length ? control.files[0].name : '') : String(control.value || '').trim();
      wrap.classList.toggle('is-filled', value !== '');
      var valid = value !== '' && (control.type !== 'email' || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value));
      wrap.classList.toggle('is-valid', valid);
      if (control.tagName === 'TEXTAREA') {
        control.style.height = 'auto';
        control.style.height = Math.min(Math.max(control.scrollHeight, 132), 420) + 'px';
        var counter = wrap.querySelector('.fk-f__count');
        if (counter) counter.textContent = control.value.length + ' Zeichen';
      }
      if (control.type === 'file') {
        var name = wrap.querySelector('.fk-f__file-name');
        if (name) name.textContent = value || 'Keine Datei ausgewählt';
      }
    }

    function bindField(wrap) {
      var control = wrap.querySelector('input, select, textarea');
      if (!control) return;
      var typingTimer = 0;
      control.addEventListener('input', function () {
        if (wrap.classList.contains('has-error')) setError(wrap, '');
        fieldState(wrap);
        wrap.classList.add('is-typing');
        window.clearTimeout(typingTimer);
        typingTimer = window.setTimeout(function () { wrap.classList.remove('is-typing'); }, 650);
      });
      control.addEventListener('change', function () {
        if (wrap.classList.contains('has-error')) setError(wrap, '');
        fieldState(wrap);
      });
      control.addEventListener('blur', function () {
        if (control.type === 'email' && control.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(control.value.trim())) {
          setError(wrap, 'Bitte geben Sie eine gültige E-Mail-Adresse ein.');
        }
      });
      fieldState(wrap);
    }

    function buildField(field) {
      var wrap = document.createElement('div');
      var control;
      wrap.className = 'fk-f fk-f--' + (field.type || 'text') + ' width-' + (field.width === 'half' ? 'half' : 'full');
      wrap.setAttribute('data-field-key', field.key);
      var controlId = 'fks-' + slug(field.key) + '-' + Math.random().toString(36).slice(2, 7);

      if (field.type === 'textarea') {
        control = document.createElement('textarea');
        control.rows = 5;
      } else if (field.type === 'select') {
        control = document.createElement('select');
        var empty = document.createElement('option');
        empty.value = '';
        empty.textContent = 'Bitte wählen';
        control.appendChild(empty);
        (field.options || []).forEach(function (option) {
          var node = document.createElement('option');
          node.value = option;
          node.textContent = option;
          control.appendChild(node);
        });
        wrap.classList.add('fk-f--select');
      } else {
        control = document.createElement('input');
        control.type = field.type === 'file' ? 'file' : (['email', 'tel', 'number', 'date', 'url'].indexOf(field.type) !== -1 ? field.type : 'text');
        if (field.type === 'file') {
          control.accept = extensions().map(function (e) { return '.' + e; }).join(',');
        }
        if (field.key === 'email') control.autocomplete = 'email';
        if (field.key === 'vorname') control.autocomplete = 'given-name';
        if (field.key === 'nachname') control.autocomplete = 'family-name';
        if (field.key === 'telefon') control.autocomplete = 'tel';
      }
      control.id = controlId;
      control.name = 'fields[' + field.key + ']';
      control.setAttribute('placeholder', ' ');
      if (field.required) control.setAttribute('data-required', '1');
      var errorId = controlId + '-error';
      control.setAttribute('aria-describedby', errorId);
      wrap.appendChild(control);

      var label = document.createElement('label');
      label.setAttribute('for', controlId);
      label.textContent = (field.label || field.key) + (field.required ? ' *' : '');
      wrap.appendChild(label);

      var ok = document.createElement('span');
      ok.className = 'fk-f__ok';
      ok.innerHTML = CHECK;
      wrap.appendChild(ok);

      if (field.type === 'textarea') {
        var count = document.createElement('span');
        count.className = 'fk-f__count';
        count.setAttribute('aria-hidden', 'true');
        count.textContent = '0 Zeichen';
        wrap.appendChild(count);
      }
      if (field.type === 'file') {
        var fileName = document.createElement('span');
        fileName.className = 'fk-f__file-name';
        fileName.textContent = 'Keine Datei ausgewählt';
        wrap.appendChild(fileName);
        var help = document.createElement('small');
        help.className = 'fk-f__help';
        help.id = controlId + '-help';
        var ext = extensions();
        help.textContent = (ext.length ? 'Erlaubt: ' + ext.map(function (e) { return e.toUpperCase(); }).join(', ') + '. ' : '') + 'Maximal ' + maxMb + ' MB.';
        control.setAttribute('aria-describedby', help.id + ' ' + errorId);
        wrap.appendChild(help);
      }
      var err = document.createElement('em');
      err.className = 'fk-f__error';
      err.id = errorId;
      wrap.appendChild(err);
      bindField(wrap);
      return wrap;
    }

    // Felder des Themas zeigen; vorhandene Eingaben gleicher Felder bleiben erhalten.
    function renderFields(list, animate) {
      var existing = {};
      qsa(fieldsBox, '[data-field-key]').forEach(function (wrap) { existing[wrap.getAttribute('data-field-key')] = wrap; });
      var keep = {};
      var order = [];
      list.forEach(function (field) {
        var key = String(field.key || '');
        if (!key) return;
        keep[key] = true;
        var wrap = existing[key];
        var sameType = wrap && wrap.classList.contains('fk-f--' + (field.type || 'text'));
        if (!wrap || !sameType) {
          if (wrap) wrap.remove();
          wrap = buildField(field);
          if (animate && !reduced) {
            wrap.classList.add('is-entering');
          }
        } else {
          var label = wrap.querySelector('label');
          if (label) label.textContent = (field.label || key) + (field.required ? ' *' : '');
          var control = wrap.querySelector('input, select, textarea');
          if (control) {
            if (field.required) control.setAttribute('data-required', '1');
            else control.removeAttribute('data-required');
          }
        }
        order.push(wrap);
      });
      Object.keys(existing).forEach(function (key) {
        if (keep[key]) return;
        var wrap = existing[key];
        if (reduced || !animate) { wrap.remove(); return; }
        wrap.classList.add('is-leaving');
        window.setTimeout(function () { wrap.remove(); }, 260);
      });
      var entering = 0;
      order.forEach(function (wrap) {
        fieldsBox.appendChild(wrap);
        if (wrap.classList.contains('is-entering')) {
          wrap.style.setProperty('--fk-delay', (entering++ * 55) + 'ms');
          window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () { wrap.classList.remove('is-entering'); });
          });
        }
      });
      // Bei Rückruf ist das Telefon Pflicht.
      syncReplyChannel();
    }

    function fillTopics(animate) {
      var dep = department();
      var preset = String(topSelect.getAttribute('data-preset') || '');
      var previous = String(topSelect.value || preset);
      topSelect.innerHTML = '';
      var empty = document.createElement('option');
      empty.value = '';
      empty.textContent = dep ? 'Bitte wählen' : 'Zuerst Abteilung wählen';
      topSelect.appendChild(empty);
      var topics = dep ? (dep.topics || []) : [];
      topics.forEach(function (t) {
        var option = document.createElement('option');
        option.value = String(t.id);
        option.textContent = t.title;
        topSelect.appendChild(option);
      });
      topSelect.disabled = !dep;
      if (topics.some(function (t) { return String(t.id) === previous; })) {
        topSelect.value = previous;
      } else if (topics.length === 1) {
        topSelect.value = String(topics[0].id);
      }
      var wrap = topSelect.closest('.fk-f');
      if (wrap) {
        fieldState(wrap);
        if (animate) pulse(wrap, 'is-pulsing');
      }
      onTopic(animate);
    }

    function onTopic(animate) {
      var t = topic();
      renderFields(t && t.fields && t.fields.length ? t.fields : defaults, animate);
    }

    function syncReplyChannel() {
      var phone = form.querySelector('[data-field-key="telefon"]');
      var choice = form.querySelector('input[name="reply_channel"]:checked');
      var callback = choice && choice.value === 'telefon';
      if (!phone) return;
      var control = phone.querySelector('input');
      var label = phone.querySelector('label');
      if (!control || !label) return;
      if (!phone.hasAttribute('data-was-required')) {
        phone.setAttribute('data-was-required', control.getAttribute('data-required') === '1' ? '1' : '0');
      }
      var base = label.textContent.replace(/\s\*$/, '');
      var required = callback || phone.getAttribute('data-was-required') === '1';
      if (required) control.setAttribute('data-required', '1');
      else control.removeAttribute('data-required');
      label.textContent = base + (required ? ' *' : '');
      if (callback) pulse(phone, 'is-pulsing');
    }

    function validate() {
      var first = null;
      function fail(wrap, text) {
        setError(wrap, text);
        if (!first) first = wrap.querySelector('input, select, textarea');
      }
      var depWrap = depSelect.closest('.fk-f');
      var topWrap = topSelect.closest('.fk-f');
      if (!department()) fail(depWrap, 'Bitte wählen Sie eine Abteilung.');
      else if (!topic()) fail(topWrap, 'Bitte wählen Sie ein Thema.');
      qsa(fieldsBox, '[data-field-key]').forEach(function (wrap) {
        var control = wrap.querySelector('input, select, textarea');
        if (!control) return;
        var value = control.type === 'file' ? (control.files && control.files.length ? control.files[0].name : '') : String(control.value || '').trim();
        if (control.getAttribute('data-required') === '1' && !value) fail(wrap, 'Dieses Feld ist erforderlich.');
        else if (control.type === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) fail(wrap, 'Bitte geben Sie eine gültige E-Mail-Adresse ein.');
        else if (control.type === 'file' && control.files && control.files.length && control.files[0].size > maxMb * 1024 * 1024) fail(wrap, 'Die Datei ist zu groß. Maximal ' + maxMb + ' MB.');
        else setError(wrap, '');
      });
      var cap = form.querySelector('[data-field-key="__captcha"]');
      if (cap && !String(cap.querySelector('input').value || '').trim()) fail(cap, 'Bitte beantworten Sie die Sicherheitsfrage.');
      var privacy = form.querySelector('[data-field-key="__privacy"]');
      if (privacy && !privacy.querySelector('input').checked) fail(privacy, 'Ohne Ihre Einwilligung können wir die Anfrage nicht bearbeiten.');
      if (first) {
        setMessage('Bitte prüfen Sie die markierten Felder.', 'error');
        first.focus({ preventScroll: true });
        first.closest('.fk-f, .fk-simple__privacy').scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
        return false;
      }
      return true;
    }

    function stage(name, state) {
      var item = statusList && statusList.querySelector('[data-stage="' + name + '"]');
      if (!item) return;
      item.classList.remove('is-active', 'is-done', 'is-warn', 'is-failed');
      if (state) item.classList.add('is-' + state);
    }

    function typeNumber(node, text) {
      if (!node) return;
      if (reduced) { node.textContent = text; return; }
      node.textContent = '';
      var i = 0;
      (function step() {
        node.textContent = text.slice(0, ++i);
        if (i < text.length) window.setTimeout(step, 70);
      })();
    }

    function showDone(payload) {
      form.classList.add('is-done');
      qsa(form, ':scope > :not([data-done]):not([type="hidden"])').forEach(function (node) {
        node.setAttribute('aria-hidden', 'true');
      });
      done.hidden = false;
      done.removeAttribute('aria-hidden');
      if (window.fkMail && window.fkMail.fillArt) window.fkMail.fillArt(done);
      typeNumber(done.querySelector('[data-done-ticket]'), payload.ticket ? '#' + payload.ticket : '—');
      var text = done.querySelector('[data-done-text]');
      if (text) {
        text.textContent = payload.deliverySuccess === false
          ? 'Ihre Anfrage ist gespeichert. Die Weiterleitung per E-Mail hat nicht geklappt; das Team sieht die Anfrage trotzdem im System.'
          : 'Ihre Anfrage ist bei der zuständigen Abteilung angekommen. Eine Bestätigung kommt per E-Mail.';
      }
      var link = done.querySelector('[data-done-status]');
      if (link && payload.statusUrl) {
        link.href = payload.statusUrl;
        link.hidden = false;
      }
      var heading = done.querySelector('[data-done-heading]');
      if (heading) heading.focus({ preventScroll: true });
      done.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    }

    function submit() {
      if (busy) return;
      setMessage('', '');
      if (!validate()) return;
      busy = true;
      form.classList.add('is-sending');
      sendButton.disabled = true;
      if (sendLabel) sendLabel.textContent = 'Wird gesendet …';
      if (statusList) {
        statusList.hidden = false;
        stage('pack', 'active');
        stage('save', '');
        stage('deliver', '');
      }

      var request = fetch(form.getAttribute('data-ajax-url'), {
        method: 'POST',
        credentials: 'same-origin',
        body: new FormData(form)
      }).then(function (response) {
        return response.json().catch(function () { return { success: false, data: { message: 'Der Server hat unerwartet geantwortet.' } }; });
      });
      // Versand-Animation: Brief in den Umschlag, Feuerwehrauto holt ihn ab.
      if (window.fkMail && window.fkMail.send) {
        request = window.fkMail.send(sendButton, request, function (json) { return !!(json && json.success); });
      }

      request.then(function (json) {
        var payload = json && json.data ? json.data : {};
        if (json && json.success) {
          stage('pack', 'done');
          stage('save', 'active');
          return wait(450).then(function () {
            stage('save', 'done');
            stage('deliver', 'active');
            return wait(450);
          }).then(function () {
            stage('deliver', payload.deliverySuccess === false ? 'warn' : 'done');
            // Erst wenn das Feuerwehrauto weggefahren ist, kommt die Bestätigung.
            var animation = window.fkMail && window.fkMail.settled ? window.fkMail.settled() : Promise.resolve();
            return Promise.all([animation, wait(600)]);
          }).then(function () { showDone(payload); });
        }
        stage('pack', 'failed');
        window.setTimeout(function () { if (statusList && !busy) statusList.hidden = true; }, reduced ? 0 : 1600);
        if (window.fkCaptcha) window.fkCaptcha.reset(form);
        if (payload.captcha) {
          form.querySelector('input[name="captcha_token"]').value = payload.captcha.token;
          var q = form.querySelector('[data-captcha-question]');
          if (q) q.textContent = 'Sicherheitsfrage: ' + payload.captcha.question;
          var answer = form.querySelector('input[name="captcha_answer"]');
          if (answer) { answer.value = ''; fieldState(answer.closest('.fk-f')); }
        }
        var first = null;
        Object.keys(payload.fieldErrors || {}).forEach(function (key) {
          var wrap = form.querySelector('[data-field-key="' + key.replace(/"/g, '') + '"]');
          if (!wrap) return;
          setError(wrap, payload.fieldErrors[key]);
          if (!first) first = wrap.querySelector('input, select, textarea');
        });
        if (first) first.focus();
        setMessage(payload.message || 'Die Anfrage konnte nicht gesendet werden.', 'error');
      }).catch(function () {
        stage('pack', 'failed');
        setMessage('Die Anfrage konnte nicht gesendet werden. Bitte prüfen Sie Ihre Verbindung.', 'error');
      }).then(function () {
        busy = false;
        form.classList.remove('is-sending');
        sendButton.disabled = false;
        if (sendLabel) sendLabel.textContent = 'Anfrage senden';
      });
    }

    // Gestaffeltes Einblenden beim ersten Sichtkontakt.
    function reveal() {
      var items = qsa(form, '.fk-reveal');
      items.forEach(function (node, index) { node.style.setProperty('--fk-delay', (index * 70) + 'ms'); });
      if (reduced || !('IntersectionObserver' in window)) {
        form.classList.add('is-in');
        return;
      }
      var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting) {
            form.classList.add('is-in');
            observer.disconnect();
          }
        });
      }, { threshold: 0.15 });
      observer.observe(form);
    }

    qsa(form, '.fk-f--select, .fk-f--captcha').forEach(bindField);
    depSelect.addEventListener('change', function () {
      topSelect.setAttribute('data-preset', '');
      fillTopics(true);
    });
    topSelect.addEventListener('change', function () { onTopic(true); });
    qsa(form, 'input[name="reply_channel"]').forEach(function (radio) {
      radio.addEventListener('change', syncReplyChannel);
    });
    var privacy = form.querySelector('[data-field-key="__privacy"] input');
    if (privacy) privacy.addEventListener('change', function () { setError(privacy.closest('[data-field-key]'), ''); });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      submit();
    });
    var again = form.querySelector('[data-done-again]');
    if (again) again.addEventListener('click', function () { window.location.reload(); });

    fillTopics(false);
    form.classList.add('is-ready');
    reveal();
  }

  function boot() {
    qsa(document, 'form[data-fk-simple]').forEach(init);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
  window.fkSimple = { init: init };
})();
