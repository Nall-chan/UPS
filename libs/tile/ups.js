/* UPS – Instanz-Kachel der Module UPS apcupsd und UPS NUT: Zustand der USV, Akkuladung und Auslastung, Verlaufsgraphen ausgewählter Messwerte
   (Daten über die Aktion TileHistory: kurzer Zeitraum aus dem Puffer der Instanz, längere aus dem Archiv) und die
   Messwerte mit ihrem aktuellen Wert.
   Aufbau nach kachel-design.md: ab „wide“ zwei Spalten (links Zustand, rechts Graphen und Messwerte), Zeitraum als Chips.
   Abweichung: Schmale, hohe Kacheln haben die eigene Stufe „tall“ (alles untereinander), sonst füllt ein einziger Graph die
   ganze Höhe, obwohl Platz für alle Graphen und die Messwerte ist.
   Abweichung: Je Messwert ein eigener Graph, weil die Messwerte verschiedene Einheiten haben. */
(function () {
  'use strict';
  const UPS = window.UPS;
  if (!UPS) return;
  const T = UPS.T, esc = UPS.esc;
  // Ab dieser Höhe passen Kopfzeile, zwei Graphen und die ersten Messwerte untereinander
  UPS.tallHeight = 380;
  const RANGE_TEXT = { '2h': '2 hours', '2d': '2 days', '30d': '30 days', '365d': '365 days' };
  // Skala der Graphen (viewBox), die Linie behält ihre Breite (vector-effect)
  const W = 1000, H = 100, PAD = 4;

  // Auswahl je Instanz im Browser merken
  const key = name => 'ups.' + UPS.cfg.instance + '.' + name;
  const load = (name, def) => {
    try {
      const v = localStorage.getItem(key(name));
      return v === null ? def : JSON.parse(v);
    } catch (e) { return def; }
  };
  const save = (name, value) => {
    try { localStorage.setItem(key(name), JSON.stringify(value)); } catch (e) { /* ohne Speicher */ }
  };
  let range = load('range', '2h');
  let picked = load('series', null); // null = Vorauswahl der Instanz
  // Verlaufsdaten je Zeitraum und Messwert. Symcon sendet jede Antwort an alle offenen Kacheln der Instanz, also auch an
  // solche mit anderer Auswahl. Eine Antwort ersetzt deshalb nur die Messwerte, die sie enthält; sonst verdrängen sich
  // zwei Kacheln gegenseitig die Daten und fordern sie endlos neu an.
  const history = {};
  let pending = { request: '', at: 0 };
  let refreshTimer = 0;

  const find = (data, id) => (data.values || []).find(v => v.id === id);
  // Messwert zu einer Rolle (Akkuladung, Auslastung …); die Zuordnung zum Ident liefert das Modul
  const role = (data, name) => find(data, (data.roles || {})[name]);
  const chartable = data => (data.values || []).filter(v => v.chart);
  // Gewählte Messwerte: Auswahl im Browser, sonst die der Instanz, sonst der erste Messwert mit Zahlenwert
  const selected = data => {
    const list = chartable(data);
    if (Array.isArray(picked)) return list.filter(v => picked.indexOf(v.id) >= 0);
    const preset = list.filter(v => v.on);
    return preset.length ? preset : list.slice(0, 1);
  };
  const rangeInfo = data => (data.ranges || []).find(r => r.key === range) || { key: range, refresh: 60 };

  const format = (v, c) => {
    if (v === null || v === undefined) return '';
    const text = v.toLocaleString(undefined, { minimumFractionDigits: c.digits || 0, maximumFractionDigits: c.digits || 0 });
    return c.suffix ? text + ' ' + c.suffix : text;
  };
  const longRange = () => range === '30d' || range === '365d';
  const clock = ts => {
    const d = new Date(ts * 1000);
    if (longRange()) return d.toLocaleDateString(undefined, { day: '2-digit', month: '2-digit', year: '2-digit' });
    const time = d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    return range === '2h' ? time : d.toLocaleDateString(undefined, { day: '2-digit', month: '2-digit' }) + ' ' + time;
  };

  // Verlaufsdaten anfordern, wenn die Kachel Graphen zeigt und ihr Stand zu alt ist oder ein gewählter Messwert fehlt
  // Neue Messwerte erreichen alle offenen Kacheln gleichzeitig. Das Auffrischen vorhandener Daten beginnt deshalb zufällig
  // verzögert: Die Antwort an die erste Kachel gilt auch für die übrigen mit gleicher Auswahl. Fehlende Daten sofort.
  function requestHistory(immediately) {
    const ids = selected(UPS.data).map(v => v.id);
    if (UPS.size === 'mini' || !ids.length) return;
    const now = Date.now() / 1000;
    const have = history[range] || {}, refresh = rangeInfo(UPS.data).refresh;
    // Das Alter zählt ab dem Empfang: Die Uhren von Server und Browser können voneinander abweichen
    if (ids.every(id => have[id] && (now - have[id].received) < refresh)) return;
    if (!immediately && ids.every(id => have[id])) {
      if (!refreshTimer) refreshTimer = setTimeout(() => { refreshTimer = 0; requestHistory(true); }, Math.random() * 2000);
      return;
    }
    const request = range + '|' + ids.join(',');
    if (pending.request === request && (now - pending.at) < 20) return;
    pending = { request: request, at: now };
    UPS.act('TileHistory', request);
  }

  function chart(c, h) {
    const head = '<div class="chart" data-ch="' + esc(c.id) + '"><div class="clabel"><span class="cname">' + esc(T(c.name)) + '</span>';
    const note = text => head + '</div><div class="cnote">' + esc(T(text)) + '</div></div>';
    if (!h) return note('Loading');
    if (h.unlogged) return note('Not archived');
    const values = h.values;
    const numbers = values.filter(v => v !== null);
    if (!numbers.length) return note('No data');
    let min = Math.min.apply(null, numbers), max = Math.max.apply(null, numbers);
    const hi = max, lo = min;
    // Die Skala umfasst mindestens 10 % des größten Betrags, sonst wirkt Messrauschen wie ein starker Ausschlag
    const least = Math.max(Math.abs(min), Math.abs(max)) * 0.1 || 1;
    if ((max - min) < least) {
      const mid = (min + max) / 2;
      min = mid - least / 2;
      max = mid + least / 2;
    }
    const span = Math.max(1, h.stamp - h.from);
    let path = '', open = false;
    values.forEach((v, i) => {
      if (v === null) { open = false; return; }
      const x = Math.max(0, Math.min(W, (h.time[i] - h.from) / span * W));
      const y = H - PAD - (v - min) / (max - min) * (H - 2 * PAD);
      // Ein einzelner Wert ergäbe keine Linie, deshalb als kurzer Strich
      path += (open ? 'L' : 'M') + x.toFixed(1) + ' ' + y.toFixed(1) + (numbers.length === 1 ? 'h1' : '');
      open = true;
    });
    // Wertebereich des Zeitraums, beim Überfahren steht dort der Wert am Fadenkreuz
    const bounds = format(lo, c) === format(hi, c) ? format(hi, c) : format(lo, { digits: c.digits }) + ' – ' + format(hi, c);
    return head + '<span class="cval" data-max="' + esc(bounds) + '">' + esc(bounds) + '</span></div>' +
      '<svg viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" aria-hidden="true"><path class="line" vector-effect="non-scaling-stroke" d="' + path + '"/></svg>' +
      '<i class="cross" hidden></i></div>';
  }

  // Jüngste Daten der gezeigten Messwerte, sie geben die Zeitachse vor
  const newest = list => list.map(c => (history[range] || {})[c.id]).filter(Boolean).reduce((a, b) => a && a.stamp >= b.stamp ? a : b, null);

  function charts(data, limit) {
    let list = selected(data);
    if (!list.length) return '<div class="empty">' + esc(T(chartable(data).length ? 'No measurement selected' : 'No data')) + '</div>';
    if (limit) list = list.slice(0, limit);
    const have = history[range] || {};
    const h = newest(list);
    const axis = h ? '<div class="xaxis"><span>' + esc(clock(h.from)) + '</span><span class="now"></span><span>' + esc(clock(h.stamp)) + '</span></div>' : '';
    return '<div class="charts">' + list.map(c => chart(c, have[c.id])).join('') + '</div>' + axis;
  }

  const chips = data => '<div class="seg">' + (data.ranges || []).map(r =>
    '<button class="' + (r.key === range ? 'on' : '') + '" data-on="range" data-range="' + esc(r.key) + '">' + esc(T(RANGE_TEXT[r.key] || r.key)) + '</button>').join('') + '</div>';

  const badge = (state, tint) => '<span class="badge ' + esc(state.role) + (tint ? ' tint' : '') + '">' + esc(T(String(state.key))) + '</span>';

  // Kennzahl: Akkuladung, darunter der Zustand der USV; ohne Akkuladung der Zustand als Text
  function kpi(data, extra) {
    const charge = role(data, 'charge');
    const alert = data.state.role === 'error' ? ' alert' : '';
    if (!charge) {
      return '<div class="kpi' + alert + '"><div class="big text">' + esc(T(String(data.state.key))) + '</div></div>';
    }
    return '<div class="kpi' + alert + '"><div class="big">' + esc(charge.text) + '</div><div class="sub">' + badge(data.state) + (extra || '') + '</div></div>';
  }

  const meter = v => {
    if (!v) return '';
    const width = Math.max(0, Math.min(100, Number(v.value) || 0));
    return '<div class="row meter"><span class="mlabel" title="' + esc(T(v.name)) + '">' + esc(T(v.name)) + '</span>' +
      '<span class="bar"><i style="width:' + width.toFixed(1) + '%"></i></span><span class="mvalue">' + esc(v.text) + '</span></div>';
  };
  const line = v => v ? '<div class="row"><span class="main"><span class="l1">' + esc(T(v.name)) + '</span></span><span class="val">' + esc(v.text) + '</span></div>' : '';

  function summary(data) {
    let html = '';
    if ((data.flags || []).length) {
      html += '<div class="flags">' + data.flags.map(f => badge(f)).join('') + '</div>';
    }
    html += '<div class="rows scroll">' + meter(role(data, 'charge')) + meter(role(data, 'load')) + line(role(data, 'runtime')) + line(role(data, 'power'));
    if (data.event) {
      html += '<div class="row" title="' + esc(data.event.text) + '"><span class="main"><span class="l1">' + esc(data.event.text) + '</span>' +
        '<span class="l2">' + esc(T('Last event')) + ' ' + esc(data.event.time) + '</span></span></div>';
    }
    const time = data.updated ? new Date(data.updated * 1000).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) : '–';
    // Kommandos an die USV (nur Module, die steuern können), jeweils mit Sicherheitsabfrage
    const controls = (data.controls || []).map(c => '<button class="tool" data-act="TileCommand" data-value="' + UPS.val(c.id) +
      '" data-confirm="' + esc(T(c.confirm)) + '">' + esc(T(c.name)) + '</button>').join('');
    html += '</div>' + (controls ? '<div class="controls">' + controls + '</div>' : '');
    return html + '<button class="tool" data-act="TileRefresh" data-value="true">↻ ' + esc(T('Updated')) + ' ' + esc(time) + '</button>';
  }

  function valueList(data) {
    const sel = selected(data).map(v => v.id);
    const rows = (data.values || []).map(v => {
      const inner = '<span class="dot' + (sel.indexOf(v.id) >= 0 ? ' on' : '') + '"></span><span class="main"><span class="l1">' + esc(T(v.name)) + '</span></span>' +
        '<span class="val">' + esc(v.text) + '</span>';
      return v.chart
        ? '<li><button class="row" data-on="series" data-ch="' + esc(v.id) + '" title="' + esc(T('Chart')) + '">' + inner + '</button></li>'
        : '<li><div class="row off">' + inner + '</div></li>';
    }).join('');
    return '<div class="group channels"><div class="ghead"><span>' + esc(T('Measurements')) + '</span></div><ul class="list">' + rows + '</ul></div>';
  }

  UPS.render = (data, size) => {
    if (!data || !data.state) return '<div class="empty">' + esc(T('No data')) + '</div>';
    if (size === 'mini') return kpi(data);
    const left = role(data, 'runtime');
    const head = () => kpi(data, left ? '<span>' + esc(left.text) + '</span>' : '');
    if (size === 'compact') return head() + chips(data) + charts(data, 1);
    const main = '<div class="group grow"><div class="ghead">' + chips(data) + '</div>' + charts(data, 0) + '</div>' + valueList(data);
    if (size === 'tall') return head() + main;
    return '<div class="cols"><div class="col side">' + kpi(data) + summary(data) + '</div><div class="col main">' + main + '</div></div>';
  };
  UPS.afterRender = () => requestHistory();
  UPS.onMessage = msg => {
    if (msg.type !== 'history') return;
    const have = history[msg.range] = history[msg.range] || {};
    (msg.idents || []).forEach(id => {
      have[id] = {
        received: Date.now() / 1000, stamp: msg.stamp, from: msg.from, time: msg.time || [],
        values: (msg.values || {})[id] || [], unlogged: (msg.unlogged || []).indexOf(id) >= 0
      };
    });
    UPS.draw();
  };
  UPS.handlers.range = el => {
    range = el.dataset.range;
    save('range', range);
    UPS.draw();
    requestHistory(true);
  };
  UPS.handlers.series = el => {
    const id = el.dataset.ch;
    const now = selected(UPS.data).map(v => v.id);
    const at = now.indexOf(id);
    if (at >= 0) now.splice(at, 1); else now.push(id);
    picked = now;
    save('series', picked);
    UPS.draw();
  };

  // Fadenkreuz: Beim Überfahren zeigen alle Graphen den Wert zum selben Zeitpunkt, die Achse die Zeit dazu
  const app = document.getElementById('app');
  function leave() {
    app.querySelectorAll('.chart .cross').forEach(el => { el.hidden = true; });
    app.querySelectorAll('.chart .cval.hover').forEach(el => {
      el.textContent = el.dataset.max;
      el.classList.remove('hover');
    });
    const now = app.querySelector('.xaxis .now');
    if (now) now.textContent = '';
  }
  function hover(e) {
    const box = e.target.closest && e.target.closest('.chart');
    const shown = Array.from(app.querySelectorAll('.chart')).map(el => ({ id: el.dataset.ch }));
    const h = newest(shown);
    if (!box || !h || !h.time.length) { leave(); return; }
    const rect = box.getBoundingClientRect();
    const t = h.from + Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width)) * (h.stamp - h.from);
    const nearest = d => d.time.reduce((best, ts, i) => Math.abs(ts - t) < Math.abs(d.time[best] - t) ? i : best, 0);
    app.querySelectorAll('.chart').forEach(el => {
      const c = find(UPS.data, el.dataset.ch);
      const cross = el.querySelector('.cross'), val = el.querySelector('.cval');
      const d = (history[range] || {})[el.dataset.ch];
      if (!c || !d || !d.time.length || !cross || !val) return;
      const index = nearest(d), v = d.values[index];
      cross.hidden = false;
      cross.style.left = Math.max(0, Math.min(1, (d.time[index] - d.from) / Math.max(1, d.stamp - d.from))) * 100 + '%';
      val.textContent = (v === null || v === undefined) ? T('No data') : format(v, c);
      val.classList.add('hover');
    });
    const now = app.querySelector('.xaxis .now');
    if (now) now.textContent = clock(h.time[nearest(h)]);
  }
  app.addEventListener('pointermove', hover);
  app.addEventListener('pointerdown', hover);
  app.addEventListener('pointerleave', leave);
})();
