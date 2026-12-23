<?php
/**
 * export_newsCSV.php  —  Economic calendar viewer + API
 *
 *   export_newsCSV.php               -> interactive page (year picker, filters, downloads)
 *   export_newsCSV.php?years=1       -> JSON list of available years
 *   export_newsCSV.php?year=2020     -> JSON events for 2020 (date, time, impact, name)
 *
 * Sort: date ASC, time ASC, impact DESC (same timestamp -> highest impact first)
 */

require_once __DIR__ . '/db.php';   // provides $conn (mysqli)
$conn->set_charset('utf8mb4');

function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------- API: available years ----------
if (isset($_GET['years'])) {
    $res = $conn->query(
        "SELECT DISTINCT YEAR(event_time) AS y
         FROM economic_events
         WHERE event_time IS NOT NULL
         ORDER BY y ASC"
    );
    if (!$res) out(['success' => false, 'error' => $conn->error], 500);

    $years = [];
    while ($row = $res->fetch_assoc()) $years[] = (int)$row['y'];
    $res->free();
    out(['success' => true, 'years' => $years]);
}

// ---------- API: events for a year ----------
if (isset($_GET['year'])) {
    $year = filter_var($_GET['year'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1970, 'max_range' => 2100]
    ]);
    if ($year === false) out(['success' => false, 'error' => 'Invalid year'], 400);

    $start = sprintf('%04d-01-01 00:00:00', $year);
    $end   = sprintf('%04d-01-01 00:00:00', $year + 1);

    $stmt = $conn->prepare(
        "SELECT
            DATE_FORMAT(event_time, '%Y-%m-%d') AS date,
            DATE_FORMAT(event_time, '%H:%i:%s') AS time,
            impact,
            event_name
         FROM economic_events
         WHERE event_time >= ? AND event_time < ?
         ORDER BY event_time ASC, impact DESC, event_name ASC"
    );
    if (!$stmt) out(['success' => false, 'error' => $conn->error], 500);

    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $stmt->bind_result($date, $time, $impact, $name);

    $events = [];
    while ($stmt->fetch()) {
        $events[] = [
            'date'   => $date,
            'time'   => $time,
            'impact' => (int)$impact,
            'name'   => $name,
        ];
    }
    $stmt->close();
    $conn->close();

    out([
        'success' => true,
        'year'    => $year,
        'count'   => count($events),
        'events'  => $events,
    ]);
}

