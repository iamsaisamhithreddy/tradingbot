<?php
/**
 * notify.php — Tradeedify control panel (alerts, voice, scrolling ticker)
 * Admin page : https://tradeedify.in/windows-app/notify.php
 * App API    : notify.php?action=poll&key=APP_KEY&since=ID
 * Settings   : config.php (same folder)
 */
require __DIR__ . '/config.php';

define('DATA_FILE', DATA_DIR . '/messages.json');
define('TICKER_FILE', DATA_DIR . '/ticker.json');
define('MAX_MESSAGES', 200);
define('MAX_TICKER', 30);

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0755, true);
}
if (!file_exists(DATA_DIR . '/.htaccess')) {
    file_put_contents(DATA_DIR . '/.htaccess',
        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

// ---------- generic locked JSON helpers ----------
function read_json_file($file, $empty) {
    if (!file_exists($file)) return $empty;
    $fp = fopen($file, 'r');
    if (!$fp) return $empty;
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : $empty;
}

function update_json_file($file, $empty, callable $fn) {
    $fp = fopen($file, 'c+');
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $d = $raw ? json_decode($raw, true) : null;
    if (!is_array($d)) $d = $empty;
    $d = $fn($d);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $d;
}

// ---------- alerts ----------
function read_store() {
    $d = read_json_file(DATA_FILE, ['last_id' => 0, 'messages' => []]);
    if (!isset($d['messages'])) $d = ['last_id' => 0, 'messages' => []];
    return $d;
}

function add_message($title, $message, $sound, $speak, $repeat, $rate, $url = '') {
    return update_json_file(DATA_FILE, ['last_id' => 0, 'messages' => []], function ($d) use ($title, $message, $sound, $speak, $repeat, $rate, $url) {
        if (!isset($d['messages'])) $d = ['last_id' => 0, 'messages' => []];
        $d['last_id']++;
        $entry = [
            'id'      => $d['last_id'],
            'title'   => $title,
            'message' => $message,
            'sound'   => $sound,
            'speak'   => $speak,
            'repeat'  => $repeat,
            'rate'    => $rate,
            'time'    => date('Y-m-d H:i:s'),
        ];
        if ($url !== '') $entry['url'] = $url;
        $d['messages'][] = $entry;
        if (count($d['messages']) > MAX_MESSAGES) {
            $d['messages'] = array_slice($d['messages'], -MAX_MESSAGES);
        }
        return $d;
    });
}

// ---------- ticker ----------
function active_ticker() {
    $d = read_json_file(TICKER_FILE, ['last_id' => 0, 'items' => []]);
    $now = time();
    $out = [];
    foreach (($d['items'] ?? []) as $it) {
        if (!empty($it['expires']) && $it['expires'] < $now) continue;
        $out[] = $it;
    }
    return $out;
}

function add_ticker($text, $type, $expires, $url = '') {
    update_json_file(TICKER_FILE, ['last_id' => 0, 'items' => []], function ($d) use ($text, $type, $expires, $url) {
        $now = time();
        $items = [];
        foreach (($d['items'] ?? []) as $it) {
            if (empty($it['expires']) || $it['expires'] >= $now) $items[] = $it;
        }
        $d['last_id'] = ($d['last_id'] ?? 0) + 1;
        $item = [
            'id'      => $d['last_id'],
            'text'    => $text,
            'type'    => $type,
            'created' => date('Y-m-d H:i:s'),
            'expires' => $expires,
        ];
        if ($url !== '') $item['url'] = $url;
        $items[] = $item;
        $d['items'] = array_slice($items, -MAX_TICKER);
        return $d;
    });
}

function delete_ticker($id) {
    update_json_file(TICKER_FILE, ['last_id' => 0, 'items' => []], function ($d) use ($id) {
        $d['items'] = array_values(array_filter($d['items'] ?? [], fn($it) => (int)$it['id'] !== (int)$id));
        return $d;
    });
}

function clear_ticker() {
    update_json_file(TICKER_FILE, ['last_id' => 0, 'items' => []], function ($d) {
        $d['items'] = [];
        return $d;
    });
}

function expiry_from_choice($choice) {
    $now = time();
    switch ($choice) {
        case '30m':   return $now + 30 * 60;
        case '1h':    return $now + 3600;
        case '4h':    return $now + 4 * 3600;
        case '24h':   return $now + 24 * 3600;
        case 'today': return strtotime('tomorrow') - 1;
        default:      return 0;
    }
}

// validate URL — must be http(s), returns '' if invalid
function sanitize_url($raw) {
    $u = trim((string)$raw);
    if ($u === '') return '';
    if (!preg_match('#^https?://#i', $u)) return '';
    $filtered = filter_var($u, FILTER_VALIDATE_URL);
    return $filtered !== false ? $filtered : '';
}

// ================= API for the Windows app =================
if (($_GET['action'] ?? '') === 'poll') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    tdfy_check_app_key();

    $store = read_store();
    $out = ['ok' => true, 'last_id' => (int)$store['last_id'], 'messages' => []];

    if (isset($_GET['since'])) {
        $since = (int)$_GET['since'];
        foreach ($store['messages'] as $m) {
            if ($m['id'] > $since) $out['messages'][] = $m;
        }
        $out['messages'] = array_slice($out['messages'], -20);
    }

    $out['ticker'] = array_map(function ($it) {
        $row = [
            'id'   => (int)$it['id'],
            'text' => $it['text'],
            'type' => $it['type'],
        ];
        if (!empty($it['url'])) $row['url'] = $it['url'];
        return $row;
    }, active_ticker());

    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ================= Admin page =================
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

$self  = strtok($_SERVER['REQUEST_URI'], '?');
$error = '';

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: $self");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    if (hash_equals(ADMIN_PASSWORD, (string)$_POST['password'])) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        header("Location: $self");
        exit;
    }
    $error = 'Wrong password';
}

