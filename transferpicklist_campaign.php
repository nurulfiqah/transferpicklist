<?php
// Campaign Exclusion — the MinMax Campaign list (minmax_campaign), managed from Transfer Pick List.
// ONE shared list: MinMax uses it for its min/max calculation, and Generate Pick List skips every
// ACTIVE campaign (outlet keeps that item's stock — it is never picked to SEND it; it can still
// receive it). Adds / edits / deletes here are written the same way minmax_campaign_list.php
// writes them (same overlap check, same minmax_campaign_log entry), so both modules stay in step.
// Super Admin (staff.transferpicklist = 1), Admin 2 (= 2) and Procurement (department 18) — add / edit / delete.
// Adding is by Excel / CSV upload only (template: ?template=1) — no one-by-one form.
// ── Timing debug: add ?debug=1 to the URL (admins only) to see how long each step takes ──
$_tplT0 = microtime(true); $_tplTimes = array(); $_tplLast = $_tplT0;
function tplT($label) { global $_tplTimes, $_tplLast; $now = microtime(true); $_tplTimes[] = array($label, $now - $_tplLast); $_tplLast = $now; }
require_once('../lock_adv.php');
$connect = 1;
date_default_timezone_set('Asia/Kuala_Lumpur');
include('../common/index_adv.php');
require_once(__DIR__ . '/transferpicklist_pager.php');
if (!isset($conn) || !($conn instanceof mysqli)) { die("Database connection not available."); }
mysqli_report(MYSQLI_REPORT_OFF);
if ((int)$transferpicklist_autho !== 1 && (int)$transferpicklist_autho !== 2 && (int)$department !== 18) { redirect('/odb/permission.php'); }

$_chk = $conn->query("SHOW TABLES LIKE 'minmax_campaign'");
if (!$_chk || $_chk->num_rows === 0) { die('The MinMax campaign table (minmax_campaign) was not found in this database.'); }

$currentUser  = isset($_SESSION['myusername']) ? $_SESSION['myusername'] : 'unknown';
$now          = date('Y-m-d H:i:s');
$remarkLabels = array(1 => 'Display Commitment', 2 => 'Promotion', 3 => 'Project', 4 => 'User Request');

if (empty($_SESSION['tpl_camp_token'])) { $_SESSION['tpl_camp_token'] = bin2hex(random_bytes(16)); }
$_token = $_SESSION['tpl_camp_token'];
// Nothing below writes to $_SESSION — release the session lock so this page never makes the
// user's other pages wait.
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
tplT('Login check + database connect (outer app)');

// Same rule as MinMax: no two records for the same outlet + item with overlapping dates
function tplCampOverlap($conn, $outletCode, $itemCode, $startDate, $endDate, $excludeId = 0) {
    $res = $conn->query("SELECT id FROM minmax_campaign
        WHERE outlet_code = '" . $conn->real_escape_string($outletCode) . "'
          AND item_code   = '" . $conn->real_escape_string($itemCode) . "'
          AND start_date <= '" . $conn->real_escape_string($endDate) . "'
          AND end_date   >= '" . $conn->real_escape_string($startDate) . "'"
        . ($excludeId ? " AND id != " . (int)$excludeId : '') . " LIMIT 1");
    return $res && $res->num_rows > 0;
}
function tplCampLog($conn, $id, $action, $snapshot, $user, $now) {
    $conn->query("INSERT INTO minmax_campaign_log (campaign_id, action, snapshot, changed_by, changed_at) VALUES ("
        . (int)$id . ", '" . $conn->real_escape_string($action) . "', '" . $conn->real_escape_string(json_encode($snapshot)) . "', '"
        . $conn->real_escape_string($user) . "', '$now')");
}
function tplCampDate($s) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false; }

$msg = ''; $msg_type = '';
$formError = '';
$keepQs = http_build_query(array_filter(array(
    'outlet' => isset($_GET['outlet']) ? $_GET['outlet'] : '', 'item_code' => isset($_GET['item_code']) ? $_GET['item_code'] : '',
    'status' => isset($_GET['status']) ? $_GET['status'] : '', 'remark' => isset($_GET['remark']) ? $_GET['remark'] : '',
    'page'   => isset($_GET['page']) ? $_GET['page'] : '',     'per_page' => isset($_GET['per_page']) ? $_GET['per_page'] : '',
), 'strlen'));
$selfUrl = 'transferpicklist_campaign.php' . ($keepQs !== '' ? '?' . $keepQs : '');

// ============================================================
// ADD / EDIT / DELETE
// ============================================================
$action = isset($_POST['action']) ? $_POST['action'] : '';
if ($action !== '' && !hash_equals($_token, isset($_POST['token']) ? (string)$_POST['token'] : '')) {
    $msg = 'Your session expired. Please try again.'; $msg_type = 'error'; $action = '';
}

// ============================================================
// ADD — only by Excel / CSV upload (the manual one-by-one form was removed on purpose).
// Each row is checked with the same rules the old form used; good rows are saved, bad rows
// are listed back with the reason so the user can fix the file and upload again.
// ============================================================

// Reads the first sheet of an .xlsx into rows of strings. Uses each cell's column letter
// (A, B, C...) so a blank cell does not shift the next values into the wrong column.
function tplCampReadXlsx($filePath) {
    if (!class_exists('ZipArchive')) { return null; }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) { return null; }
    $shared = array();
    $ssXml  = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml && ($ss = simplexml_load_string($ssXml))) {
        foreach ($ss->si as $si) {
            $t = '';
            if (isset($si->t)) { $t = (string)$si->t; }
            elseif (isset($si->r)) { foreach ($si->r as $r) { $t .= (string)$r->t; } }
            $shared[] = $t;
        }
    }
    $shXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if (!$shXml || !($sh = simplexml_load_string($shXml)) || !isset($sh->sheetData)) { return null; }
    $rows = array();
    foreach ($sh->sheetData->row as $row) {
        $data = array();
        foreach ($row->c as $c) {
            $col = 0;
            if (preg_match('/^([A-Z]+)/', (string)$c['r'], $m)) {
                foreach (str_split($m[1]) as $ch) { $col = $col * 26 + (ord($ch) - 64); }
                $col--;
            } else {
                $col = count($data);
            }
            $type = (string)$c['t'];
            if ($type === 's')             { $v = isset($shared[(int)$c->v]) ? $shared[(int)$c->v] : ''; }
            elseif ($type === 'inlineStr') { $v = (string)$c->is->t; }
            else                           { $v = (string)$c->v; }
            $data[$col] = trim($v);
        }
        if (!empty($data)) {
            $full = array_fill(0, max(array_keys($data)) + 1, '');
            foreach ($data as $k => $v) { $full[$k] = $v; }
            $rows[] = $full;
        }
    }
    return $rows;
}