// ---------- No params -> serve the UI ----------
$conn->close();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Economic Calendar</title>
<style>
  :root{
    --bg:#0e1117; --panel:#161b22; --line:#262c36; --text:#e6edf3;
    --muted:#8b949e; --accent:#4c9aff; --chip:#21262d;
  }
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
  header{background:var(--panel);border-bottom:1px solid var(--line)}
  .wrap{max-width:1000px;margin:0 auto;padding:16px}
  h1{font-size:18px;margin:0 0 12px;display:flex;align-items:center;gap:10px}
  h1 small{font-size:12px;color:var(--muted);font-weight:400}
  .controls{display:flex;gap:8px;flex-wrap:wrap}
  select,input,button{background:var(--bg);color:var(--text);border:1px solid var(--line);border-radius:6px;padding:7px 10px;font:inherit}
  input{flex:1;min-width:180px}
  select:focus,input:focus{outline:none;border-color:var(--accent)}
  button{cursor:pointer}
  button:hover{border-color:var(--accent)}
  .filters{margin-top:12px;display:flex;flex-direction:column;gap:8px}
  .group{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
  .group>.label{color:var(--muted);width:70px;font-size:11px;text-transform:uppercase;letter-spacing:.05em}
  .chip{padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;background:var(--chip);border:1px solid transparent}
  .chip.off{opacity:.3}
  .mini{background:none;border:none;color:var(--accent);padding:2px 4px;font-size:12px}
  .bar{display:flex;justify-content:space-between;align-items:center;margin-top:12px;gap:8px;flex-wrap:wrap}
  #stats{color:var(--muted)}
  .bar .btns{display:flex;gap:6px}
  .bar a{color:var(--accent);font-size:12px;text-decoration:none;align-self:center;margin-right:6px}
  .hint{color:var(--muted);font-size:11px;margin-top:6px}

  main{max-width:1000px;margin:0 auto;padding:0 16px 48px}
  table{width:100%;border-collapse:collapse}
  td{padding:7px 8px;border-bottom:1px solid var(--line);vertical-align:middle}
  tr.day td{position:sticky;top:0;z-index:1;background:var(--panel);font-weight:600;padding:10px 8px}
  tr.day span{color:var(--muted);font-weight:400;font-size:12px;margin-left:8px}
  tr.ev:hover td{background:#1a2029}
  tr.same td{border-top:none}
  td.t{width:60px;color:var(--muted);font-variant-numeric:tabular-nums}
  td.c{width:56px}
  td.i{width:90px;text-align:right}
  .cur{font-size:11px;font-weight:700;padding:2px 6px;border-radius:4px;background:var(--chip);letter-spacing:.03em}
  .imp{font-size:11px;font-weight:600;padding:2px 8px;border-radius:999px}
  .imp0{background:var(--chip);color:var(--muted)}
  .imp1{background:rgba(245,197,66,.14);color:#f5c542}
  .imp2{background:rgba(255,140,66,.16);color:#ff8c42}
  .imp3{background:rgba(255,77,77,.18);color:#ff5c5c}
  .msg{text-align:center;color:var(--muted);padding:48px 8px}
  .msg.err{color:#ff6b6b}
  @media (max-width:560px){
    td.t{width:48px} td.c{width:48px} td.i{width:70px}
    .group>.label{width:100%}
  }
</style>
</head>
<body>
<header>
  <div class="wrap">
    <h1>Economic Calendar <small>times as stored in DB</small></h1>

    <div class="controls">
      <select id="year" title="Year"></select>
      <select id="month" title="Month"><option value="0">All months</option></select>
      <input id="search" type="search" placeholder="Search events… (e.g. CPI, NFP, PMI)">
    </div>

    <div class="filters">
      <div class="group" id="impactGroup">
        <span class="label">Impact</span>
        <span id="impactChips"></span>
        <button class="mini" data-all="impact">All</button>
      </div>
      <div class="group" id="curGroup">
        <span class="label">Currency</span>
        <span id="curChips"></span>
        <button class="mini" data-all="cur">All</button>
        <button class="mini" data-none="cur">None</button>
      </div>
    </div>
    <div class="hint">Click a chip to toggle · Shift+click to show only that one</div>

    <div class="bar">
      <span id="stats">—</span>
      <div class="btns">
        <a id="rawLink" href="#" target="_blank">Raw JSON ↗</a>
        <button id="dlJson">⬇ JSON</button>
        <button id="dlCsv">⬇ CSV</button>
      </div>
    </div>
  </div>
</header>

<main>
  <table><tbody id="tbody"><tr><td class="msg">Loading…</td></tr></tbody></table>
</main>

<script>
const API = location.pathname;
const IMPACT = {0:'None', 1:'Low', 2:'Medium', 3:'High'};
const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const $ = s => document.querySelector(s);
const tbody = $('#tbody');

let year = null, events = [], filtered = [];
let allImp = [], allCur = [];
let impOn = new Set(), curOn = new Set();

const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const impLabel = i => IMPACT[i] ?? ('Impact ' + i);

function showMsg(text, isErr = false) {
  tbody.innerHTML = `<tr><td class="msg${isErr ? ' err' : ''}">${esc(text)}</td></tr>`;
}

async function getJSON(url) {
  const r = await fetch(url, {cache: 'no-store'});
  const t = await r.text();
  let j;
  try { j = JSON.parse(t); } catch (e) { throw new Error('Bad response: ' + t.slice(0, 200)); }
  if (!j.success) throw new Error(j.error || 'Request failed');
  return j;
}

// ---------- init ----------
MONTHS.forEach((m, i) => $('#month').insertAdjacentHTML('beforeend', `<option value="${i + 1}">${m}</option>`));

async function init() {
  try {
    const {years} = await getJSON(API + '?years=1');
    if (!years.length) return showMsg('No events in database');
    $('#year').innerHTML = years.slice().reverse().map(y => `<option value="${y}">${y}</option>`).join('');
    const fromHash = parseInt(location.hash.slice(1), 10);
    const start = years.includes(fromHash) ? fromHash : years[years.length - 1];
    $('#year').value = String(start);
    loadYear(start);
  } catch (e) { showMsg(e.message, true); }
}

async function loadYear(y) {
  year = y;
  history.replaceState(null, '', '#' + y);
  $('#rawLink').href = API + '?year=' + y;
  showMsg('Loading ' + y + '…');
  $('#stats').textContent = '—';
  try {
    const j = await getJSON(API + '?year=' + y);
    events = j.events.map(e => {
      const m = e.name.match(/^([A-Z]{3})\s+(.*)$/);
      return {
        ...e,
        cur:   m ? m[1] : '—',
        title: m ? m[2] : e.name,
        month: +e.date.slice(5, 7),
        key:   e.name.toLowerCase()
      };
    });
    allImp = [...new Set(events.map(e => e.impact))].sort((a, b) => b - a);
    allCur = [...new Set(events.map(e => e.cur))].sort();

    // keep previous selections where possible, otherwise select all
    const keep = (prev, all) => {
      const s = new Set(all.filter(v => prev.has(v)));
      return s.size ? s : new Set(all);
    };
    impOn = impOn.size ? keep(impOn, allImp) : new Set(allImp);
    curOn = curOn.size ? keep(curOn, allCur) : new Set(allCur);

    buildChips();
    render();
  } catch (e) { showMsg(e.message, true); }
}

// ---------- chips ----------
function makeChips(container, values, set, labelFn, clsFn) {
  container.innerHTML = '';
  values.forEach(v => {
    const b = document.createElement('button');
    b.className = 'chip ' + clsFn(v) + (set.has(v) ? '' : ' off');
    b.textContent = labelFn(v);
    b.onclick = ev => {
      if (ev.shiftKey) { set.clear(); set.add(v); }
      else if (set.has(v)) set.delete(v);
      else set.add(v);
      buildChips(); render();
    };
    container.appendChild(b);
  });
}

function buildChips() {
  makeChips($('#impactChips'), allImp, impOn, impLabel, i => 'imp imp' + i);
  makeChips($('#curChips'), allCur, curOn, c => c, () => '');
}

document.querySelectorAll('[data-all]').forEach(b => b.onclick = () => {
  if (b.dataset.all === 'impact') impOn = new Set(allImp); else curOn = new Set(allCur);
  buildChips(); render();
});
document.querySelectorAll('[data-none]').forEach(b => b.onclick = () => {
  curOn.clear(); buildChips(); render();
});

// ---------- render ----------
function fmtDate(d) {
  return new Date(d + 'T00:00:00').toLocaleDateString('en-GB',
    {weekday: 'short', day: '2-digit', month: 'short', year: 'numeric'});
}

function render() {
  const q = $('#search').value.trim().toLowerCase();
  const m = +$('#month').value;

  filtered = events.filter(e =>
    impOn.has(e.impact) &&
    curOn.has(e.cur) &&
    (!m || e.month === m) &&
    (!q || e.key.includes(q))
  );

  $('#stats').textContent = `${filtered.length.toLocaleString()} of ${events.length.toLocaleString()} events · ${year}`;

  if (!filtered.length) return showMsg('No events match these filters');

  const out = [];
  let i = 0;
  while (i < filtered.length) {
    const d = filtered[i].date;
    let j = i;
    while (j < filtered.length && filtered[j].date === d) j++;
    const n = j - i;
    out.push(`<tr class="day"><td colspan="4">${fmtDate(d)}<span>${n} event${n > 1 ? 's' : ''}</span></td></tr>`);

    let prevTime = null;
    for (let k = i; k < j; k++) {
      const e = filtered[k];
      const same = e.time === prevTime;
      prevTime = e.time;
      out.push(
        `<tr class="ev${same ? ' same' : ''}">` +
          `<td class="t">${same ? '' : e.time.slice(0, 5)}</td>` +
          `<td class="c"><span class="cur">${esc(e.cur)}</span></td>` +
          `<td>${esc(e.title)}</td>` +
          `<td class="i"><span class="imp imp${e.impact}">${esc(impLabel(e.impact))}</span></td>` +
        `</tr>`
      );
    }
    i = j;
  }
  tbody.innerHTML = out.join('');
}

// ---------- downloads ----------
function download(name, text, type) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([text], {type}));
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
const fileBase = () => `news_${year}${filtered.length !== events.length ? '_filtered' : ''}`;

$('#dlJson').onclick = () => {
  if (!filtered.length) return;
  const data = {
    year,
    count: filtered.length,
    events: filtered.map(({date, time, impact, name}) => ({date, time, impact, name}))
  };
  download(fileBase() + '.json', JSON.stringify(data, null, 2), 'application/json');
};

$('#dlCsv').onclick = () => {
  if (!filtered.length) return;
  const rows = filtered.map(e =>
    [e.date, e.time, e.impact, '"' + e.name.replace(/"/g, '""') + '"'].join(','));
  download(fileBase() + '.csv', 'date,time,impact,name\n' + rows.join('\n'), 'text/csv');
};

// ---------- events ----------
$('#year').onchange = e => loadYear(+e.target.value);
$('#month').onchange = render;
let t;
$('#search').oninput = () => { clearTimeout(t); t = setTimeout(render, 150); };

init();
</script>
</body>
</html>