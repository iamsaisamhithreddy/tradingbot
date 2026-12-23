<?php
/**
 * pdf_broadcast.php
 * ---------------------------------------------------
 * Provides two things trade_router.php requires:
 *
 *   class  TradeReportPDF   — FPDF subclass for the multi-page trade PDF
 *   function generatePdfReport() — orchestrates everything and always exits
 *
 * Flow (CLI cron path, set by trade_router.php):
 *   $GLOBALS['pdf_trade_ids'] = [id, id, ...]
 *   $_GET['generate_pdf']     = '1'
 *   $_GET['broadcast']        = '1'
 *
 * Flow (web / session path):
 *   $_SESSION['pdf_trade_ids'] is set by the set_pdf_ids AJAX call
 *   trade_router.php redirects browser to ?generate_pdf=1
 *
 * Telegram config is read from db.php globals:
 *   $botToken  — bot token string
 *   $telegramChatIds   — array of chat IDs  (preferred)
 *   OR the subscribers are fetched from a DB table named `telegram_subscribers`
 *     with a `chat_id` column (fallback when $telegramChatIds is not set)
 *
 * FPDF library is at ../fpdf.php  (confirmed from plotter_debug.log)
 */

// ============================================================
// FPDF LOADER
// ============================================================
$_fpdfCandidates = [
    __DIR__ . '/../fpdf.php',        // confirmed location from debug log
    __DIR__ . '/fpdf.php',
    __DIR__ . '/../../fpdf.php',
];
$_fpdfLoaded = false;
foreach ($_fpdfCandidates as $_fpdfPath) {
    if (file_exists($_fpdfPath)) {
        echo "Loading FPDF library from: {$_fpdfPath}\n";
        require_once $_fpdfPath;
        $_fpdfLoaded = true;
        break;
    }
}
if (!$_fpdfLoaded) {
    // Try composer autoload as last resort
    if (file_exists(__DIR__ . '/vendor/autoload.php')) {
        require_once __DIR__ . '/vendor/autoload.php';
        $_fpdfLoaded = class_exists('FPDF');
    }
    if (!$_fpdfLoaded) {
        $msg = "FATAL: fpdf.php not found. Searched: " . implode(', ', $_fpdfCandidates);
        error_log($msg);
        echo $msg . "\n";
        exit(1);
    }
}

// ============================================================
// TradeReportPDF — one page per trade
// ============================================================
class TradeReportPDF extends FPDF
{
    public string $reportDate;
    public array  $tradesSummary = [];  // filled per-page for header/footer use

    public function __construct(string $reportDate = '')
    {
        parent::__construct('L', 'mm', 'A4');   // Landscape A4: 297 x 210 mm
        $this->reportDate = $reportDate ?: date('Y-m-d');
        $this->SetAutoPageBreak(false);
        $this->SetMargins(8, 8, 8);
    }

    // -----------------------------------------------------------
    // Header: thin top bar with logo text + date
    // -----------------------------------------------------------
    public function Header(): void
    {
        $this->SetFont('Arial', 'B', 9);
        $this->SetTextColor(80, 80, 80);
        $this->Cell(0, 6, 'Tradeedify  |  Daily Trade Report  |  ' . $this->reportDate, 0, 1, 'C');
        $this->SetDrawColor(200, 200, 200);
        $this->Line(8, $this->GetY(), 289, $this->GetY());
        $this->Ln(1);
    }

    // -----------------------------------------------------------
    // Footer: page number
    // -----------------------------------------------------------
    public function Footer(): void
    {
        $this->SetY(-10);
        $this->SetFont('Arial', 'I', 7);
        $this->SetTextColor(150, 150, 150);
        $this->Cell(0, 8, 'Page ' . $this->PageNo() . ' / {nb}', 0, 0, 'C');
    }

