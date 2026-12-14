/**
 * Feuer-Kontaktform – shared helpers for the desk apps (no build step).
 * Uses WordPress' bundled React (wp.element) and wp.apiFetch, which already
 * sends the REST nonce of the logged-in user.
 */
(function (wp, config) {
  'use strict';

  var el = wp.element;
  var h = el.createElement;
  var NS = '/' + config.restNamespace;

  /** REST call; returns {data, headers} for lists, else data. */
  function api(path, options) {
    options = options || {};
    var url = NS + path;
    if (options.query) {
      var params = Object.keys(options.query)
        .filter(function (key) { var v = options.query[key]; return v !== '' && v !== null && v !== undefined && v !== false; })
        .map(function (key) { return encodeURIComponent(key) + '=' + encodeURIComponent(options.query[key]); });
      if (params.length) { url += (url.indexOf('?') === -1 ? '?' : '&') + params.join('&'); }
    }
    var request = { path: url, method: options.method || 'GET' };
    if (options.data) { request.data = options.data; }
    if (!options.withHeaders) { return wp.apiFetch(request); }
    request.parse = false;
    return wp.apiFetch(request).then(function (response) {
      return response.json().then(function (data) {
        return { data: data, total: parseInt(response.headers.get('X-WP-Total') || '0', 10), pages: parseInt(response.headers.get('X-WP-TotalPages') || '1', 10) };
      });
    });
  }

  function errorMessage(error) {
    if (!error) { return 'Unbekannter Fehler.'; }
    if (error.message) { return error.message; }
    return 'Die Anfrage an den Server ist fehlgeschlagen.';
  }

  /* ---------- Toasts ---------- */
  var toastListeners = [];
  var toastId = 0;
  function toast(message, options) {
    options = options || {};
    var item = { id: ++toastId, message: message, actionLabel: options.actionLabel, onAction: options.onAction, tone: options.tone || 'info', icon: options.icon || '' };
    toastListeners.forEach(function (fn) { fn(item); });
  }

  /** Toasts slide in from below and slide out to the right before they are removed. */
  function ToastHost() {
    var state = el.useState([]);
    var items = state[0];
    var setItems = state[1];
    el.useEffect(function () {
      function leave(id) {
        setItems(function (current) { return current.map(function (t) { return t.id === id ? Object.assign({}, t, { leaving: true }) : t; }); });
        setTimeout(function () {
          setItems(function (current) { return current.filter(function (t) { return t.id !== id; }); });
        }, motion() && motion().reduced() ? 0 : 200);
      }
      function add(item) {
        setItems(function (current) { return current.concat([item]).slice(-3); });
        setTimeout(function () { leave(item.id); }, item.onAction ? 8000 : 5000);
      }
      toastListeners.push(add);
      return function () { toastListeners = toastListeners.filter(function (fn) { return fn !== add; }); };
    }, []);
    function remove(id) {
      setItems(function (current) { return current.map(function (t) { return t.id === id ? Object.assign({}, t, { leaving: true }) : t; }); });
      setTimeout(function () { setItems(function (current) { return current.filter(function (t) { return t.id !== id; }); }); }, 200);
    }
    return h('div', { className: 'fk-toast-region', role: 'status', 'aria-live': 'polite' },
      items.map(function (item) {
        return h('div', { key: item.id, className: 'fk-toast' + (item.tone === 'error' ? ' fk-toast--error' : '') + (item.tone === 'new' ? ' fk-toast--new' : '') + (item.leaving ? ' is-leaving' : '') },
          item.icon ? h(Icon, { name: item.icon, className: 'fk-toast__icon' }) : null,
          h('span', null, item.message),
          item.onAction ? h('button', {
            type: 'button',
            className: 'fk-button fk-button--ghost fk-button--sm',
            onClick: function () { item.onAction(); remove(item.id); }
          }, item.actionLabel || 'Rückgängig') : null
        );
      })
    );
  }

  function motion() { return window.fkMotion || null; }

  /** Keeps the sliding underline of a .fk-tabs list on the selected tab. */
  function useTabIndicator(ref, dependency) {
    el.useLayoutEffect(function () {
      var m = motion();
      if (!m || !ref.current) { return; }
      m.tabIndicator(ref.current);
      function onResize() { m.tabIndicator(ref.current); }
      window.addEventListener('resize', onResize);
      return function () { window.removeEventListener('resize', onResize); };
    }, [dependency]);
  }

  /** Counter that gives a short pulse when its value grows. */
  function Count(props) {
    var ref = el.useRef(null);
    var previous = el.useRef(props.value);
    el.useEffect(function () {
      var m = motion();
      if (m && ref.current && typeof previous.current === 'number' && props.value > previous.current) { m.bump(ref.current); }
      previous.current = props.value;
    }, [props.value]);
    return h('span', { ref: ref, className: 'fk-count' + (props.className ? ' ' + props.className : '') }, props.value);
  }

  /* ---------- Formatting ---------- */
  var dateFormat = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  var dayFormat = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
  var timeFormat = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit' });

  function formatDate(iso) { return iso ? dateFormat.format(new Date(iso)) : '–'; }
  function formatDay(iso) { return iso ? dayFormat.format(new Date(iso)) : '–'; }

  /** Short time for lists: "14:05" today, "gestern", "Mo., 12.12." etc. */
  function shortTime(iso) {
    if (!iso) { return ''; }
    var date = new Date(iso);
    var now = new Date();
    var startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    if (date.getTime() >= startToday) { return timeFormat.format(date); }
    if (date.getTime() >= startToday - 86400000) { return 'gestern'; }
    if (now.getTime() - date.getTime() < 6 * 86400000) { return new Intl.DateTimeFormat('de-DE', { weekday: 'short' }).format(date); }
    return dayFormat.format(date);
  }

  /** "in 3 Std.", "vor 2 Tagen" */
  function relative(iso) {
    if (!iso) { return ''; }
    var diff = (new Date(iso).getTime() - Date.now()) / 1000;
    var rtf = new Intl.RelativeTimeFormat('de-DE', { numeric: 'auto', style: 'short' });
    var abs = Math.abs(diff);
    if (abs < 3600) { return rtf.format(Math.round(diff / 60), 'minute'); }
    if (abs < 86400) { return rtf.format(Math.round(diff / 3600), 'hour'); }
    return rtf.format(Math.round(diff / 86400), 'day');
  }

  function initials(name) {
    var parts = String(name || '?').trim().split(/\s+/);
    return ((parts[0] || '?').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase();
  }

  function bytes(size) {
    if (size >= 1048576) { return (size / 1048576).toFixed(1).replace('.', ',') + ' MB'; }
    if (size >= 1024) { return Math.round(size / 1024) + ' KB'; }
    return size + ' B';
  }

  function Icon(props) {
    return h('span', { className: 'dashicons dashicons-' + props.name + (props.className ? ' ' + props.className : ''), 'aria-hidden': 'true' });
  }

  function Avatar(props) {
    return h('span', { className: 'fk-avatar' + (props.large ? ' fk-avatar--lg' : ''), title: props.name, 'aria-hidden': props.decorative ? 'true' : undefined }, initials(props.name));
  }

  function Notice(props) {
    return h('div', { className: 'fk-notice fk-notice--' + (props.tone || 'info'), role: props.tone === 'danger' ? 'alert' : undefined },
      h('div', null, props.children));
  }

  /** Decorative mail picture from fk-mail.js (inbox, done, truck); empty when the script is missing. */
  function MailArt(props) {
    var markup = window.fkMail ? window.fkMail.art(props.kind) : '';
    return h('span', { className: 'fk-mail-art fk-mail-art--' + props.kind + (props.className ? ' ' + props.className : ''), 'aria-hidden': 'true', dangerouslySetInnerHTML: { __html: markup } });
  }

  function Empty(props) {
    return h('div', { className: 'fk-empty' },
      props.art && window.fkMail ? h(MailArt, { kind: props.art }) : h(Icon, { name: props.icon || 'yes-alt' }),
      h('p', { className: 'fk-empty__title' }, props.title),
      props.text ? h('p', null, props.text) : null,
      props.children || null);
  }

  /** Small accessible dialog with focus trap. */
  function Dialog(props) {
    var ref = el.useRef(null);
    el.useEffect(function () {
      var previous = document.activeElement;
      var node = ref.current;
      if (node) { var focusable = node.querySelector('button, [href], input, select, textarea'); if (focusable) { focusable.focus(); } }
      function onKey(event) {
        if (event.key === 'Escape') { event.stopPropagation(); props.onClose(); }
        if (event.key === 'Tab' && node) {
          var items = node.querySelectorAll('button, [href], input, select, textarea');
          if (!items.length) { return; }
          var first = items[0];
          var last = items[items.length - 1];
          if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
      }
      document.addEventListener('keydown', onKey, true);
      return function () { document.removeEventListener('keydown', onKey, true); if (previous && previous.focus) { previous.focus(); } };
    }, []);
    return h('div', { className: 'fk-dialog-backdrop', onMouseDown: function (e) { if (e.target === e.currentTarget) { props.onClose(); } } },
      h('div', { className: 'fk-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'fk-dialog-title', ref: ref },
        h('div', { className: 'fk-dialog__head' },
          h('h2', { id: 'fk-dialog-title', className: 'fk-heading' }, props.title),
          h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--icon', onClick: props.onClose, 'aria-label': 'Schließen' }, h(Icon, { name: 'no-alt' }))),
        h('div', { className: 'fk-dialog__body' }, props.children),
        props.footer ? h('div', { className: 'fk-dialog__foot' }, props.footer) : null));
  }

  /** Persists a value in the URL query string without reloading. */
  function setUrlParams(values) {
    var url = new URL(window.location.href);
    Object.keys(values).forEach(function (key) {
      if (values[key] === '' || values[key] === null || values[key] === undefined) { url.searchParams.delete(key); }
      else { url.searchParams.set(key, values[key]); }
    });
    window.history.replaceState(null, '', url.toString());
  }

  function urlParam(key) {
    return new URL(window.location.href).searchParams.get(key) || '';
  }

  function isTyping(event) {
    var t = event.target;
    return t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
  }

  function mount(App) {
    var root = document.getElementById('fk-app');
    if (!root) { return; }
    var tree = h(el.Fragment, null, h(App), h(ToastHost));
    if (el.createRoot) { el.createRoot(root).render(tree); } else { el.render(tree, root); }
  }

  window.fkUI = {
    h: h, el: el, api: api, config: config, errorMessage: errorMessage, toast: toast,
    formatDate: formatDate, formatDay: formatDay, shortTime: shortTime, relative: relative, initials: initials, bytes: bytes,
    Icon: Icon, Avatar: Avatar, Notice: Notice, Empty: Empty, MailArt: MailArt, Dialog: Dialog, Count: Count, useTabIndicator: useTabIndicator, motion: motion,
    setUrlParams: setUrlParams, urlParam: urlParam, isTyping: isTyping, mount: mount
  };
})(window.wp, window.fkDeskConfig || {});
