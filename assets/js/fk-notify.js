/**
 * Feuer-Kontaktform – "Meine Benachrichtigungen": personal notification
 * settings (e-mail, Telegram, browser push, Signal). Used by the desk and the
 * dashboard. Plain wp.element without JSX.
 */
(function (ui) {
  'use strict';
  if (!ui) { return; }

  var h = ui.h;
  var el = ui.el;
  var useState = el.useState;
  var useEffect = el.useEffect;
  var config = ui.config;

  function base64ToBytes(value) {
    var padded = (value + '===='.slice((value.length + 3) % 4 + 1)).replace(/-/g, '+').replace(/_/g, '/');
    var raw = window.atob(padded);
    var bytes = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
    return bytes;
  }

  function browserLabel() {
    var ua = navigator.userAgent;
    var name = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
    var os = /Windows/.test(ua) ? 'Windows' : /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Mac OS/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : '';
    return name + (os ? ' auf ' + os : '');
  }

  function pushSupported() {
    return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && window.isSecureContext;
  }

  function currentSubscription() {
    if (!pushSupported()) { return Promise.resolve(null); }
    return navigator.serviceWorker.getRegistration(config.pushScope).then(function (reg) {
      return reg ? reg.pushManager.getSubscription() : null;
    }).catch(function () { return null; });
  }

  function subscribe(publicKey) {
    return Notification.requestPermission().then(function (permission) {
      if (permission !== 'granted') { throw new Error('Der Browser hat Benachrichtigungen nicht erlaubt. Sie können das in den Website-Einstellungen des Browsers ändern.'); }
      return navigator.serviceWorker.register(config.pushWorkerUrl, { scope: config.pushScope });
    }).then(function () {
      return navigator.serviceWorker.ready;
    }).then(function () {
      return navigator.serviceWorker.getRegistration(config.pushScope);
    }).then(function (reg) {
      return reg.pushManager.getSubscription().then(function (existing) {
        return existing || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: base64ToBytes(publicKey) });
      });
    }).then(function (subscription) {
      return ui.api('/me/push-subscriptions', { method: 'POST', data: { subscription: subscription.toJSON(), label: browserLabel() } });
    });
  }

  function ChannelStatus(props) {
    return h('div', { className: 'fk-notify__channel' },
      h('div', { className: 'fk-notify__channel-head' },
        h(ui.Icon, { name: props.icon }),
        h('strong', null, props.title),
        h('span', { className: 'fk-badge ' + (props.ok ? 'fk-badge--success' : '') }, props.ok ? 'Bereit' : 'Nicht eingerichtet')),
      h('div', { className: 'fk-hint' }, props.text),
      props.children || null);
  }

  function Panel() {
    var dataState = useState(null);
    var data = dataState[0];
    var setData = dataState[1];
    var prefsState = useState(null);
    var prefs = prefsState[0];
    var setPrefs = prefsState[1];
    var errorState = useState('');
    var error = errorState[0];
    var setError = errorState[1];
    var busyState = useState('');
    var busy = busyState[0];
    var setBusy = busyState[1];
    var subState = useState(null);
    var browserSub = subState[0];
    var setBrowserSub = subState[1];

    function load(payload) {
      setData(payload);
      setPrefs(JSON.parse(JSON.stringify(payload.prefs)));
    }

    useEffect(function () {
      ui.api('/me/notifications').then(load).catch(function (e) { setError(ui.errorMessage(e)); });
      currentSubscription().then(setBrowserSub);
    }, []);

    if (error && !data) { return h(ui.Notice, { tone: 'danger' }, error); }
    if (!data || !prefs) { return h('p', { className: 'fk-muted' }, 'Wird geladen …'); }

    var available = data.available || {};
    var push = available.webpush || {};
    var channelReady = {
      email: !!available.email,
      telegram: !!available.telegram,
      webpush: !!(push.enabled && (data.push_subscriptions || []).length),
      signal: !!(available.signal && prefs.signal_phone)
    };
    var browserSubscribed = !!(browserSub && (data.push_subscriptions || []).some(function (s) { return s.endpoint === browserSub.endpoint; }));

    function toggle(channel, event) {
      var next = JSON.parse(JSON.stringify(prefs));
      var list = next.channels[channel] || [];
      next.channels[channel] = list.indexOf(event) === -1 ? list.concat([event]) : list.filter(function (e) { return e !== event; });
      setPrefs(next);
    }

    function save() {
      setBusy('save');
      ui.api('/me/notifications', { method: 'POST', data: { prefs: prefs } })
        .then(function (payload) { load(payload); ui.toast('Benachrichtigungen gespeichert'); })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(''); });
    }

    function test() {
      setBusy('test');
      ui.api('/me/notifications/test', { method: 'POST' })
        .then(function (result) {
          var names = data.channels;
          var sent = Object.keys(result.results || {}).filter(function (k) { return result.results[k]; }).map(function (k) { return names[k]; });
          ui.toast(sent.length ? 'Test gesendet über: ' + sent.join(', ') : 'Kein Kanal ist eingerichtet.', { tone: sent.length ? 'info' : 'error' });
        })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(''); });
    }

    function enablePush() {
      setBusy('push');
      subscribe(push.public_key)
        .then(function (payload) { load(payload); return currentSubscription().then(setBrowserSub); })
        .then(function () { ui.toast('Benachrichtigungen in diesem Browser eingeschaltet'); })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(''); });
    }

    function removeDevice(endpoint) {
      setBusy('push');
      var unsubscribeLocal = browserSub && browserSub.endpoint === endpoint ? browserSub.unsubscribe().catch(function () {}) : Promise.resolve();
      unsubscribeLocal
        .then(function () { return ui.api('/me/push-subscriptions', { method: 'DELETE', data: { endpoint: endpoint } }); })
        .then(function (payload) { load(payload); return currentSubscription().then(setBrowserSub); })
        .catch(function (e) { ui.toast(ui.errorMessage(e), { tone: 'error' }); })
        .then(function () { setBusy(''); });
    }

    var channelKeys = Object.keys(data.channels).filter(function (k) { return k !== 'signal' || available.signal; });

    return h('div', { className: 'fk-stack fk-notify' },
      h('p', { className: 'fk-muted' }, 'Wählen Sie, worüber und auf welchem Weg Sie informiert werden. Die Nachrichten enthalten nur Nummer, Betreff und Abteilung, keine Inhalte oder Kontaktdaten.'),

      h('div', { className: 'fk-notify__channels' },
        h(ChannelStatus, { icon: 'email', title: 'E-Mail', ok: channelReady.email, text: available.email ? 'An ' + available.email : 'Ihr Konto hat keine E-Mail-Adresse.' }),
        h(ChannelStatus, { icon: 'format-chat', title: 'Telegram', ok: channelReady.telegram,
          text: available.telegram ? 'Ihr Telegram-Konto ist verknüpft.' : 'Noch nicht verknüpft. Die Verknüpfung erstellt ein Administrator unter Kontaktform → Telegram.' }),
        h(ChannelStatus, { icon: 'bell', title: 'Browser', ok: channelReady.webpush,
          text: !push.enabled ? 'Vom Administrator nicht eingeschaltet (Automatisierung → Benachrichtigungen).'
            : !pushSupported() ? 'Dieser Browser unterstützt keine Benachrichtigungen oder die Seite läuft nicht über HTTPS.'
            : 'Kostenlos. Der Browser muss die Freigabe erlauben. Ist der Browser geschlossen, kommt die Nachricht erst beim nächsten Start.' },
          push.enabled && pushSupported() ? h('div', { className: 'fk-stack' },
            browserSubscribed
              ? h('span', { className: 'fk-hint' }, 'In diesem Browser eingeschaltet.')
              : h('button', { type: 'button', className: 'fk-button fk-button--sm', disabled: busy === 'push', onClick: enablePush }, 'In diesem Browser einschalten'),
            (data.push_subscriptions || []).length ? h('ul', { className: 'fk-notify__devices' }, data.push_subscriptions.map(function (s) {
              return h('li', { key: s.endpoint },
                h('span', null, (s.label || 'Browser') + (browserSub && browserSub.endpoint === s.endpoint ? ' (dieser Browser)' : '')),
                h('button', { type: 'button', className: 'fk-button fk-button--ghost fk-button--sm', disabled: busy === 'push', onClick: function () { removeDevice(s.endpoint); } }, 'Entfernen'));
            })) : null) : null),
        available.signal ? h(ChannelStatus, { icon: 'smartphone', title: 'Signal', ok: channelReady.signal, text: 'Inoffizieller Weg über signal-cli.' },
          h('div', { className: 'fk-field' },
            h('label', { className: 'fk-label', htmlFor: 'fk-signal-phone' }, 'Ihre Signal-Nummer'),
            h('input', { id: 'fk-signal-phone', className: 'fk-input', type: 'tel', placeholder: '+49 170 1234567', value: prefs.signal_phone || '',
              onChange: function (e) { setPrefs(Object.assign({}, prefs, { signal_phone: e.target.value })); } }),
            h('span', { className: 'fk-hint' }, available.signal_risk))) : null),

      h('table', { className: 'fk-table fk-notify__matrix' },
        h('caption', { className: 'screen-reader-text' }, 'Benachrichtigungen je Ereignis und Kanal'),
        h('thead', null, h('tr', null,
          h('th', { scope: 'col' }, 'Ereignis'),
          channelKeys.map(function (k) { return h('th', { key: k, scope: 'col', className: 'fk-num' }, data.channels[k]); }))),
        h('tbody', null, Object.keys(data.events).map(function (event) {
          return h('tr', { key: event },
            h('th', { scope: 'row' }, data.events[event], event === 'new_ticket' ? h('div', { className: 'fk-hint' }, 'Jede neue Anfrage – für Leitung oder kleine Teams.') : null),
            channelKeys.map(function (channel) {
              var checked = (prefs.channels[channel] || []).indexOf(event) !== -1;
              return h('td', { key: channel, className: 'fk-num' },
                h('input', { type: 'checkbox', checked: checked, 'aria-label': data.events[event] + ' per ' + data.channels[channel], onChange: function () { toggle(channel, event); } }));
            }));
        }))),

      h('div', { className: 'fk-row' },
        h('button', { type: 'button', className: 'fk-button fk-button--primary', disabled: busy === 'save', onClick: save }, busy === 'save' ? 'Wird gespeichert …' : 'Speichern'),
        h('button', { type: 'button', className: 'fk-button', disabled: busy === 'test', onClick: test }, 'Test an mich senden')));
  }

  function Dialog(props) {
    return h(ui.Dialog, { title: 'Meine Benachrichtigungen', onClose: props.onClose }, h(Panel));
  }

  window.fkNotify = { Panel: Panel, Dialog: Dialog };
})(window.fkUI);