    // -----------------------------------------------------------
    // AddTradePage — one full-landscape page per trade
    // -----------------------------------------------------------
    public function AddTradePage(
        int    $tradeId,
        string $pair,
        string $direction,
        string $result,
        string $alertTimeIST,
        string $winLossTimeIST,
        float  $targetPrice,
        ?float $winLossPrice,
        string $chartImagePath,
        string $winType = ''
    ): void {
        $this->AddPage();
        $this->AliasNbPages();

        $pageW = $this->GetPageWidth();    // 297
        $pageH = $this->GetPageHeight();   // 210
        $marginTop = $this->GetY();        // after header

        // ── Chart image (left side, full height minus margins) ──
        $chartX = 8;
        $chartW = 210;                     // ~71% of page width
        $chartH = $pageH - $marginTop - 12;

        if ($chartImagePath && file_exists($chartImagePath)) {
            $this->Image($chartImagePath, $chartX, $marginTop, $chartW, $chartH, 'PNG');
        } else {
            $this->SetFillColor(30, 30, 30);
            $this->Rect($chartX, $marginTop, $chartW, $chartH, 'F');
            $this->SetFont('Arial', 'I', 9);
            $this->SetTextColor(160, 160, 160);
            $this->SetXY($chartX + 2, $marginTop + $chartH / 2 - 4);
            $this->Cell($chartW - 4, 8, 'Chart image unavailable', 0, 1, 'C');
        }

        // ── Info panel (right side) ──
        $panelX = $chartX + $chartW + 4;
        $panelW = $pageW - $panelX - 8;
        $y      = $marginTop;

        // Result badge colour
        $resultUpper = strtoupper($result) . (($result === 'win' && $winType !== '') ? ' (' . strtoupper($winType) . ')' : '');
        if ($result === 'win') {
            $this->SetFillColor(16, 185, 129);     // green
        } elseif ($result === 'loss') {
            $this->SetFillColor(239, 68, 68);      // red
        } else {
            $this->SetFillColor(148, 163, 184);    // grey
        }

        // Large result badge
        $this->SetXY($panelX, $y);
        $this->SetFont('Arial', 'B', 18);
        $this->SetTextColor(255, 255, 255);
        $this->Cell($panelW, 12, $resultUpper, 0, 1, 'C', true);
        $y += 14;

        // Trade ID + Pair
        $this->SetFont('Arial', 'B', 13);
        $this->SetTextColor(20, 20, 20);
        $this->SetXY($panelX, $y);
        $this->Cell($panelW, 8, $pair . '  #' . $tradeId, 0, 1, 'C');
        $y += 9;

        // Separator
        $this->SetDrawColor(200, 200, 200);
        $this->Line($panelX, $y, $panelX + $panelW, $y);
        $y += 3;

        // Info rows
        $rows = [
            ['Direction',   strtoupper($direction)],
            ['Alert Time',  $alertTimeIST],
            ['Target Price', number_format($targetPrice, 5)],
        ];
        if ($winLossPrice !== null) {
            $rows[] = ['Exit Price', number_format($winLossPrice, 5)];
        }
        if ($winLossTimeIST && $winLossTimeIST !== 'N/A') {
            $rows[] = ['Exit Time',  $winLossTimeIST];
        }

        foreach ($rows as [$label, $value]) {
            $this->SetFont('Arial', '', 8);
            $this->SetTextColor(100, 100, 100);
            $this->SetXY($panelX, $y);
            $this->Cell($panelW * 0.45, 7, $label . ':', 0, 0, 'L');

            $this->SetFont('Arial', 'B', 8);
            $this->SetTextColor(20, 20, 20);
            $this->Cell($panelW * 0.55, 7, $value, 0, 1, 'L');
            $y += 7;
        }

        echo "Adding page for trade #{$tradeId} with chart " . basename($chartImagePath ?: 'N/A') . "...\n";
    }
}

