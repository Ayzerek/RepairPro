@echo off
setlocal
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%~dp0Start-RepairPro-Mobile.ps1" %*
if errorlevel 1 goto failed
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%~dp0Start-RepairPro-Mobile.ps1" -FullSite %*
if errorlevel 1 goto failed
exit /b 0
:failed
pause
exit /b 1
