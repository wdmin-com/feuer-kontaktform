/**
 * Feuer-Kontaktform – Ticket-Desk (inbox with list, detail and reply).
 * Plain wp.element without JSX, so the plugin needs no build step.
 */
(function (ui) {
  'use strict';
  if (!ui) { return; }

  var h = ui.h;
  var el = ui.el;
  var useState = el.useState;
  var useEffect = el.useEffect;
  var useRef = el.useRef;
  var useCallback = el.useCallback;
  var useLayoutEffect = el.useLayoutEffect;
  var motion = ui.motion;
  /** Where an action sends a ticket in the views navigation. */
  var SEND_TARGET = { trash: 'trash', spam: 'spam', archive: 'archived' };
  var POLL_MS = 30000;
  var Icon = ui.Icon;
  var config = ui.config;
  var canReply = !!(config.user && config.user.canReply);

  var NAV = [
    { key: 'unresolved', label: 'Offen', icon: 'email-alt', query: { view: 'active', status: 'unresolved' } },
    { key: 'mine', label: 'Mir zugewiesen', icon: 'admin-users', query: { view: 'active', status: 'unresolved', assigned: 'me' } },
    { key: 'unassigned', label: 'Nicht zugewiesen', icon: 'groups', query: { view: 'active', status: 'unresolved', assigned: 'none' } },
    { key: 'overdue', label: 'Überfällig', icon: 'clock', query: { view: 'active', overdue: 1 } },
    { key: 'pending', label: 'Wartet auf Rückmeldung', icon: 'format-chat', query: { view: 'active', status: 'pending' } },
    { key: 'resolved', label: 'Erledigt', icon: 'yes-alt', query: { view: 'active', status: 'resolved' } },
    { key: 'all', label: 'Alle aktiven', icon: 'list-view', query: { view: 'active' }, divider: true },
    { key: 'archived', label: 'Archiv', icon: 'archive', query: { view: 'archived' }, countKey: 'archived' },
    { key: 'spam', label: 'Spam', icon: 'shield', query: { view: 'spam' }, countKey: 'spam' },
    { key: 'trash', label: 'Papierkorb', icon: 'trash', query: { view: 'trash' }, countKey: 'trash' }
  ];
  var EMPTY_TEXT = {
    unresolved: ['Alles erledigt', 'Es gibt keine offenen Anfragen.'],
    mine: ['Nichts zu tun', 'Ihnen sind keine offenen Anfragen zugewiesen.'],
    unassigned: ['Alles verteilt', 'Jede offene Anfrage hat eine zuständige Person.'],
    overdue: ['Keine Frist überschritten', 'Alle Anfragen wurden rechtzeitig beantwortet.'],
    pending: ['Keine wartenden Anfragen', 'Hier erscheinen Anfragen, bei denen eine Rückmeldung des Absenders aussteht.'],
    resolved: ['Noch nichts erledigt', ''],
    all: ['Keine Anfragen', ''],
    archived: ['Archiv ist leer', ''],
    spam: ['Kein Spam', ''],
    trash: ['Papierkorb ist leer', 'Anfragen im Papierkorb werden nach der eingestellten Frist endgültig gelöscht.']
  };
  var ACTION_LABELS = {
    open: 'Wieder öffnen', in_progress: 'In Bearbeitung', pending: 'Auf Rückmeldung warten', resolve: 'Erledigt',
    archive: 'Archivieren', unarchive: 'Wiederherstellen', spam: 'Als Spam markieren', unspam: 'Kein Spam',
    trash: 'In den Papierkorb', untrash: 'Wiederherstellen'
  };
  /** Kurze Beschriftung für die Schnellaktionen; der volle Text steht im title. */
  var QUICK_LABELS = { archive: 'Archivieren', spam: 'Spam', trash: 'Papierkorb', unspam: 'Kein Spam', untrash: 'Wiederherstellen', unarchive: 'Wiederherstellen' };
  var ACTION_ICONS = {
    open: 'undo', in_progress: 'hammer', pending: 'format-chat', resolve: 'yes-alt',
    archive: 'archive', unarchive: 'undo', spam: 'shield', unspam: 'undo', trash: 'trash', untrash: 'undo'
  };
  var DONE_LABELS = {
    open: 'wieder geöffnet', in_progress: 'in Bearbeitung', pending: 'wartet auf Rückmeldung', resolve: 'erledigt',
    archive: 'archiviert', unarchive: 'wiederhergestellt', spam: 'als Spam markiert', unspam: 'wiederhergestellt',
    trash: 'in den Papierkorb gelegt', untrash: 'wiederhergestellt'
  };
  var HOLD = { spam: 'unspam', trash: 'untrash', archived: 'unarchive' };
  var STATUS_ACTION = { open: 'open', in_progress: 'in_progress', pending: 'pending', resolved: 'resolve' };

  /** Actions that bring a ticket back to its previous status. */
  function undoActions(previous, next) {
    if (HOLD[next]) {
      var steps = [HOLD[next]];
      if (HOLD[previous] && previous !== next) { steps.push({ spam: 'spam', trash: 'trash', archived: 'archive' }[previous]); }
      return steps;
    }
    if (HOLD[previous]) { return [{ spam: 'spam', trash: 'trash', archived: 'archive' }[previous]]; }
    return STATUS_ACTION[previous] ? [STATUS_ACTION[previous]] : [];
  }

  function runSequence(id, actions) {
    return actions.reduce(function (promise, action) {
      return promise.then(function () { return ui.api('/tickets/' + id + '/workflow', { method: 'POST', data: { action: action } }); });
    }, Promise.resolve());
  }

  /** Schnellaktionen für einen Status, passend zu den Regeln im Ticket-Service. */
  function quickActions(status) {
    if (HOLD[status]) { return [HOLD[status]].concat(status === 'trash' ? [] : ['trash']); }
    return ['archive', 'spam', 'trash'];
  }

  // Öffnet die Vorschauseite, auf der das Team Links zum Teilen erstellt.
  function shareLink(t, className) {
    if (!t.share_url || t.status === 'spam' || t.status === 'trash') { return null; }
    return h('a', {
      className: className, href: t.share_url, target: '_blank', rel: 'noopener', title: 'Link zum Ansehen erstellen', 'aria-label': 'Teilen: Anfrage ' + t.code,
      onClick: function (e) { e.stopPropagation(); }
    }, h(Icon, { name: 'share' }), 'Teilen');
  }

  /** Absender blockieren oder Blockierung aufheben. */
  function BlockButton(props) {
    var t = props.ticket;
    if (!t.sender || !t.sender.email) { return null; }
    var label = t.blocked ? 'Blockierung aufheben' : 'Kontakt blockieren';
    return h('button', {
      type: 'button', disabled: props.disabled, 'aria-label': label + ': ' + t.sender.email,
      title: t.blocked ? 'Neue Nachrichten kommen wieder normal an' : 'Neue Nachrichten dieser Adresse landen im Spam',
      className: 'fk-button' + (props.className ? ' ' + props.className : '') + (t.blocked ? '' : ' fk-button--danger'),
      onClick: function (e) { e.stopPropagation(); props.onBlock(t.id, !t.blocked, t.status); }
    }, h(Icon, { name: t.blocked ? 'undo' : 'dismiss' }), label);
  }

  /** Aktion als Knopf mit Symbol und Text. */
  function ActionButton(props) {
    var action = props.action;
    var label = props.short ? (QUICK_LABELS[action] || ACTION_LABELS[action]) : ACTION_LABELS[action];
    return h('button', {
      type: 'button', title: ACTION_LABELS[action], disabled: props.disabled,
      'aria-label': props.code ? ACTION_LABELS[action] + ': Anfrage ' + props.code : undefined,
      className: 'fk-button' + (props.className ? ' ' + props.className : '') + (action === 'trash' || action === 'spam' ? ' fk-button--danger' : ''),
      onClick: function (e) { e.stopPropagation(); props.onAction(action); }
    }, h(Icon, { name: ACTION_ICONS[action] }), label);
  }

  /** Drei-Punkte-Knopf; die Aktionen liegen in einem Menü darunter. */
  function MoreMenu(props) {
    var openState = useState(false);
    var open = openState[0];
    var setOpen = openState[1];
    var button = useRef(null);
    var menu = useRef(null);

    useLayoutEffect(function () {
      var panel = menu.current;
      if (!open || !panel || !button.current) { return undefined; }
      // Oberste Ebene: Die scrollende Liste schneidet das Menü nicht ab.
      if (panel.showPopover) { panel.showPopover(); }
      var rect = button.current.getBoundingClientRect();
      var below = rect.bottom + 4;
      var top = below + panel.offsetHeight > window.innerHeight - 8 ? rect.top - 4 - panel.offsetHeight : below;
      panel.style.top = Math.max(8, top) + 'px';
      panel.style.left = Math.max(8, Math.min(rect.right, window.innerWidth - 8) - panel.offsetWidth) + 'px';
      var first = panel.querySelector('button:not(:disabled), a');
      if (first) { first.focus({ preventScroll: true }); }

      function close() { setOpen(false); }
      function outside(e) { if (!panel.contains(e.target) && !button.current.contains(e.target)) { close(); } }
      document.addEventListener('pointerdown', outside, true);
      window.addEventListener('scroll', close, true);
      window.addEventListener('resize', close);
      return function () {
        document.removeEventListener('pointerdown', outside, true);
        window.removeEventListener('scroll', close, true);
        window.removeEventListener('resize', close);
      };
    }, [open]);

    function onKeyDown(e) {
      if (!open) { return; }
      // Tastenkürzel des Ticket-Desks gelten nicht, solange das Menü offen ist.
      e.stopPropagation();
      if (e.key === 'Escape') {
        e.preventDefault();
        setOpen(false);
        button.current.focus();
      } else if (e.key === 'Tab') {
        setOpen(false);
        button.current.focus();
      } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        var items = Array.prototype.slice.call(menu.current.querySelectorAll('button:not(:disabled), a'));
        var next = items.indexOf(document.activeElement) + (e.key === 'ArrowDown' ? 1 : -1);
        if (items.length) { items[(next + items.length) % items.length].focus(); }
      }
    }

    return h('div', { className: 'fk-more' + (open ? ' is-open' : '') + (props.className ? ' ' + props.className : ''), onClick: function (e) { e.stopPropagation(); }, onKeyDown: onKeyDown },
      h('button', {
        type: 'button', ref: button, className: 'fk-button fk-button--ghost fk-button--icon fk-more__button', title: 'Aktionen',
        'aria-label': 'Aktionen für Anfrage ' + props.code, 'aria-expanded': open ? 'true' : 'false',
        onClick: function () { setOpen(!open); }
      }, h(Icon, { name: 'ellipsis' })),
      open ? h('div', { ref: menu, popover: 'manual', className: 'fk-more__menu', role: 'group', 'aria-label': 'Aktionen für Anfrage ' + props.code, onClickCapture: function () { setOpen(false); } }, props.children) : null);
  }

  function StatusBadge(props) {
    return h('span', { className: 'fk-badge fk-badge--dot fk-status--' + props.status }, props.label);
  }

  function PriorityLabel(props) {
    if (!props.priority) { return null; }
    return h('span', { className: 'fk-priority fk-priority--' + props.priority }, props.label);
  }

  /* ------------------------------------------------------------------ */
  /* List                                                               */
  /* ------------------------------------------------------------------ */

  function TicketRow(props) {
    var t = props.ticket;
    return h('div', {
      className: 'fk-ticket-row fk-desk-row' + (t.awaiting_reply ? ' is-unread' : ''),
      'aria-current': props.current ? 'true' : undefined,
      role: 'option',
      'aria-selected': props.current ? 'true' : 'false',
      id: 'fk-row-' + t.id,
      'data-flip-key': t.id,
      onClick: function () { props.onOpen(t.id); }
    },
      canReply ? h('label', { className: 'fk-checkbox fk-desk-row__check', onClick: function (e) { e.stopPropagation(); } },
        h('input', { type: 'checkbox', checked: props.selected, onChange: function () { props.onToggle(t.id); }, 'aria-label': 'Anfrage ' + t.code + ' auswählen' })) : h('span'),
      h('div', { className: 'fk-desk-row__main' },
        h('div', { className: 'fk-ticket-row__subject' },
          t.priority !== 'normal' ? h('span', { className: 'fk-priority fk-priority--' + t.priority, title: 'Priorität: ' + (t.priority_label || t.priority) },
            h('span', { className: 'screen-reader-text' }, 'Priorität ' + (t.priority_label || t.priority) + ': ')) : null,
          h('span', { className: 'fk-mono fk-muted' }, '#' + t.code), ' ',
          t.subject || '(ohne Betreff)'),
        t.excerpt ? h('p', { className: 'fk-desk-row__preview' }, t.excerpt) : null,
        h('div', { className: 'fk-ticket-row__meta' },
          h('span', { className: 'fk-desk-row__who' }, (t.sender.name || t.sender.email) + (t.department.name ? ' · ' + t.department.name : '')),
          h(StatusBadge, { status: t.status, label: t.status_label }),
          t.awaiting_reply && t.first_response_at ? h('span', { className: 'fk-badge fk-badge--info' }, 'Neue Nachricht') : null,
          t.overdue ? h('span', { className: 'fk-badge fk-badge--danger' }, 'Überfällig') : null,
          t.assigned_user ? h(ui.Avatar, { name: t.assigned_user.name }) : null)),
      h('div', { className: 'fk-desk-row__side' },
        h('span', { className: 'fk-ticket-row__time', title: ui.formatDate(t.updated_at) }, ui.shortTime(t.updated_at)),
        canReply ? h(MoreMenu, { code: t.code },
        HOLD[t.status] ? null : h('button', {
          type: 'button', className: 'fk-button', 'aria-label': 'Antworten: Anfrage ' + t.code,
          onClick: function (e) { e.stopPropagation(); props.onReply(t.id); }
        }, h(Icon, { name: 'email' }), 'Antworten'),
        quickActions(t.status).map(function (action) {
          return h(ActionButton, { key: action, action: action, short: true, code: t.code, disabled: props.busy, onAction: function (a) { props.onAction(t.id, a, t.status); } });
        }),
        shareLink(t, 'fk-button'),
        h(BlockButton, { ticket: t, disabled: props.busy, onBlock: props.onBlock })) : null));
  }

  function SkeletonRows() {
    var rows = [];
    for (var i = 0; i < 6; i++) {
      rows.push(h('div', { key: i, className: 'fk-desk-skeleton' },
        h('span', { className: 'fk-skeleton', style: { width: (55 + (i * 7) % 35) + '%' } }),
        h('span', { className: 'fk-skeleton', style: { width: '35%' } })));
    }
    return h('div', { 'aria-hidden': 'true' }, rows);
  }

  function BulkBar(props) {
    var view = props.view;
    var actions = HOLD[view]
      ? [HOLD[view]].concat(view === 'trash' ? [] : ['trash'])
      : ['resolve', 'in_progress', 'pending', 'archive', 'spam', 'trash'];
    return h('div', { className: 'fk-desk-bulk', role: 'toolbar', 'aria-label': 'Aktionen für ausgewählte Anfragen' },
      h('strong', null, props.count + ' ausgewählt'),
      actions.map(function (action) {
        return h(ActionButton, { key: action, action: action, className: 'fk-button--sm', disabled: props.busy, onAction: props.onAction });
      }),
      h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm', onClick: props.onClear }, 'Auswahl aufheben'));
  }

  /* ------------------------------------------------------------------ */
  /* Detail                                                             */
  /* ------------------------------------------------------------------ */

  function eventText(event, meta) {
    var d = event.data || {};
    var statuses = (meta && meta.statuses) || {};
    var priorities = (meta && meta.priorities) || {};
    if (event.type === 'status') {
      if (d.reason === 'customer_reply') { return 'Automatisch wieder geöffnet, weil der Absender geantwortet hat'; }
      if (d.reason && String(d.reason).indexOf('automation_') === 0) { return 'Automatisch: ' + (statuses[d.to] || d.to); }
      return 'Status: ' + (statuses[d.from] || d.from || '–') + ' → ' + (statuses[d.to] || d.to);
    }
    if (event.type === 'priority') { return 'Priorität: ' + (priorities[d.from] || d.from) + ' → ' + (priorities[d.to] || d.to); }
    if (event.type === 'tags') {
      var parts = [];
      if (d.added && d.added.length) { parts.push('+' + d.added.join(', +')); }
      if (d.removed && d.removed.length) { parts.push('−' + d.removed.join(', −')); }
      return 'Schlagwörter ' + parts.join(' ');
    }
    if (event.type === 'department') { return 'Abteilung: ' + (d.from || '–') + ' → ' + (d.to || '–'); }
    if (event.type === 'department_notified') { return d.success ? 'Abteilung ' + d.department + ' benachrichtigt' : 'Benachrichtigung an ' + d.department + ' fehlgeschlagen'; }
    if (event.type === 'assigned') { return d.user_name ? 'Zugewiesen an ' + d.user_name : 'Zuständigkeit entfernt'; }
    if (event.type === 'rule') { return 'Regel angewendet: ' + (d.name || '') + (d.changes && d.changes.length ? ' (' + d.changes.join(', ') + ')' : ''); }
    if (event.type === 'auto_reply') {
      if (d.skipped) { return 'Keine automatische Antwort: Tageslimit für diesen Absender erreicht'; }
      return 'Automatische Antwort gesendet' + (d.kind === 'out_of_office' ? ' (außerhalb der Bürozeiten)' : '');
    }
    if (event.type === 'overdue') { return 'Antwortfrist überschritten – Team benachrichtigt'; }
    if (event.type === 'customer_portal') { return 'Absender hat über die Statusseite geantwortet'; }
    return event.type;
  }

  function Timeline(props) {
    var t = props.ticket;
    var showEvents = props.showEvents;
    var attachmentsByMessage = {};
    var loose = [];
    (t.attachments || []).forEach(function (a) {
      if (a.message_id) { (attachmentsByMessage[a.message_id] = attachmentsByMessage[a.message_id] || []).push(a); } else { loose.push(a); }
    });
    var items = [];
    (t.messages || []).forEach(function (m) { items.push({ kind: 'message', at: m.created_at, key: 'm' + m.id, data: m }); });
    (t.notes || []).forEach(function (n) { items.push({ kind: 'note', at: n.created_at, key: 'n' + n.id, data: n }); });
    if (showEvents) { (t.events || []).forEach(function (e) { items.push({ kind: 'event', at: e.created_at, key: 'e' + e.id, data: e }); }); }
    items.sort(function (a, b) { return String(a.at).localeCompare(String(b.at)); });

    function attachmentList(list) {
      if (!list || !list.length) { return null; }
      return h('ul', { className: 'fk-desk-attachments' }, list.map(function (a) {
        return h('li', { key: a.id }, h('a', { href: a.url, target: '_blank', rel: 'noopener' }, h(Icon, { name: 'paperclip' }), a.name), h('span', { className: 'fk-muted' }, ' ' + ui.bytes(a.size)));
      }));
    }

    var listRef = useRef(null);
    var seen = useRef(null);
    useLayoutEffect(function () {
      var m = motion();
      var nodes = listRef.current ? listRef.current.querySelectorAll('[data-key]') : [];
      if (seen.current === null) {
        seen.current = {};
        Array.prototype.forEach.call(nodes, function (node) { seen.current[node.getAttribute('data-key')] = true; });
        return;
      }
      var fresh = [];
      Array.prototype.forEach.call(nodes, function (node) {
        var key = node.getAttribute('data-key');
        if (!seen.current[key]) { seen.current[key] = true; fresh.push(node); }
      });
      fresh.forEach(function (node, i) { if (m) { m.enter(node, { from: 'bottom', noHeight: true, delay: i * 80 }); } });
      var last = fresh[fresh.length - 1];
      if (last && last.scrollIntoView) { last.scrollIntoView({ block: 'nearest', behavior: m && m.reduced() ? 'auto' : 'smooth' }); }
    });

    return h('ol', { className: 'fk-desk-timeline', ref: listRef },
      items.map(function (item) {
        if (item.kind === 'event') {
          return h('li', { key: item.key, 'data-key': item.key, className: 'fk-event' },
            h('span', null, eventText(item.data, props.meta)),
            item.data.actor ? h('span', null, '· ' + item.data.actor.name) : null,
            h('time', { dateTime: item.at, title: ui.formatDate(item.at) }, '· ' + ui.shortTime(item.at)));
        }
        if (item.kind === 'note') {
          var n = item.data;
          return h('li', { key: item.key, 'data-key': item.key, className: 'fk-message fk-message--note' },
            h('div', { className: 'fk-message__head' }, h(ui.Avatar, { name: n.author.name }), h('strong', null, n.author.name || 'Team'),
              h('span', { className: 'fk-badge fk-badge--warning' }, 'Interne Notiz'),
              h('time', { className: 'fk-muted', dateTime: n.created_at }, ui.formatDate(n.created_at))),
            h('div', { className: 'fk-message__body' }, n.body));
        }
        var m = item.data;
        var outbound = m.direction === 'outbound';
        var name = m.author_name || (outbound ? config.siteName : t.sender.name) || m.from;
        return h('li', { key: item.key, 'data-key': item.key, className: 'fk-message' + (outbound ? ' fk-message--outbound' : '') },
          h('div', { className: 'fk-message__head' },
            h(ui.Avatar, { name: name }), h('strong', null, name),
            h('span', { className: 'fk-muted' }, outbound ? 'an ' + (m.to || t.sender.email) : m.from),
            m.source === 'auto_reply' || m.source === 'out_of_office' ? h('span', { className: 'fk-badge' }, 'Automatisch') : null,
            h('time', { className: 'fk-muted fk-desk-push', dateTime: m.created_at }, ui.formatDate(m.created_at))),
          h('div', { className: 'fk-message__body' }, m.body),
          attachmentList(attachmentsByMessage[m.id]));
      }),
      loose.length ? h('li', { key: 'loose', className: 'fk-message' }, h('strong', null, 'Weitere Anhänge'), attachmentList(loose)) : null);
  }

  function TagEditor(props) {
    var state = useState('');
    var value = state[0];
    var setValue = state[1];
    function add() {
      var tag = value.trim();
      if (!tag) { return; }
      props.onChange(props.tags.concat([tag]));
      setValue('');
    }
    return h('div', { className: 'fk-desk-tags' },
      props.tags.map(function (tag) {
        return h('span', { key: tag, className: 'fk-badge fk-desk-tag' }, tag,
          props.disabled ? null : h('button', { type: 'button', className: 'fk-desk-tag__remove', 'aria-label': 'Schlagwort ' + tag + ' entfernen', onClick: function () { props.onChange(props.tags.filter(function (x) { return x !== tag; })); } }, '×'));
      }),
      props.disabled ? null : h('input', {
        className: 'fk-input fk-desk-tags__input', value: value, list: 'fk-tag-options', placeholder: '+ Schlagwort',
        'aria-label': 'Schlagwort hinzufügen',
        onChange: function (e) { setValue(e.target.value); },
        onKeyDown: function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add(); } },
        onBlur: add
      }),
      h('datalist', { id: 'fk-tag-options' }, (props.allTags || []).map(function (tag) { return h('option', { key: tag, value: tag }); })));
  }

  function renderMacros(text, ticket) {
    return String(text || '')
      .replace(/\{name\}/g, ticket.sender.name || '')
      .replace(/\{ticket_code\}/g, ticket.code)
      .replace(/\{email\}/g, ticket.sender.email || '')
      .replace(/\{subject\}/g, ticket.subject || '')
      .replace(/\{department\}/g, ticket.department.name || '')
      .replace(/\{site_name\}/g, config.siteName || '');
  }

  function Composer(props) {
    var t = props.ticket;
    var draftKey = 'fk-draft-' + t.id;
    var modeState = useState('reply');
    var mode = modeState[0];
    var setMode = modeState[1];
    var textState = useState(function () { try { return window.sessionStorage.getItem(draftKey) || ''; } catch (e) { return ''; } });
    var text = textState[0];
    var setText = textState[1];
    var afterState = useState('pending');
    var after = afterState[0];
    var setAfter = afterState[1];
    var busyState = useState(false);
    var busy = busyState[0];
    var setBusy = busyState[1];
    var errorState = useState('');
    var error = errorState[0];
    var setError = errorState[1];
    var onHold = !!HOLD[t.status];

    useEffect(function () { try { if (text) { window.sessionStorage.setItem(draftKey, text); } else { window.sessionStorage.removeItem(draftKey); } } catch (e) { /* storage unavailable */ } }, [text]);
    useEffect(function () {
      if (props.focusSignal && props.focusSignal.id === t.id) {
        setMode(props.focusSignal.mode);
        setTimeout(function () { if (props.textareaRef.current) { props.textareaRef.current.focus(); } props.onFocused(); }, 0);
      }
    }, [props.focusSignal]);

    function submit() {
      if (!text.trim() || busy) { return; }
      setBusy(true);
      setError('');
      var request = mode === 'note'
        ? ui.api('/tickets/' + t.id + '/notes', { method: 'POST', data: { body: text } })
        : ui.api('/tickets/' + t.id + '/reply', { method: 'POST', data: { message: text } });
      // Antworten an den Absender: Brief wird verpackt und vom Feuerwehrauto abgeholt.
      if (mode === 'reply' && window.fkMail) { request = window.fkMail.send(props.textareaRef.current, request); }
      request.then(function (data) {
        var followUp = mode === 'reply' && after && after !== 'keep' && (data.allowed_actions || []).indexOf(after) !== -1
          ? ui.api('/tickets/' + t.id + '/workflow', { method: 'POST', data: { action: after } })
          : Promise.resolve(data);
        return followUp;
      }).then(function (data) {
        setText('');
        ui.toast(mode === 'note' ? 'Notiz gespeichert' : 'Antwort an ' + (t.sender.email || 'den Absender') + ' gesendet');
        props.onUpdated(data);
      }).catch(function (err) {
        setError(ui.errorMessage(err));
      }).finally(function () { setBusy(false); });
    }

    var canned = (props.meta && props.meta.canned_responses) || [];
    var tabsRef = useRef(null);
    ui.useTabIndicator(tabsRef, mode);
    return h('div', { className: 'fk-desk-composer' + (mode === 'note' ? ' is-note' : '') },
      h('div', { className: 'fk-tabs', role: 'tablist', ref: tabsRef },
        h('button', { type: 'button', role: 'tab', className: 'fk-tab', 'aria-selected': mode === 'reply' ? 'true' : 'false', onClick: function () { setMode('reply'); } }, h(Icon, { name: 'email' }), 'Antwort an Absender'),
        h('button', { type: 'button', role: 'tab', className: 'fk-tab', 'aria-selected': mode === 'note' ? 'true' : 'false', onClick: function () { setMode('note'); } }, h(Icon, { name: 'edit' }), 'Interne Notiz')),
      mode === 'reply' && onHold ? h(ui.Notice, { tone: 'warning' }, 'Anfragen in Spam, Archiv oder Papierkorb können nicht beantwortet werden. Stellen Sie die Anfrage zuerst wieder her.') : null,
      h('label', { className: 'screen-reader-text', htmlFor: 'fk-composer-text' }, mode === 'note' ? 'Interne Notiz' : 'Antwort'),
      h('textarea', {
        id: 'fk-composer-text', ref: props.textareaRef, className: 'fk-textarea', rows: 5, value: text,
        disabled: mode === 'reply' && onHold,
        placeholder: mode === 'note' ? 'Nur für das Team sichtbar …' : 'Antwort an ' + (t.sender.name || t.sender.email || 'den Absender') + ' …',
        onChange: function (e) { setText(e.target.value); },
        onKeyDown: function (e) { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); submit(); } }
      }),
      error ? h('p', { className: 'fk-error', role: 'alert' }, error) : null,
      h('div', { className: 'fk-desk-composer__bar' },
        mode === 'reply' && canned.length ? h('select', {
          className: 'fk-select fk-desk-composer__canned', value: '', 'aria-label': 'Textbaustein einfügen',
          onChange: function (e) {
            var item = canned.filter(function (c) { return c.id === e.target.value; })[0];
            if (item) { setText((text ? text.replace(/\s*$/, '') + '\n\n' : '') + renderMacros(item.body, t)); }
          }
        }, h('option', { value: '' }, 'Textbaustein einfügen …'), canned.map(function (c) { return h('option', { key: c.id, value: c.id }, c.title); })) : null,
        h('span', { className: 'fk-desk-push' }),
        mode === 'reply' ? h('label', { className: 'fk-desk-composer__after' }, 'Danach ',
          h('select', { className: 'fk-select', value: after, onChange: function (e) { setAfter(e.target.value); } },
            h('option', { value: 'pending' }, 'auf Rückmeldung warten'),
            h('option', { value: 'resolve' }, 'als erledigt markieren'),
            h('option', { value: 'keep' }, 'Status nicht ändern'))) : null,
        h('button', { type: 'button', className: 'fk-button fk-button--primary', disabled: busy || !text.trim() || (mode === 'reply' && onHold), onClick: submit },
          busy ? 'Wird gesendet …' : (mode === 'note' ? 'Notiz speichern' : 'Senden')),
        h('span', { className: 'fk-hint' }, h('kbd', { className: 'fk-kbd' }, 'Strg'), '+', h('kbd', { className: 'fk-kbd' }, 'Enter'))));
  }

  function Detail(props) {
    var t = props.ticket;
    var meta = props.meta || {};
    var eventsState = useState(true);
    var showEvents = eventsState[0];
    var setShowEvents = eventsState[1];
    var fieldsState = useState(false);
    var showFields = fieldsState[0];
    var setShowFields = fieldsState[1];

    var allowed = t.allowed_actions || [];
    var workflow = ['resolve', 'in_progress', 'pending', 'open'].filter(function (a) { return allowed.indexOf(a) !== -1; });
    var quick = quickActions(t.status).filter(function (a) { return allowed.indexOf(a) !== -1; });
    var fields = t.fields || {};
    var fieldKeys = Object.keys(fields).filter(function (k) { return fields[k] !== '' && fields[k] !== null && k !== 'nachricht'; });

    function actionButtons() {
      return [
        workflow.concat(quick).map(function (action) {
          return h(ActionButton, { key: action, action: action, short: true, disabled: props.busy, onAction: props.onAction });
        }),
        h(el.Fragment, { key: 'share' }, shareLink(t, 'fk-button')),
        h(BlockButton, { key: 'block', ticket: t, disabled: props.busy, onBlock: props.onBlock })
      ];
    }

    return h('article', { className: 'fk-desk-detail', 'aria-labelledby': 'fk-detail-title' },
      h('header', { className: 'fk-desk-detail__head' },
        h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-desk-back', onClick: props.onClose }, h(Icon, { name: 'arrow-left-alt2' }), 'Zur Liste'),
        h('div', { className: 'fk-row' },
          h('span', { className: 'fk-mono fk-muted' }, '#' + t.code),
          h(StatusBadge, { status: t.status, label: t.status_label }),
          t.overdue ? h('span', { className: 'fk-badge fk-badge--danger' }, 'Frist überschritten') : null),
        h('h2', { id: 'fk-detail-title', className: 'fk-desk-detail__title' }, t.subject || '(ohne Betreff)'),
        h('p', { className: 'fk-muted' },
          (t.sender.name || '') + (t.sender.email ? ' <' + t.sender.email + '>' : '') + (t.sender_phone ? ' · ' + t.sender_phone : '') + ' · eingegangen ' + ui.formatDate(t.created_at)),
        canReply ? h('div', { className: 'fk-row fk-desk-actions' },
          HOLD[t.status] ? null : h('button', { type: 'button', className: 'fk-button fk-button--primary', onClick: function () { props.onReply(t.id); } }, h(Icon, { name: 'email' }), 'Antworten'),
          // Breite Ansicht: Knöpfe nebeneinander. Schmale Ansicht: alles im Menü.
          h('div', { className: 'fk-desk-actions__wide' }, actionButtons()),
          h(MoreMenu, { code: t.code, className: 'fk-desk-actions__narrow' }, actionButtons())) : null),

      h('dl', { className: 'fk-desk-props' },
        h('div', null, h('dt', null, 'Priorität'), h('dd', null,
          canReply ? h('select', { className: 'fk-select', value: t.priority, onChange: function (e) { props.onPriority(e.target.value); }, 'aria-label': 'Priorität' },
            Object.keys(meta.priorities || {}).map(function (key) { return h('option', { key: key, value: key }, meta.priorities[key]); }))
            : h(PriorityLabel, { priority: t.priority, label: t.priority_label }))),
        h('div', null, h('dt', null, 'Zuständig'), h('dd', null,
          canReply ? h('select', { className: 'fk-select', value: t.assigned_user ? String(t.assigned_user.id) : '0', onChange: function (e) { props.onAssign(parseInt(e.target.value, 10)); }, 'aria-label': 'Zuständige Person' },
            h('option', { value: '0' }, '– niemand –'),
            (meta.users || []).map(function (u) { return h('option', { key: u.id, value: String(u.id) }, u.name + (u.id === config.user.id ? ' (ich)' : '')); }))
            : (t.assigned_user ? t.assigned_user.name : '–'))),
        h('div', null, h('dt', null, 'Abteilung'), h('dd', null,
          (meta.current_user && meta.current_user.can_route && props.onDepartment) ? h('select', {
            className: 'fk-select', value: String(t.department.id || 0), disabled: props.busy, 'aria-label': 'Abteilung (weiterleiten)',
            onChange: function (e) { props.onDepartment(parseInt(e.target.value, 10)); }
          },
            h('option', { value: '0' }, meta.general_name || 'Allgemein'),
            (meta.departments || []).filter(function (d) { return d.active || d.id === t.department.id; }).map(function (d) { return h('option', { key: d.id, value: String(d.id) }, d.name); }))
            : (t.department.name || '–') + (t.topic.title ? ' · ' + t.topic.title : ''))),
        h('div', null, h('dt', null, 'Antwortfrist'), h('dd', { className: t.overdue ? 'fk-error' : '' },
          t.first_response_at ? 'beantwortet ' + ui.formatDate(t.first_response_at) : (t.due_at ? ui.formatDate(t.due_at) + ' (' + ui.relative(t.due_at) + ')' : 'keine'))),
        t.status_url ? h('div', { className: 'fk-desk-props__wide' }, h('dt', null, 'Statusseite für den Absender'), h('dd', { className: 'fk-row' },
          h('a', { href: t.status_url, target: '_blank', rel: 'noopener noreferrer' }, 'Öffnen'),
          h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm', onClick: function () {
            if (navigator.clipboard) { navigator.clipboard.writeText(t.status_url).then(function () { ui.toast('Link kopiert'); }); }
          } }, h(Icon, { name: 'admin-links' }), 'Link kopieren'),
          h('span', { className: 'fk-hint' }, 'Persönlicher Link. Nur an den Absender weitergeben.'))) : null,
        h('div', { className: 'fk-desk-props__wide' }, h('dt', null, 'Schlagwörter'), h('dd', null,
          h(TagEditor, { tags: t.tags || [], allTags: meta.tags, disabled: !canReply, onChange: props.onTags })))),

      fieldKeys.length ? h('div', { className: 'fk-desk-fields' },
        h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm', 'aria-expanded': showFields ? 'true' : 'false', onClick: function () { setShowFields(!showFields); } },
          h(Icon, { name: showFields ? 'arrow-up-alt2' : 'arrow-down-alt2' }), 'Formularangaben (' + fieldKeys.length + ')'),
        showFields ? h('dl', { className: 'fk-desk-fields__list' }, fieldKeys.map(function (key) {
          var value = fields[key];
          var text = Array.isArray(value) ? value.join(', ') : (typeof value === 'object' ? JSON.stringify(value) : String(value));
          return h('div', { key: key }, h('dt', null, key.replace(/_/g, ' ')), h('dd', null, text));
        })) : null) : null,

      h('div', { className: 'fk-desk-detail__section-head' },
        h('h3', { className: 'fk-heading' }, 'Verlauf'),
        h('label', { className: 'fk-checkbox' }, h('input', { type: 'checkbox', checked: showEvents, onChange: function () { setShowEvents(!showEvents); } }), 'Änderungen anzeigen')),
      h(Timeline, { ticket: t, meta: meta, showEvents: showEvents }),
      canReply ? h(Composer, { ticket: t, meta: meta, onUpdated: props.onUpdated, textareaRef: props.textareaRef, focusSignal: props.focusSignal, onFocused: props.onFocused, key: 'composer-' + t.id }) : null);
  }

  /* ------------------------------------------------------------------ */
  /* App                                                                */
  /* ------------------------------------------------------------------ */

  function ShortcutHelp(props) {
    var rows = [
      ['j / k', 'Nächste / vorherige Anfrage'], ['r', 'Antworten'], ['n', 'Interne Notiz'], ['e', 'Als erledigt markieren'],
      ['x', 'Anfrage auswählen'], ['/', 'Suche'], ['Strg + Enter', 'Antwort senden'], ['Esc', 'Detailansicht schließen'], ['?', 'Diese Hilfe']
    ];
    return h(ui.Dialog, { title: 'Tastenkürzel', onClose: props.onClose },
      h('table', { className: 'fk-table' }, h('tbody', null, rows.map(function (row) {
        return h('tr', { key: row[0] }, h('td', null, h('kbd', { className: 'fk-kbd' }, row[0])), h('td', null, row[1]));
      }))));
  }

  function App() {
    var initialView = ui.urlParam('view');
    var viewState = useState(NAV.some(function (n) { return n.key === initialView; }) ? initialView : 'unresolved');
    var view = viewState[0];
    var setView = viewState[1];
    var metaState = useState(null);
    var meta = metaState[0];
    var setMeta = metaState[1];
    var filterState = useState({ search: ui.urlParam('q'), department_id: '', priority: '', tag: '', orderby: 'updated' });
    var filters = filterState[0];
    var setFilters = filterState[1];
    var searchState = useState(filters.search);
    var searchInput = searchState[0];
    var setSearchInput = searchState[1];
    var pageState = useState(1);
    var page = pageState[0];
    var setPage = pageState[1];
    var listState = useState({ items: [], total: 0, pages: 1, loading: true, error: '' });
    var list = listState[0];
    var setList = listState[1];
    var listRef = useRef(list);
    listRef.current = list;
    var selectedState = useState([]);
    var selected = selectedState[0];
    var setSelected = selectedState[1];
    var currentState = useState(parseInt(ui.urlParam('ticket'), 10) || 0);
    var currentId = currentState[0];
    var setCurrentId = currentState[1];
    var detailState = useState({ data: null, loading: false, error: '' });
    var detail = detailState[0];
    var setDetail = detailState[1];
    var busyState = useState(false);
    var busy = busyState[0];
    var setBusy = busyState[1];
    var helpState = useState(false);
    var help = helpState[0];
    var setHelp = helpState[1];
    var notifyState = useState(false);
    var notify = notifyState[0];
    var setNotify = notifyState[1];
    var focusState = useState(null);
    var focusSignal = focusState[0];
    var setFocusSignal = focusState[1];
    var searchRef = useRef(null);
    var textareaRef = useRef(null);
    var listRequest = useRef(0);
    var rowsRef = useRef(null);
    var flipRef = useRef(null);
    var enterIds = useRef([]);
    var listKey = useRef('');

    var loadMeta = useCallback(function () {
      return ui.api('/meta').then(setMeta).catch(function () { /* counts are optional */ });
    }, []);

    /**
     * Loads the list. mode: undefined (with skeleton), 'quiet' (after an
     * action) or 'poll' (timer). Quiet loads animate the change: rows that
     * left the view collapse, new rows grow in at their place and moved
     * rows glide. A poll also announces new requests and new messages.
     */
    var loadList = useCallback(function (mode) {
      var quiet = !!mode;
      var nav = NAV.filter(function (n) { return n.key === view; })[0];
      var query = Object.assign({}, nav.query, {
        page: page, per_page: 25, search: filters.search,
        department_id: filters.department_id === 'general' ? '' : filters.department_id,
        general: filters.department_id === 'general' ? 1 : '',
        priority: filters.priority, tag: filters.tag, orderby: filters.orderby
      });
      var key = JSON.stringify(query);
      var requestId = ++listRequest.current;
      if (!quiet) { setList(function (l) { return Object.assign({}, l, { loading: true, error: '' }); }); }
      return ui.api('/tickets', { query: query, withHeaders: true }).then(function (result) {
        if (requestId !== listRequest.current) { return; }
        var next = { items: result.data, total: result.total, pages: result.pages, loading: false, error: '' };
        var sameList = listKey.current === key;
        listKey.current = key;
        if (!quiet || !sameList) { enterIds.current = []; setList(next); return; }

        var before = {};
        listRef.current.items.forEach(function (t) { before[t.id] = t; });
        var after = {};
        next.items.forEach(function (t) { after[t.id] = t; });
        var added = next.items.filter(function (t) { return !before[t.id]; });
        var removed = listRef.current.items.filter(function (t) { return !after[t.id]; });

        if (mode === 'poll') { announce(added, next.items.filter(function (t) {
          var old = before[t.id];
          return old && t.awaiting_reply && t.updated_at !== old.updated_at && t.first_response_at;
        })); }

        var m = motion();
        var leaving = removed.map(function (t) { return document.getElementById('fk-row-' + t.id); })
          .filter(function (node) { return node && !node.hasAttribute('data-leaving'); });
        var exits = m ? Promise.all(leaving.map(function (node, i) { return m.collapse(node, { delay: i * 40 }); })) : Promise.resolve();
        return exits.then(function () {
          if (requestId !== listRequest.current) { return; }
          flipRef.current = m ? m.flip(rowsRef.current) : null;
          if (flipRef.current) { flipRef.current.measure(); }
          enterIds.current = added.map(function (t) { return t.id; });
          setList(next);
        });
      }).catch(function (err) {
        if (requestId !== listRequest.current) { return; }
        if (quiet) { return; }
        setList({ items: [], total: 0, pages: 1, loading: false, error: ui.errorMessage(err) });
      });
    }, [view, page, filters]);

    /** Notice for requests and messages that arrived since the last poll. */
    function announce(added, replied) {
      var fresh = added.filter(function (t) { return t.awaiting_reply; });
      if (fresh.length === 1) {
        var t = fresh[0];
        ui.toast('Neue Anfrage von ' + (t.sender.name || t.sender.email) + ': ' + (t.subject || '#' + t.code), { tone: 'new', icon: 'email-alt', actionLabel: 'Öffnen', onAction: function () { setCurrentId(t.id); } });
      } else if (fresh.length > 1) {
        ui.toast(fresh.length + ' neue Anfragen', { tone: 'new', icon: 'email-alt' });
      }
      replied.forEach(function (r) {
        ui.toast('Neue Nachricht von ' + (r.sender.name || r.sender.email) + ' zu #' + r.code, { tone: 'new', icon: 'format-chat', actionLabel: 'Öffnen', onAction: function () { setCurrentId(r.id); } });
      });
    }

    // Plays the list animations after React has put the new rows in place.
    useLayoutEffect(function () {
      if (flipRef.current) { flipRef.current.play(); flipRef.current = null; }
      var m = motion();
      if (m && enterIds.current.length) {
        enterIds.current.forEach(function (id, i) { m.enter(document.getElementById('fk-row-' + id), { delay: i * 60 }); });
      }
      enterIds.current = [];
    }, [list]);

    var loadDetail = useCallback(function (id, quiet) {
      if (!id) { setDetail({ data: null, loading: false, error: '' }); return Promise.resolve(); }
      if (!quiet) { setDetail(function (d) { return { data: d.data && d.data.id === id ? d.data : null, loading: true, error: '' }; }); }
      return ui.api('/tickets/' + id).then(function (data) {
        setDetail({ data: data, loading: false, error: '' });
      }).catch(function (err) {
        setDetail({ data: null, loading: false, error: ui.errorMessage(err) });
      });
    }, []);

    useEffect(function () { loadMeta(); }, []);
    useEffect(function () { loadList(); }, [loadList]);
    useEffect(function () { loadDetail(currentId); ui.setUrlParams({ ticket: currentId || '' }); }, [currentId]);
    useEffect(function () { ui.setUrlParams({ view: view === 'unresolved' ? '' : view, q: filters.search }); }, [view, filters.search]);
    useEffect(function () {
      var timer = setTimeout(function () {
        if (searchInput !== filters.search) { setPage(1); setFilters(Object.assign({}, filters, { search: searchInput })); }
      }, 300);
      return function () { clearTimeout(timer); };
    }, [searchInput]);
    useEffect(function () {
      var timer = setInterval(function () {
        if (document.visibilityState !== 'visible') { return; }
        loadList('poll');
        loadMeta();
        if (currentId) { loadDetail(currentId, true); }
      }, POLL_MS);
      return function () { clearInterval(timer); };
    }, [loadList, currentId]);

    function refreshAll() {
      loadList('quiet');
      loadMeta();
    }

    /**
     * Visual part of an action: tickets that go to Papierkorb, Archiv or
     * Spam are thrown into that entry of the views navigation.
     */
    function throwRows(ids, action) {
      var m = motion();
      var target = SEND_TARGET[action] && document.getElementById('fk-nav-' + SEND_TARGET[action]);
      if (!m || !target || SEND_TARGET[action] === view) { return { done: Promise.resolve(), restore: function () {} }; }
      var handles = [];
      var waits = ids.map(function (id, i) {
        var row = document.getElementById('fk-row-' + id);
        if (!row) { return Promise.resolve(); }
        return new Promise(function (resolve) {
          setTimeout(function () { var handle = m.sendTo(row, target); handles.push(handle); handle.done.then(resolve); }, Math.min(i, 8) * 70);
        });
      });
      return {
        done: Promise.all(waits),
        restore: function () { handles.forEach(function (handle) { handle.restore(); }); }
      };
    }

    function applyAction(id, action, previousStatus) {
      setBusy(true);
      var flight = throwRows([id], action);
      return ui.api('/tickets/' + id + '/workflow', { method: 'POST', data: { action: action } }).then(function (data) {
        if (data && data.id === currentId) { setDetail({ data: data, loading: false, error: '' }); }
        var steps = undoActions(previousStatus, data.status);
        ui.toast('Anfrage #' + data.code + ' ' + DONE_LABELS[action], steps.length ? {
          actionLabel: 'Rückgängig',
          onAction: function () {
            runSequence(id, steps).then(function () { refreshAll(); if (id === currentId) { loadDetail(id, true); } ui.toast('Rückgängig gemacht'); })
              .catch(function (err) { ui.toast(ui.errorMessage(err), { tone: 'error' }); });
          }
        } : {});
        return flight.done.then(refreshAll);
      }).catch(function (err) {
        flight.restore();
        ui.toast(ui.errorMessage(err), { tone: 'error' });
      }).finally(function () { setBusy(false); });
    }

    /** Blockiert den Absender (die Anfrage geht in den Spam) oder hebt die Blockierung auf. */
    function blockContact(id, blocked, previousStatus) {
      setBusy(true);
      var flight = blocked && !HOLD[previousStatus] ? throwRows([id], 'spam') : null;
      var send = function (value) { return ui.api('/tickets/' + id + '/block', { method: 'POST', data: { blocked: value } }); };
      return send(blocked).then(function (data) {
        if (data.id === currentId) { setDetail({ data: data, loading: false, error: '' }); }
        ui.toast(blocked ? 'Kontakt blockiert. Neue Nachrichten landen im Spam.' : 'Blockierung aufgehoben', blocked ? {
          actionLabel: 'Rückgängig',
          onAction: function () {
            send(false).then(function () { return runSequence(id, data.status !== previousStatus ? undoActions(previousStatus, data.status) : []); })
              .then(function () { refreshAll(); if (id === currentId) { loadDetail(id, true); } ui.toast('Rückgängig gemacht'); })
              .catch(function (err) { ui.toast(ui.errorMessage(err), { tone: 'error' }); });
          }
        } : {});
        return (flight ? flight.done : Promise.resolve()).then(refreshAll);
      }).catch(function (err) {
        if (flight) { flight.restore(); }
        ui.toast(ui.errorMessage(err), { tone: 'error' });
      }).finally(function () { setBusy(false); });
    }

    function bulkAction(action) {
      var ids = selected.slice();
      var previous = {};
      list.items.forEach(function (t) { previous[t.id] = t.status; });
      setBusy(true);
      var flight = throwRows(ids, action);
      ui.api('/tickets/bulk', { method: 'POST', data: { ids: ids, action: action } }).then(function (result) {
        setSelected([]);
        var changed = result.changed || [];
        var message = changed.length + (changed.length === 1 ? ' Anfrage ' : ' Anfragen ') + DONE_LABELS[action];
        if ((result.skipped || []).length) { message += ', ' + result.skipped.length + ' übersprungen'; }
        ui.toast(message, changed.length ? {
          actionLabel: 'Rückgängig',
          onAction: function () {
            Promise.all(changed.map(function (id) {
              // Restoring actions leave Spam, Archiv or Papierkorb: the undo puts the ticket back there.
              var next = { spam: 'spam', trash: 'trash', archive: 'archived', unarchive: 'restored', unspam: 'restored', untrash: 'restored', resolve: 'resolved', in_progress: 'in_progress', pending: 'pending', open: 'open' }[action];
              return runSequence(id, undoActions(previous[id], next));
            })).then(function () { refreshAll(); ui.toast('Rückgängig gemacht'); })
              .catch(function (err) { refreshAll(); ui.toast(ui.errorMessage(err), { tone: 'error' }); });
          }
        } : {});
        if ((result.skipped || []).length) { flight.restore(); }
        if (currentId && changed.indexOf(currentId) !== -1) { loadDetail(currentId, true); }
        return flight.done.then(refreshAll);
      }).catch(function (err) {
        flight.restore();
        ui.toast(ui.errorMessage(err), { tone: 'error' });
      }).finally(function () { setBusy(false); });
    }

    function updateTicket(path, data, message) {
      if (!detail.data) { return; }
      ui.api('/tickets/' + detail.data.id + path, { method: 'POST', data: data }).then(function (fresh) {
        setDetail({ data: fresh, loading: false, error: '' });
        if (message) { ui.toast(message); }
        refreshAll();
      }).catch(function (err) { ui.toast(ui.errorMessage(err), { tone: 'error' }); });
    }

    function moveDepartment(departmentId) {
      if (!detail.data) { return; }
      ui.api('/tickets/' + detail.data.id + '/department', { method: 'POST', data: { department_id: departmentId } }).then(function (fresh) {
        setDetail({ data: fresh, loading: false, error: '' });
        var routing = fresh.routing || {};
        ui.toast(routing.message || 'Abteilung geändert', routing.notified === false && departmentId > 0 ? { tone: 'error' } : undefined);
        refreshAll();
      }).catch(function (err) { ui.toast(ui.errorMessage(err), { tone: 'error' }); });
    }

    function openTicket(id) { setCurrentId(id); }

    /** Öffnet die Anfrage und setzt den Cursor ins Antwort- bzw. Notizfeld. */
    function compose(id, mode) {
      setCurrentId(id);
      setFocusSignal({ id: id, mode: mode, at: Date.now() });
    }

    function replyTo(id) { compose(id, 'reply'); }

    function move(step) {
      if (!list.items.length) { return; }
      var index = list.items.findIndex(function (t) { return t.id === currentId; });
      var next = list.items[Math.min(list.items.length - 1, Math.max(0, index === -1 ? 0 : index + step))];
      if (next) {
        setCurrentId(next.id);
        var row = document.getElementById('fk-row-' + next.id);
        if (row && row.scrollIntoView) { row.scrollIntoView({ block: 'nearest' }); }
      }
    }

    useEffect(function () {
      function onKey(event) {
        if (help || event.ctrlKey || event.metaKey || event.altKey) { return; }
        if (event.key === 'Escape' && ui.isTyping(event)) { event.target.blur(); return; }
        if (ui.isTyping(event)) { return; }
        var key = event.key;
        if (key === 'j') { event.preventDefault(); move(1); }
        else if (key === 'k') { event.preventDefault(); move(-1); }
        else if (key === '/') { event.preventDefault(); if (searchRef.current) { searchRef.current.focus(); } }
        else if (key === '?') { event.preventDefault(); setHelp(true); }
        else if (key === 'Escape' && currentId) { setCurrentId(0); }
        else if (canReply && detail.data && key === 'r') { event.preventDefault(); compose(detail.data.id, 'reply'); }
        else if (canReply && detail.data && key === 'n') { event.preventDefault(); compose(detail.data.id, 'note'); }
        else if (canReply && detail.data && key === 'e' && (detail.data.allowed_actions || []).indexOf('resolve') !== -1) { event.preventDefault(); applyAction(detail.data.id, 'resolve', detail.data.status); }
        else if (canReply && key === 'x' && currentId) { event.preventDefault(); toggle(currentId); }
      }
      document.addEventListener('keydown', onKey);
      return function () { document.removeEventListener('keydown', onKey); };
    });

    function toggle(id) {
      setSelected(function (current) { return current.indexOf(id) === -1 ? current.concat([id]) : current.filter(function (x) { return x !== id; }); });
    }

    function changeView(key) {
      setView(key);
      setPage(1);
      setSelected([]);
    }

    function count(nav) {
      if (!meta) { return null; }
      if (nav.countKey) { return meta.counts ? meta.counts[nav.countKey] : null; }
      return meta.desk_counts ? meta.desk_counts[nav.key] : null;
    }

    var allSelected = list.items.length > 0 && list.items.every(function (t) { return selected.indexOf(t.id) !== -1; });
    var currentNav = NAV.filter(function (n) { return n.key === view; })[0];
    var empty = EMPTY_TEXT[view] || ['Keine Anfragen', ''];
    var filtered = filters.search || filters.department_id || filters.priority || filters.tag;

    return h('div', { className: 'fk-desk' + (currentId ? ' has-detail' : '') },
      h('nav', { className: 'fk-desk-nav', 'aria-label': 'Ansichten' },
        h('div', { className: 'fk-desk-nav__title' }, h('span', { className: 'fk-title' }, 'Ticket-Desk')),
        h('ul', null, NAV.map(function (nav) {
          var c = count(nav);
          return h(el.Fragment, { key: nav.key },
            nav.divider ? h('li', { className: 'fk-desk-nav__divider', role: 'presentation' }) : null,
            h('li', null, h('button', {
              type: 'button', id: 'fk-nav-' + nav.key, title: nav.label,
              className: 'fk-desk-nav__item' + (nav.key === view ? ' is-active' : '') + (nav.key === 'overdue' && c ? ' is-alert' : ''),
              'aria-current': nav.key === view ? 'page' : undefined, onClick: function () { changeView(nav.key); }
            }, h(Icon, { name: nav.icon }), h('span', { className: 'fk-desk-nav__label' }, nav.label), c !== null && c !== undefined ? h(ui.Count, { value: c }) : null)));
        })),
        h('div', { className: 'fk-desk-nav__foot' },
          h('button', { type: 'button', className: 'fk-desk-nav__link', onClick: function () { setNotify(true); } }, h(Icon, { name: 'bell' }), 'Meine Benachrichtigungen'),
          h('button', { type: 'button', className: 'fk-desk-nav__link', onClick: function () { setHelp(true); } }, h(Icon, { name: 'editor-help' }), 'Tastenkürzel'),
          h('a', { className: 'fk-desk-nav__link', href: config.blockedUrl }, h(Icon, { name: 'dismiss' }), 'Blockierte Kontakte'),
          h('a', { className: 'fk-desk-nav__link', href: config.legacyUrl }, h(Icon, { name: 'list-view' }), 'Klassische Ansicht'))),

      h('section', { className: 'fk-desk-list', 'aria-label': 'Anfragen' },
        h('div', { className: 'fk-desk-toolbar' },
          h('div', { className: 'fk-search fk-desk-search' },
            h(Icon, { name: 'search' }),
            h('input', { ref: searchRef, type: 'search', className: 'fk-input', value: searchInput, placeholder: 'Suchen: Name, E-Mail, Nr., Betreff', 'aria-label': 'Anfragen durchsuchen', onChange: function (e) { setSearchInput(e.target.value); } })),
          h('div', { className: 'fk-row fk-desk-filters' },
            h('select', { className: 'fk-select', value: filters.department_id, 'aria-label': 'Abteilung', onChange: function (e) { setPage(1); setFilters(Object.assign({}, filters, { department_id: e.target.value })); } },
              h('option', { value: '' }, 'Alle Abteilungen'),
              h('option', { value: 'general' }, (meta && meta.general_name) || 'Allgemein'),
              ((meta && meta.departments) || []).map(function (d) { return h('option', { key: d.id, value: String(d.id) }, d.name); })),
            h('select', { className: 'fk-select', value: filters.priority, 'aria-label': 'Priorität', onChange: function (e) { setPage(1); setFilters(Object.assign({}, filters, { priority: e.target.value })); } },
              h('option', { value: '' }, 'Jede Priorität'),
              Object.keys((meta && meta.priorities) || {}).map(function (k) { return h('option', { key: k, value: k }, meta.priorities[k]); })),
            (meta && meta.tags && meta.tags.length) ? h('select', { className: 'fk-select', value: filters.tag, 'aria-label': 'Schlagwort', onChange: function (e) { setPage(1); setFilters(Object.assign({}, filters, { tag: e.target.value })); } },
              h('option', { value: '' }, 'Alle Schlagwörter'),
              meta.tags.map(function (tag) { return h('option', { key: tag, value: tag }, tag); })) : null)),

        selected.length && canReply ? h(BulkBar, { count: selected.length, view: view, busy: busy, onAction: bulkAction, onClear: function () { setSelected([]); } })
          : h('div', { className: 'fk-desk-listhead' },
            canReply ? h('label', { className: 'fk-checkbox' }, h('input', {
              type: 'checkbox', checked: allSelected, disabled: !list.items.length, 'aria-label': 'Alle auf dieser Seite auswählen',
              onChange: function () { setSelected(allSelected ? [] : list.items.map(function (t) { return t.id; })); }
            })) : null,
            h('span', { className: 'fk-muted' }, list.loading ? 'Lädt …' : list.total + (list.total === 1 ? ' Anfrage' : ' Anfragen') + ' · ' + currentNav.label),
            h('select', { className: 'fk-select fk-select--quiet fk-desk-sort', value: filters.orderby, 'aria-label': 'Sortierung', onChange: function (e) { setFilters(Object.assign({}, filters, { orderby: e.target.value })); } },
              h('option', { value: 'updated' }, 'Zuletzt aktualisiert'),
              h('option', { value: 'created' }, 'Neueste zuerst'),
              h('option', { value: 'due' }, 'Frist zuerst'),
              h('option', { value: 'priority' }, 'Priorität zuerst'))),

        list.error ? h(ui.Notice, { tone: 'danger' }, list.error, ' ', h('button', { type: 'button', className: 'fk-button fk-button--sm', onClick: function () { loadList(); } }, 'Erneut versuchen')) : null,
        list.loading && !list.items.length ? h(SkeletonRows) : null,
        !list.loading && !list.error && !list.items.length ? (filtered
          ? h(ui.Empty, { icon: 'search', title: 'Keine Treffer', text: 'Keine Anfrage passt zu Suche und Filtern.' },
            h('button', { type: 'button', className: 'fk-button', onClick: function () { setSearchInput(''); setFilters({ search: '', department_id: '', priority: '', tag: '', orderby: filters.orderby }); } }, 'Filter zurücksetzen'))
          : h(ui.Empty, { icon: view === 'trash' ? 'trash' : 'yes-alt', art: ['unresolved', 'mine', 'unassigned', 'overdue'].indexOf(view) !== -1 ? 'done' : '', title: empty[0], text: empty[1] })) : null,
        list.items.length ? h('div', { key: 'rows-' + view, ref: rowsRef, className: 'fk-desk-rows', role: 'listbox', 'aria-label': currentNav.label },
          list.items.map(function (t) {
            return h(TicketRow, { key: t.id, ticket: t, current: t.id === currentId, selected: selected.indexOf(t.id) !== -1, busy: busy, onOpen: openTicket, onToggle: toggle, onReply: replyTo, onAction: applyAction, onBlock: blockContact });
          })) : null,
        list.pages > 1 ? h('div', { className: 'fk-desk-pager' },
          h('button', { type: 'button', className: 'fk-button fk-button--sm', disabled: page <= 1, onClick: function () { setPage(page - 1); } }, '‹ Zurück'),
          h('span', { className: 'fk-muted' }, 'Seite ' + page + ' von ' + list.pages),
          h('button', { type: 'button', className: 'fk-button fk-button--sm', disabled: page >= list.pages, onClick: function () { setPage(page + 1); } }, 'Weiter ›')) : null),

      h('section', { className: 'fk-desk-pane', 'aria-label': 'Anfrage' },
        detail.error ? h(ui.Notice, { tone: 'danger' }, detail.error) : null,
        !currentId ? h(ui.Empty, { icon: 'email-alt2', art: 'inbox', title: 'Keine Anfrage ausgewählt', text: 'Wählen Sie links eine Anfrage aus.' },
          h('p', { className: 'fk-hint' }, 'Tipp: ', h('kbd', { className: 'fk-kbd' }, 'j'), ' / ', h('kbd', { className: 'fk-kbd' }, 'k'), ' blättert, ', h('kbd', { className: 'fk-kbd' }, '?'), ' zeigt alle Tastenkürzel.')) : null,
        currentId && detail.loading && !detail.data ? h('div', { className: 'fk-desk-detail' }, h(SkeletonRows)) : null,
        detail.data ? h(Detail, {
          key: 'detail-' + detail.data.id,
          ticket: detail.data, meta: meta, busy: busy, textareaRef: textareaRef, focusSignal: focusSignal,
          onClose: function () { setCurrentId(0); },
          onReply: replyTo,
          onFocused: function () { setFocusSignal(null); },
          onAction: function (action) { applyAction(detail.data.id, action, detail.data.status); },
          onBlock: blockContact,
          onPriority: function (priority) { updateTicket('/priority', { priority: priority }, 'Priorität geändert'); },
          onDepartment: function (departmentId) { moveDepartment(departmentId); },
          onAssign: function (userId) { updateTicket('/assign', { user_id: userId }, userId ? 'Zuständigkeit gespeichert' : 'Zuständigkeit entfernt'); },
          onTags: function (tags) { updateTicket('/tags', { tags: tags }); },
          onUpdated: function (data) { setDetail({ data: data, loading: false, error: '' }); refreshAll(); }
        }) : null),

      help ? h(ShortcutHelp, { onClose: function () { setHelp(false); } }) : null,
      notify && window.fkNotify ? h(window.fkNotify.Dialog, { onClose: function () { setNotify(false); } }) : null);
  }

  ui.mount(App);
})(window.fkUI);