$logged = !empty($_SESSION['admin']);

if ($logged && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Session expired, try again';
    } else {
        $form = $_POST['form'];

        if ($form === 'alert') {
            $title   = trim(mb_substr((string)($_POST['title'] ?? ''), 0, 80));
            $message = trim(mb_substr((string)($_POST['message'] ?? ''), 0, 3000));
            $sound   = in_array($_POST['sound'] ?? '', ['beep', 'chime', 'alarm', 'none'], true) ? $_POST['sound'] : 'beep';
            $speak   = !empty($_POST['speak']);
            $repeat  = max(1, min(3, (int)($_POST['repeat'] ?? 1)));
            $rate    = in_array($_POST['rate'] ?? '', ['slow', 'normal', 'fast'], true) ? $_POST['rate'] : 'normal';
            $url     = sanitize_url($_POST['alert_url'] ?? '');

            if ($message === '') {
                $error = 'Message cannot be empty';
            } elseif (($_POST['alert_url'] ?? '') !== '' && $url === '') {
                $error = 'Invalid URL — must start with http:// or https://';
            } else {
                add_message($title !== '' ? $title : 'Tradeedify Alert', $message, $sound, $speak, $repeat, $rate, $url);
                $_SESSION['last_speak'] = $speak;
                header("Location: $self?sent=1");
                exit;
            }
        }

        if ($form === 'ticker_add') {
            $text = trim(mb_substr((string)($_POST['ticker_text'] ?? ''), 0, 300));
            $type = in_array($_POST['ticker_type'] ?? '', ['news', 'info', 'buy', 'sell', 'warn'], true) ? $_POST['ticker_type'] : 'info';
            $url  = sanitize_url($_POST['ticker_url'] ?? '');
            if ($text === '') {
                $error = 'Ticker text cannot be empty';
            } elseif (($_POST['ticker_url'] ?? '') !== '' && $url === '') {
                $error = 'Invalid URL — must start with http:// or https://';
            } else {
                add_ticker($text, $type, expiry_from_choice($_POST['ticker_expiry'] ?? 'never'), $url);
                header("Location: $self?ticker=1#ticker");
                exit;
            }
        }

        if ($form === 'ticker_delete') {
            delete_ticker((int)($_POST['id'] ?? 0));
            header("Location: $self#ticker");
            exit;
        }

        if ($form === 'ticker_clear') {
            clear_ticker();
            header("Location: $self#ticker");
            exit;
        }
    }
}

