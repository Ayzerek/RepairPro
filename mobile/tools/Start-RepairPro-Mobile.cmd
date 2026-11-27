@echo off
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%~dp0Start-RepairPro-Mobile.ps1" %*
if errorlevel 1 pause
