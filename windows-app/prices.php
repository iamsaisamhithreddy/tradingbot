<?php
/**
 * prices.php — live prices for the Tradeedify desktop app
 * URL      : https://tradeedify.in/windows-app/prices.php?key=APP_KEY
 * Settings : config.php (same folder)
 * Reads the latest price per pair from the live_price_data table.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require __DIR__ . '/config.php';
tdfy_check_app_key();

try {
    $pdo = tdfy_db();

    // Latest row per pair. Works whether the table has one row per pair (updated in place)
    // or keeps a history of rows. age_sec = how old the price is, measured by MySQL itself
    // (so timezones don't matter).
    $sql = "
        SELECT l.pair_name,
               l.current_price,
               l.updated_at,
               TIMESTAMPDIFF(SECOND, l.updated_at, NOW()) AS age_sec
        FROM live_price_data l
        JOIN (
            SELECT pair_name, MAX(id) AS max_id
            FROM live_price_data
            GROUP BY pair_name
        ) latest ON latest.max_id = l.id
        ORDER BY l.pair_name
    ";

    $prices = [];
    foreach ($pdo->query($sql) as $row) {
        if ($row['current_price'] === null || $row['current_price'] === '') continue;
        $prices[] = [
            'pair'       => (string)$row['pair_name'],
            'price'      => (float)$row['current_price'],
            'updated_at' => (string)$row['updated_at'],
            'age_sec'    => max(0, (int)$row['age_sec']),
        ];
    }

    echo json_encode(['ok' => true, 'prices' => $prices], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    // Short message only — never print DB credentials
    echo json_encode(['ok' => false, 'error' => 'database error: ' . $e->getMessage()]);
}