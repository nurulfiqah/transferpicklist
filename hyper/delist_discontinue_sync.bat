@echo off
rem MinMax Delist + Discontinue only (manual run). Runs automatically right after auto-generate
rem through after_auto_generate.bat.
rem Log: transferpicklist\logs\delist_discontinue_sync.log
cd /d "%~dp0"
set PY1="C:\Users\ALPRO\AppData\Local\Programs\Python\Python314\python.exe"
set PY2="C:\Users\app-octopus-a\AppData\Local\Programs\Python\Python313\python.exe"
if exist %PY1% (set PYTHON=%PY1%) else (set PYTHON=%PY2%)
%PYTHON% delist_discontinue_sync.py
