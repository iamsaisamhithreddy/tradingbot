<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

$watchlist = array(
    'AUDCAD','AUDCHF','AUDJPY','AUDUSD',
    'CADJPY','CHFJPY',
    'EURAUD','EURCAD','EURCHF','EURGBP','EURJPY','EURUSD',
    'GBPAUD','GBPCAD','GBPCHF','GBPJPY','GBPUSD',
    'USDCAD','USDCHF','USDJPY',
);

$baseDir    = __DIR__ . '/BEFORE-JUN-2025';
$dryRun     = isset($_GET['dry']) && $_GET['dry'] === '1';
$filterPair = isset($_GET['pair']) ? strtoupper(trim($_GET['pair'])) : '';

$log     = array();
$moved   = 0;
$skipped = 0;
$errors  = 0;

if ($filterPair && in_array($filterPair, $watchlist, true)) {
    $pairs = array($filterPair);
} else {
    $pairs = $watchlist;
}

foreach ($pairs as $pair) {
    $pairDir = $baseDir . '/' . $pair;

    if (!is_dir($pairDir)) {
        $log[] = array('type' => 'skip', 'msg' => "$pair — folder not found, skipping");
        $skipped++;
        continue;
    }

    $files = glob($pairDir . '/FX_' . $pair . '-*.csv');

    if (!$files) {
        $log[] = array('type' => 'info', 'msg' => "$pair — no flat CSV files found (already sorted or empty)");
        continue;
    }

    $pairMoved   = 0;
    $pairSkipped = 0;

    foreach ($files as $filePath) {
        $filename = basename($filePath);

        if (!preg_match('/FX_' . $pair . '-(\d{4})-\d{2}-\d{2}\.csv$/i', $filename, $m)) {
            $log[] = array('type' => 'error', 'msg' => "$pair / $filename — filename doesn't match expected pattern, skipped");
            $errors++;
            continue;
        }

        $year     = $m[1];
        $yearDir  = $pairDir . '/' . $year;
        $destPath = $yearDir . '/' . $filename;

        if (!is_dir($yearDir)) {
            if (!$dryRun) {
                if (!mkdir($yearDir, 0755, true)) {
                    $log[] = array('type' => 'error', 'msg' => "$pair / $year — failed to create folder");
                    $errors++;
                    continue;
                }
            }
            $log[] = array('type' => 'info', 'msg' => "$pair / $year — " . ($dryRun ? '[DRY] would create folder' : 'created folder'));
        }

        if (file_exists($destPath)) {
            $log[] = array('type' => 'skip', 'msg' => "$pair / $filename — already exists in $year/, skipped");
            $pairSkipped++;
            $skipped++;
            continue;
        }

        if (!$dryRun) {
            if (!rename($filePath, $destPath)) {
                $log[] = array('type' => 'error', 'msg' => "$pair / $filename — rename failed");
                $errors++;
                continue;
            }
        }

        $log[] = array('type' => 'move', 'msg' => "$pair / $filename → $year/$filename" . ($dryRun ? ' [DRY RUN]' : ''));
        $pairMoved++;
        $moved++;
    }

    if ($pairMoved > 0 || $pairSkipped > 0) {
        $log[] = array('type' => 'info', 'msg' => "── $pair done: $pairMoved moved, $pairSkipped skipped ──");
    }
}

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Sort by Year</title>
<style>
    :root{--border:#e5e7eb;--muted:#6b7280;--bg:#f9fafb;--card:#fff;--ink:#111827;}
    *{box-sizing:border-box;}
    body{font:14px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;
         background:var(--bg);color:var(--ink);margin:0;padding:24px;}
    h1{margin:0 0 4px;font-size:22px;}
    .sub{color:var(--muted);margin-bottom:20px;font-size:13px;}
    .card{background:var(--card);border:1px solid var(--border);
          border-radius:12px;padding:18px;margin-bottom:16px;}
    .stat-row{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;}
    .stat{background:#f8fafc;border:1px solid var(--border);
          border-radius:8px;padding:8px 14px;min-width:110px;}
    .stat-label{font-size:11px;color:var(--muted);}
    .stat-val{font-size:22px;font-weight:700;}
    .green{color:#16a34a;}
    .yellow{color:#d97706;}
    .red{color:#dc2626;}
    .blue{color:#2563eb;}
    form{display:flex;gap:10px;align-items:flex-end;margin-bottom:20px;flex-wrap:wrap;}
    label{font-size:12px;color:var(--muted);display:block;margin-bottom:2px;}
    select,a.btn{font:inherit;padding:6px 12px;border:1px solid var(--border);
                 border-radius:6px;background:#fff;cursor:pointer;
                 text-decoration:none;color:var(--ink);display:inline-block;}
    button.run{font:inherit;padding:6px 14px;border-radius:6px;cursor:pointer;
               background:#111827;color:#fff;border:1px solid #111827;}
    button.dry-btn{font:inherit;padding:6px 14px;border-radius:6px;cursor:pointer;
                   background:#7c3aed;color:#fff;border:1px solid #7c3aed;}
    .log{font-family:monospace;font-size:12px;max-height:500px;overflow-y:auto;
         border:1px solid var(--border);border-radius:8px;padding:12px;background:#f8fafc;}
    .log-line{padding:2px 0;border-bottom:1px solid #f1f5f9;}
    .log-line:last-child{border-bottom:none;}
    .log-move{color:#16a34a;}
    .log-skip{color:var(--muted);}
    .log-error{color:#dc2626;font-weight:600;}
    .log-info{color:#2563eb;}
    .alert{border-radius:8px;padding:10px 14px;font-size:13px;margin-bottom:16px;}
    .alert-purple{background:#ede9fe;border:1px solid #c4b5fd;color:#5b21b6;font-weight:600;}
    .alert-green{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46;font-weight:600;}
</style>
</head>
<body>

<h1>Sort BEFORE-JUN-2025 Files by Year</h1>
<p class="sub">
    Moves flat <code>FX_{PAIR}-YYYY-MM-DD.csv</code> files into <code>{PAIR}/{YEAR}/</code> subfolders.<br>
    Base directory: <code>BEFORE-JUN-2025/</code> (relative to this script) — covers all 20 pairs.
</p>

<form method="get">
    <div>
        <label>Pair (optional)</label>
        <select name="pair">
            <option value="">-- all 20 pairs --</option>
            <?php foreach ($watchlist as $p) { ?>
                <option value="<?php echo $p; ?>" <?php if ($p === $filterPair) echo 'selected'; ?>><?php echo $p; ?></option>
            <?php } ?>
        </select>
    </div>
    <div>
        <label>&nbsp;</label>
        <button type="submit" name="dry" value="0" class="run">&#9654; Run (move files)</button>
    </div>
    <div>
        <label>&nbsp;</label>
        <button type="submit" name="dry" value="1" class="dry-btn">&#128065; Dry Run (preview only)</button>
    </div>
    <?php if ($filterPair) { ?>
        <a class="btn" href="?">All Pairs</a>
    <?php } ?>
</form>

<?php if ($dryRun) { ?>
<div class="alert alert-purple">&#128065; DRY RUN — no files were moved. Click "Run" to actually move them.</div>
<?php } elseif ($moved > 0) { ?>
<div class="alert alert-green">&#10003; Done — <?php echo $moved; ?> file<?php echo $moved !== 1 ? 's' : ''; ?> moved successfully.</div>
<?php } ?>

<div class="stat-row">
    <div class="stat">
        <div class="stat-label">Moved</div>
        <div class="stat-val green"><?php echo $moved; ?></div>
    </div>
    <div class="stat">
        <div class="stat-label">Skipped</div>
        <div class="stat-val yellow"><?php echo $skipped; ?></div>
    </div>
    <div class="stat">
        <div class="stat-label">Errors</div>
        <div class="stat-val red"><?php echo $errors; ?></div>
    </div>
    <div class="stat">
        <div class="stat-label">Mode</div>
        <div class="stat-val blue" style="font-size:14px;"><?php echo $dryRun ? 'DRY RUN' : 'LIVE'; ?></div>
    </div>
</div>

<div class="card">
    <div style="font-weight:600;margin-bottom:8px;font-size:13px;">
        Activity Log (<?php echo count($log); ?> entries)
    </div>
    <div class="log">
        <?php if (!$log) { ?>
            <div class="log-line log-info">Nothing to do — all files may already be sorted, or no pairs matched.</div>
        <?php } else { ?>
            <?php foreach ($log as $entry) { ?>
                <div class="log-line log-<?php echo $entry['type']; ?>">
                    <?php
                        if ($entry['type'] === 'move')        $icon = '&rarr;';
                        elseif ($entry['type'] === 'skip')    $icon = '&#9675;';
                        elseif ($entry['type'] === 'error')   $icon = '&#10007;';
                        else                                  $icon = '&middot;';
                    ?>
                    <?php echo $icon; ?> <?php echo htmlspecialchars($entry['msg']); ?>
                </div>
            <?php } ?>
        <?php } ?>
    </div>
</div>

<p style="font-size:12px;color:#6b7280;">
    After sorting, <code>missing_candles_report.php</code> will automatically pick up files
    from both flat and year-subfolder layouts.
</p>

</body>
</html>