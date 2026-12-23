<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);
set_time_limit(300);
ini_set('memory_limit', '512M');

// ─────────────────────────────────────────────
// CONFIG — pulled from root db.php
// ─────────────────────────────────────────────
// db.php defines:
//   GITHUB_TOKEN   — personal access token (constant)
//   GITHUB_REPO    — "username/reponame"
//   LOCAL_DATA_DIR — absolute path to dataset root  (e.g. /home/sairedd1/public_html/dataset)
require_once __DIR__ . '/../db.php';

// OLD DATA lives under  {dataset_root}/old_data/{PAIR}/{YEAR}/
// LOCAL_DATA_DIR may already point one level deeper (e.g. …/dataset/dataset),
// so we resolve upward to the true dataset root first, then append old_data.
define('DATA_SUBFOLDER', 'old_data');

define('GITHUB_USER',    explode('/', GITHUB_REPO)[0]);
define('DATASET_ROOT',   dirname(rtrim(LOCAL_DATA_DIR, '/')));                 // …/dataset
define('LOCAL_BASE',     DATASET_ROOT . '/' . DATA_SUBFOLDER);                // …/dataset/old_data
define('CHUNK_SIZE',  150);                                                    // files per commit

$watchlist = array(
    'AUDCAD','AUDCHF','AUDJPY','AUDUSD',
    'CADJPY','CHFJPY',
    'EURAUD','EURCAD','EURCHF','EURGBP','EURJPY','EURUSD',
    'GBPAUD','GBPCAD','GBPCHF','GBPJPY','GBPUSD',
    'USDCAD','USDCHF','USDJPY',
);

$filterYear  = isset($_GET['year'])  ? intval($_GET['year'])           : 0;
$filterPair  = isset($_GET['pair'])  ? strtoupper(trim($_GET['pair'])) : '';
$filterChunk = isset($_GET['chunk']) ? intval($_GET['chunk'])          : 0;
$doRun       = isset($_GET['run'])   && $_GET['run'] === '1';

// ─────────────────────────────────────────────
// GITHUB API
// ─────────────────────────────────────────────

function ghRequest($method, $endpoint, $body = null) {
    $url = 'https://api.github.com' . $endpoint;
    $ch  = curl_init($url);
    $headers = array(
        'Authorization: token ' . GITHUB_TOKEN,
        'Accept: application/vnd.github+json',
        'User-Agent: FX-Dataset-Uploader',
        'Content-Type: application/json',
        'X-GitHub-Api-Version: 2022-11-28',
    );
    curl_setopt($ch, CURLOPT_HTTPHEADER,     $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT,        120);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST,       true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    } elseif ($method === 'PATCH') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($ch, CURLOPT_POSTFIELDS,    json_encode($body));
    }
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err      = curl_error($ch);
    curl_close($ch);
    return array(
        'code'     => $httpCode,
        'body'     => json_decode($response, true),
        'curl_err' => $err,
    );
}

function ensureRepo($repoName) {
    $check = ghRequest('GET', '/repos/' . GITHUB_USER . '/' . $repoName);
    if ($check['code'] === 200) {
        return array('status' => 'exists', 'error' => null);
    }
    $res = ghRequest('POST', '/user/repos', array(
        'name'        => $repoName,
        'description' => 'FX Historical Dataset ' . $repoName,
        'private'     => false,
        'auto_init'   => true,
    ));
    if ($res['code'] === 201) {
        sleep(3);
        return array('status' => 'created', 'error' => null);
    }
    $msg = isset($res['body']['message']) ? $res['body']['message'] : 'HTTP ' . $res['code'];
    return array('status' => 'error', 'error' => $msg);
}

function getLatestCommitSha($repoName) {
    $res = ghRequest('GET', '/repos/' . GITHUB_USER . '/' . $repoName . '/git/refs/heads/main');
    if ($res['code'] === 200 && isset($res['body']['object']['sha'])) {
        return $res['body']['object']['sha'];
    }
    return null;
}

function getBaseTreeSha($repoName, $commitSha) {
    $res = ghRequest('GET', '/repos/' . GITHUB_USER . '/' . $repoName . '/git/commits/' . $commitSha);
    if ($res['code'] === 200 && isset($res['body']['tree']['sha'])) {
        return $res['body']['tree']['sha'];
    }
    return null;
}

function createTreeInline($repoName, $baseTreeSha, $treeItems) {
    $res = ghRequest('POST', '/repos/' . GITHUB_USER . '/' . $repoName . '/git/trees', array(
        'base_tree' => $baseTreeSha,
        'tree'      => $treeItems,
    ));
    if ($res['code'] === 201 && isset($res['body']['sha'])) {
        return $res['body']['sha'];
    }
    return null;
}

