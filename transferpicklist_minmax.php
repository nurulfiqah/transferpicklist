<?php
// MinMax Calculation inside Transfer Pick List — a copy of ../minmax/minmax_recommendation_list.php
// (Min/Max & Export) shown with the Transfer Pick List header + sidebar, like Campaign (MinMax).
// SAME data and SAME files as the MinMax page: table minmax_recommendation, ../minmax/logs (summary
// cache, calc lock/log) and ../minmax/upload (ACMM + export files). The MinMax page is kept too.
// If you change the logic in one of the two pages, change the other the same way.
// Access: same as the MinMax page — MinMax admin (staff.minmax >= 1) or Procurement (department 18).
// PhpSpreadsheet classes used by the ACMM export block below.
// PHP requires `use` imports at file top-level, not inside functions/if-blocks.
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

// ── Timing debug: add ?debug=1 to the URL to see how long each step takes ──
$_mmT0 = microtime(true); $_mmTimes = array(); $_mmLast = $_mmT0;
function mmT($label) { global $_mmTimes, $_mmLast; $now = microtime(true); $_mmTimes[] = array($label, $now - $_mmLast); $_mmLast = $now; }

require_once('../lock_adv.php');
$connect = 1;
date_default_timezone_set('Asia/Kuala_Lumpur');
include('../common/index_adv.php');
require_once(__DIR__ . '/../minmax/minmax_access.php');
$_mmDir = dirname(__DIR__) . '/minmax'; // MinMax folder: logs/ and upload/ are shared with the MinMax page
mm_require_procurement_or_admin();
if (!isset($conn) || !($conn instanceof mysqli)) {
    die("Database connection not available.");
}
// This page never writes to $_SESSION — release the session lock so a slow load here
// never makes the user's other pages wait.
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
mmT('Login check + database connect (outer app)');

// ------------------------------------------------------------------
// Summary cache. minmax_recommendation only changes when minmax_calc.php runs (TRUNCATE +
// re-insert), so the officer dropdown, staff names, totals, outlet dropdown, last run time
// and ACMM counts — all whole-table scans — are cached in logs/recommendation_summary.json
// and rebuilt automatically once minmax_calc.log is newer than the cache (= a new
// calculation ran). 6-hour safety expiry. Delete the file to force a rebuild.
// ------------------------------------------------------------------
$_mmCacheFile = $_mmDir . '/logs/recommendation_summary.json';
$_mmCalcLog   = $_mmDir . '/logs/minmax_calc.log';
$_mmSummary   = null;
if (is_file($_mmCacheFile)) {
    $_cm = filemtime($_mmCacheFile);
    if ($_cm > time() - 6 * 3600 && (!is_file($_mmCalcLog) || filemtime($_mmCalcLog) < $_cm)) {
        $_mmSummary = json_decode((string)@file_get_contents($_mmCacheFile), true);
        if (!is_array($_mmSummary) || !isset($_mmSummary['officerList'], $_mmSummary['staffNameMap'], $_mmSummary['outletList'])) { $_mmSummary = null; }
    }
}

$filterOutlet  = isset($_GET['outlet'])    ? trim($_GET['outlet'])    : '';
$filterItem    = isset($_GET['item_code']) ? trim($_GET['item_code']) : '';
$filterPathway = isset($_GET['pathway'])   ? trim($_GET['pathway'])   : '';
$filterBypass  = isset($_GET['bypass'])    ? trim($_GET['bypass'])    : 'applied_all';
$filterOfficer = isset($_GET['officer'])   ? trim($_GET['officer'])   : '';
$perPage = 100;
$page    = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset  = ($page - 1) * $perPage;

// Build WHERE
$where = '1=1';
if ($filterOutlet  !== '') { $where .= " AND r.outlet_code = '" . $conn->real_escape_string($filterOutlet) . "'"; }
if ($filterItem    !== '') { $where .= " AND r.item_code LIKE '%" . $conn->real_escape_string($filterItem) . "%'"; }
if ($filterPathway !== '') { $where .= " AND r.pathway = '" . $conn->real_escape_string($filterPathway) . "'"; }
if ($filterBypass === 'applied_all') {
    $where .= " AND (r.bypass = 0 OR (r.bypass = 1 AND r.bypass_reason IN ('delist','discontinue')))";
} elseif ($filterBypass === '0') {
    $where .= " AND r.bypass = 0";
} elseif ($filterBypass !== '') {
    $where .= " AND r.bypass = 1 AND r.bypass_reason = '" . $conn->real_escape_string($filterBypass) . "'";
}
if ($filterOfficer !== '') {
    $escOf   = $conn->real_escape_string($filterOfficer);
    $ofIcRes = $conn->query("SELECT DISTINCT item_code FROM simple WHERE procurement_officer = '$escOf'");
    $ofCodes = array();
    if ($ofIcRes) { while ($r = $ofIcRes->fetch_assoc()) { $ofCodes[] = "'" . $conn->real_escape_string($r['item_code']) . "'"; } }
    $where .= !empty($ofCodes) ? " AND r.item_code IN (" . implode(',', $ofCodes) . ")" : " AND 1=0";
}

// Export CSV always includes every Status (Applied + all Bypass reasons) —
// the Status dropdown only filters the on-screen table, not the download.
// Outlet/Item Code/Pathway/Officer filters still apply to the export if set.
$exportWhere = '1=1';
if ($filterOutlet  !== '') { $exportWhere .= " AND r.outlet_code = '" . $conn->real_escape_string($filterOutlet) . "'"; }
if ($filterItem    !== '') { $exportWhere .= " AND r.item_code LIKE '%" . $conn->real_escape_string($filterItem) . "%'"; }
if ($filterPathway !== '') { $exportWhere .= " AND r.pathway = '" . $conn->real_escape_string($filterPathway) . "'"; }
if ($filterOfficer !== '') {
    $exportWhere .= !empty($ofCodes) ? " AND r.item_code IN (" . implode(',', $ofCodes) . ")" : " AND 1=0";
}

