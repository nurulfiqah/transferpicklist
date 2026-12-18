<?php
// Runs the MinMax Min/Max Recommendation calculation (../../minmax/minmax_calc.php) from the
// command line, with no browser and no login — called by after_auto_generate.bat right after the
// MinMax Delist + Discontinue sync, so MinMax always calculates with the fresh lists.
//
// minmax_calc.php already has an unattended mode for its own monthly schedule
// (minmax/minmax_sync_schedule.php calls it as minmax_calc.php?secret=...). This file just starts
// that same mode directly, so nothing in the calculation itself changes:
//   - same lock file (minmax/logs/minmax_calc.lock) — never runs twice at the same time
//   - same log (minmax/logs/minmax_calc.log)
// Usage: php minmax_calc_run.php
if (php_sapi_name() !== 'cli') { die("CLI only.\n"); }
date_default_timezone_set('Asia/Kuala_Lumpur');

$_mmCalcDir = dirname(__DIR__, 2) . '/minmax';
if (!is_file($_mmCalcDir . '/minmax_calc.php')) {
    fwrite(STDERR, "[ERROR] minmax_calc.php not found in $_mmCalcDir\n");
    exit(1);
}
$_GET['secret'] = 'ALPRO2026'; // the unattended-mode key minmax_calc.php checks
chdir($_mmCalcDir);            // minmax_calc.php uses paths relative to its own folder
echo '[' . date('Y-m-d H:i:s') . "] MinMax calculation started. Log: minmax/logs/minmax_calc.log\n";
include $_mmCalcDir . '/minmax_calc.php';