// ============================================================
// generatePdfReport()
// Called by trade_router.php — always exits internally.
// ============================================================
function generatePdfReport(): void
{
    global $conn, $isCli, $istTimezone, $utcTimezone;

    // ── 1. Resolve trade IDs ──────────────────────────────────
    $tradeIds = [];

    if ($isCli && !empty($GLOBALS['pdf_trade_ids'])) {
        // CLI cron path: trade_router set $GLOBALS
        $tradeIds = array_filter(array_map('intval', $GLOBALS['pdf_trade_ids']));
    } elseif (!empty($_SESSION['pdf_trade_ids'])) {
        // Web path: trade IDs were stored in session
        $tradeIds = array_filter(array_map('intval', $_SESSION['pdf_trade_ids']));
    } elseif (!empty($_GET['trade_ids'])) {
        // Direct URL path (fallback)
        $tradeIds = array_filter(array_map('intval', explode(',', $_GET['trade_ids'])));
    }

    if (empty($tradeIds)) {
        $msg = json_encode(['error' => 'No trade IDs provided to generatePdfReport.']);
        echo $msg;
        if (!$isCli) {
            header('Content-Type: application/json');
        }
        exit;
    }

    $shouldBroadcast = isset($_GET['broadcast']) && $_GET['broadcast'] == '1';

    // ── 2. Fetch trade details from DB ───────────────────────
    $idsString = implode(',', array_map('intval', $tradeIds));

    $query = "
        SELECT
            p.raw_trade_id,
            p.pair_name,
            p.trade_direction,
            p.price_target,
            p.signal_generation_ist,
            o.trade_result,
            o.signal_evaluation,
            o.win_loss_price,
            o.win_type
        FROM prediction_trade_data p
        LEFT JOIN trade_outcome_details o ON p.raw_trade_id = o.raw_trade_id
        WHERE p.raw_trade_id IN ({$idsString})
        ORDER BY p.raw_trade_id DESC
    ";

    $result = $conn->query($query);

    if (!$result || $result->num_rows === 0) {
        $msg = json_encode(['error' => 'No trade records found for provided IDs.']);
        echo $msg;
        exit;
    }

    $trades = [];
    while ($row = $result->fetch_assoc()) {
        $trades[] = $row;
    }

    // ── 2b. Download all needed GitHub day files in parallel (cached) so the charts below render without waiting ──
    if (function_exists('plotPrefetchForTrades')) { plotPrefetchForTrades($trades); }

    // ── 3. Build PDF ─────────────────────────────────────────
    $reportDateIST = date('Y-m-d');   // current IST date label
    $pdf = new TradeReportPDF($reportDateIST);
    $pdf->SetCreator('Tradeedify');
    $pdf->SetAuthor('Tradeedify Bot');
    $pdf->SetTitle('Daily Trade Report ' . $reportDateIST);

    $tempDir = __DIR__ . '/temp_images';

    foreach ($trades as $trade) {
        $tradeId    = (int)$trade['raw_trade_id'];
        $pair       = $trade['pair_name']       ?? 'UNKNOWN';
        $direction  = $trade['trade_direction'] ?? '';
        $result     = $trade['trade_result']    ?? 'pending';
        $priceTarget = (float)($trade['price_target'] ?? 0);

        // Convert alert time UTC → IST
        $alertTimeIST = 'N/A';
        if (!empty($trade['signal_generation_ist'])) {
            try {
                $alertDT = new DateTime($trade['signal_generation_ist'], $istTimezone);
                $alertDT->setTimezone($istTimezone);
                $alertTimeIST = $alertDT->format('Y-m-d H:i:s');
            } catch (Exception $e) {
                $alertTimeIST = $trade['signal_generation_ist'];
            }
        }

        // signal_evaluation is stored as IST already
        $winLossTimeIST = $trade['signal_evaluation'] ?? 'N/A';
        $winLossPrice   = ($trade['win_loss_price'] !== null)
                        ? (float)$trade['win_loss_price']
                        : null;

        // Chart image path
        $chartPath = $tempDir . '/trade_' . $tradeId . '.png';

        // Generate chart if not already on disk (safety net)
        if ((!file_exists($chartPath) || filemtime($chartPath) < @filemtime(__DIR__ . '/chart_style.php')) && function_exists('generateTradeChartGD')) {   // old-style PNG -> redraw
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }
            generateTradeChartGD($tradeId, $chartPath);
        }

        $pdf->AddTradePage(
            $tradeId,
            $pair,
            $direction,
            $result,
            $alertTimeIST,
            $winLossTimeIST ?: 'N/A',
            $priceTarget,
            $winLossPrice,
            $chartPath,
            (string)($trade['win_type'] ?? '')
        );
    }

    $pageCount = $pdf->PageNo();
    echo "PDF compiled successfully with {$pageCount} page(s).\n";

    // ── 4. Save PDF ──────────────────────────────────────────
    if (!is_dir($tempDir)) {
        mkdir($tempDir, 0755, true);
    }

    $pdfFilename = 'daily_trades_' . date('Ymd_His') . '.pdf';
    $pdfPath     = $tempDir . '/' . $pdfFilename;

    echo "Saving PDF report to: {$pdfPath}\n";
    $pdf->Output('F', $pdfPath);

    if (!file_exists($pdfPath)) {
        echo "ERROR: PDF file was not saved to disk.\n";
        echo json_encode(['error' => 'PDF save failed.']);
        exit(1);
    }

    $fileSize = filesize($pdfPath);
    echo "PDF saved successfully. File size: {$fileSize} bytes.\n";

    // ── 5. Telegram broadcast ────────────────────────────────
    if (!$shouldBroadcast) {
        // Web mode: stream PDF to browser instead
        if (!$isCli) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $pdfFilename . '"');
            header('Content-Length: ' . $fileSize);
            readfile($pdfPath);
        } else {
            echo json_encode(['success' => true, 'pdf_path' => $pdfPath]);
        }
        exit;
    }

    // ── Telegram config ──
    // Expects db.php to define:
    //   $botToken  string   — bot token
    //   $telegramChatIds   array    — list of chat IDs (optional; falls back to DB table)
    global $botToken, $telegramChatIds;

    if (empty($botToken)) {
        echo "ERROR: \$botToken not set in db.php. Cannot send Telegram messages.\n";
        echo json_encode(['error' => 'Telegram bot token missing.']);
        exit(1);
    }

    // Fetch chat IDs: prefer global array, else query DB
    $chatIds = [];

    if (!empty($telegramChatIds) && is_array($telegramChatIds)) {
        // db.php hardcoded array takes priority
        $chatIds = $telegramChatIds;
    } else {
        // Fetch all rows from telegram_users table (id, chat_id, description, created_at)
        $allRes = $conn->query("SELECT chat_id FROM `telegram_users`");
        if ($allRes) {
            while ($row = $allRes->fetch_assoc()) {
                $chatIds[] = $row['chat_id'];
            }
        } else {
            echo "ERROR: Could not query telegram_users table: " . $conn->error . "\n";
        }
    }

    if (empty($chatIds)) {
        echo "WARNING: No Telegram subscribers found. PDF was saved but not sent.\n";
        echo json_encode(['success' => true, 'sent_count' => 0, 'pdf_path' => $pdfPath]);
        exit;
    }

    $subscriberCount = count($chatIds);
    echo "Sending PDF report via Telegram Bot API to {$subscriberCount} subscribers...\n";

    $telegramApiUrl = 'https://api.telegram.org/bot' . $botToken . '/sendDocument';
    $caption        = "📊 Daily Trade Report — " . $reportDateIST
                    . "\n✅ " . count($trades) . " trade(s) included.";

    $sentCount  = 0;
    $failCount  = 0;

    foreach ($chatIds as $chatId) {
        $ch = curl_init($telegramApiUrl);

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => [
                'chat_id'              => $chatId,
                'document'             => new CURLFile($pdfPath, 'application/pdf', $pdfFilename),
                'caption'              => $caption,
                'parse_mode'           => 'HTML',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response  = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        $decoded = $response ? json_decode($response, true) : null;
        $ok      = !$curlError && ($decoded['ok'] ?? false);

        if ($ok) {
            echo "Sending to chat ID #{$chatId}... SUCCESS\n";
            $sentCount++;
        } else {
            $errDesc = $curlError ?: ($decoded['description'] ?? 'Unknown error');
            echo "Sending to chat ID #{$chatId}... FAILED: {$errDesc}\n";
            $failCount++;
        }
    }

    // ── 6. Mark trades as broadcasted in outcomes_db.json ───
    $broadcastTime = date('Y-m-d H:i:s');
    $jsonDb        = function_exists('getJsonDb') ? getJsonDb() : [];

    foreach ($tradeIds as $id) {
        $idStr = (string)$id;
        if (!isset($jsonDb[$idStr])) {
            $jsonDb[$idStr] = [];
        }
        $jsonDb[$idStr]['is_broadcasted']  = 1;
        $jsonDb[$idStr]['broadcast_time']  = $broadcastTime;
    }

    if (function_exists('saveJsonDb')) {
        saveJsonDb($jsonDb);
    }

    echo "Marking trades completed. Headless broadcast finished! Sent: {$sentCount} message(s).\n";

    // Clean up temp images
    foreach ($tradeIds as $id) {
        $imgPath = $tempDir . '/trade_' . $id . '.png';
        if (file_exists($imgPath)) {
            @unlink($imgPath);
        }
    }

    $finalResult = json_encode(['success' => true, 'sent_count' => $sentCount]);
    echo $finalResult;

    exit;
}