// Turns what people type into Excel into YYYY-MM-DD: 2026-12-18, 18/12/2026, 18-12-2026,
// 18.12.2026, or an Excel date number (what .xlsx stores when the cell is formatted as a date).
// Returns '' if it cannot be read.
function tplCampParseDate($s) {
    $s = trim((string)$s);
    if ($s === '') { return ''; }
    if (preg_match('/^\d+(\.\d+)?$/', $s) && (float)$s > 20000 && (float)$s < 80000) {
        return gmdate('Y-m-d', (int)round(((float)$s - 25569) * 86400));
    }
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $m))   { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/', $s, $m)) { $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3]; }
    else { return ''; }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
}

// Remark column accepts "1", "1 - Display Commitment" or "Display Commitment"
function tplCampParseRemark($s, $remarkLabels) {
    $s = trim((string)$s);
    if (preg_match('/^(\d+)/', $s, $m)) { return isset($remarkLabels[(int)$m[1]]) ? (int)$m[1] : 0; }
    foreach ($remarkLabels as $k => $l) { if (strcasecmp($s, $l) === 0) { return $k; } }
    return 0;
}

// Template download — a real .xlsx (sheet 1 = the rows to fill, sheet 2 = how to fill them).
//  - Outlet / Item Code columns are Text, so Excel keeps codes exactly as typed.
//  - Start / End Date columns are real dates shown in the computer's own short-date format
//    (Excel's built-in format 14 follows Windows' regional setting), and Excel only accepts
//    a real date inside the allowed years — so a wrong format or a typo year is refused at typing.
//  - Remark is a dropdown: "1 - Display Commitment", "2 - Promotion", ...
if (isset($_GET['template'])) {
    if (!class_exists('ZipArchive')) { die('The PHP zip extension is not enabled on this server, so the template cannot be built.'); }
    while (ob_get_level() > 0) { ob_end_clean(); }
    $xe     = function ($v) { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
    $serial = function ($ymd) { return (int)round(strtotime($ymd . ' 00:00:00 UTC') / 86400) + 25569; }; // Excel date number
    // Cell values: string = text cell, array('d' => 'YYYY-MM-DD') = date cell, null = empty
    $sheetRows = function ($rows) use ($xe, $serial) {
        $x = '';
        foreach ($rows as $ri => $row) {
            $x .= '<row r="' . ($ri + 1) . '">';
            foreach ($row as $ci => $v) {
                $ref = chr(65 + $ci) . ($ri + 1);
                if ($v === null) { continue; }
                if (is_array($v)) { $x .= '<c r="' . $ref . '" s="3"><v>' . $serial($v['d']) . '</v></c>'; continue; }
                $x .= '<c r="' . $ref . '" t="inlineStr"' . ($ri === 0 ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $xe($v) . '</t></is></c>';
            }
            $x .= '</row>';
        }
        return $x;
    };
    // $cols = array(array(width, style), ...)
    $sheet = function ($rowsXml, $cols, $extra = '') {
        $c = '';
        foreach ($cols as $i => $w) { $c .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w[0] . '" customWidth="1" style="' . $w[1] . '"/>'; }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . $c . '</cols><sheetData>' . $rowsXml . '</sheetData>' . $extra . '</worksheet>';
    };

    $remarkOptions = array();
    foreach ($remarkLabels as $k => $l) { $remarkOptions[] = $k . ' - ' . $l; }
    $yFrom = (int)date('Y') - 1; $yTo = (int)date('Y') + 5; // same year window the upload checks
    $lastRow = 5001;
    $validations = '<dataValidations count="2">'
        . '<dataValidation type="date" operator="between" allowBlank="1" showInputMessage="1" showErrorMessage="1"'
        . ' errorTitle="Invalid date" error="' . $xe("Please enter a real date between 1/1/$yFrom and 31/12/$yTo (use your computer's date format, e.g. 18/12/2026).") . '"'
        . ' promptTitle="Date" prompt="' . $xe("Type a date, e.g. 18/12/2026. End Date: leave empty for no expiry.") . '" sqref="C2:D' . $lastRow . '">'
        . '<formula1>' . $serial("$yFrom-01-01") . '</formula1><formula2>' . $serial("$yTo-12-31") . '</formula2></dataValidation>'
        . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1"'
        . ' errorTitle="Invalid remark" error="Please choose a Remark from the list." promptTitle="Remark" prompt="Choose from the list." sqref="E2:E' . $lastRow . '">'
        . '<formula1>' . $xe('"' . implode(',', $remarkOptions) . '"') . '</formula1></dataValidation>'
        . '</dataValidations>';

    // No example rows (people forget to delete them) — the examples live in the header text instead.
    // The upload skips row 1 because its first cell starts with "Outlet".
    $main = array(
        array('Outlet Code (e.g. QKC3M1 or ALL)', 'Item Code (e.g. 100005719)', 'Start Date (e.g. 18/12/2026)', 'End Date (empty = no expiry)', 'Remark (choose from list)'),
    );
    $guide = array(
        array('Column', 'How to fill'),
        array('Outlet Code', 'Outlet code, e.g. QKC3M1. Type ALL for every outlet.'),
        array('Item Code', 'One item code per row, e.g. 100005719. ALL is not allowed for Item Code.'),
        array('Start Date', "A date in your computer's format, e.g. 18/12/2026. Year must be $yFrom to $yTo."),
        array('End Date', 'Same as Start Date. Leave EMPTY for no expiry.'),
        array('Remark', 'Choose from the dropdown list.'),
        array('', ''),
        array('Remark', 'Meaning'),
    );
    foreach ($remarkOptions as $o) { $guide[] = array('', $o); }
    $guide[] = array('', '');
    $guide[] = array('Note', 'Fill from row 2 of the Campaign sheet. Do not delete the header row.');
    $guide[] = array('', 'Rows that clash with an existing campaign (same outlet + item, overlapping dates) are skipped.');
    $guide[] = array('', 'When copy-pasting, use Paste Values (Ctrl+Alt+V > Values) so the date format and dropdown are kept.');

    $tmp = tempnam(sys_get_temp_dir(), 'tplcamp');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Campaign" sheetId="1" r:id="rId1"/><sheet name="Guide" sheetId="2" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    // style 1 = bold header with grey fill, 2 = Text (@), 3 = date in the computer's short-date format (built-in 14)
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEFEFEF"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="4"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/><xf numFmtId="49" applyNumberFormat="1"/><xf numFmtId="14" applyNumberFormat="1"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet($sheetRows($main), array(array(32, 2), array(33, 2), array(27, 3), array(28, 3), array(26, 0)), $validations));
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet($sheetRows($guide), array(array(14, 2), array(95, 2))));
    $zip->close();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Campaign_Upload_Template.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

$importResult = null; // array('added' => n, 'errors' => array(...)) after an upload
if ($action === 'import') {
    $file = isset($_FILES['import_file']) ? $_FILES['import_file'] : null;
    $ext  = $file ? strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) : '';
    $rows = null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $formError = 'Please choose a file to upload.';
    } elseif ($ext === 'xlsx') {
        $rows = tplCampReadXlsx($file['tmp_name']);
        if ($rows === null) { $formError = 'Could not read the Excel file. Please use the template and save it as .xlsx.'; }
    } elseif ($ext === 'csv') {
        $rows = array();
        $h = fopen($file['tmp_name'], 'r');
        if (fread($h, 3) !== "\xEF\xBB\xBF") { rewind($h); }
        while (($r = fgetcsv($h)) !== false) { $rows[] = array_map('trim', $r); }
        fclose($h);
    } else {
        $formError = 'Only .xlsx or .csv files can be uploaded.';
    }

    if ($rows !== null && $formError === '') {
        // Skip the header row if the first cell looks like a heading
        if (!empty($rows) && stripos((string)$rows[0][0], 'outlet') !== false) { array_shift($rows); $firstRowNo = 2; } else { $firstRowNo = 1; }
        if (count($rows) > 5000) {
            $formError = 'The file has ' . count($rows) . ' rows. Please upload at most 5,000 rows at a time.';
        } else {
            // Active outlets, looked up once (not once per row)
            $outletIds = array();
            $oRes = $conn->query("SELECT id, code FROM outlet WHERE recycle = 0");
            while ($oRes && $o = $oRes->fetch_assoc()) { $outletIds[strtoupper($o['code'])] = (int)$o['id']; }

            $added = 0; $errors = array();
            $yearMin = (int)date('Y') - 1; $yearMax = (int)date('Y') + 5; // same window as the template's date check
            foreach ($rows as $i => $r) {
                $rowNo = $i + $firstRowNo;
                $r = array_pad($r, 5, '');
                if (implode('', $r) === '') { continue; } // blank line
                $outletCode = strtoupper(trim($r[0]));
                $itemCode   = trim($r[1]);
                $startDate  = tplCampParseDate($r[2]);
                $endRaw     = trim($r[3]);
                $endDate    = ($endRaw === '' || strcasecmp($endRaw, 'no expiry') === 0) ? '9999-12-31' : tplCampParseDate($endRaw);
                $remark     = tplCampParseRemark($r[4], $remarkLabels);
                $outletId   = $outletCode === 'ALL' ? 0 : (isset($outletIds[$outletCode]) ? $outletIds[$outletCode] : -1);

                $err = '';
                if ($outletCode === '' || $itemCode === '' || trim($r[2]) === '') { $err = 'Outlet Code, Item Code and Start Date are required.'; }
                elseif ($startDate === '')                            { $err = "Start Date '" . $r[2] . "' is not a valid date."; }
                elseif ($endDate === '')                              { $err = "End Date '" . $endRaw . "' is not a valid date."; }
                elseif ((int)substr($startDate, 0, 4) < $yearMin || (int)substr($startDate, 0, 4) > $yearMax
                    || ($endDate !== '9999-12-31' && ((int)substr($endDate, 0, 4) < $yearMin || (int)substr($endDate, 0, 4) > $yearMax))) {
                    $err = "Date year must be $yearMin to $yearMax (Start $startDate, End " . ($endDate === '9999-12-31' ? 'no expiry' : $endDate) . ').';
                }
                elseif ($endDate < $startDate)                        { $err = 'End Date is before Start Date.'; }
                elseif (!$remark)                                     { $err = "Remark '" . $r[4] . "' is not valid. Choose from the Remark dropdown in the template."; }
                elseif ($outletId === -1)                             { $err = "Unknown or inactive Outlet Code '$outletCode'."; }
                elseif (strtoupper($itemCode) === 'ALL')              { $err = 'Item Code cannot be ALL. Put one item code per row.'; }
                elseif (tplCampOverlap($conn, $outletCode, $itemCode, $startDate, $endDate)) {
                    $err = "A campaign for $outletCode + $itemCode already covers these dates.";
                }
                if ($err !== '') { $errors[] = array($rowNo, $outletCode, $itemCode, $err); continue; }

                $ok = $conn->query("INSERT INTO minmax_campaign (outlet_code, outlet_id, item_code, start_date, end_date, remark, created_by, created_at) VALUES ('"
                    . $conn->real_escape_string($outletCode) . "', $outletId, '" . $conn->real_escape_string($itemCode) . "', '"
                    . $conn->real_escape_string($startDate) . "', '" . $conn->real_escape_string($endDate) . "', $remark, '"
                    . $conn->real_escape_string($currentUser) . "', '$now')");
                if (!$ok) { $errors[] = array($rowNo, $outletCode, $itemCode, 'Save failed: ' . $conn->error); continue; }
                tplCampLog($conn, $conn->insert_id, 'add', array('outlet_code' => $outletCode, 'item_code' => $itemCode,
                    'start_date' => $startDate, 'end_date' => $endDate, 'remark' => $remark, 'source' => 'transferpicklist_upload'), $currentUser, $now);
                $added++;
            }
            $importResult = array('added' => $added, 'errors' => $errors);
            if ($added === 0 && empty($errors)) { $formError = 'The file has no rows to add.'; $importResult = null; }
        }
    }
}