function createCommit($repoName, $message, $treeSha, $parentSha) {
    $res = ghRequest('POST', '/repos/' . GITHUB_USER . '/' . $repoName . '/git/commits', array(
        'message' => $message,
        'tree'    => $treeSha,
        'parents' => array($parentSha),
    ));
    if ($res['code'] === 201 && isset($res['body']['sha'])) {
        return $res['body']['sha'];
    }
    return null;
}

function updateRef($repoName, $commitSha) {
    $res = ghRequest('PATCH', '/repos/' . GITHUB_USER . '/' . $repoName . '/git/refs/heads/main', array(
        'sha'   => $commitSha,
        'force' => true,
    ));
    return $res['code'] === 200;
}

// ─────────────────────────────────────────────
// SCAN available years from old_data/
// ─────────────────────────────────────────────

$availableYears = array();
foreach ($watchlist as $pair) {
    $pairDir = LOCAL_BASE . '/' . $pair;
    if (!is_dir($pairDir)) continue;
    $yearDirs = glob($pairDir . '/*', GLOB_ONLYDIR);
    if (!$yearDirs) continue;
    foreach ($yearDirs as $yd) {
        $yr = basename($yd);
        if (is_numeric($yr)) $availableYears[$yr] = true;
    }
}
ksort($availableYears);
$availableYears = array_keys($availableYears);

// ─────────────────────────────────────────────
// NEXT helper — skips pairs/years with no files
// ─────────────────────────────────────────────

function getNextTarget($watchlist, $availableYears, $currentYear, $currentPair, $currentChunk, $totalChunks) {
    // More chunks for same pair?
    if ($currentChunk + 1 < $totalChunks) {
        return array('year' => $currentYear, 'pair' => $currentPair, 'chunk' => $currentChunk + 1);
    }
    // Next pair in same year
    $pairIdx = array_search($currentPair, $watchlist);
    $yearIdx = array_search((string)$currentYear, $availableYears);
    for ($pi = $pairIdx + 1; $pi < count($watchlist); $pi++) {
        $p      = $watchlist[$pi];
        $srcDir = LOCAL_BASE . '/' . $p . '/' . $currentYear;
        $files  = is_dir($srcDir) ? glob($srcDir . '/FX_' . $p . '-*.csv') : array();
        if ($files) return array('year' => $currentYear, 'pair' => $p, 'chunk' => 0);
    }
    // First pair of next year
    for ($yi = $yearIdx + 1; $yi < count($availableYears); $yi++) {
        $y = $availableYears[$yi];
        foreach ($watchlist as $p) {
            $srcDir = LOCAL_BASE . '/' . $p . '/' . $y;
            $files  = is_dir($srcDir) ? glob($srcDir . '/FX_' . $p . '-*.csv') : array();
            if ($files) return array('year' => $y, 'pair' => $p, 'chunk' => 0);
        }
    }
    return null; // all done
}

// ─────────────────────────────────────────────
// RUN
// ─────────────────────────────────────────────

$runLog      = array();
$runStatus   = '';
$totalChunks = 0;
$nextTarget  = null;

