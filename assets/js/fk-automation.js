/**
 * Feuer-Kontaktform – Automatisierung: rules, canned responses, business
 * hours with out-of-office reply, deadlines and clean-up timers, customer
 * status page and notification channels. Plain wp.element without JSX.
 */
(function (ui) {
  'use strict';
  if (!ui) { return; }

  var h = ui.h;
  var el = ui.el;
  var useState = el.useState;
  var useEffect = el.useEffect;
  var Icon = ui.Icon;

  var TABS = [
    ['rules', 'Regeln'], ['canned', 'Textbausteine'], ['hours', 'Bürozeiten & Abwesenheit'],
    ['timers', 'Fristen & Aufräumen'], ['status', 'Statusseite für Absender'], ['channels', 'Benachrichtigungen']
  ];
  var DAYS = [[1, 'Mo'], [2, 'Di'], [3, 'Mi'], [4, 'Do'], [5, 'Fr'], [6, 'Sa'], [7, 'So']];
  var PRIORITY_LABELS = { urgent: 'Dringend', high: 'Hoch', normal: 'Normal', low: 'Niedrig' };

  function clone(value) { return JSON.parse(JSON.stringify(value)); }

  /** Lets the card shrink and drop out before it leaves the draft. */
  function discardThen(event, selector, done) {
    var node = event.currentTarget.closest(selector);
    var m = ui.motion();
    if (m && node) { m.discard(node).then(done); } else { done(); }
  }
  function uid() { return 'n' + Math.random().toString(36).slice(2, 10); }

  function Field(props) {
    return h('div', { className: 'fk-field' + (props.className ? ' ' + props.className : '') },
      h('label', { className: 'fk-label', htmlFor: props.id }, props.label),
      props.children,
      props.hint ? h('span', { className: 'fk-hint' }, props.hint) : null);
  }

  function Toggle(props) {
    return h('label', { className: 'fk-checkbox' },
      h('input', { type: 'checkbox', checked: !!props.checked, onChange: function (e) { props.onChange(e.target.checked); } }),
      props.label);
  }

  function NumberField(props) {
    return h(Field, { id: props.id, label: props.label, hint: props.hint },
      h('input', { id: props.id, className: 'fk-input fk-input--short', type: 'number', min: 0, max: props.max || 3650, value: props.value,
        onChange: function (e) { props.onChange(parseInt(e.target.value, 10) || 0); } }));
  }

  /* ---------------- Rules ---------------- */

  function valueInput(kind, value, onChange, meta, label) {
    var common = { className: 'fk-select', value: value, 'aria-label': label, onChange: function (e) { onChange(e.target.value); } };
    if (kind === 'department_id') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), (meta.departments || []).map(function (d) { return h('option', { key: d.id, value: String(d.id) }, d.name); }));
    }
    if (kind === 'topic_id') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), (meta.topics || []).map(function (t) {
        var dep = (meta.departments || []).filter(function (d) { return d.id === t.department_id; })[0];
        return h('option', { key: t.id, value: String(t.id) }, (dep ? dep.name + ' › ' : '') + t.title);
      }));
    }
    if (kind === 'set_priority') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), Object.keys(PRIORITY_LABELS).map(function (k) { return h('option', { key: k, value: k }, PRIORITY_LABELS[k]); }));
    }
    if (kind === 'assign') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), (meta.users || []).map(function (u) { return h('option', { key: u.id, value: String(u.id) }, u.name); }));
    }
    if (kind === 'set_status') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), Object.keys(meta.statusOptions || {}).map(function (k) { return h('option', { key: k, value: k }, meta.statusOptions[k]); }));
    }
    if (kind === 'origin') {
      return h('select', common, h('option', { value: '' }, '– wählen –'), Object.keys(meta.origins || {}).map(function (k) { return h('option', { key: k, value: k }, meta.origins[k]); }));
    }
    return h('input', { className: 'fk-input', value: value, 'aria-label': label, onChange: function (e) { onChange(e.target.value); } });
  }

  function RuleEditor(props) {
    var rule = props.rule;
    var o = props.options;
    var meta = props.meta;
    function set(patch) { props.onChange(Object.assign({}, rule, patch)); }
    function setCondition(i, patch) {
      var list = rule.conditions.slice();
      list[i] = Object.assign({}, list[i], patch);
      if (patch.field) { list[i].value = ''; if (['department_id', 'topic_id', 'origin'].indexOf(patch.field) !== -1) { list[i].operator = 'equals'; } }
      set({ conditions: list });
    }
    function setAction(i, patch) {
      var list = rule.actions.slice();
      list[i] = Object.assign({}, list[i], patch);
      if (patch.type) { list[i].value = ''; }
      set({ actions: list });
    }

    return h('div', { className: 'fk-card fk-auto__rule' + (rule.enabled ? '' : ' is-disabled') },
      h('div', { className: 'fk-card__header' },
        h('div', { className: 'fk-row' },
          h('input', { className: 'fk-input fk-auto__rule-name', value: rule.name, 'aria-label': 'Name der Regel', onChange: function (e) { set({ name: e.target.value }); } }),
          h(Toggle, { label: 'Aktiv', checked: rule.enabled, onChange: function (v) { set({ enabled: v }); } })),
        h('div', { className: 'fk-row' },
          h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--icon', disabled: props.first, onClick: function () { props.onMove(-1); }, 'aria-label': 'Nach oben' }, h(Icon, { name: 'arrow-up-alt2' })),
          h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--icon', disabled: props.last, onClick: function () { props.onMove(1); }, 'aria-label': 'Nach unten' }, h(Icon, { name: 'arrow-down-alt2' })),
          h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm fk-button--danger-text', onClick: function (e) { discardThen(e, '.fk-auto__rule', props.onRemove); } }, h(Icon, { name: 'trash' }), 'Löschen'))),
      h('div', { className: 'fk-card__body fk-stack' },
        h('div', { className: 'fk-row' },
          h('span', null, 'Wenn'),
          h('select', { className: 'fk-select', value: rule.trigger, 'aria-label': 'Auslöser', onChange: function (e) { set({ trigger: e.target.value }); } },
            Object.keys(o.triggers).map(function (k) { return h('option', { key: k, value: k }, o.triggers[k]); })),
          h('span', null, 'und'),
          h('select', { className: 'fk-select', value: rule.match, 'aria-label': 'Verknüpfung', onChange: function (e) { set({ match: e.target.value }); } },
            h('option', { value: 'all' }, 'alle Bedingungen'), h('option', { value: 'any' }, 'mindestens eine Bedingung')),
          h('span', null, 'zutreffen:')),
        rule.conditions.length ? h('ul', { className: 'fk-auto__list' }, rule.conditions.map(function (c, i) {
          return h('li', { key: i, className: 'fk-row' },
            h('select', { className: 'fk-select', value: c.field, 'aria-label': 'Feld', onChange: function (e) { setCondition(i, { field: e.target.value }); } },
              Object.keys(o.fields).map(function (k) { return h('option', { key: k, value: k }, o.fields[k]); })),
            h('select', { className: 'fk-select', value: c.operator, 'aria-label': 'Vergleich', onChange: function (e) { setCondition(i, { operator: e.target.value }); } },
              Object.keys(o.operators).map(function (k) { return h('option', { key: k, value: k }, o.operators[k]); })),
            valueInput(c.field, c.value, function (v) { setCondition(i, { value: v }); }, meta, 'Wert'),
            h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--icon', 'aria-label': 'Bedingung entfernen', onClick: function () { set({ conditions: rule.conditions.filter(function (_, j) { return j !== i; }) }); } }, h(Icon, { name: 'no-alt' })));
        })) : h('p', { className: 'fk-hint' }, 'Ohne Bedingung gilt die Regel für jede Anfrage.'),
        h('div', null, h('button', { type: 'button', className: 'fk-button fk-button--sm', onClick: function () { set({ conditions: rule.conditions.concat([{ field: 'subject', operator: 'contains', value: '' }]) }); } }, h(Icon, { name: 'plus-alt2' }), 'Bedingung')),
        h('p', { className: 'fk-heading' }, 'Dann:'),
        h('ul', { className: 'fk-auto__list' }, rule.actions.map(function (a, i) {
          return h('li', { key: i, className: 'fk-row' },
            h('select', { className: 'fk-select', value: a.type, 'aria-label': 'Aktion', onChange: function (e) { setAction(i, { type: e.target.value }); } },
              Object.keys(o.actions).map(function (k) { return h('option', { key: k, value: k }, o.actions[k]); })),
            valueInput(a.type, a.value, function (v) { setAction(i, { value: v }); }, meta, 'Wert der Aktion'),
            h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--icon', 'aria-label': 'Aktion entfernen', onClick: function () { set({ actions: rule.actions.filter(function (_, j) { return j !== i; }) }); } }, h(Icon, { name: 'no-alt' })));
        })),
        h('div', null, h('button', { type: 'button', className: 'fk-button fk-button--sm', onClick: function () { set({ actions: rule.actions.concat([{ type: 'add_tag', value: '' }]) }); } }, h(Icon, { name: 'plus-alt2' }), 'Aktion')),
        h(Toggle, { label: 'Danach keine weiteren Regeln anwenden', checked: rule.stop, onChange: function (v) { set({ stop: v }); } })));
  }

  function RulesTab(props) {
    var rules = props.settings.rules;
    function update(list) { props.onChange({ rules: list }); }
    function move(i, dir) {
      var list = rules.slice();
      var item = list.splice(i, 1)[0];
      list.splice(i + dir, 0, item);
      update(list);
    }
    return h('div', { className: 'fk-stack' },
      h('p', { className: 'fk-muted' }, 'Regeln laufen von oben nach unten, wenn eine Anfrage eingeht oder der Absender antwortet. Jede Änderung steht im Verlauf der Anfrage. Regeln ohne gültige Aktion werden beim Speichern entfernt.'),
      rules.length ? rules.map(function (rule, i) {
        return h(RuleEditor, {
          key: rule.id, rule: rule, options: props.options, meta: props.meta, first: i === 0, last: i === rules.length - 1,
          onChange: function (next) { var list = rules.slice(); list[i] = next; update(list); },
          onRemove: function () { var id = rule.id; update(rules.filter(function (x) { return x.id !== id; })); },
          onMove: function (dir) { move(i, dir); }
        });
      }) : h(ui.Empty, { icon: 'randomize', title: 'Noch keine Regeln', text: 'Zum Beispiel: Betreff enthält „Spende“ → Schlagwort „spende“ und zuweisen an die Kasse.' }),
      h('div', null, h('button', { type: 'button', className: 'fk-button', onClick: function () {
        update(rules.concat([{ id: uid(), name: 'Neue Regel', enabled: true, trigger: 'ticket_created', match: 'all', conditions: [{ field: 'subject', operator: 'contains', value: '' }], actions: [{ type: 'add_tag', value: '' }], stop: false }]));
      } }, h(Icon, { name: 'plus-alt2' }), 'Regel hinzufügen')));
  }

  /* ---------------- Canned responses ---------------- */

  function CannedTab(props) {
    var items = props.settings.canned_responses;
    function update(list) { props.onChange({ canned_responses: list }); }
    return h('div', { className: 'fk-stack' },
      h('p', { className: 'fk-muted' }, 'Textbausteine stehen im Ticket-Desk beim Antworten zur Auswahl. Platzhalter: {name}, {ticket_code}, {subject}, {department}, {site_name}, {status_url}.'),
      items.map(function (item, i) {
        return h('div', { key: item.id, className: 'fk-card' },
          h('div', { className: 'fk-card__body fk-stack' },
            h(Field, { id: 'fk-canned-title-' + i, label: 'Titel' },
              h('input', { id: 'fk-canned-title-' + i, className: 'fk-input', value: item.title, onChange: function (e) { var l = items.slice(); l[i] = Object.assign({}, item, { title: e.target.value }); update(l); } })),
            h(Field, { id: 'fk-canned-body-' + i, label: 'Text' },
              h('textarea', { id: 'fk-canned-body-' + i, className: 'fk-textarea', rows: 5, value: item.body, onChange: function (e) { var l = items.slice(); l[i] = Object.assign({}, item, { body: e.target.value }); update(l); } })),
            h('div', null, h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm fk-button--danger-text', onClick: function (e) { var id = item.id; discardThen(e, '.fk-card', function () { update(items.filter(function (x) { return x.id !== id; })); }); } }, h(Icon, { name: 'trash' }), 'Löschen'))));
      }),
      h('div', null, h('button', { type: 'button', className: 'fk-button', onClick: function () { update(items.concat([{ id: uid(), title: '', body: '' }])); } }, h(Icon, { name: 'plus-alt2' }), 'Textbaustein hinzufügen')));
  }

  /* ---------------- Business hours ---------------- */

  function HoursTab(props) {
    var s = props.settings;
    var hours = s.business_hours;
    var ooo = s.out_of_office;
    function setHours(patch) { props.onChange({ business_hours: Object.assign({}, hours, patch) }); }
    function setOoo(patch) { props.onChange({ out_of_office: Object.assign({}, ooo, patch) }); }
    var textState = useState((s.holidays || []).join('\n'));
    var holidaysText = textState[0];
    var setHolidaysText = textState[1];

    return h('div', { className: 'fk-stack' },
      h('div', { className: 'fk-card' }, h('div', { className: 'fk-card__body fk-stack' },
        h(Toggle, { label: 'Bürozeiten verwenden', checked: hours.enabled, onChange: function (v) { setHours({ enabled: v }); } }),
        h('p', { className: 'fk-hint' }, 'Mit Bürozeiten zählen Antwortfristen nur während dieser Zeiten. Ohne Bürozeiten zählt jede Stunde.'),
        h('fieldset', { className: 'fk-auto__days', disabled: !hours.enabled },
          h('legend', { className: 'fk-label' }, 'Arbeitstage'),
          DAYS.map(function (d) {
            var on = hours.days.indexOf(d[0]) !== -1;
            return h(Toggle, { key: d[0], label: d[1], checked: on, onChange: function () {
              setHours({ days: on ? hours.days.filter(function (x) { return x !== d[0]; }) : hours.days.concat([d[0]]).sort() });
            } });
          })),
        h('div', { className: 'fk-row' },
          h(Field, { id: 'fk-hours-start', label: 'Beginn' }, h('input', { id: 'fk-hours-start', type: 'time', className: 'fk-input', value: hours.start, disabled: !hours.enabled, onChange: function (e) { setHours({ start: e.target.value }); } })),
          h(Field, { id: 'fk-hours-end', label: 'Ende' }, h('input', { id: 'fk-hours-end', type: 'time', className: 'fk-input', value: hours.end, disabled: !hours.enabled, onChange: function (e) { setHours({ end: e.target.value }); } }))),
        h(Field, { id: 'fk-holidays', label: 'Feiertage und Schließtage', hint: 'Ein Datum pro Zeile im Format JJJJ-MM-TT, z. B. 2026-12-24.' },
          h('textarea', { id: 'fk-holidays', className: 'fk-textarea', rows: 4, value: holidaysText, disabled: !hours.enabled,
            onChange: function (e) { setHolidaysText(e.target.value); props.onChange({ holidays: e.target.value.split(/\s+/).filter(Boolean) }); } })))),
      h('div', { className: 'fk-card' }, h('div', { className: 'fk-card__body fk-stack' },
        h(Toggle, { label: 'Abwesenheitsnotiz außerhalb der Bürozeiten senden', checked: ooo.enabled, onChange: function (v) { setOoo({ enabled: v }); } }),
        !hours.enabled && ooo.enabled ? h(ui.Notice, { tone: 'warning' }, 'Die Abwesenheitsnotiz wird nur verschickt, wenn Bürozeiten eingeschaltet sind.') : null,
        h(Field, { id: 'fk-ooo-subject', label: 'Betreff' }, h('input', { id: 'fk-ooo-subject', className: 'fk-input', value: ooo.subject, onChange: function (e) { setOoo({ subject: e.target.value }); } })),
        h(Field, { id: 'fk-ooo-body', label: 'Text', hint: 'Platzhalter: {name}, {ticket_code}, {subject}, {department}, {site_name}, {status_url}.' },
          h('textarea', { id: 'fk-ooo-body', className: 'fk-textarea', rows: 8, value: ooo.body, onChange: function (e) { setOoo({ body: e.target.value }); } })),
        h(NumberField, { id: 'fk-ooo-limit', label: 'Höchstens automatische Antworten je Absender und Tag', max: 50, value: s.auto_reply_limit_per_day,
          hint: 'Schützt vor Endlosschleifen mit anderen Abwesenheitsnotizen. 0 schaltet die Notiz ab.',
          onChange: function (v) { props.onChange({ auto_reply_limit_per_day: v }); } }))));
  }

  /* ---------------- Timers ---------------- */

  function TimersTab(props) {
    var s = props.settings;
    function setSla(key, value) { var sla = Object.assign({}, s.sla_hours); sla[key] = value; props.onChange({ sla_hours: sla }); }
    return h('div', { className: 'fk-stack' },
      h('div', { className: 'fk-card' },
        h('div', { className: 'fk-card__header' }, h('h2', { className: 'fk-heading' }, 'Antwortfrist für die erste Antwort')),
        h('div', { className: 'fk-card__body fk-stack' },
          h('p', { className: 'fk-hint' }, 'In Stunden je Priorität. 0 = keine Frist. Gilt für neue Anfragen.'),
          h('div', { className: 'fk-row fk-auto__sla' }, Object.keys(PRIORITY_LABELS).map(function (key) {
            return h(NumberField, { key: key, id: 'fk-sla-' + key, label: PRIORITY_LABELS[key], max: 2000, value: s.sla_hours[key], onChange: function (v) { setSla(key, v); } });
          })),
          h(Toggle, { label: 'Bei überschrittener Frist benachrichtigen (zuständige Person, sonst Benachrichtigungsliste)', checked: s.overdue_alerts, onChange: function (v) { props.onChange({ overdue_alerts: v }); } }))),
      h('div', { className: 'fk-card' },
        h('div', { className: 'fk-card__header' }, h('h2', { className: 'fk-heading' }, 'Automatisch aufräumen')),
        h('div', { className: 'fk-card__body fk-stack' },
          h('p', { className: 'fk-hint' }, 'Läuft stündlich. 0 schaltet den jeweiligen Schritt ab.'),
          h(NumberField, { id: 'fk-auto-close', label: '„Wartet auf Rückmeldung“ nach so vielen Tagen ohne Antwort als erledigt markieren', max: 365, value: s.auto_close_pending_days, onChange: function (v) { props.onChange({ auto_close_pending_days: v }); } }),
          h(NumberField, { id: 'fk-auto-archive', label: 'Erledigte Anfragen nach so vielen Tagen archivieren', value: s.auto_archive_resolved_days, onChange: function (v) { props.onChange({ auto_archive_resolved_days: v }); } }),
          h(NumberField, { id: 'fk-purge', label: 'Papierkorb nach so vielen Tagen endgültig leeren', value: s.purge_trash_days, hint: 'Endgültig gelöschte Anfragen lassen sich nicht wiederherstellen.', onChange: function (v) { props.onChange({ purge_trash_days: v }); } }))));
  }

  /* ---------------- Status page ---------------- */

  function StatusTab(props) {
    var sp = props.settings.status_page;
    var pagesState = useState(null);
    var pages = pagesState[0];
    var setPages = pagesState[1];
    useEffect(function () {
      window.wp.apiFetch({ path: '/wp/v2/pages?per_page=100&status=publish&_fields=id,title' })
        .then(setPages).catch(function () { setPages([]); });
    }, []);
    function set(patch) { props.onChange({ status_page: Object.assign({}, sp, patch) }); }

    return h('div', { className: 'fk-card' }, h('div', { className: 'fk-card__body fk-stack' },
      h('p', { className: 'fk-muted' }, 'Absender sehen über einen persönlichen Link den Stand ihrer Anfrage und den Verlauf und können direkt antworten. Interne Notizen und Änderungen sehen sie nicht.'),
      h(Toggle, { label: 'Statusseite einschalten', checked: sp.enabled, onChange: function (v) { set({ enabled: v }); } }),
      h(Field, { id: 'fk-status-page', label: 'Seite mit dem Shortcode [feuer-kontaktform-status]',
        hint: sp.page_id ? 'Adresse: ' + (props.statusPageUrl || '–') : 'Ohne eigene Seite wird eine schlichte Ersatzseite verwendet: ' + props.fallbackUrl },
        h('select', { id: 'fk-status-page', className: 'fk-select', value: String(sp.page_id || 0), onChange: function (e) { set({ page_id: parseInt(e.target.value, 10) || 0 }); } },
          h('option', { value: '0' }, '– keine eigene Seite (Ersatzseite) –'),
          (pages || []).map(function (p) { return h('option', { key: p.id, value: String(p.id) }, (p.title && p.title.rendered) || ('Seite ' + p.id)); }))),
      h(Toggle, { label: 'Absender dürfen über die Statusseite antworten', checked: sp.allow_reply, onChange: function (v) { set({ allow_reply: v }); } }),
      h('p', { className: 'fk-hint' }, 'Der Link steht automatisch in jeder Antwort aus dem Ticket-Desk. In Autoantworten der Themen können Sie {{status_url}} einsetzen, in Textbausteinen und der Abwesenheitsnotiz {status_url}.')));
  }

  /* ---------------- Channels (own save) ---------------- */

  function ChannelsTab() {
    var state = useState(null);
    var channels = state[0];
    var setChannels = state[1];
    var busyState = useState(false);
    var busy = busyState[0];
    var setBusy = busyState[1];
    useEffect(function () { ui.api('/notification-channels').then(setChannels).catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); }); }, []);
    if (!channels) { return h('p', { className: 'fk-muted' }, 'Wird geladen …'); }

    var push = channels.webpush;
    var signal = channels.signal;
    function setSignal(patch) { setChannels(Object.assign({}, channels, { signal: Object.assign({}, signal, patch) })); }
    function save() {
      setBusy(true);
      ui.api('/notification-channels', { method: 'POST', data: { channels: { webpush: { enabled: push.enabled }, signal: { enabled: signal.configured_enabled, api_url: signal.api_url, sender: signal.sender, accepted_risk: signal.accepted_risk } } } })
        .then(function (next) { setChannels(next); ui.toast('Kanäle gespeichert'); })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(false); });
    }

    return h('div', { className: 'fk-stack' },
      h('p', { className: 'fk-muted' }, 'Hier schalten Sie Kanäle für die ganze Website ein. Was jede Person bekommt, stellt sie selbst unter „Meine Benachrichtigungen“ im Ticket-Desk ein. E-Mail und Telegram (Kontaktform → Telegram) sind immer verfügbar.'),
      h('div', { className: 'fk-card' },
        h('div', { className: 'fk-card__header' }, h('h2', { className: 'fk-heading' }, 'Browser-Benachrichtigungen (Web-Push)')),
        h('div', { className: 'fk-card__body fk-stack' },
          !push.supported ? h(ui.Notice, { tone: 'warning' }, 'Auf diesem Server fehlt die nötige OpenSSL-Unterstützung (PHP 8.1 mit OpenSSL und AES-GCM).') : null,
          h(Toggle, { label: 'Web-Push einschalten', checked: push.enabled, onChange: function (v) { setChannels(Object.assign({}, channels, { webpush: Object.assign({}, push, { enabled: v }) })); } }),
          h('p', { className: 'fk-hint' }, 'Kostenlos und ohne fremdes Konto. Jede Person muss die Freigabe im Browser erlauben. Ist der Browser geschlossen, kommt die Nachricht erst beim nächsten Start (bis zu 24 Stunden später). Die Website muss über HTTPS laufen. Beim ersten Einschalten werden eigene Schlüssel (VAPID) erzeugt.'))),
      h('div', { className: 'fk-card' },
        h('div', { className: 'fk-card__header' }, h('h2', { className: 'fk-heading' }, 'Signal (inoffiziell)')),
        h('div', { className: 'fk-card__body fk-stack' },
          h(ui.Notice, { tone: 'warning' }, h('strong', null, 'Risiko: '), signal.risk_text),
          h(Toggle, { label: 'Ich habe das Risiko verstanden', checked: signal.accepted_risk, onChange: function (v) { setSignal({ accepted_risk: v, configured_enabled: v ? signal.configured_enabled : false }); } }),
          h(Toggle, { label: 'Signal-Benachrichtigungen einschalten', checked: signal.configured_enabled, onChange: function (v) { setSignal({ configured_enabled: v }); } }),
          h(Field, { id: 'fk-signal-url', label: 'Adresse des signal-cli-REST-Servers', hint: 'Zum Beispiel http://127.0.0.1:8080 (Docker-Image bbernhard/signal-cli-rest-api). Der Server muss vom WordPress-Server aus erreichbar sein.' },
            h('input', { id: 'fk-signal-url', className: 'fk-input', value: signal.api_url, disabled: !signal.accepted_risk, onChange: function (e) { setSignal({ api_url: e.target.value }); } })),
          h(Field, { id: 'fk-signal-sender', label: 'Absendernummer (im signal-cli registriert)', hint: 'Im internationalen Format, z. B. +4915112345678.' },
            h('input', { id: 'fk-signal-sender', className: 'fk-input', type: 'tel', value: signal.sender, disabled: !signal.accepted_risk, onChange: function (e) { setSignal({ sender: e.target.value }); } })),
          h('p', { className: 'fk-hint' }, signal.enabled ? 'Signal ist bereit.' : 'Signal ist nicht aktiv. Nötig sind: Risiko bestätigt, eingeschaltet, gültige Adresse und Absendernummer.'))),
      h('div', null, h('button', { type: 'button', className: 'fk-button fk-button--primary', disabled: busy, onClick: save }, busy ? 'Wird gespeichert …' : 'Kanäle speichern')));
  }

  /* ---------------- App ---------------- */

  function App() {
    var tabState = useState(TABS.some(function (t) { return t[0] === ui.urlParam('bereich'); }) ? ui.urlParam('bereich') : 'rules');
    var tab = tabState[0];
    var setTab = tabState[1];
    var loadState = useState({ loading: true, error: '', payload: null });
    var load = loadState[0];
    var setLoad = loadState[1];
    var draftState = useState(null);
    var draft = draftState[0];
    var setDraft = draftState[1];
    var metaState = useState({});
    var meta = metaState[0];
    var setMeta = metaState[1];
    var busyState = useState(false);
    var busy = busyState[0];
    var setBusy = busyState[1];
    var dirtyState = useState(false);
    var dirty = dirtyState[0];
    var setDirty = dirtyState[1];

    useEffect(function () {
      Promise.all([ui.api('/desk-settings'), ui.api('/meta')]).then(function (results) {
        setLoad({ loading: false, error: '', payload: results[0] });
        setDraft(clone(results[0].settings));
        setMeta(results[1]);
      }).catch(function (e) { setLoad({ loading: false, error: ui.errorMessage(e), payload: null }); });
    }, []);

    useEffect(function () {
      function warn(event) { if (dirty) { event.preventDefault(); event.returnValue = ''; } }
      window.addEventListener('beforeunload', warn);
      return function () { window.removeEventListener('beforeunload', warn); };
    }, [dirty]);

    var tabsRef = el.useRef(null);
    ui.useTabIndicator(tabsRef, tab + (draft ? ':ready' : ''));
    function change(patch) { setDraft(function (current) { return Object.assign({}, current, patch); }); setDirty(true); }
    function selectTab(key) { setTab(key); ui.setUrlParams({ bereich: key === 'rules' ? '' : key }); }

    function save() {
      setBusy(true);
      ui.api('/desk-settings', { method: 'POST', data: { settings: draft } })
        .then(function (payload) {
          var removed = (draft.rules.length - payload.settings.rules.length) + (draft.canned_responses.length - payload.settings.canned_responses.length);
          setLoad({ loading: false, error: '', payload: payload });
          setDraft(clone(payload.settings));
          setDirty(false);
          ui.toast(removed > 0 ? 'Gespeichert. ' + removed + ' unvollständige Einträge wurden entfernt.' : 'Gespeichert');
        })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(false); });
    }

    if (load.error) { return h(ui.Notice, { tone: 'danger' }, load.error); }
    if (!draft) { return h('p', { className: 'fk-muted' }, 'Wird geladen …'); }

    var options = load.payload.options;
    var ruleMeta = { departments: meta.departments, topics: meta.topics, users: meta.users, statusOptions: options.statuses, origins: options.origins };
    var body;
    if (tab === 'rules') { body = h(RulesTab, { settings: draft, options: options, meta: ruleMeta, onChange: change }); }
    else if (tab === 'canned') { body = h(CannedTab, { settings: draft, onChange: change }); }
    else if (tab === 'hours') { body = h(HoursTab, { settings: draft, onChange: change }); }
    else if (tab === 'timers') { body = h(TimersTab, { settings: draft, onChange: change }); }
    else if (tab === 'status') { body = h(StatusTab, { settings: draft, onChange: change, statusPageUrl: load.payload.status_page_url, fallbackUrl: load.payload.fallback_status_url }); }
    else { body = h(ChannelsTab); }

    return h('div', { className: 'fk-auto' },
      h('div', { className: 'fk-title', 'aria-hidden': 'true' }, 'Automatisierung'),
      h('div', { className: 'fk-tabs fk-tabs--scroll', role: 'tablist', 'aria-label': 'Bereiche', ref: tabsRef }, TABS.map(function (t) {
        return h('button', { key: t[0], type: 'button', role: 'tab', id: 'fk-tab-' + t[0], className: 'fk-tab', 'aria-selected': tab === t[0] ? 'true' : 'false', 'aria-controls': 'fk-tabpanel', onClick: function () { selectTab(t[0]); } },
          t[1], t[0] === 'rules' && draft.rules.length ? h('span', { className: 'fk-count' }, draft.rules.length) : null);
      })),
      h('div', { key: 'panel-' + tab, id: 'fk-tabpanel', role: 'tabpanel', 'aria-labelledby': 'fk-tab-' + tab, className: 'fk-auto__panel fk-view-enter' }, body),
      tab !== 'channels' ? h('div', { className: 'fk-auto__savebar' + (dirty ? ' is-dirty' : '') },
        h('span', { className: 'fk-hint', role: 'status' }, dirty ? 'Ungespeicherte Änderungen' : 'Alle Änderungen gespeichert'),
        h('button', { type: 'button', className: 'fk-button fk-button--primary', disabled: busy || !dirty, onClick: save }, busy ? 'Wird gespeichert …' : 'Speichern')) : null);
  }

  ui.mount(App);
})(window.fkUI);