// Procurement Officer dropdown — distinct officers among items present in minmax_recommendation
// Two-step lookup (instead of a nested IN-subquery) avoids MySQL running simple's WHERE
// as a dependent subquery per row — nested version took ~0.8s, this takes ~0.2-0.4s.
$officerList  = array();
$staffNameMap = array();
$icCodes      = array(); // every item code in minmax_recommendation — loaded only when needed
function mmrAllItemCodes($conn) {
    $codes = array();
    $icRes = $conn->query("SELECT DISTINCT item_code FROM minmax_recommendation");
    if ($icRes) { while ($r = $icRes->fetch_assoc()) { $codes[] = "'" . $conn->real_escape_string($r['item_code']) . "'"; } }
    return $codes;
}
if ($_mmSummary) {
    $officerList  = $_mmSummary['officerList'];
    $staffNameMap = $_mmSummary['staffNameMap'];
} else {
$icCodes  = mmrAllItemCodes($conn);
$rawOfficerCodes = array();
if (!empty($icCodes)) {
    $offRes = $conn->query("SELECT DISTINCT procurement_officer FROM simple WHERE item_code IN (" . implode(',', $icCodes) . ") AND procurement_officer != '' AND procurement_officer IS NOT NULL ORDER BY procurement_officer");
    if ($offRes) { while ($r = $offRes->fetch_assoc()) { if ($r['procurement_officer'] !== '') { $rawOfficerCodes[] = $r['procurement_officer']; } } }
}
if (!empty($rawOfficerCodes)) {
    // Procurement department (18) staff only — matches the officer code derived from their username
    $stRes = $conn->query("SELECT nama_staff, username FROM staff WHERE recycle = 0 AND department = 18");
    if ($stRes) {
        while ($st = $stRes->fetch_assoc()) {
            $ic = preg_replace('/\D/', '', $st['username']);
            if (strlen($ic) >= 8) {
                $id = substr($ic, 0, 6) . substr($ic, -2);
                $staffNameMap[$id] = $st['nama_staff'];
            }
        }
    }
}
// Only list officer codes that actually resolve to a procurement-department staff name —
// hides orphaned/unmatched codes that used to show up as raw numbers in the dropdown.
foreach ($rawOfficerCodes as $code) {
    if (isset($staffNameMap[$code]) && $staffNameMap[$code] !== '') { $officerList[] = $code; }
}
}
mmT($_mmSummary ? 'P.Officer dropdown (from cache)' : 'P.Officer dropdown (all item codes + item master)');

// ============================================================
// Status text/badge — single source of truth, shared by the on-screen table
// and the Export XLS button, so they can never show different wording.
// ============================================================
function mmrStatusInfo($bypass, $bypassReason, $campaignRemarkLabel = null) {
    static $brLabels = array(
        'delist'            => 'Delist',
        'discontinue'       => 'Discontinue',
        'new_outlet'        => 'New Outlet',
        'warehouse'         => 'Warehouse',
        'manual_exclusion'  => 'Manual Exclusion',
        'new_item'          => 'Manual Excl: New Item',
        'must_keep'         => 'Manual Excl: Must Keep',
        'clinic_essential'  => 'Manual Excl: Clinic Essential',
        'campaign'          => 'Active Campaign',
        'picklist_outlet'      => 'Pick List Outlet Exclusion',
        'picklist_item_outlet' => 'Pick List Excluded Item (Per Outlet)',
        'picklist_item_global' => 'Pick List Excluded Item (Global)',
    );
    $br = $bypassReason;
    $brLabel = isset($brLabels[$br]) ? $brLabels[$br] : ucfirst(str_replace('_', ' ', (string)$br));
    if ($br === 'campaign' && $campaignRemarkLabel) { $brLabel .= ' (' . $campaignRemarkLabel . ')'; }
    if (!$bypass) {
        return array('class' => 'badge-applied', 'text' => 'Applied');
    } elseif ($br === 'delist' || $br === 'discontinue') {
        return array('class' => 'badge-zero', 'text' => '0/0: ' . $brLabel);
    }
    return array('class' => 'badge-bypass', 'text' => 'Bypass: ' . $brLabel);
}

// Resolves which Campaign Remark category (Display Commitment/Promotion/Project/
// User Request) matched a bypassed row — same priority order mmClassify() in
// minmax_calc.php uses: specific outlet+item, outlet+ALL items, ALL outlets+item,
// then ALL+ALL.
$mmrRemarkLabels = array(1 => 'Display Commitment', 2 => 'Promotion', 3 => 'Project', 4 => 'User Request');
$activeCampaignRemarks = array(); // "outletId|itemCode" => remark label
$acRes = $conn->query("SELECT outlet_id, outlet_code, item_code, remark FROM minmax_campaign WHERE CURDATE() BETWEEN start_date AND end_date");
if ($acRes) {
    while ($acRow = $acRes->fetch_assoc()) {
        $acOid = ($acRow['outlet_code'] === 'ALL') ? 0 : (int)$acRow['outlet_id'];
        $activeCampaignRemarks[$acOid . '|' . $acRow['item_code']] = isset($mmrRemarkLabels[(int)$acRow['remark']]) ? $mmrRemarkLabels[(int)$acRow['remark']] : null;
    }
}
function mmrCampaignRemarkLabel($activeCampaignRemarks, $outletId, $itemCode) {
    foreach (array($outletId . '|' . $itemCode, $outletId . '|ALL', '0|' . $itemCode, '0|ALL') as $key) {
        if (isset($activeCampaignRemarks[$key])) { return $activeCampaignRemarks[$key]; }
    }
    return null;
}