if ($doRun && $filterYear && $filterPair) {
    $repoName = 'Historical-Dataset-' . $filterYear;
    $srcDir   = LOCAL_BASE . '/' . $filterPair . '/' . $filterYear;

    if (!is_dir($srcDir)) {
        $runLog[]  = array('type' => 'error', 'msg' => "Folder not found: $srcDir");
        $runStatus = 'error';
    } else {
        $allFiles = glob($srcDir . '/FX_' . $filterPair . '-*.csv');
        if (!$allFiles) {
            $runLog[]  = array('type' => 'error', 'msg' => "No CSV files in $srcDir");
            $runStatus = 'error';
        } else {
            sort($allFiles);
            $totalChunks = (int)ceil(count($allFiles) / CHUNK_SIZE);
            $chunkFiles  = array_slice($allFiles, $filterChunk * CHUNK_SIZE, CHUNK_SIZE);
            $runLog[]    = array('type' => 'info', 'msg' => "Total files: " . count($allFiles) . " | Chunk " . ($filterChunk + 1) . "/$totalChunks (" . count($chunkFiles) . " files)");

            // Ensure repo
            $repoResult = ensureRepo($repoName);
            if ($repoResult['status'] === 'error') {
                $runLog[]  = array('type' => 'error', 'msg' => "Repo error: " . $repoResult['error']);
                $runStatus = 'error';
            } else {
                $runLog[] = array('type' => 'ok', 'msg' => "Repo $repoName — " . $repoResult['status']);

                // Get latest commit
                $commitSha = getLatestCommitSha($repoName);
                if (!$commitSha) {
                    $runLog[]  = array('type' => 'error', 'msg' => "Cannot get latest commit SHA");
                    $runStatus = 'error';
                } else {
                    $treeSha = getBaseTreeSha($repoName, $commitSha);
                    $runLog[] = array('type' => 'ok', 'msg' => "Parent commit: $commitSha");

                    // Build inline tree items
                    $treeItems = array();
                    $readErr   = 0;
                    foreach ($chunkFiles as $filePath) {
                        $filename = basename($filePath);
                        $content  = file_get_contents($filePath);
                        if ($content === false) {
                            $runLog[] = array('type' => 'error', 'msg' => "Cannot read: $filename");
                            $readErr++;
                            continue;
                        }
                        $treeItems[] = array(
                            'path'    => $filterPair . '/' . $filename,
                            'mode'    => '100644',
                            'type'    => 'blob',
                            'content' => $content,
                        );
                    }

                    $runLog[] = array('type' => 'ok', 'msg' => count($treeItems) . " files loaded into tree payload");

                    if (!$treeItems) {
                        $runLog[]  = array('type' => 'error', 'msg' => "Nothing to commit");
                        $runStatus = 'error';
                    } else {
                        // Create tree
                        $newTreeSha = createTreeInline($repoName, $treeSha, $treeItems);
                        if (!$newTreeSha) {
                            $runLog[]  = array('type' => 'error', 'msg' => "Tree creation failed");
                            $runStatus = 'error';
                        } else {
                            $runLog[] = array('type' => 'ok', 'msg' => "Tree: $newTreeSha");

                            // Create commit
                            $chunkLabel   = $totalChunks > 1 ? " [chunk " . ($filterChunk + 1) . "/$totalChunks]" : "";
                            $commitMsg    = "Add $filterPair $filterYear data (" . count($treeItems) . " files)$chunkLabel";
                            $newCommitSha = createCommit($repoName, $commitMsg, $newTreeSha, $commitSha);
                            if (!$newCommitSha) {
                                $runLog[]  = array('type' => 'error', 'msg' => "Commit creation failed");
                                $runStatus = 'error';
                            } else {
                                $runLog[] = array('type' => 'ok', 'msg' => "Commit: $newCommitSha");

                                // Update ref
                                if (updateRef($repoName, $newCommitSha)) {
                                    $runLog[]  = array('type' => 'ok', 'msg' => "main branch updated — DONE!");
                                    $runStatus = 'done';
                                } else {
                                    $runLog[]  = array('type' => 'error', 'msg' => "Failed to update branch ref");
                                    $runStatus = 'error';
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    if ($runStatus === 'done') {
        $nextTarget = getNextTarget($watchlist, $availableYears, $filterYear, $filterPair, $filterChunk, $totalChunks);
    }
}

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>GitHub Dataset Uploader</title>
<style>
    :root{--border:#e5e7eb;--muted:#6b7280;--bg:#f9fafb;--card:#fff;--ink:#111827;}
    *{box-sizing:border-box;}
    body{font:14px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;
         background:var(--bg);color:var(--ink);margin:0;padding:24px;}
    h1{margin:0 0 4px;font-size:22px;}
    .sub{color:var(--muted);margin-bottom:20px;font-size:13px;}
    .card{background:var(--card);border:1px solid var(--border);
          border-radius:12px;padding:18px;margin-bottom:16px;}
    table{border-collapse:collapse;width:100%;font-size:13px;}
    th,td{border:1px solid var(--border);padding:6px 10px;text-align:left;}
    th{background:#f3f4f6;font-weight:600;}
    a.btn{display:inline-block;font:inherit;padding:5px 12px;border-radius:6px;
          text-decoration:none;border:1px solid var(--border);
          background:#fff;color:var(--ink);margin:2px;}
    a.btn-green{background:#16a34a;color:#fff;border-color:#16a34a;}
    a.btn-blue{background:#2563eb;color:#fff;border-color:#2563eb;}
    a.btn-next{background:#7c3aed;color:#fff;border-color:#7c3aed;font-size:15px;padding:8px 20px;}
    .log{font-family:monospace;font-size:12px;max-height:400px;overflow-y:auto;
         border:1px solid var(--border);border-radius:8px;padding:12px;background:#f8fafc;}
    .log-line{padding:2px 0;border-bottom:1px solid #f1f5f9;}
    .ok{color:#16a34a;} .error{color:#dc2626;font-weight:700;}
    .warn{color:#d97706;} .info{color:#2563eb;}
    .alert{border-radius:8px;padding:10px 14px;font-size:13px;margin-bottom:16px;font-weight:600;}
    .alert-green{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46;}
    .alert-red{background:#fee2e2;border:1px solid #fca5a5;color:#991b1b;}
    .alert-blue{background:#dbeafe;border:1px solid #93c5fd;color:#1e40af;}
    .auto-next{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;
               padding:14px 18px;margin-bottom:16px;display:flex;align-items:center;gap:16px;}
    .countdown{font-size:28px;font-weight:700;color:#16a34a;min-width:36px;text-align:center;}
    .chunk-badge{display:inline-block;background:#fef3c7;color:#92400e;border-radius:4px;
                 padding:1px 8px;font-size:11px;font-weight:600;margin-left:6px;}
    .path-badge{display:inline-block;background:#ede9fe;color:#4c1d95;border-radius:4px;
                padding:2px 8px;font-size:11px;font-weight:600;}
</style>
</head>
<body>

<h1>GitHub FX Dataset Uploader</h1>
<p class="sub">
    Source: <code><?php echo htmlspecialchars(LOCAL_BASE); ?>/{PAIR}/{YEAR}/</code>
    <span class="path-badge"><?php echo DATA_SUBFOLDER; ?></span>
    &nbsp;<span style="color:#6b7280;font-size:11px;">(LOCAL_DATA_DIR parent: <?php echo htmlspecialchars(DATASET_ROOT); ?>)</span>
    &rarr;
    <code><?php echo htmlspecialchars(GITHUB_USER); ?>/Historical-Dataset-{YEAR}</code><br>
    Chunks of <?php echo CHUNK_SIZE; ?> files per commit &mdash; inline tree push (no blob API).
</p>

<?php if (!is_dir(LOCAL_BASE)): ?>
<div class="alert alert-red">
    &#10007; LOCAL_BASE path not found: <code><?php echo htmlspecialchars(LOCAL_BASE); ?></code>
    &mdash; check <code>DATA_SUBFOLDER</code> or <code>LOCAL_DATA_DIR</code> in db.php.
</div>
<?php endif; ?>

<?php if ($doRun && $filterYear && $filterPair): ?>

    <?php if ($runStatus === 'done'): ?>
        <div class="alert alert-green">
            &#10003; <?php echo $filterPair; ?> <?php echo $filterYear; ?>
            chunk <?php echo ($filterChunk + 1); ?>/<?php echo $totalChunks; ?> pushed!
        </div>

        <?php if ($nextTarget): ?>
        <div class="auto-next">
            <div class="countdown" id="cd">4</div>
            <div>
                <strong>Next:</strong>
                <?php echo $nextTarget['pair']; ?> <?php echo $nextTarget['year']; ?>
                <?php if ($nextTarget['chunk'] > 0): ?>
                    <span class="chunk-badge">chunk <?php echo ($nextTarget['chunk'] + 1); ?></span>
                <?php endif; ?>
                &nbsp;
                <a class="btn btn-next" id="nextBtn"
                   href="?run=1&year=<?php echo $nextTarget['year']; ?>&pair=<?php echo $nextTarget['pair']; ?>&chunk=<?php echo $nextTarget['chunk']; ?>">
                    &#9654; Push Now
                </a>
            </div>
        </div>
        <script>
            var sec = 4;
            var cd  = document.getElementById('cd');
            var btn = document.getElementById('nextBtn');
            var t   = setInterval(function() {
                sec--;
                cd.textContent = sec;
                if (sec <= 0) { clearInterval(t); window.location.href = btn.href; }
            }, 1000);
        </script>
        <?php else: ?>
        <div class="alert alert-green" style="font-size:16px;">
            &#127881; ALL DONE &mdash; every pair and year uploaded!
        </div>
        <?php endif; ?>

    <?php else: ?>
        <div class="alert alert-red">
            &#10007; Error &mdash; <?php echo $filterPair; ?> <?php echo $filterYear; ?>
            chunk <?php echo ($filterChunk + 1); ?> &mdash; see log.
            <br><a class="btn btn-next" style="margin-top:8px;"
               href="?run=1&year=<?php echo $filterYear; ?>&pair=<?php echo $filterPair; ?>&chunk=<?php echo $filterChunk; ?>">
                &#8635; Retry This Chunk
            </a>
        </div>
    <?php endif; ?>

    <div class="card">
        <div style="font-weight:600;margin-bottom:8px;">
            Log &mdash; <?php echo $filterPair; ?> <?php echo $filterYear; ?>
            chunk <?php echo ($filterChunk + 1); ?>
            (<?php echo count($runLog); ?> entries)
        </div>
        <div class="log">
            <?php foreach ($runLog as $entry): ?>
                <div class="log-line <?php echo $entry['type']; ?>">
                    <?php
                        if ($entry['type'] === 'ok')         echo '&#10003; ';
                        elseif ($entry['type'] === 'error')  echo '&#10007; ';
                        elseif ($entry['type'] === 'warn')   echo '! ';
                        else                                 echo '&middot; ';
                    ?>
                    <?php echo htmlspecialchars($entry['msg']); ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <p><a class="btn" href="?">&#8592; Dashboard</a></p>

<?php else: ?>

    <?php if (empty($availableYears)): ?>
    <div class="alert alert-red">
        No year folders found under <code><?php echo htmlspecialchars(LOCAL_BASE); ?></code>.
        Make sure <code>DATA_SUBFOLDER</code> is set correctly.
    </div>
    <?php else: ?>

    <div class="alert alert-blue">
        Scanning <strong><?php echo DATA_SUBFOLDER; ?>/</strong> &mdash;
        found <?php echo count($availableYears); ?> year(s):
        <strong><?php echo implode(', ', $availableYears); ?></strong>.
        Each pair is split into chunks of <?php echo CHUNK_SIZE; ?> files. Auto-advances every 4 s.
    </div>

    <?php foreach ($availableYears as $year): ?>
    <div class="card">
        <div style="font-weight:700;font-size:15px;margin-bottom:10px;">
            &#128194; Historical-Dataset-<?php echo $year; ?>
        </div>
        <table>
            <thead><tr><th>Pair</th><th>Files</th><th>Chunks</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($watchlist as $pair):
                $srcDir = LOCAL_BASE . '/' . $pair . '/' . $year;
                $files  = is_dir($srcDir) ? glob($srcDir . '/FX_' . $pair . '-*.csv') : array();
                $count  = $files ? count($files) : 0;
                $chunks = $count > 0 ? (int)ceil($count / CHUNK_SIZE) : 0;
            ?>
            <tr>
                <td><strong><?php echo $pair; ?></strong></td>
                <td><?php echo $count > 0 ? $count : '<span style="color:#9ca3af;">—</span>'; ?></td>
                <td><?php echo $chunks > 0 ? $chunks : '<span style="color:#9ca3af;">—</span>'; ?></td>
                <td>
                    <?php if ($count > 0): ?>
                        <a class="btn btn-green"
                           href="?run=1&year=<?php echo $year; ?>&pair=<?php echo $pair; ?>&chunk=0">
                            &#9654; Push
                        </a>
                    <?php else: ?>
                        <span style="color:#9ca3af;font-size:12px;">no files</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php
            $firstPair = null;
            foreach ($watchlist as $pair) {
                $srcDir = LOCAL_BASE . '/' . $pair . '/' . $year;
                $files  = is_dir($srcDir) ? glob($srcDir . '/FX_' . $pair . '-*.csv') : array();
                if ($files) { $firstPair = $pair; break; }
            }
        ?>
        <?php if ($firstPair): ?>
        <div style="margin-top:10px;">
            <a class="btn btn-blue"
               href="?run=1&year=<?php echo $year; ?>&pair=<?php echo $firstPair; ?>&chunk=0">
                &#9654;&#9654; Push All Pairs for <?php echo $year; ?>
            </a>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php
        $firstYear = isset($availableYears[0]) ? $availableYears[0] : null;
        $firstPair = null;
        if ($firstYear) {
            foreach ($watchlist as $pair) {
                $srcDir = LOCAL_BASE . '/' . $pair . '/' . $firstYear;
                $files  = is_dir($srcDir) ? glob($srcDir . '/FX_' . $pair . '-*.csv') : array();
                if ($files) { $firstPair = $pair; break; }
            }
        }
    ?>
    <?php if ($firstYear && $firstPair): ?>
    <div style="margin-top:8px;padding-bottom:24px;">
        <a class="btn btn-next"
           href="?run=1&year=<?php echo $firstYear; ?>&pair=<?php echo $firstPair; ?>&chunk=0">
            &#9654;&#9654;&#9654; Push EVERYTHING (all years + all pairs, hands-free)
        </a>
    </div>
    <?php endif; ?>

    <?php endif; ?>

<?php endif; ?>

</body>
</html>