if ($action === 'edit') {
    $id        = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
    $startDate = trim(isset($_POST['start_date']) ? $_POST['start_date'] : '');
    $endDate   = !empty($_POST['no_expiry']) ? '9999-12-31' : trim(isset($_POST['end_date']) ? $_POST['end_date'] : '');
    $remark    = isset($_POST['remark']) ? (int)$_POST['remark'] : 0;
    $rowRes    = $conn->query("SELECT * FROM minmax_campaign WHERE id = $id");
    $old       = $rowRes ? $rowRes->fetch_assoc() : null;
    if (!$old)                                                    { $msg = 'Campaign not found.'; $msg_type = 'error'; }
    elseif (!tplCampDate($startDate) || !tplCampDate($endDate))   { $msg = 'Dates must be in YYYY-MM-DD format.'; $msg_type = 'error'; }
    elseif ($endDate < $startDate)                                { $msg = 'End Date cannot be before Start Date.'; $msg_type = 'error'; }
    elseif (!isset($remarkLabels[$remark]))                       { $msg = 'Please select a valid Remark.'; $msg_type = 'error'; }
    elseif (tplCampOverlap($conn, $old['outlet_code'], $old['item_code'], $startDate, $endDate, $id)) {
        $msg = 'Another campaign for this outlet + item already covers those dates.'; $msg_type = 'error';
    } else {
        $conn->query("UPDATE minmax_campaign SET start_date = '" . $conn->real_escape_string($startDate) . "', end_date = '"
            . $conn->real_escape_string($endDate) . "', remark = $remark, updated_by = '" . $conn->real_escape_string($currentUser)
            . "', updated_at = '$now' WHERE id = $id");
        tplCampLog($conn, $id, 'edit', array('start_date' => $startDate, 'end_date' => $endDate, 'remark' => $remark, 'source' => 'transferpicklist'), $currentUser, $now);
        header('Location: ' . $selfUrl . ($keepQs !== '' ? '&' : '?') . 'done=edited'); exit;
    }
}

