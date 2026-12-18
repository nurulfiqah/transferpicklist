<?php
// ============================================================
// MinMax Delist / Discontinue Sync — browser trigger for the Python sync
// hyper/delist_discontinue_sync.py (same script hyper/after_auto_generate.bat runs right
// after auto-generate). Like the other *_sync.php pages: no sync logic of its own — it runs the script
// as a subprocess and streams its output back.
// Used by the "Sync Now" buttons on transferpicklist_sync_status.php.
//   ?only=delist | ?only=discontinue | (none) = both
// Super Admin (transferpicklist = 1) only.
// ============================================================
require_once('../lock_adv.php');
$connect = 1;
date_default_timezone_set('Asia/Kuala_Lumpur');
include('../common/index_adv.php');
if (!isset($conn) || !($conn instanceof mysqli)) {
    die("Database connection not available.");
}
if ((int)$transferpicklist_autho !== 1) { redirect('/odb/permission.php'); }
// The sync takes a few seconds to a minute — don't hold the session lock meanwhile
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }

ini_set('max_execution_time', 3000);
set_time_limit(0);
ignore_user_abort(true);

$_only  = isset($_GET['only']) && in_array($_GET['only'], array('delist', 'discontinue'), true) ? $_GET['only'] : '';
$_title = $_only === 'delist' ? 'Delist' : ($_only === 'discontinue' ? 'Discontinue' : 'Delist + Discontinue');

// Same Python installs as the other *_sync.php pages (local dev / production), else PATH
$_pythonCandidates = array(
    'C:\\Users\\ALPRO\\AppData\\Local\\Programs\\Python\\Python314\\python.exe',
    'C:\\Users\\app-octopus-a\\AppData\\Local\\Programs\\Python\\Python313\\python.exe',
);
$_pythonExe = 'python';
foreach ($_pythonCandidates as $_cand) {
    if (file_exists($_cand)) { $_pythonExe = $_cand; break; }
}
$_scriptPath = __DIR__ . '\\hyper\\delist_discontinue_sync.py';
$_cmd = escapeshellarg($_pythonExe) . ' ' . escapeshellarg($_scriptPath) . ($_only !== '' ? ' --only ' . $_only : '') . ' 2>&1';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>MinMax <?php echo $_title; ?> Sync</title>
<style>
    body { font-family: Consolas, "Courier New", monospace; background:#1b1e23; color:#e6e6e6; padding:20px; }
    h2 { color:#fff; }
    pre { white-space: pre-wrap; word-wrap: break-word; font-size:13px; line-height:1.4; }
    a { color:#64b5f6; }
</style>
</head>
<body>
<h2>MinMax <?php echo $_title; ?> Sync</h2>
<pre id="log">
<?php
while (ob_get_level() > 0) { ob_end_flush(); }
flush();

echo "Running: {$_scriptPath}" . ($_only !== '' ? " --only {$_only}" : '') . "\n";
echo str_repeat('-', 60) . "\n";
flush();

$_descriptors = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
$_process = proc_open($_cmd, $_descriptors, $_pipes, __DIR__ . '\\hyper');

if (is_resource($_process)) {
    fclose($_pipes[0]);
    stream_set_blocking($_pipes[1], false);
    stream_set_blocking($_pipes[2], false);
    while (true) {
        $_status = proc_get_status($_process);
        foreach (array(1, 2) as $_i) {
            $_out = stream_get_contents($_pipes[$_i]);
            if ($_out !== '' && $_out !== false) { echo htmlspecialchars($_out); flush(); }
        }
        if (!$_status['running']) { break; }
        usleep(300000);
    }
    fclose($_pipes[1]);
    fclose($_pipes[2]);
    // proc_close() returns -1 once proc_get_status() has seen the exit — use the code it saw
    $_exitCode = $_status['exitcode'];
    proc_close($_process);
    echo "\n" . str_repeat('-', 60) . "\n";
    echo $_exitCode === 0 ? "DONE\n" : "FAILED (exit {$_exitCode})\n";
} else {
    echo "ERROR: failed to start the Python sync process.\n";
}
?>
</pre>
<p><a href="transferpicklist_sync_status.php">&larr; Back to Sync Status</a></p>
</body>
</html>
<?php
$connect = 0;
include('../common/index_adv.php');
?>