// ============================================================
// ACMM Template Export — split into files of max 61,000 data rows each
// ============================================================
if (isset($_GET['acmm_export'])) {
    ob_end_clean();
    ini_set('memory_limit', '1024M');
    set_time_limit(600);
    // Migrated from PHPExcel (unmaintained since 2015) to PhpSpreadsheet.
    // Install once on the server: composer require phpoffice/phpspreadsheet
    // Adjust this path to wherever vendor/autoload.php sits relative to this file.
    require_once('../common/vendor/autoload.php');

    // Note: PhpSpreadsheet no longer uses PHPExcel's disk-cache settings API —
    // it handles cell storage internally, so the cache_to_discISAM setup is removed.

    // Re-use: the ACMM files only change when MinMax recalculates. If files built AFTER the
    // last calculation (minmax_calc.log) are already in upload/, send those instead of
    // rebuilding them (~10s+ per 61,000-row file). ?acmm_export=1&rebuild=1 forces a rebuild.
    // The files also depend on Ratio Setting (negative New Min is floored using it at export time),
    // which can change WITHOUT a recalculation — so its fingerprint is stored with the build too.
    $_acDir   = $_mmDir . '/upload/';
    $_acFiles = glob($_acDir . 'ItemsdlIm_*.xls');
    $_acCalc  = $_mmDir . '/logs/minmax_calc.log';
    $_acRatio = '';
    $_rRes    = $conn->query("SELECT min_range_to, max_level FROM minmax_ratio_setting ORDER BY sort_order ASC");
    while ($_rRes && $_rr = $_rRes->fetch_row()) { $_acRatio .= implode(',', $_rr) . ';'; }
    $_acStamp = md5($_acRatio); // stored as "<file count>|<ratio fingerprint>" in logs/acmm_built.txt
    if (!isset($_GET['rebuild']) && $_acFiles && !is_file($_mmDir . '/logs/minmax_calc.lock')
        && is_file($_mmDir . '/logs/acmm_built.txt') && filemtime($_mmDir . '/logs/acmm_built.txt') > (is_file($_acCalc) ? filemtime($_acCalc) : 0)
        && trim((string)@file_get_contents($_mmDir . '/logs/acmm_built.txt')) === count($_acFiles) . '|' . $_acStamp) {
        setcookie('acmm_download_done', '1', time() + 60, '/');
        header('Location: transferpicklist_minmax.php?acmm_done=' . count($_acFiles));
        exit;
    }

    $res = $conn->query("
        SELECT r.item_code, o.acmm_id, r.new_min, r.new_max, r.pathway, r.bypass
        FROM minmax_recommendation r
        JOIN outlet o ON o.id = r.outlet_id
        WHERE r.new_min IS NOT NULL AND r.new_max IS NOT NULL
          AND (r.bypass = 0 OR (r.bypass = 1 AND r.bypass_reason IN ('delist','discontinue')))
        ORDER BY o.code, r.item_code
    ");

    // Ratio Setting Factors — same lookup minmax_calc.php uses, re-fetched here
    // so a negative New Min (e.g. a negative "Quantity Sold" from Tableau
    // dragging the 3-month average below zero) can be floored to 0 and New Max
    // recalculated from that floored value, specifically for this ACMM file.
    // The on-screen table and CSV export still show the true calculated value.
    $acmmRatioSettings = array();
    $arRes = $conn->query("SELECT min_range_to, max_level FROM minmax_ratio_setting ORDER BY sort_order ASC");
    if ($arRes) {
        while ($arRow = $arRes->fetch_assoc()) {
            $acmmRatioSettings[] = array(
                'min_range_to' => $arRow['min_range_to'] !== null ? (float)$arRow['min_range_to'] : null,
                'max_level'    => (float)$arRow['max_level'],
            );
        }
    }
    function acmmRatioMax($newMin, $ratioSettings) {
        foreach ($ratioSettings as $rs) {
            if ($rs['min_range_to'] === null || $newMin <= $rs['min_range_to']) {
                return $rs['max_level'];
            }
        }
        return 0;
    }

    $dlDir = $_mmDir . '/upload/';
    if (!is_dir($dlDir)) { mkdir($dlDir, 0755, true); }
    // Delete all old ACMM template files (both current and legacy naming)
    foreach (glob($dlDir . 'ItemsdlIm*.xls') as $old) { unlink($old); }
    foreach (glob($dlDir . 'Item_Store_Inventory_Template*.xls') as $old) { unlink($old); }

    $wrapStyle   = array('alignment' => array('wrap' => true));
    $maxDataRows = 61000;
    $fileIndex   = 1;
    $dataCount   = 0;
    $rowNum      = 3;

    function acmmInitSheet($objSpreadsheet, $wrapStyle) {
        $sheet = $objSpreadsheet->getActiveSheet();
        $sheet->setTitle('Sheet1');
        $sheet->setCellValue('B1', 'SHORT_SKU');
        $sheet->setCellValue('C1', 'STORE');
        $sheet->setCellValue('D1', 'REORDER_FORMULA');
        $sheet->setCellValue('E1', 'SAFETY_STOCK');
        $sheet->setCellValue('F1', 'REORDER_QTY');
        $sheet->setCellValue('B2', "Item Code\n");
        $sheet->setCellValue('C2', "Store Code\n");
        $sheet->setCellValue('D2', "Reorder Formula\nleave blank if to remain current value\n1 - Manual\n2 - System");
        $sheet->setCellValue('E2', "Manual \nSafety Stock\nleave blank if to remain current value");
        $sheet->setCellValue('F2', "Manual \nReorder Stock\nleave blank if to remain current value");

        // Row 1 + Row 2 headers are bold in the ACMM template; Row 2 is also wrapped.
        $sheet->getStyle('B1:F1')->getFont()->setBold(true);
        $sheet->getStyle('B2:F2')->getFont()->setBold(true);
        foreach (array('B2','C2','D2','E2','F2') as $cell) {
            $sheet->getStyle($cell)->applyFromArray($wrapStyle);
        }

        // Column widths + row 2 height, matched to Item_Store_Inventory_Template.xls
        // (template widths are in 1/256-char units: 2844/1649/4778/3527/3413 -> /256)
        $sheet->getColumnDimension('B')->setWidth(2844 / 256);
        $sheet->getColumnDimension('C')->setWidth(1649 / 256);
        $sheet->getColumnDimension('D')->setWidth(4778 / 256);
        $sheet->getColumnDimension('E')->setWidth(3527 / 256);
        $sheet->getColumnDimension('F')->setWidth(3413 / 256);
        // Template row 2 height is 1440 twips = 72pt, to fit the wrapped instruction text.
        $sheet->getRowDimension(2)->setRowHeight(72);

        return $sheet;
    }

    function acmmSaveFile($objSpreadsheet, $dlDir, $fileIndex, $rowNum) {
        $objSpreadsheet->getActiveSheet()->setCellValue('B' . $rowNum, 'END');
        $writer = new Xls($objSpreadsheet);
        $writer->setPreCalculateFormulas(false); // the file has no formulas — skip the pass
        $writer->save($dlDir . 'ItemsdlIm_' . $fileIndex . '.xls');
        // PhpSpreadsheet doesn't need disconnectWorksheets(); just release the reference.
        $objSpreadsheet->disconnectWorksheets();
        unset($objSpreadsheet);
    }

    $objSpreadsheet = new Spreadsheet();
    $sheet = acmmInitSheet($objSpreadsheet, $wrapStyle);

    while ($r = $res->fetch_assoc()) {
        // File full — save and start a new one
        if ($dataCount > 0 && $dataCount % $maxDataRows === 0) {
            acmmSaveFile($objSpreadsheet, $dlDir, $fileIndex, $rowNum);
            $fileIndex++;
            $rowNum         = 3;
            $objSpreadsheet = new Spreadsheet();
            $sheet          = acmmInitSheet($objSpreadsheet, $wrapStyle);
        }

        $store = !empty($r['acmm_id']) ? str_pad($r['acmm_id'], 4, '0', STR_PAD_LEFT) : '';

        // A negative New Min (e.g. a negative 3-month average from the source
        // data) is floored to 0 for this ACMM file only, with New Max
        // recalculated from the ratio table to match the floored value.
        $newMinOut = (float)$r['new_min'];
        $newMaxOut = (float)$r['new_max'];
        if ($newMinOut < 0) {
            $newMinOut = 0;
            $newMaxOut = acmmRatioMax(0, $acmmRatioSettings);
        }

        // Slow-Moving items with a real (non-zero) system-calculated New Min get
        // REORDER_FORMULA = 2 (System); everything else stays blank (no change).
        $isSystemAdjusted = ($r['pathway'] === 'slowmoving' && (int)$r['bypass'] === 0 && $newMinOut != 0);
        // Explicit types straight on the cell (skips PhpSpreadsheet's value-guessing — ~30%
        // faster to fill). A blank REORDER_FORMULA is simply not written: same empty cell.
        $sheet->getCell('B' . $rowNum)->setValueExplicit($r['item_code'], DataType::TYPE_STRING);
        $sheet->getCell('C' . $rowNum)->setValueExplicit($store,          DataType::TYPE_STRING);
        if ($isSystemAdjusted) { $sheet->getCell('D' . $rowNum)->setValueExplicit(2, DataType::TYPE_NUMERIC); }
        $sheet->getCell('E' . $rowNum)->setValueExplicit($newMinOut, DataType::TYPE_NUMERIC);
        $sheet->getCell('F' . $rowNum)->setValueExplicit($newMaxOut, DataType::TYPE_NUMERIC);
        $rowNum++;
        $dataCount++;
    }

    // Save the last (or only) file
    acmmSaveFile($objSpreadsheet, $dlDir, $fileIndex, $rowNum);
    if (is_dir($_mmDir . '/logs')) { @file_put_contents($_mmDir . '/logs/acmm_built.txt', $fileIndex . '|' . $_acStamp, LOCK_EX); }

    setcookie('acmm_download_done', '1', time() + 60, '/');
    header('Location: transferpicklist_minmax.php?acmm_done=' . $fileIndex);
    exit;
}

// ============================================================
// Serve individual ACMM file from upload/
// ============================================================
if (isset($_GET['acmm_dl'])) {
    $safe = basename($_GET['acmm_dl']);
    if (!preg_match('/^ItemsdlIm_\d+\.xls$/', $safe)) { die('Invalid file.'); }
    $path = $_mmDir . '/upload/' . $safe;
    if (!file_exists($path)) { die('File not found.'); }
    ob_end_clean();
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// ============================================================
// Export XLS of recommendation results
// ============================================================
if (isset($_GET['export'])) {
    ob_end_clean();
    ini_set('memory_limit', '512M');
    $res = $conn->query("
        SELECT r.outlet_id, r.outlet_code, r.item_code, r.pathway, r.avg_monthly, r.avg_3month,
               r.current_min, r.current_max, r.new_min, r.new_max, r.reorder_formula,
               r.bypass, r.bypass_reason, r.timestamp
        FROM minmax_recommendation r
        WHERE $exportWhere
        ORDER BY r.outlet_code, r.item_code
    ");
    // Note: not a JOIN — minmax_recommendation.item_code (utf8mb4) and simple.item_code (latin1)
    // have mismatched collations, which forces MySQL to full-scan+nested-loop the join instead
    // of using the index. Batch-lookup by IN-list avoids that entirely.
    $exportOfficerMap = array();
    if (empty($icCodes)) { $icCodes = mmrAllItemCodes($conn); }
    if (!empty($icCodes)) {
        $eoRes = $conn->query("SELECT item_code, procurement_officer FROM simple WHERE item_code IN (" . implode(',', $icCodes) . ")");
        if ($eoRes) { while ($er = $eoRes->fetch_assoc()) { $exportOfficerMap[$er['item_code']] = $er['procurement_officer']; } }
    }
    $fname  = 'MinMax_Recommendation_' . date('Ymd_His') . '.xls';
    $dlDir  = $_mmDir . '/upload/';
    $dlPath = $dlDir . $fname;
    if (!is_dir($dlDir)) { mkdir($dlDir, 0755, true); }
    foreach (glob($dlDir . 'MinMax_Recommendation_*.xls') as $old) { unlink($old); }
    // Columns/values match the on-screen table exactly (same order, same
    // "—" for blanks, same Non-Moving/Slow-Moving text, same Status wording
    // via mmrStatusInfo()) — no separate Bypass/Bypass Reason/Timestamp
    // columns, so the download never looks different from what's on screen.
    // + "Calculated At" (the row's timestamp from minmax_calc.php), so the file shows which
    // calculation run it came from.
    // Current Min / Current Max / Reorder Formula left out — always blank (Item Master import not used).
    $cols = array('#','Outlet','Outlet ID','Item Code','Pathway','Avg Monthly (6m)','Avg 3-Month','New Min','New Max','P.Officer','Status','Calculated At');
    $xls  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<?mso-application progid=\"Excel.Sheet\"?>\n";
    $xls .= "<Workbook xmlns=\"urn:schemas-microsoft-com:office:spreadsheet\" xmlns:ss=\"urn:schemas-microsoft-com:office:spreadsheet\">\n";
    $xls .= "<Worksheet ss:Name=\"Recommendation\"><Table>\n<Row>";
    foreach ($cols as $c) { $xls .= "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($c) . "</Data></Cell>"; }
    $xls .= "</Row>\n";
    $i = 1;
    while ($r = $res->fetch_assoc()) {
        $ofCode = isset($exportOfficerMap[$r['item_code']]) ? $exportOfficerMap[$r['item_code']] : '';
        $ofName = $ofCode && isset($staffNameMap[$ofCode]) ? $staffNameMap[$ofCode] : $ofCode;

        $pathwayOut = $r['pathway'] === 'nonmoving' ? 'Non-Moving' : 'Slow-Moving';
        $numOut = function ($v) { return $v !== null ? number_format((float)$v, 2) : '—'; };
        $officerOut = $ofName !== '' ? $ofName : '—';
        $campaignLabel = mmrCampaignRemarkLabel($activeCampaignRemarks, (int)$r['outlet_id'], $r['item_code']);
        $statusOut  = mmrStatusInfo((int)$r['bypass'], $r['bypass_reason'], $campaignLabel)['text'];

        $xls .= "<Row>"
            . "<Cell><Data ss:Type=\"Number\">" . $i++ . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($r['outlet_code']) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"Number\">" . (int)$r['outlet_id'] . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($r['item_code']) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($pathwayOut) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($numOut($r['avg_monthly'])) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($numOut($r['avg_3month'])) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($numOut($r['new_min'])) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($numOut($r['new_max'])) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($officerOut) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($statusOut) . "</Data></Cell>"
            . "<Cell><Data ss:Type=\"String\">" . htmlspecialchars($r['timestamp'] ? date('d M Y, h:i A', strtotime($r['timestamp'])) : '—') . "</Data></Cell>"
            . "</Row>\n";
    }
    $xls .= "<Row></Row>\n<Row><Cell><Data ss:Type=\"String\">Generated: " . htmlspecialchars(date('Y-m-d H:i:s')) . "</Data></Cell></Row>\n";
    $xls .= "</Table></Worksheet></Workbook>";
    file_put_contents($dlPath, $xls);
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($dlPath));
    readfile($dlPath);
    exit;
}

// Stats
$totalRes   = $conn->query("SELECT COUNT(*) AS cnt FROM minmax_recommendation r WHERE $where");
$totalItems = $totalRes ? (int)$totalRes->fetch_assoc()['cnt'] : 0;
$totalPages = max(1, ceil($totalItems / $perPage));
mmT('Count (current filter)');

if ($_mmSummary) {
    $grandTotal  = (int)$_mmSummary['grandTotal'];
    $bypassTotal = (int)$_mmSummary['bypassTotal'];
    $outletList  = $_mmSummary['outletList'];
} else {
$grandTotal = 0;
$res = $conn->query("SELECT COUNT(*) AS cnt FROM minmax_recommendation");
if ($res) { $grandTotal = (int)$res->fetch_assoc()['cnt']; }

$bypassTotal = 0;
$res = $conn->query("SELECT COUNT(*) AS cnt FROM minmax_recommendation WHERE bypass = 1");
if ($res) { $bypassTotal = (int)$res->fetch_assoc()['cnt']; }

// Outlet list for dropdown
$outletRes  = $conn->query("SELECT DISTINCT outlet_code FROM minmax_recommendation ORDER BY outlet_code");
$outletList = array();
if ($outletRes) { while ($r = $outletRes->fetch_assoc()) { $outletList[] = $r['outlet_code']; } }
}
mmT($_mmSummary ? 'Totals + outlet dropdown (from cache)' : 'Totals + outlet dropdown');

// Main query
// Not a JOIN — see collation note above; batch-lookup officers for just this page's item codes instead.
$rows = array();
$res  = $conn->query("
    SELECT r.outlet_id, r.outlet_code, r.item_code, r.pathway, r.avg_monthly, r.avg_3month,
           r.current_min, r.current_max, r.new_min, r.new_max, r.reorder_formula,
           r.bypass, r.bypass_reason, r.timestamp
    FROM minmax_recommendation r
    WHERE $where
    ORDER BY r.outlet_code, r.item_code
    LIMIT $perPage OFFSET $offset
");
$pageItemCodes = array();
if ($res) { while ($r = $res->fetch_assoc()) { $pageItemCodes[] = "'" . $conn->real_escape_string($r['item_code']) . "'"; $rows[] = $r; } }

$pageOfficerMap = array();
if (!empty($pageItemCodes)) {
    $poRes = $conn->query("SELECT item_code, procurement_officer FROM simple WHERE item_code IN (" . implode(',', $pageItemCodes) . ")");
    if ($poRes) { while ($pr = $poRes->fetch_assoc()) { $pageOfficerMap[$pr['item_code']] = $pr['procurement_officer']; } }
}
foreach ($rows as &$r) {
    $ofCode = isset($pageOfficerMap[$r['item_code']]) ? $pageOfficerMap[$r['item_code']] : '';
    $r['officer_name'] = $ofCode && isset($staffNameMap[$ofCode]) ? $staffNameMap[$ofCode] : $ofCode;
}
unset($r);
mmT('Load 100 rows + officers');

// URL builder
function mmrUrl($params) {
    $base = 'transferpicklist_minmax.php';
    return $params ? $base . '?' . http_build_query($params) : $base;
}
$currentParams = array();
if ($filterOutlet  !== '') { $currentParams['outlet']    = $filterOutlet; }
if ($filterItem    !== '') { $currentParams['item_code'] = $filterItem; }
if ($filterPathway !== '') { $currentParams['pathway']   = $filterPathway; }
if ($filterBypass  !== '') { $currentParams['bypass']    = $filterBypass; }
if ($filterOfficer !== '') { $currentParams['officer']   = $filterOfficer; }

// Last calc run time
$lastRunTime = '';
$acmmTotal = 0; $acmmApplied = 0; $acmmZero = 0;
if ($_mmSummary) {
    $lastRunTime = $_mmSummary['lastRunTime'];
    $acmmTotal   = (int)$_mmSummary['acmmTotal'];
    $acmmApplied = (int)$_mmSummary['acmmApplied'];
    $acmmZero    = (int)$_mmSummary['acmmZero'];
} else {
$lrRes = $conn->query("SELECT MAX(timestamp) AS lr FROM minmax_recommendation");
if ($lrRes) { $lrRow = $lrRes->fetch_assoc(); $lastRunTime = $lrRow['lr']; }

// ACMM export stats
$res = $conn->query("SELECT bypass, COUNT(*) AS cnt FROM minmax_recommendation WHERE new_min IS NOT NULL AND new_max IS NOT NULL AND (bypass = 0 OR (bypass = 1 AND bypass_reason IN ('delist','discontinue'))) GROUP BY bypass");
if ($res) { while ($r = $res->fetch_assoc()) { if ((int)$r['bypass'] === 0) { $acmmApplied = (int)$r['cnt']; } else { $acmmZero = (int)$r['cnt']; } $acmmTotal += (int)$r['cnt']; } }

// Save the summary cache (only when the table has rows — never cache an empty / mid-calc state)
if ($grandTotal > 0 && is_dir($_mmDir . '/logs') && !is_file($_mmDir . '/logs/minmax_calc.lock')) {
    @file_put_contents($_mmCacheFile, json_encode(array(
        'officerList' => $officerList, 'staffNameMap' => $staffNameMap,
        'grandTotal' => $grandTotal, 'bypassTotal' => $bypassTotal, 'outletList' => $outletList,
        'lastRunTime' => $lastRunTime, 'acmmTotal' => $acmmTotal, 'acmmApplied' => $acmmApplied, 'acmmZero' => $acmmZero,
    )), LOCK_EX);
}
}
mmT($_mmSummary ? 'Last run + ACMM counts (from cache)' : 'Last run + ACMM counts');

// All known bypass reasons (including new ones: warehouse, manual_exclusion)
$bypassReasons = array(
    ''                     => '-- All --',
    'applied_all'          => 'All Applied',
    '0'                    => 'Applied',
    'delist'               => 'Applied: Delist',
    'discontinue'          => 'Applied: Discontinue',
    'campaign'             => 'Bypass: Active Campaign',
    'picklist_outlet'      => 'Bypass: Picklist Outlet',
    'picklist_item_outlet' => 'Bypass: Picklist Item/Outlet',
    'picklist_item_global' => 'Bypass: Picklist Item Global',
);
?>
<!DOCTYPE html>
<html>
<head>
<title>MinMax Calculation</title>
<link rel="stylesheet" href="../common/css/layout.css">
<link rel="stylesheet" href="../common/css/page.css">
<link rel="stylesheet" href="../common/css/alpro-core.css">
<link rel="stylesheet" href="../common/css/alpro-components.css">
<link rel="stylesheet" href="../common/css/alpro-utils.css">
<style>
    .stat-box { display:inline-block; background:#f8f9fa; border:1px solid #dee2e6; border-radius:6px; padding:12px 20px; margin-right:12px; margin-bottom:10px; text-align:center; min-width:140px; }
    .stat-box .stat-num { font-size:22px; font-weight:bold; color:#1565c0; }
    .stat-box .stat-lbl { font-size:12px; color:#666; margin-top:2px; }
    .tbl-wrap { overflow-x:auto; }
    .outlet-code { font-weight:600; color:#1565c0; }
    .filter-row { display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-bottom:15px; width:100%; }
    .filter-row label { display:block; font-size:11px; color:#888; margin-bottom:3px; }
    .filter-row select, .filter-row input[type=text] { padding:6px 10px; border:1px solid #ccc; border-radius:4px; font-size:13px; height:32px; }
    .pagination { margin-top:15px; display:flex; gap:5px; flex-wrap:wrap; align-items:center; }
    .pagination a, .pagination span { padding:5px 10px; border:1px solid #ddd; border-radius:4px; font-size:13px; text-decoration:none; color:#333; }
    .pagination a:hover { background:#eaf0fb; }
    .pagination .active { background:#1565c0; color:#fff; border-color:#1565c0; font-weight:bold; }
    .badge-bypass   { background:#ffebee; color:#c62828; font-size:11px; font-weight:bold; padding:2px 7px; border-radius:3px; white-space:nowrap; }
    .badge-applied  { background:#e8f5e9; color:#388e3c; font-size:11px; font-weight:bold; padding:2px 7px; border-radius:3px; white-space:nowrap; }
    .badge-zero     { background:#fff3e0; color:#e65100; font-size:11px; font-weight:bold; padding:2px 7px; border-radius:3px; white-space:nowrap; }
</style>
</head>
<body>

<div class="header">
    <b class="rtop"><b class="r1"></b><b class="r2"></b><b class="r3"></b><b class="r4"></b></b>
    <h1 class="headerH1"><img src="../common/img/library2.png"> MinMax Calculation</h1>
    <b class="rbottom"><b class="r4"></b><b class="r3"></b><b class="r2"></b><b class="r1"></b></b>
</div>

<?php include('transferpicklist_sidebar.php'); ?>

<div class="alpro-box">

    <?php $minmaxLocked = file_exists($_mmDir . '/logs/minmax_calc.lock'); ?>

    <?php if ($_mm_is_admin): ?>
    <!-- Action Cards (admin only) -->
    <div style="display:flex; gap:14px; margin-bottom:18px;">

        <!-- Run Calculation -->
        <div style="flex:1; background:#f0f4ff; border:1px solid #c5cae9; border-radius:6px; padding:16px 18px; display:flex; flex-direction:column; gap:8px;">
            <div style="font-size:11px; font-weight:700; color:#1565c0; letter-spacing:.8px;">RUN CALCULATION</div>
            <div style="font-size:12px; color:#666; flex:1;">Re-run Min/Max calculation after updating Delist, Discontinue, Exclusion or Campaign data.</div>
            <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                <div style="font-size:11px; color:#888;">Last run: <b style="color:#555;"><?php echo $lastRunTime ? htmlspecialchars($lastRunTime) : '—'; ?></b></div>
                <?php if ($minmaxLocked): ?>
                <span class="alpro-btn alpro-btn-grey" style="opacity:.45; cursor:not-allowed;">&#9650; Running&hellip;</span>
                <?php else: ?>
                <a href="../minmax/minmax_calc.php?from=tpl" class="alpro-btn alpro-btn-blue">&#9654; Run Calculation</a>
                <?php endif; ?>
            </div>
        </div>

    </div>
    <?php endif; ?>


    <!-- Filter -->
    <form method="get" action="transferpicklist_minmax.php">
        <div class="filter-row">
            <div>
                <label>Outlet</label>
                <select name="outlet" style="width:150px;">
                    <option value="">-- All Outlets --</option>
                    <?php foreach ($outletList as $oc): ?>
                    <option value="<?php echo htmlspecialchars($oc); ?>" <?php echo $filterOutlet === $oc ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($oc); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Pathway</label>
                <select name="pathway" style="width:115px;">
                    <option value="">-- All --</option>
                    <option value="nonmoving"  <?php echo $filterPathway === 'nonmoving'  ? 'selected' : ''; ?>>Non-Moving</option>
                    <option value="slowmoving" <?php echo $filterPathway === 'slowmoving' ? 'selected' : ''; ?>>Slow-Moving</option>
                </select>
            </div>
            <div>
                <label>Status</label>
                <select name="bypass" style="width:260px;">
                    <?php foreach ($bypassReasons as $val => $lbl): ?>
                    <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $filterBypass === (string)$val ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($lbl); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Item Code</label>
                <input type="text" name="item_code" value="<?php echo htmlspecialchars($filterItem); ?>" placeholder="e.g. 100005719" style="width:160px;">
            </div>
            <div>
                <label>Procurement Officer</label>
                <select name="officer" style="width:130px;">
                    <option value="">-- All Officers --</option>
                    <?php foreach ($officerList as $of): ?>
                    <option value="<?php echo htmlspecialchars($of); ?>" <?php echo $filterOfficer === $of ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars(isset($staffNameMap[$of]) && $staffNameMap[$of] !== '' ? $staffNameMap[$of] : $of); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex; align-items:center; gap:6px; flex:1;">
                <button type="submit" class="alpro-btn alpro-btn-blue">Search</button>
                <a href="transferpicklist_minmax.php" class="alpro-btn alpro-btn-grey">Clear</a>
                <?php $expP = $currentParams; $expP['export'] = '1'; ?>
                <a href="<?php echo mmrUrl($expP); ?>" class="alpro-btn alpro-btn-grey" style="color:#1565c0;">&#8595; Export CSV</a>
                <span style="flex:1;"></span>
                <?php if ($acmmTotal > 0): ?>
                <a href="?acmm_export=1" id="acmmBtn" class="alpro-btn alpro-btn-blue" style="white-space:nowrap;"
                   onclick="var b=this; b.style.opacity='.5'; b.style.pointerEvents='none'; b.innerHTML='&#9203; Generating&hellip;';">
                   &#8595; Download ACMM XLS</a>
                <?php else: ?>
                <span class="alpro-btn alpro-btn-grey" style="opacity:.5; cursor:not-allowed; white-space:nowrap;">&#8595; Download ACMM XLS</span>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <?php if (empty($rows)): ?>
    <div class="alpro-alert alpro-success">No records found.</div>
    <?php else: ?>

    <div style="margin-bottom:8px; font-size:13px; color:#555;">
        Showing <b><?php echo number_format($offset + 1); ?></b>–<b><?php echo number_format(min($offset + $perPage, $totalItems)); ?></b>
        of <b><?php echo number_format($totalItems); ?></b> records
    </div>

    <div class="tbl-wrap">
    <table class="myTable alpro-table" width="100%" cellpadding="4" cellspacing="1" bgcolor="#EFEFEF">
        <thead>
            <tr>
                <th>#</th>
                <th>Outlet</th>
                <th>Item Code</th>
                <th>Pathway</th>
                <th>Avg Monthly (6m)</th>
                <th>Avg 3-Month</th>
                <th>New Min</th>
                <th>New Max</th>
                <th>P.Officer</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
        <?php $rowNum = $offset + 1; foreach ($rows as $r): ?>
        <tr>
            <td style="color:#999;"><?php echo $rowNum++; ?></td>
            <td><span class="outlet-code"><?php echo htmlspecialchars($r['outlet_code']); ?></span></td>
            <td style="font-family:monospace;"><?php echo htmlspecialchars($r['item_code']); ?></td>
            <td><?php echo $r['pathway'] === 'nonmoving' ? 'Non-Moving' : 'Slow-Moving'; ?></td>
            <td style="text-align:center;"><?php echo $r['avg_monthly'] !== null ? number_format((float)$r['avg_monthly'], 2) : '—'; ?></td>
            <td style="text-align:center;"><?php echo $r['avg_3month']  !== null ? number_format((float)$r['avg_3month'],  2) : '—'; ?></td>
            <?php /* Current Min / Current Max / Reorder Formula columns removed — they only come from the
                     Item Master import (minmax_item_master), which isn't used, so they were always blank. */ ?>
            <td style="text-align:center; font-weight:bold; color:#1565c0;"><?php echo $r['new_min'] !== null ? number_format((float)$r['new_min'], 2) : '—'; ?></td>
            <td style="text-align:center; font-weight:bold; color:#1565c0;"><?php echo $r['new_max'] !== null ? number_format((float)$r['new_max'], 2) : '—'; ?></td>
            <td style="text-align:left;"><?php echo htmlspecialchars($r['officer_name'] !== '' ? $r['officer_name'] : '—'); ?></td>
            <td>
                <?php
                $campaignLabel = mmrCampaignRemarkLabel($activeCampaignRemarks, (int)$r['outlet_id'], $r['item_code']);
                $statusInfo = mmrStatusInfo((int)$r['bypass'], $r['bypass_reason'], $campaignLabel);
                ?>
                <span class="<?php echo $statusInfo['class']; ?>"><?php echo htmlspecialchars($statusInfo['text']); ?></span>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1):
        $prevP  = $currentParams; $prevP['page']  = $page - 1;
        $nextP  = $currentParams; $nextP['page']  = $page + 1;
        $lastP  = $currentParams; $lastP['page']  = $totalPages;
        $firstP = $currentParams; $firstP['page'] = 1;
    ?>
    <div class="pagination">
        <?php if ($page > 1): ?>
        <a href="<?php echo mmrUrl($firstP); ?>">&laquo;&laquo; First</a>
        <a href="<?php echo mmrUrl($prevP); ?>">&laquo; Prev</a>
        <?php endif; ?>
        <?php
        $start = max(1, $page - 3);
        $end   = min($totalPages, $page + 3);
        for ($p = $start; $p <= $end; $p++):
            $pP = $currentParams; $pP['page'] = $p;
        ?>
        <?php if ($p === $page): ?>
        <span class="active"><?php echo $p; ?></span>
        <?php else: ?>
        <a href="<?php echo mmrUrl($pP); ?>"><?php echo $p; ?></a>
        <?php endif; ?>
        <?php endfor; ?>
        <?php if ($page < $totalPages): ?>
        <a href="<?php echo mmrUrl($nextP); ?>">Next &raquo;</a>
        <a href="<?php echo mmrUrl($lastP); ?>">Last &raquo;&raquo;</a>
        <?php endif; ?>
        <span style="color:#888; border:none;">Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
    </div>
    <?php endif; ?>

    <?php endif; ?>

</div>

<?php if (isset($_GET['acmm_done']) && (int)$_GET['acmm_done'] > 0): ?>
<script>
(function() {
    var n = <?php echo (int)$_GET['acmm_done']; ?>;
    // Remove acmm_done from URL so refresh doesn't re-trigger downloads
    history.replaceState(null, '', 'transferpicklist_minmax.php');
    for (var i = 1; i <= n; i++) {
        (function(idx) {
            setTimeout(function() {
                var a = document.createElement('a');
                a.href = '?acmm_dl=ItemsdlIm_' + idx + '.xls';
                a.download = 'ItemsdlIm_' + idx + '.xls';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
            }, (idx - 1) * 1500);
        })(i);
    }
})();
</script>
<?php endif; ?>

<?php
mmT('Build page HTML');
if (isset($_GET['debug'])):
    $_mmTotal = microtime(true) - $_mmT0;
?>
<div class="alpro-box" style="margin-top:12px; font-size:12px;">
    <b>Timing debug</b> — total <b><?php echo number_format($_mmTotal, 2); ?>s</b> (server side)
    <table class="myTable alpro-table" width="100%" cellpadding="4" cellspacing="1" bgcolor="#EFEFEF" style="margin-top:6px;">
        <tr><th style="text-align:left;">Step</th><th class="alpro-center" width="110">Seconds</th><th class="alpro-center" width="90">% of total</th></tr>
        <?php foreach ($_mmTimes as $_tt): ?>
        <tr<?php echo $_tt[1] >= 1 ? ' style="background:#fff3e0;"' : ''; ?>>
            <td><?php echo htmlspecialchars($_tt[0]); ?></td>
            <td class="alpro-center"><b><?php echo number_format($_tt[1], 3); ?></b></td>
            <td class="alpro-center"><?php echo $_mmTotal > 0 ? round($_tt[1] / $_mmTotal * 100) : 0; ?>%</td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>
<?php
$connect = 0;
include('../common/index_adv.php');
?>
</body>
</html>