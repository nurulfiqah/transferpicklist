@echo off
rem Runs right after "transferpicklist_generate.php --auto" in past3m_sync.bat,
rem sync_group_a.bat and sync_group_b.bat.
rem If auto-generate REALLY generated a pick list this time, it leaves
rem transferpicklist\logs\auto_generated.flag  ->  run the MinMax Delist + Discontinue
rem sync now (once), then the MinMax calculation (minmax_calc_run.php), then delete the
rem marker. If it skipped, there is no marker and nothing runs here.
rem Needs %PYTHON% and %PHPEXE% set by the calling .bat.
cd /d "%~dp0"
set FLAG="%~dp0..\logs\auto_generated.flag"
if not exist %FLAG% (
    echo [SKIP] No pick list was generated this run - Delist / Discontinue sync not needed.
    goto :eof
)
del %FLAG%
echo.
echo ================================================
echo  MINMAX DELIST + DISCONTINUE SYNC (after auto-generate)
echo  Log: transferpicklist\logs\delist_discontinue_sync.log
echo  Started: %date% %time%
echo ================================================
%PYTHON% delist_discontinue_sync.py
echo  Delist + Discontinue DONE at %time%
echo.
echo ================================================
echo  MINMAX CALCULATION (after Delist + Discontinue sync)
echo  Log: minmax\logs\minmax_calc.log  (raw output: transferpicklist\logs\minmax_calc_run.log)
echo  Started: %date% %time%
echo ================================================
if exist %PHPEXE% (
    %PHPEXE% "%~dp0minmax_calc_run.php" > "%~dp0..\logs\minmax_calc_run.log" 2>&1
) else (
    echo [SKIP] PHP not found - MinMax calculation not run.
)
echo  MinMax calculation DONE at %time%