$lastSpeak = !empty($_SESSION['last_speak']);
$recent = $logged ? array_reverse(array_slice(read_store()['messages'], -15)) : [];
$ticker = $logged ? active_ticker() : [];
$typeIcon = ['news' => '🚨', 'info' => 'ℹ️', 'buy' => '🟢', 'sell' => '🔴', 'warn' => '⚠️'];

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function expires_label($ts) {
    if (empty($ts)) return 'never expires';
    $left = $ts - time();
    if ($left <= 0) return 'expired';
    if ($left < 3600) return 'expires in ' . ceil($left / 60) . ' min';
    return 'expires ' . date('d M, h:i A', $ts);
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tradeedify Alerts</title>
<style>
  * { box-sizing: border-box; }
  body { font-family: Segoe UI, Arial, sans-serif; background: #0f172a; color: #e2e8f0; margin: 0; padding: 24px 16px; }
  .wrap { max-width: 680px; margin: 0 auto; }
  h1 { font-size: 24px; margin: 0 0 16px; }
  h2 { font-size: 18px; margin: 0 0 4px; }
  .sub { font-size: 13px; color: #64748b; margin-bottom: 8px; }
  .card { background: #1e293b; border-radius: 12px; padding: 20px; margin-bottom: 20px; }
  label { display: block; font-size: 13px; color: #94a3b8; margin: 12px 0 6px; }
  input[type=text], input[type=url], input[type=password], textarea, select {
    width: 100%; padding: 10px 12px; border-radius: 8px; border: 1px solid #334155;
    background: #0f172a; color: #e2e8f0; font-size: 15px; font-family: inherit;
  }
  textarea { min-height: 100px; resize: vertical; }
  .row { display: flex; gap: 12px; }
  .row > div { flex: 1; }
  .speak-box { display: flex; align-items: center; gap: 10px; background: #0f172a; border: 1px solid #334155; border-radius: 8px; padding: 12px; margin-top: 16px; cursor: pointer; }
  .speak-box input { width: 20px; height: 20px; accent-color: #22c55e; }
  .speak-box span { font-size: 15px; color: #e2e8f0; }
  #voiceOpts { display: none; }
  #voiceOpts.show { display: block; }
  .templates { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
  .templates button { width: auto; margin: 0; padding: 6px 12px; font-size: 13px; background: #334155; }
  .templates button:hover { background: #475569; }
  button { margin-top: 16px; padding: 12px 24px; border: none; border-radius: 8px; background: #22c55e; color: #fff; font-size: 16px; cursor: pointer; width: 100%; font-family: inherit; }
  button:hover { background: #16a34a; }
  button.small { width: auto; margin: 0; padding: 6px 12px; font-size: 13px; }
  button.danger { background: #7f1d1d; color: #fecaca; }
  button.danger:hover { background: #991b1b; }
  .ok { background: #14532d; color: #bbf7d0; padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; }
  .err { background: #7f1d1d; color: #fecaca; padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; }
  .msg { border-bottom: 1px solid #334155; padding: 10px 0; }
  .msg:last-child { border-bottom: none; }
  .msg b { color: #f8fafc; }
  .meta { font-size: 12px; color: #64748b; margin-top: 4px; }
  .top { display: flex; justify-content: space-between; align-items: center; }
  .top a { color: #94a3b8; font-size: 14px; }
  .tick { display: flex; justify-content: space-between; align-items: center; gap: 12px; border-bottom: 1px solid #334155; padding: 10px 0; }
  .tick:last-child { border-bottom: none; }
  .tick-text { flex: 1; word-break: break-word; }
  .tick-url { font-size: 12px; color: #60a5fa; margin-top: 3px; word-break: break-all; }
  .url-hint { font-size: 12px; color: #64748b; margin-top: 4px; }
  .preview { margin-top: 14px; background: #0b1220; border: 1px solid #334155; border-radius: 8px; overflow: hidden; height: 32px; position: relative; }
  .preview-track { position: absolute; white-space: nowrap; top: 6px; animation: scroll 20s linear infinite; font-size: 14px; }
  @keyframes scroll { from { transform: translateX(100%); } to { transform: translateX(-100%); } }
  .t-news { color: #fca5a5; } .t-info { color: #93c5fd; } .t-buy { color: #86efac; } .t-sell { color: #fca5a5; } .t-warn { color: #fde68a; }
</style>
</head>
<body>
<div class="wrap">
<?php if (!$logged): ?>
  <h1>🔔 Tradeedify Alerts</h1>
  <div class="card">
    <?php if ($error): ?><div class="err"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
      <label>Admin password</label>
      <input type="password" name="password" autofocus required>
      <button type="submit">Login</button>
    </form>
  </div>
<?php else: ?>
  <div class="top">
    <h1>🔔 Tradeedify Control Panel</h1>
    <a href="?logout=1">Logout</a>
  </div>

  <?php if ($error): ?><div class="err"><?= e($error) ?></div><?php endif; ?>

  <!-- ================= ALERT ================= -->
  <div class="card">
    <h2>Send Desktop Alert</h2>
    <div class="sub">Popup + sound (+ voice) on every app</div>
    <?php if (isset($_GET['sent'])): ?><div class="ok">✅ Sent! The app will show it within 5 seconds.</div><?php endif; ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="form" value="alert">

      <label>Quick templates</label>
      <div class="templates">
        <button type="button" onclick="tpl('🚨 High Impact News','High impact news in 5 minutes. Avoid new trades.','alarm',true)">News in 5 min</button>
        <button type="button" onclick="tpl('📰 News Released','News is out. Watch for volatility.','alarm',true)">News released</button>
        <button type="button" onclick="tpl('🟢 BUY Signal','EURUSD buy signal. Check the chart.','chime',true)">BUY signal</button>
        <button type="button" onclick="tpl('🔴 SELL Signal','EURUSD sell signal. Check the chart.','chime',true)">SELL signal</button>
      </div>

      <label>Title</label>
      <input type="text" name="title" id="title" maxlength="80" placeholder="e.g. 🚨 US CPI News">

      <label>Message</label>
      <textarea name="message" id="message" maxlength="3000" required placeholder="Type your alert message (any language)..."></textarea>

      <label>Link URL <span style="font-weight:400;color:#475569">(optional — clicking the notification or history item opens this)</span></label>
      <input type="url" name="alert_url" maxlength="500" placeholder="https://example.com/article">
      <div class="url-hint">🔗 Leave blank for no link. When set, clicking the popup notification opens your browser directly.</div>

      <label>Sound</label>
      <select name="sound" id="sound">
        <option value="beep">🔊 Beep (2 short)</option>
        <option value="chime">🎵 Chime</option>
        <option value="alarm">🚨 Alarm (urgent)</option>
        <option value="none">🔇 No sound</option>
      </select>

      <label class="speak-box">
        <input type="checkbox" name="speak" id="speak" value="1" <?= $lastSpeak ? 'checked' : '' ?> onchange="toggleVoice()">
        <span>🗣 Speak out loud (app reads the message)</span>
      </label>

      <div id="voiceOpts" class="<?= $lastSpeak ? 'show' : '' ?>">
        <div class="row">
          <div>
            <label>Repeat</label>
            <select name="repeat">
              <option value="1">1 time</option>
              <option value="2">2 times</option>
              <option value="3">3 times</option>
            </select>
          </div>
          <div>
            <label>Speed</label>
            <select name="rate">
              <option value="normal">Normal</option>
              <option value="slow">Slow</option>
              <option value="fast">Fast</option>
            </select>
          </div>
        </div>
      </div>

      <button type="submit">Send Alert</button>
    </form>
  </div>

  <!-- ================= TICKER ================= -->
  <div class="card" id="ticker">
    <h2>📰 Scrolling Ticker</h2>
    <div class="sub">Lines that keep scrolling under the app toolbar (no popup, no sound)</div>
    <?php if (isset($_GET['ticker'])): ?><div class="ok">✅ Added! It will appear in the app within 5 seconds.</div><?php endif; ?>

    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="form" value="ticker_add">

      <label>Ticker text</label>
      <input type="text" name="ticker_text" maxlength="300" required placeholder="e.g. US CPI at 6:00 PM IST — expect volatility on USD pairs">

      <label>Link URL <span style="font-weight:400;color:#475569">(optional — clicking the item in the app opens this)</span></label>
      <input type="url" name="ticker_url" maxlength="500" placeholder="https://example.com/article">
      <div class="url-hint">🔗 Leave blank for no link. When set, a 🔗 icon appears on the item and clicking it opens your browser.</div>

      <div class="row">
        <div>
          <label>Type</label>
          <select name="ticker_type">
            <option value="news">🚨 News</option>
            <option value="info">ℹ️ Info</option>
            <option value="buy">🟢 Buy</option>
            <option value="sell">🔴 Sell</option>
            <option value="warn">⚠️ Warning</option>
          </select>
        </div>
        <div>
          <label>Auto-remove</label>
          <select name="ticker_expiry">
            <option value="never">Never</option>
            <option value="30m">After 30 minutes</option>
            <option value="1h">After 1 hour</option>
            <option value="4h">After 4 hours</option>
            <option value="today">End of today</option>
            <option value="24h">After 24 hours</option>
          </select>
        </div>
      </div>
      <button type="submit">Add to Ticker</button>
    </form>

    <?php if ($ticker): ?>
      <div class="preview">
        <div class="preview-track">
          <?php foreach ($ticker as $it): ?>
            <span class="t-<?= e($it['type']) ?>"><?= $typeIcon[$it['type']] ?? '' ?> <?= e($it['text']) ?><?= !empty($it['url']) ? ' 🔗' : '' ?></span> &nbsp;&nbsp;•&nbsp;&nbsp;
          <?php endforeach; ?>
        </div>
      </div>

      <div style="margin-top:14px">
        <?php foreach (array_reverse($ticker) as $it): ?>
          <div class="tick">
            <div class="tick-text">
              <span class="t-<?= e($it['type']) ?>"><?= $typeIcon[$it['type']] ?? '' ?></span> <?= e($it['text']) ?>
              <?php if (!empty($it['url'])): ?>
                <div class="tick-url">🔗 <a href="<?= e($it['url']) ?>" target="_blank" rel="noopener" style="color:#60a5fa"><?= e($it['url']) ?></a></div>
              <?php endif; ?>
              <div class="meta"><?= e($it['created']) ?> · <?= e(expires_label($it['expires'])) ?></div>
            </div>
            <form method="post">
              <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
              <input type="hidden" name="form" value="ticker_delete">
              <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
              <button type="submit" class="small danger" title="Remove">✕</button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>

      <form method="post" onsubmit="return confirm('Remove all ticker lines?')">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="form" value="ticker_clear">
        <button type="submit" class="danger">Clear ticker</button>
      </form>
    <?php else: ?>
      <div class="meta" style="margin-top:12px">Ticker is empty — it's hidden in the app.</div>
    <?php endif; ?>
  </div>

  <!-- ================= RECENT ================= -->
  <div class="card">
    <h2>Recent alerts</h2>
    <?php if (!$recent): ?>
      <div class="meta">No alerts sent yet.</div>
    <?php endif; ?>
    <?php foreach ($recent as $m): ?>
      <div class="msg">
        <b><?= e($m['title']) ?></b><br>
        <?= nl2br(e($m['message'])) ?>
        <div class="meta">
          #<?= (int)$m['id'] ?> · <?= e($m['time']) ?> · sound: <?= e($m['sound']) ?>
          <?php if (!empty($m['speak'])): ?> · 🗣 spoken ×<?= (int)($m['repeat'] ?? 1) ?><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <script>
    function toggleVoice() {
      document.getElementById('voiceOpts').classList.toggle('show', document.getElementById('speak').checked);
    }
    function tpl(title, msg, sound, speak) {
      document.getElementById('title').value = title;
      document.getElementById('message').value = msg;
      document.getElementById('sound').value = sound;
      document.getElementById('speak').checked = speak;
      toggleVoice();
      document.getElementById('message').focus();
    }
  </script>
<?php endif; ?>
</div>
</body>
</html>