if ($action === 'delete' || $action === 'bulk_delete') {
    $ids = $action === 'delete' ? array((int)(isset($_POST['id']) ? $_POST['id'] : 0)) : array_map('intval', (array)(isset($_POST['ids']) ? $_POST['ids'] : array()));
    $n = 0;
    foreach (array_unique(array_filter($ids)) as $id) {
        $rowRes = $conn->query("SELECT * FROM minmax_campaign WHERE id = $id");
        if ($rowRes && $row = $rowRes->fetch_assoc()) {
            tplCampLog($conn, $id, 'delete', $row + array('source' => 'transferpicklist'), $currentUser, $now);
            $conn->query("DELETE FROM minmax_campaign WHERE id = $id");
            $n++;
        }
    }
    header('Location: ' . $selfUrl . ($keepQs !== '' ? '&' : '?') . 'done=deleted&n=' . $n); exit;
}

if (isset($_GET['done'])) {
    $msg_type = 'success';
    if ($_GET['done'] === 'added')   { $msg = 'Campaign added. It applies to the next pick list generated (and to MinMax).'; }
    if ($_GET['done'] === 'edited')  { $msg = 'Campaign updated.'; }
    if ($_GET['done'] === 'deleted') { $msg = (int)(isset($_GET['n']) ? $_GET['n'] : 0) . ' campaign(s) deleted.'; }
}

// ============================================================
// LIST
// ============================================================
$filterOutlet = isset($_GET['outlet'])    ? strtoupper(trim($_GET['outlet'])) : '';
$filterItem   = isset($_GET['item_code']) ? trim($_GET['item_code'])         : '';
$filterStatus = isset($_GET['status'])    ? trim($_GET['status'])            : '';
$filterRemark = isset($_GET['remark'])    ? (int)$_GET['remark']             : 0;
$editId       = isset($_GET['edit'])      ? (int)$_GET['edit']               : 0;

$where = '1=1';
if ($filterOutlet !== '')         { $where .= " AND outlet_code = '" . $conn->real_escape_string($filterOutlet) . "'"; }
if ($filterItem   !== '')         { $where .= " AND item_code LIKE '%" . $conn->real_escape_string($filterItem) . "%'"; }
if ($filterStatus === 'active')   { $where .= " AND CURDATE() BETWEEN start_date AND end_date"; }
if ($filterStatus === 'upcoming') { $where .= " AND start_date > CURDATE()"; }
if ($filterStatus === 'expired')  { $where .= " AND end_date < CURDATE()"; }
if ($filterRemark > 0)            { $where .= " AND remark = $filterRemark"; }

$stats = array('active' => 0, 'upcoming' => 0, 'expired' => 0);
$sRes  = $conn->query("SELECT SUM(CURDATE() BETWEEN start_date AND end_date) a, SUM(start_date > CURDATE()) u, SUM(end_date < CURDATE()) e FROM minmax_campaign");
if ($sRes && $s = $sRes->fetch_assoc()) { $stats = array('active' => (int)$s['a'], 'upcoming' => (int)$s['u'], 'expired' => (int)$s['e']); }
tplT('Stats (active / upcoming / expired)');

