@echo off
choice /C YN /M "Reset only the local accountant trial database"
if errorlevel 2 exit /b 0
if not errorlevel 1 exit /b 1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\accountant-trial.ps1" -Reset
pause
