/**
 * Feuer-Kontaktform – Übersicht (dashboard): current workload and figures
 * for a chosen period. Plain wp.element without JSX.
 */
(function (ui) {
  'use strict';
  if (!ui) { return; }

  var h = ui.h;
  var el = ui.el;
  var useState = el.useState;
  var useEffect = el.useEffect;
  var Icon = ui.Icon;
  var config = ui.config;

  var PERIODS = [[7, '7 Tage'], [30, '30 Tage'], [90, '90 Tage'], [365, '12 Monate']];
  var number = new Intl.NumberFormat('de-DE');

  function duration(minutes) {
    if (minutes === null || minutes === undefined) { return '–'; }
    if (minutes < 60) { return minutes + ' Min.'; }
    var hours = Math.floor(minutes / 60);
    if (hours < 48) { var rest = minutes % 60; return hours + ' Std.' + (rest ? ' ' + rest + ' Min.' : ''); }
    return Math.round(hours / 24) + ' Tage';
  }

  function deskLink(view) { return config.deskUrl + '&view=' + view; }

  /** Groups the daily series into weeks (90 days) or months (12 months). */
  function bucket(series, days) {
    if (days <= 30) {
      return series.map(function (d) { return { label: d.date.slice(8, 10) + '.' + d.date.slice(5, 7) + '.', title: d.date.split('-').reverse().join('.'), created: d.created, resolved: d.resolved }; });
    }
    var groups = [];
    var map = {};
    series.forEach(function (d) {
      var date = new Date(d.date + 'T12:00:00');
      var key;
      var label;
      if (days > 90) {
        key = d.date.slice(0, 7);
        label = new Intl.DateTimeFormat('de-DE', { month: 'short' }).format(date);
      } else {
        var monday = new Date(date);
        monday.setDate(date.getDate() - ((date.getDay() + 6) % 7));
        key = monday.toISOString().slice(0, 10);
        label = String(monday.getDate()).padStart(2, '0') + '.' + String(monday.getMonth() + 1).padStart(2, '0') + '.';
      }
      if (!map[key]) { map[key] = { label: label, title: days > 90 ? label + ' ' + d.date.slice(0, 4) : 'Woche ab ' + label, created: 0, resolved: 0 }; groups.push(map[key]); }
      map[key].created += d.created;
      map[key].resolved += d.resolved;
    });
    return groups;
  }

  function BarChart(props) {
    var data = props.data;
    var max = Math.max(1, Math.max.apply(null, data.map(function (d) { return Math.max(d.created, d.resolved); })));
    var step = max <= 5 ? 1 : Math.ceil(max / 4);
    var top = Math.ceil(max / step) * step;
    var width = 720;
    var height = 220;
    var padL = 32;
    var padB = 26;
    var plotW = width - padL - 8;
    var plotH = height - padB - 8;
    var slot = plotW / data.length;
    var bar = Math.max(2, Math.min(18, slot / 2 - 2));
    var labelEvery = Math.ceil(data.length / 12);
    var ticks = [];
    for (var v = 0; v <= top; v += step) { ticks.push(v); }
    var totalCreated = data.reduce(function (a, d) { return a + d.created; }, 0);
    var totalResolved = data.reduce(function (a, d) { return a + d.resolved; }, 0);

    function y(value) { return 8 + plotH - (value / top) * plotH; }

    return h('figure', { className: 'fk-chart' },
      h('div', { className: 'fk-chart__legend', 'aria-hidden': 'true' },
        h('span', { className: 'fk-chart__key fk-chart__key--created' }, 'Eingegangen'),
        h('span', { className: 'fk-chart__key fk-chart__key--resolved' }, 'Erledigt')),
      h('svg', { viewBox: '0 0 ' + width + ' ' + height, role: 'img', 'aria-label': 'Eingegangen ' + totalCreated + ', erledigt ' + totalResolved + ' im Zeitraum', className: 'fk-chart__svg' },
        ticks.map(function (t) {
          return h('g', { key: 't' + t },
            h('line', { x1: padL, x2: width - 8, y1: y(t), y2: y(t), className: 'fk-chart__grid' }),
            h('text', { x: padL - 6, y: y(t) + 4, textAnchor: 'end', className: 'fk-chart__axis' }, number.format(t)));
        }),
        data.map(function (d, i) {
          var x = padL + i * slot + slot / 2;
          return h('g', { key: i },
            h('rect', { x: x - bar - 1, y: y(d.created), width: bar, height: Math.max(0, 8 + plotH - y(d.created)), className: 'fk-chart__bar fk-chart__bar--created' },
              h('title', null, d.title + ': ' + d.created + ' eingegangen')),
            h('rect', { x: x + 1, y: y(d.resolved), width: bar, height: Math.max(0, 8 + plotH - y(d.resolved)), className: 'fk-chart__bar fk-chart__bar--resolved' },
              h('title', null, d.title + ': ' + d.resolved + ' erledigt')),
            i % labelEvery === 0 ? h('text', { x: x, y: height - 8, textAnchor: 'middle', className: 'fk-chart__axis' }, d.label) : null);
        })),
      h('table', { className: 'screen-reader-text' },
        h('caption', null, 'Eingang und Erledigung'),
        h('thead', null, h('tr', null, h('th', null, 'Zeitraum'), h('th', null, 'Eingegangen'), h('th', null, 'Erledigt'))),
        h('tbody', null, data.map(function (d, i) { return h('tr', { key: i }, h('td', null, d.title), h('td', null, d.created), h('td', null, d.resolved)); }))));
  }

  function Tile(props) {
    var body = [
      h('span', { key: 'l', className: 'fk-stat__label' }, props.label),
      h('span', { key: 'v', className: 'fk-stat__value' + (props.alert ? ' fk-dash__alert' : '') }, props.value),
      props.hint ? h('span', { key: 'h', className: 'fk-stat__delta' }, props.hint) : null
    ];
    return props.href
      ? h('a', { className: 'fk-card fk-stat fk-dash__tile', href: props.href }, body)
      : h('div', { className: 'fk-card fk-stat' }, body);
  }

  function ShareList(props) {
    var total = props.items.reduce(function (a, i) { return a + i.count; }, 0) || 1;
    if (!props.items.length || props.items.every(function (i) { return !i.count; })) { return h('p', { className: 'fk-muted' }, 'Keine Daten im Zeitraum.'); }
    return h('ul', { className: 'fk-dash__shares' }, props.items.map(function (item) {
      var pct = Math.round(item.count * 100 / total);
      return h('li', { key: item.name },
        h('span', null, item.name),
        h('span', { className: 'fk-dash__share-bar', 'aria-hidden': 'true' }, h('span', { style: { width: pct + '%' } })),
        h('span', { className: 'fk-num' }, number.format(item.count)));
    }));
  }

  function App() {
    var daysState = useState(parseInt(ui.urlParam('tage'), 10) || 30);
    var days = daysState[0];
    var setDays = daysState[1];
    var dataState = useState({ loading: true, error: '', payload: null });
    var state = dataState[0];
    var setState = dataState[1];
    var notifyState = useState(false);
    var notify = notifyState[0];
    var setNotify = notifyState[1];

    useEffect(function () {
      setState(function (s) { return { loading: true, error: '', payload: s.payload, days: s.days }; });
      ui.setUrlParams({ tage: days === 30 ? '' : days });
      ui.api('/reports', { query: { days: days } })
        .then(function (payload) { setState({ loading: false, error: '', payload: payload, days: days }); })
        .catch(function (e) { setState({ loading: false, error: ui.errorMessage(e), payload: null }); });
    }, [days]);

    var tabsRef = el.useRef(null);
    ui.useTabIndicator(tabsRef, days);
    var p = state.payload;
    var counts = (p && p.counts) || {};
    var report = (p && p.report) || null;
    var k = (report && report.kpis) || {};

    return h('div', { className: 'fk-dash' },
      h('header', { className: 'fk-dash__head fk-dash__hero' },
        h(ui.MailArt, { kind: 'truck', className: 'fk-dash__hero-art' }),
        h('div', { className: 'fk-dash__hero-text' },
          h('div', { className: 'fk-title', 'aria-hidden': 'true' }, 'Übersicht'),
          h('p', { className: 'fk-muted' }, p ? (counts.awaiting ? counts.awaiting + (counts.awaiting === 1 ? ' Anfrage wartet' : ' Anfragen warten') + ' auf eine Antwort.' : 'Alle Anfragen sind beantwortet.') : '\u00a0')),
        h('div', { className: 'fk-row' },
          h('button', { type: 'button', className: 'fk-button', onClick: function () { setNotify(true); } }, h(Icon, { name: 'bell' }), 'Meine Benachrichtigungen'),
          h('a', { className: 'fk-button fk-button--primary', href: config.deskUrl }, 'Zum Ticket-Desk'))),

      h('section', { 'aria-labelledby': 'fk-dash-now' },
        h('h2', { id: 'fk-dash-now', className: 'fk-eyebrow' }, 'Jetzt'),
        h('div', { className: 'fk-dash__tiles' },
          // Same figure as the "Offen" view of the desk: without requests waiting for the sender.
          h(Tile, { label: 'Offen', value: p ? number.format(Math.max(0, (counts.open_total || 0) - (counts.pending || 0))) : '…', href: deskLink('unresolved') }),
          h(Tile, { label: 'Warten auf Antwort', value: p ? number.format(counts.awaiting || 0) : '…', href: deskLink('unresolved'), hint: 'neu oder Absender hat geschrieben' }),
          h(Tile, { label: 'Frist überschritten', value: p ? number.format(counts.overdue || 0) : '…', href: deskLink('overdue'), alert: counts.overdue > 0 }),
          h(Tile, { label: 'Nicht zugewiesen', value: p ? number.format(counts.unassigned || 0) : '…', href: deskLink('unassigned') }),
          h(Tile, { label: 'Wartet auf Rückmeldung', value: p ? number.format(counts.pending || 0) : '…', href: deskLink('pending') }))),

      h('section', { 'aria-labelledby': 'fk-dash-period', className: 'fk-dash__period' },
        h('div', { className: 'fk-dash__period-head' },
          h('h2', { id: 'fk-dash-period', className: 'fk-eyebrow' }, 'Zeitraum'),
          h('div', { className: 'fk-tabs', role: 'tablist', 'aria-label': 'Zeitraum wählen', ref: tabsRef }, PERIODS.map(function (period) {
            return h('button', { key: period[0], type: 'button', role: 'tab', className: 'fk-tab', 'aria-selected': days === period[0] ? 'true' : 'false', onClick: function () { setDays(period[0]); } }, period[1]);
          }))),
        state.error ? h(ui.Notice, { tone: 'danger' }, state.error) : null,
        report ? h('div', { key: 'report-' + (state.days || 0), className: 'fk-stack fk-view-enter' + (state.loading ? ' is-loading' : ''), 'aria-busy': state.loading ? 'true' : 'false' },
          h('div', { className: 'fk-dash__tiles' },
            h(Tile, { label: 'Neue Anfragen', value: number.format(k.created) }),
            h(Tile, { label: 'Erledigt', value: number.format(k.resolved) }),
            h(Tile, { label: 'Erste Antwort (Median)', value: duration(k.first_response_median_minutes), hint: k.answered ? 'aus ' + number.format(k.answered) + ' beantworteten Anfragen' : 'noch keine Antworten' }),
            h(Tile, { label: 'Antwortfrist eingehalten', value: k.sla_percent === null ? '–' : k.sla_percent + ' %', hint: k.sla_total ? number.format(k.sla_met) + ' von ' + number.format(k.sla_total) : 'keine Fristen im Zeitraum' })),
          h('div', { className: 'fk-card' },
            h('div', { className: 'fk-card__header' }, h('h3', { className: 'fk-heading' }, days > 90 ? 'Eingang und Erledigung pro Monat' : days > 30 ? 'Eingang und Erledigung pro Woche' : 'Eingang und Erledigung pro Tag')),
            h('div', { className: 'fk-card__body' }, h(BarChart, { data: bucket(report.series, days) }))),
          h('div', { className: 'fk-dash__columns' },
            h('div', { className: 'fk-card' },
              h('div', { className: 'fk-card__header' }, h('h3', { className: 'fk-heading' }, 'Nach Abteilung')),
              report.by_department.length ? h('table', { className: 'fk-table' },
                h('thead', null, h('tr', null, h('th', null, 'Abteilung'), h('th', { className: 'fk-num' }, 'Neu'), h('th', { className: 'fk-num' }, 'davon offen'))),
                h('tbody', null, report.by_department.map(function (d) {
                  return h('tr', { key: d.name }, h('td', null, d.name), h('td', { className: 'fk-num' }, number.format(d.created)), h('td', { className: 'fk-num' }, number.format(d.open)));
                }))) : h('div', { className: 'fk-card__body' }, h('p', { className: 'fk-muted' }, 'Keine Anfragen im Zeitraum.'))),
            h('div', { className: 'fk-card' },
              h('div', { className: 'fk-card__header' }, h('h3', { className: 'fk-heading' }, 'Nach zuständiger Person')),
              report.by_assignee.length ? h('table', { className: 'fk-table' },
                h('thead', null, h('tr', null, h('th', null, 'Person'), h('th', { className: 'fk-num' }, 'Neu zugewiesen'), h('th', { className: 'fk-num' }, 'Erledigt'))),
                h('tbody', null, report.by_assignee.map(function (d) {
                  return h('tr', { key: d.name }, h('td', null, d.name), h('td', { className: 'fk-num' }, number.format(d.created)), h('td', { className: 'fk-num' }, number.format(d.resolved)));
                }))) : h('div', { className: 'fk-card__body' }, h('p', { className: 'fk-muted' }, 'Keine Anfragen im Zeitraum.'))),
            h('div', { className: 'fk-card' },
              h('div', { className: 'fk-card__header' }, h('h3', { className: 'fk-heading' }, 'Eingangsweg')),
              h('div', { className: 'fk-card__body' }, h(ShareList, { items: report.by_origin }))),
            h('div', { className: 'fk-card' },
              h('div', { className: 'fk-card__header' }, h('h3', { className: 'fk-heading' }, 'Priorität')),
              h('div', { className: 'fk-card__body' }, h(ShareList, { items: report.by_priority }))))) : (state.loading ? h('p', { className: 'fk-muted' }, 'Wird geladen …') : null)),

      notify && window.fkNotify ? h(window.fkNotify.Dialog, { onClose: function () { setNotify(false); } }) : null);
  }

  ui.mount(App);
})(window.fkUI);
