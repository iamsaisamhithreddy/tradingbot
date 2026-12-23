<?php
require_once __DIR__ . '/db.php';

$log_file = __DIR__ . '/push_github.log';

function log_msg($msg) {
    global $log_file;
    file_put_contents($log_file, date('Y-m-d H:i:s') . " | $msg\n", FILE_APPEND);
}

// ← added $repo param
function github_api($method, $endpoint, $data = null, $repo = GITHUB_REPO) {
    $url = "https://api.github.com/repos/" . $repo . $endpoint;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => [
            "Authorization: token " . GITHUB_TOKEN,
            "User-Agent: forex-auto-push",
            "Content-Type: application/json",
            "Accept: application/vnd.github.v3+json"
        ],
    ]);
    if ($data) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $response = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return $response;
}

// ── Main ──────────────────────────────────────────────────

// Last 7 days
$recent_dates = [];
for ($i = 0; $i < 7; $i++) {
    $recent_dates[] = date('Y-m-d', strtotime("-$i days"));
}

$pairs = glob(LOCAL_DATA_DIR . '*', GLOB_ONLYDIR);

// ── DAILY PUSH (tradingbot repo) ──────────────────────────

$branch_info       = github_api('GET', "/git/ref/heads/" . GITHUB_BRANCH);
$latest_commit_sha = $branch_info['object']['sha'];
$commit_info       = github_api('GET', "/git/commits/$latest_commit_sha");
$base_tree_sha     = $commit_info['tree']['sha'];

$tree = [];
$file_count = 0;
$skipped = 0;

foreach ($pairs as $pair_dir) {
    $pair  = basename($pair_dir);
    $files = glob("$pair_dir/FX_{$pair}-*.csv");

    foreach ($files as $local_file) {
        $filename  = basename($local_file);
        $is_recent = false;
        foreach ($recent_dates as $date) {
            if (strpos($filename, $date) !== false) { $is_recent = true; break; }
        }
        if (!$is_recent) { $skipped++; continue; }

        $tree[] = [
            'path'    => "dataset/dataset/{$pair}/{$filename}",
            'mode'    => '100644',
            'type'    => 'blob',
            'content' => file_get_contents($local_file)
        ];
        $file_count++;
    }
}

if (empty($tree)) {
    log_msg("No recent files found. Skipped: $skipped");
    echo "Nothing to push.";
    exit;
}

$new_tree     = github_api('POST', '/git/trees', ['base_tree' => $base_tree_sha, 'tree' => $tree]);
$new_tree_sha = $new_tree['sha'];

if ($new_tree_sha === $base_tree_sha) {
    log_msg("No changes detected. Skipped commit.");
    echo "No changes. Nothing to commit.";
    exit;
}

$new_commit     = github_api('POST', '/git/commits', [
    'message' => 'auto: forex candles update ' . date('Y-m-d'),
    'tree'    => $new_tree_sha,
    'parents' => [$latest_commit_sha]
]);
$new_commit_sha = $new_commit['sha'];

github_api('PATCH', '/git/refs/heads/' . GITHUB_BRANCH, ['sha' => $new_commit_sha]);
log_msg("✓ Daily | Files: $file_count | Skipped: $skipped | Commit: $new_commit_sha");
echo "Daily done. $file_count files pushed.\n";

// ── WEEKLY PUSH (Historical-Dataset-YYYY repo) ────────────

if (date('N') === '7') { // Sunday only
    $weekly_tree = [];

    foreach ($pairs as $pair_dir) {
        $pair  = basename($pair_dir);
        $files = glob("$pair_dir/FX_{$pair}-*.csv");

        foreach ($files as $local_file) {
            $weekly_tree[] = [
                'path'    => "{$pair}/" . basename($local_file),
                'mode'    => '100644',
                'type'    => 'blob',
                'content' => file_get_contents($local_file)
            ];
        }
    }

    if (!empty($weekly_tree)) {
        $w_branch        = github_api('GET', "/git/ref/heads/" . GITHUB_BRANCH, null, GITHUB_REPO_WEEKLY);
        $w_commit_sha    = $w_branch['object']['sha'];
        $w_commit_info   = github_api('GET', "/git/commits/$w_commit_sha", null, GITHUB_REPO_WEEKLY);
        $w_base_tree_sha = $w_commit_info['tree']['sha'];

        $w_new_tree    = github_api('POST', '/git/trees', ['base_tree' => $w_base_tree_sha, 'tree' => $weekly_tree], GITHUB_REPO_WEEKLY);
        $w_new_commit  = github_api('POST', '/git/commits', [
            'message' => 'weekly: full forex dump ' . date('Y-m-d'),
            'tree'    => $w_new_tree['sha'],
            'parents' => [$w_commit_sha]
        ], GITHUB_REPO_WEEKLY);

        github_api('PATCH', '/git/refs/heads/' . GITHUB_BRANCH, ['sha' => $w_new_commit['sha']], GITHUB_REPO_WEEKLY);
        log_msg("✓ Weekly | Files: " . count($weekly_tree) . " | Commit: " . $w_new_commit['sha']);
        echo "Weekly done. " . count($weekly_tree) . " files pushed.\n";
    }
}