$perPage    = tplPerPage(50);
$page       = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$cRes       = $conn->query("SELECT COUNT(*) c FROM minmax_campaign WHERE $where");
$totalItems = $cRes ? (int)$cRes->fetch_assoc()['c'] : 0;
$totalPages = max(1, (int)ceil($totalItems / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

// Adds to each row: 'by' (who created it), 'src' (Pick List exclusion it came from, or ''),
// 'desc' (item description). Used by the table AND the Excel export so both always match.
function tplCampEnrich($conn, &$rows) {
    // Staff names for real users — looked up with string literals instead of JOINing staff:
    // staff.username is latin1 and created_by is utf8mb4, so a JOIN can't use the username
    // index and scans the whole staff table once per row.
    $staffNames = array(); $users = array();
    // Rows copied in from a Pick List exclusion carry only a source tag as created_by — the real
    // person is on the exclusion itself (transferpicklist_excluded / _excluded_items.created_by,
    // a staff name; only recorded since 2026-10-29, so older exclusions have none).
    $srcLabels = array(
        'sync_transferpicklist_excluded_items'    => 'Pick List – Excluded Item (Global)',
        'migrate_transferpicklist_excluded_items' => 'Pick List – Excluded Item (Global)',
        'sync_transferpicklist_excluded'          => 'Pick List – Excluded Item (Per Outlet)',
        'migrate_transferpicklist_excluded'       => 'Pick List – Excluded Item (Per Outlet)',
    );
    $exclByPair = array(); $exclByItem = array(); $pairs = array(); $globals = array(); $codes = array();
    foreach ($rows as $r) {
        $cb = (string)$r['created_by'];
        if (isset($srcLabels[$cb])) {
            if (strpos($cb, '_excluded_items') !== false) { $globals[$r['item_code']] = "'" . $conn->real_escape_string($r['item_code']) . "'"; }
            else { $pairs[$r['outlet_code'] . '|' . $r['item_code']] = "('" . $conn->real_escape_string($r['outlet_code']) . "','" . $conn->real_escape_string($r['item_code']) . "')"; }
        } elseif ($cb !== '') {
            $users[$cb] = "'" . $conn->real_escape_string($cb) . "'";
        }
        // Descriptions as string literals too, so simple's (latin1) item_code index is used
        if ($r['item_code'] !== 'ALL') { $codes[$r['item_code']] = "'" . $conn->real_escape_string($r['item_code']) . "'"; }
    }
    foreach (array_chunk($users, 1000) as $ch) {
        $q = $conn->query("SELECT username, nama_staff FROM staff WHERE username IN (" . implode(',', $ch) . ") AND recycle != 1");
        while ($q && $x = $q->fetch_assoc()) { $staffNames[$x['username']] = $x['nama_staff']; }
    }
    foreach (array_chunk($pairs, 1000) as $ch) {
        $q = $conn->query("SELECT outlet_code, item_code, created_by FROM transferpicklist_excluded WHERE (outlet_code, item_code) IN (" . implode(',', $ch) . ") AND created_by IS NOT NULL AND created_by != ''");
        while ($q && $x = $q->fetch_assoc()) { $exclByPair[strtoupper($x['outlet_code']) . '|' . $x['item_code']] = $x['created_by']; }
    }
    foreach (array_chunk($globals, 1000) as $ch) {
        $q = $conn->query("SELECT item_code, created_by FROM transferpicklist_excluded_items WHERE item_code IN (" . implode(',', $ch) . ") AND created_by IS NOT NULL AND created_by != ''");
        while ($q && $x = $q->fetch_assoc()) { $exclByItem[$x['item_code']] = $x['created_by']; }
    }
    $descMap = array();
    foreach (array_chunk($codes, 1000) as $ch) {
        $q = $conn->query("SELECT item_code, name FROM simple WHERE item_code IN (" . implode(',', $ch) . ")");
        while ($q && $x = $q->fetch_assoc()) { $descMap[$x['item_code']] = $x['name']; }
    }
    foreach ($rows as &$r) {
        $cb       = (string)$r['created_by'];
        $r['src'] = isset($srcLabels[$cb]) ? $srcLabels[$cb] : '';
        if ($r['src'] !== '') {
            $who = strpos($cb, '_excluded_items') !== false
                ? (isset($exclByItem[$r['item_code']]) ? $exclByItem[$r['item_code']] : '')
                : (isset($exclByPair[strtoupper($r['outlet_code']) . '|' . $r['item_code']]) ? $exclByPair[strtoupper($r['outlet_code']) . '|' . $r['item_code']] : '');
            $r['by'] = $who !== '' ? $who : 'Not recorded';
        } else {
            $r['by'] = isset($staffNames[$cb]) ? $staffNames[$cb] : $cb;
        }
        $r['desc'] = $r['item_code'] === 'ALL' ? 'All items' : (isset($descMap[$r['item_code']]) ? $descMap[$r['item_code']] : '');
    }
    unset($r);
}

// ============================================================
// EXPORT EXCEL — every campaign matching the current filters (all pages)
// ============================================================
if (isset($_GET['export'])) {
    set_time_limit(0);
    $all = array();
    $res = $conn->query("SELECT * FROM minmax_campaign WHERE $where ORDER BY start_date DESC, outlet_code, item_code");
    while ($res && $r = $res->fetch_assoc()) { $all[] = $r; }
    tplCampEnrich($conn, $all);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="Campaign_' . date('Ymd_His') . '.xls"');
    $x = function ($v) { return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
    $cell = function ($v) use ($x) { return '<Cell><Data ss:Type="String">' . $x($v) . '</Data></Cell>'; };
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<?mso-application progid=\"Excel.Sheet\"?>\n";
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'
       . '<Styles><Style ss:ID="h"><Font ss:Bold="1"/><Interior ss:Color="#EFEFEF" ss:Pattern="Solid"/></Style></Styles>'
       . '<Worksheet ss:Name="Campaign"><Table>' . "\n<Row>";
    foreach (array('No.', 'Outlet', 'Item Code', 'Description', 'Start Date', 'End Date', 'Remark', 'Status', 'Created By', 'Source', 'Created At', 'Updated By', 'Updated At') as $h) {
        echo '<Cell ss:StyleID="h"><Data ss:Type="String">' . $x($h) . '</Data></Cell>';
    }
    echo "</Row>\n";
    $today = date('Y-m-d');
    foreach ($all as $i => $r) {
        $status = $today < $r['start_date'] ? 'Upcoming' : ($today > $r['end_date'] ? 'Expired' : 'Active');
        echo '<Row><Cell><Data ss:Type="Number">' . ($i + 1) . '</Data></Cell>'
           . $cell($r['outlet_code']) . $cell($r['item_code']) . $cell($r['desc'])
           . $cell($r['start_date']) . $cell($r['end_date'] === '9999-12-31' ? 'No expiry' : $r['end_date'])
           . $cell((int)$r['remark'] . ' - ' . (isset($remarkLabels[(int)$r['remark']]) ? $remarkLabels[(int)$r['remark']] : '?'))
           . $cell($status) . $cell($r['by']) . $cell($r['src'] !== '' ? $r['src'] : 'Manual')
           . $cell($r['created_at']) . $cell((string)$r['updated_by']) . $cell((string)$r['updated_at'])
           . "</Row>\n";
    }
    echo '</Table></Worksheet></Workbook>';
    exit;
}

$rows = array();
$res  = $conn->query("SELECT * FROM minmax_campaign WHERE $where ORDER BY start_date DESC, outlet_code, item_code LIMIT $perPage OFFSET $offset");
while ($res && $r = $res->fetch_assoc()) { $rows[] = $r; }

tplCampEnrich($conn, $rows);
tplT('Created By names + item descriptions');

// Outlet filter dropdown (outlets that have campaigns) + Add form outlet list
$campOutlets = array();
$res = $conn->query("SELECT DISTINCT outlet_code FROM minmax_campaign ORDER BY outlet_code");
while ($res && $r = $res->fetch_assoc()) { $campOutlets[] = $r['outlet_code']; }
$today = date('Y-m-d');
function tplCampStatus($r, $today) {
    if ($today < $r['start_date']) { return array('Upcoming', 'tpl-cp-up'); }
    if ($today > $r['end_date'])   { return array('Expired', 'tpl-cp-exp'); }
    return array('Active', 'tpl-cp-act');
}
$showAdd = isset($_GET['add']) || $formError !== '' || $importResult !== null;
tplT('Outlet dropdowns');
?>
<!DOCTYPE html>
<html>
<head>
<title>Campaign Exclusion</title>
<link rel="stylesheet" href="../common/css/layout.css">
<link rel="stylesheet" href="../common/css/page.css">
<link rel="stylesheet" href="../common/css/alpro-core.css">
<link rel="stylesheet" href="../common/css/alpro-components.css">
<link rel="stylesheet" href="../common/css/alpro-utils.css">
<style>
.tpl-cp-title{display:flex;align-items:center;gap:8px;font-size:16px;font-weight:bold;color:#222;padding-bottom:10px;border-bottom:1px solid #e5e7eb;margin-bottom:10px;}
.tpl-cp-title small{font-size:12px;font-weight:normal;color:#888;}
.tpl-cp-stats{display:flex;gap:10px;margin-bottom:10px;flex-wrap:wrap;}
.tpl-cp-stat{flex:1 1 140px;border:1px solid #e5e7eb;border-radius:6px;padding:8px 12px;text-decoration:none;color:#222;background:#fff;}
.tpl-cp-stat b{display:block;font-size:22px;}
.tpl-cp-stat span{font-size:12px;color:#888;}
.tpl-cp-stat.on{border-color:#1976d2;box-shadow:0 0 0 1px #1976d2 inset;}
.tpl-cp-act{background:#e8f5e9;color:#2e7d32;}
.tpl-cp-up{background:#e3f2fd;color:#1565c0;}
.tpl-cp-exp{background:#f5f5f5;color:#888;}
.tpl-cp-pill{display:inline-block;border-radius:10px;padding:1px 8px;font-size:11px;font-weight:600;}
.tpl-cp-form{display:flex;align-items:flex-end;gap:8px;flex-wrap:wrap;}
.tpl-cp-form label{display:block;font-size:11px;color:#888;margin-bottom:3px;}
.tpl-cp-form .f{flex:1 1 150px;}
.tpl-cp-form input[type=text],.tpl-cp-form input[type=date],.tpl-cp-form select{width:100%;height:28px;padding:0 6px;border:1px solid #ccc;border-radius:4px;font-size:12px;box-sizing:border-box;}
.tpl-cp-form .btn{flex:0 0 auto;height:28px;padding:0 14px;line-height:28px;}
.tpl-cp-icon{display:inline-flex;align-items:center;justify-content:center;width:26px;height:22px;border-radius:5px;border:none;background:none;cursor:pointer;text-decoration:none;vertical-align:middle;padding:0;}
.tpl-cp-edit{color:#1976d2;} .tpl-cp-edit:hover{background:#e3f2fd;}
.tpl-cp-del{color:#c62828;}  .tpl-cp-del:hover{background:#ffebee;}
.tpl-cp-src{font-size:10px;color:#888;}
.tpl-cp-inline input[type=date],.tpl-cp-inline select{height:24px;font-size:12px;}
.myTable td,.myTable th{text-align:left;}
.tpl-cp-wrap{overflow-x:auto;}
.tpl-cp-table td,.tpl-cp-table th{white-space:nowrap;vertical-align:middle;}
.tpl-cp-table .tpl-cp-src{display:inline;margin-left:6px;}
</style>
</head>
<body>

<div class="header">
    <b class="rtop"><b class="r1"></b><b class="r2"></b><b class="r3"></b><b class="r4"></b></b>
    <h1 class="headerH1"><img src="../common/img/library2.png"> Campaign Exclusion</h1>
    <b class="rbottom"><b class="r4"></b><b class="r3"></b><b class="r2"></b><b class="r1"></b></b>
</div>

<?php include('transferpicklist_sidebar.php'); ?>

<?php if ($msg): ?><div class="alpro-alert alpro-<?php echo $msg_type; ?>"><?php echo $msg; ?></div><?php endif; ?>

<div class="alpro-box">
    <div class="tpl-cp-title">&#127991; MinMax Campaigns <small>— same list as MinMax. Active campaigns are not sent out when a pick list is generated (the outlet can still receive them).</small></div>

    <div class="tpl-cp-stats">
        <?php foreach (array('active' => 'Active', 'upcoming' => 'Upcoming', 'expired' => 'Expired') as $_k => $_l): ?>
        <a class="tpl-cp-stat <?php echo $filterStatus === $_k ? 'on' : ''; ?>" href="transferpicklist_campaign.php?status=<?php echo $_k; ?>">
            <b><?php echo number_format($stats[$_k]); ?></b><span><?php echo $_l; ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <form method="get" action="transferpicklist_campaign.php" class="tpl-cp-form tpl-filter-bar" style="margin-bottom:10px;">
        <div class="f"><label>Outlet</label>
            <select name="outlet">
                <option value="">-- All --</option>
                <?php foreach ($campOutlets as $_o): ?>
                <option value="<?php echo htmlspecialchars($_o); ?>" <?php echo $filterOutlet === $_o ? 'selected' : ''; ?>><?php echo htmlspecialchars($_o); ?></option>
                <?php endforeach; ?>
            </select></div>
        <div class="f"><label>Item Code</label><input type="text" name="item_code" value="<?php echo htmlspecialchars($filterItem); ?>" placeholder="Item code"></div>
        <div class="f"><label>Status</label>
            <select name="status">
                <option value="">-- All --</option>
                <?php foreach (array('active' => 'Active', 'upcoming' => 'Upcoming', 'expired' => 'Expired') as $_k => $_l): ?>
                <option value="<?php echo $_k; ?>" <?php echo $filterStatus === $_k ? 'selected' : ''; ?>><?php echo $_l; ?></option>
                <?php endforeach; ?>
            </select></div>
        <div class="f"><label>Remark</label>
            <select name="remark">
                <option value="">-- All --</option>
                <?php foreach ($remarkLabels as $_k => $_l): ?>
                <option value="<?php echo $_k; ?>" <?php echo $filterRemark === $_k ? 'selected' : ''; ?>><?php echo $_k . ' - ' . $_l; ?></option>
                <?php endforeach; ?>
            </select></div>
        <input type="submit" value="Search" class="alpro-btn alpro-btn-blue btn">
        <a href="transferpicklist_campaign.php" class="alpro-btn alpro-btn-grey btn">Clear</a>
        <a href="<?php echo htmlspecialchars($selfUrl . ($keepQs !== '' ? '&' : '?') . 'export=1'); ?>" class="alpro-btn alpro-btn-grey btn">&#8659; Export Excel</a>
        <a href="<?php echo htmlspecialchars($selfUrl . ($keepQs !== '' ? '&' : '?') . 'add=1'); ?>" class="alpro-btn alpro-btn-green btn">&#8679; Upload Campaign</a>
    </form>

    <?php if ($showAdd): ?>
    <div style="border:1px solid #c8e6c9;background:#f6fbf6;border-radius:6px;padding:10px;margin-bottom:10px;">
        <?php if ($formError): ?><div class="alpro-alert alpro-danger" style="margin-bottom:8px;"><?php echo htmlspecialchars($formError); ?></div><?php endif; ?>
        <?php if ($importResult !== null): ?>
        <div class="alpro-alert <?php echo empty($importResult['errors']) ? 'alpro-success' : ($importResult['added'] ? 'alpro-warn' : 'alpro-danger'); ?>" style="margin-bottom:8px;">
            <b><?php echo (int)$importResult['added']; ?></b> campaign(s) added.
            <?php if ($importResult['errors']): ?><b><?php echo count($importResult['errors']); ?></b> row(s) NOT added — fix them in the file and upload again (rows already added will be skipped as duplicates).<?php endif; ?>
        </div>
        <?php if ($importResult['errors']): ?>
        <div style="max-height:220px;overflow:auto;margin-bottom:8px;">
        <table class="myTable alpro-table" width="100%" cellpadding="4" cellspacing="1" bgcolor="#EFEFEF">
            <tr><th width="60">Row</th><th width="110">Outlet</th><th width="120">Item Code</th><th>Reason</th></tr>
            <?php foreach (array_slice($importResult['errors'], 0, 500) as $_e): ?>
            <tr><td><?php echo (int)$_e[0]; ?></td><td><?php echo htmlspecialchars($_e[1]); ?></td><td class="alpro-mono"><?php echo htmlspecialchars($_e[2]); ?></td><td style="color:#c62828;"><?php echo htmlspecialchars($_e[3]); ?></td></tr>
            <?php endforeach; ?>
            <?php if (count($importResult['errors']) > 500): ?><tr><td colspan="4" class="alpro-muted">+<?php echo count($importResult['errors']) - 500; ?> more…</td></tr><?php endif; ?>
        </table>
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <form method="post" action="<?php echo htmlspecialchars($selfUrl); ?>" enctype="multipart/form-data" class="tpl-cp-form">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars($_token); ?>">
            <input type="hidden" name="action" value="import">
            <div class="f" style="flex:2 1 300px;"><label>Upload Excel (.xlsx) or CSV — columns: Outlet Code, Item Code, Start Date, End Date, Remark</label>
                <input type="file" name="import_file" accept=".xlsx,.csv" required style="font-size:12px;"></div>
            <a href="transferpicklist_campaign.php?template=1" class="alpro-btn alpro-btn-grey btn">&#8659; Download Template</a>
            <input type="submit" value="Upload" class="alpro-btn alpro-btn-green btn">
            <a href="<?php echo htmlspecialchars($selfUrl); ?>" class="alpro-btn alpro-btn-grey btn">Close</a>
        </form>
        <div style="font-size:11px;color:#666;margin-top:6px;">
            Please use the template: dates and Remark are checked by Excel as you type.
            Outlet Code can be <b>ALL</b> (every outlet); Item Code cannot. Year must be <?php echo (int)date('Y') - 1; ?>–<?php echo (int)date('Y') + 5; ?>. Leave End Date empty for no expiry.
        </div>
    </div>
    <?php endif; ?>

    <form method="post" action="<?php echo htmlspecialchars($selfUrl); ?>" id="tplCpBulk"
          onsubmit="var n=document.querySelectorAll('.tpl-cp-chk:checked').length; if(!n){alert('Tick at least one campaign.');return false;} return confirm('Delete '+n+' campaign(s)?\n\nThey are removed from MinMax too.');">
        <input type="hidden" name="token" value="<?php echo htmlspecialchars($_token); ?>">
        <input type="hidden" name="action" value="bulk_delete">
    </form>

    <div class="tpl-cp-wrap">
    <table class="myTable alpro-table tpl-cp-table" width="100%" cellpadding="4" cellspacing="1" bgcolor="#EFEFEF">
        <tr>
            <th width="24"><input type="checkbox" onclick="document.querySelectorAll('.tpl-cp-chk').forEach(function(c){c.checked=this.checked;}, this);"></th>
            <th width="36">No.</th><th>Outlet</th><th>Item Code</th><th>Description</th><th>Start</th><th>End</th><th>Remark</th><th>Status</th><th>Created By</th><th width="70">Action</th>
        </tr>
        <?php if (empty($rows)): ?>
        <tr><td colspan="11" class="alpro-muted">No campaigns found.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $i => $r):
            list($_st, $_cls) = tplCampStatus($r, $today);
            $_perm  = $r['end_date'] === '9999-12-31';
            $_src = $r['src'];
            $_by  = $r['by'];
        ?>
        <tr>
            <td><input type="checkbox" class="tpl-cp-chk" name="ids[]" value="<?php echo (int)$r['id']; ?>" form="tplCpBulk"></td>
            <td><?php echo $offset + $i + 1; ?></td>
            <td><b><?php echo htmlspecialchars($r['outlet_code']); ?></b></td>
            <td class="alpro-mono"><?php echo htmlspecialchars($r['item_code']); ?></td>
            <td><?php echo $r['item_code'] === 'ALL' ? '<span class="alpro-muted">All items</span>' : htmlspecialchars($r['desc']); ?></td>
            <?php if ($editId === (int)$r['id']): ?>
            <td colspan="3" class="tpl-cp-inline">
                <form method="post" action="<?php echo htmlspecialchars($selfUrl); ?>" style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($_token); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                    <input type="date" name="start_date" value="<?php echo htmlspecialchars($r['start_date']); ?>" required>
                    <input type="date" name="end_date" id="tplCpEditEnd" value="<?php echo $_perm ? '' : htmlspecialchars($r['end_date']); ?>" <?php echo $_perm ? 'disabled' : ''; ?>>
                    <label style="font-size:11px;"><input type="checkbox" name="no_expiry" value="1" <?php echo $_perm ? 'checked' : ''; ?> onchange="document.getElementById('tplCpEditEnd').disabled=this.checked;"> No expiry</label>
                    <select name="remark">
                        <?php foreach ($remarkLabels as $_k => $_l): ?>
                        <option value="<?php echo $_k; ?>" <?php echo (int)$r['remark'] === $_k ? 'selected' : ''; ?>><?php echo $_k . ' - ' . $_l; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="alpro-btn alpro-btn-green" style="height:24px;padding:0 10px;font-size:12px;">Save</button>
                    <a href="<?php echo htmlspecialchars($selfUrl); ?>" class="alpro-btn alpro-btn-grey" style="height:24px;line-height:24px;padding:0 10px;font-size:12px;">Cancel</a>
                </form>
            </td>
            <?php else: ?>
            <td><?php echo htmlspecialchars($r['start_date']); ?></td>
            <td><?php echo $_perm ? '<span class="alpro-muted">No expiry</span>' : htmlspecialchars($r['end_date']); ?></td>
            <td><?php echo (int)$r['remark'] . ' - ' . htmlspecialchars(isset($remarkLabels[(int)$r['remark']]) ? $remarkLabels[(int)$r['remark']] : '?'); ?></td>
            <?php endif; ?>
            <td><span class="tpl-cp-pill <?php echo $_cls; ?>"><?php echo $_st; ?></span></td>
            <td><?php echo $_by === 'Not recorded' ? '<span class="alpro-muted">Not recorded</span>' : htmlspecialchars((string)$_by); ?>
                <span class="tpl-cp-src"><?php echo htmlspecialchars(date('d M Y', strtotime($r['created_at']))); ?><?php echo $_src !== '' ? ' &middot; via ' . htmlspecialchars($_src) : ''; ?></span></td>
            <td style="text-align:center;white-space:nowrap;">
                <a class="tpl-cp-icon tpl-cp-edit" title="Edit dates / remark" href="<?php echo htmlspecialchars($selfUrl . ($keepQs !== '' ? '&' : '?') . 'edit=' . (int)$r['id']); ?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></a>
                <form method="post" action="<?php echo htmlspecialchars($selfUrl); ?>" style="display:inline;" onsubmit="return confirm('Delete this campaign?\n\nIt is removed from MinMax too.');">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($_token); ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                    <button type="submit" class="tpl-cp-icon tpl-cp-del" title="Delete"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg></button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php if (!empty($rows)): ?>
    <div style="margin-top:6px;text-align:left;"><button type="submit" form="tplCpBulk" class="alpro-btn alpro-btn-grey" style="height:26px;padding:0 12px;font-size:12px;color:#c62828;">Delete selected</button></div>
    <?php endif; ?>
    <?php if ($totalItems > 0) { tplPager($page, $totalPages, $totalItems, $perPage); } ?>
</div>

<?php
tplT('Build page HTML');
if (isset($_GET['debug'])):
    $_tplTotal = microtime(true) - $_tplT0;
?>
<div class="alpro-box" style="margin-top:12px; font-size:12px;">
    <b>Timing debug</b> — total <b><?php echo number_format($_tplTotal, 2); ?>s</b> (server side)
    <table class="myTable alpro-table" width="100%" cellpadding="4" cellspacing="1" bgcolor="#EFEFEF" style="margin-top:6px;">
        <tr><th style="text-align:left;">Step</th><th class="alpro-center" width="110">Seconds</th><th class="alpro-center" width="90">% of total</th></tr>
        <?php foreach ($_tplTimes as $_tt): ?>
        <tr<?php echo $_tt[1] >= 1 ? ' style="background:#fff3e0;"' : ''; ?>>
            <td><?php echo htmlspecialchars($_tt[0]); ?></td>
            <td class="alpro-center"><b><?php echo number_format($_tt[1], 3); ?></b></td>
            <td class="alpro-center"><?php echo $_tplTotal > 0 ? round($_tt[1] / $_tplTotal * 100) : 0; ?>%</td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>

</body>
</html>
<?php
$connect = 0;
include('../common/index_adv.php');
?>
