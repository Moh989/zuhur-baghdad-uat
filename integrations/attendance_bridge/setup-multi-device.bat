@echo off
chcp 65001 >nul
setlocal EnableExtensions DisableDelayedExpansion
cd /d "%~dp0"

set "TASK_NAME=QistAttendanceBridge"
net session >nul 2>&1
if errorlevel 1 (
    powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b 0
)

if not exist "%~dp0config.json" (
    echo ERROR: Download config.json from Attendance Settings and place it in this folder.
    pause
    exit /b 1
)

set "PHP_EXE="
if exist "%~dp0php\php.exe" set "PHP_EXE=%~dp0php\php.exe"
if not defined PHP_EXE if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
if not defined PHP_EXE if exist "C:\php\php.exe" set "PHP_EXE=C:\php\php.exe"
for /f "delims=" %%P in ('where php.exe 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%P"
if not defined PHP_EXE set /p "PHP_EXE=Enter full path to php.exe: "
if not exist "%PHP_EXE%" (
    echo ERROR: php.exe was not found.
    pause
    exit /b 1
)

"%PHP_EXE%" -m | findstr /I /X "curl" >nul
if errorlevel 1 (
    echo ERROR: PHP cURL extension is not enabled.
    pause
    exit /b 1
)

echo Preparing four-device folders...
"%PHP_EXE%" "%~dp0bridge.php" --prepare
if errorlevel 1 goto failed

echo Testing all device connections...
"%PHP_EXE%" "%~dp0bridge.php" --test
if errorlevel 1 goto failed

(echo %PHP_EXE%)>"%~dp0php-path.txt"
set "BRIDGE_ROOT=%~dp0"
set "BRIDGE_VBS=%~dp0run-hidden.vbs"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$a=New-ScheduledTaskAction -Execute 'wscript.exe' -Argument ('\"'+$env:BRIDGE_VBS+'\"') -WorkingDirectory $env:BRIDGE_ROOT;$t=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650);$p=New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest;Register-ScheduledTask -TaskName '%TASK_NAME%' -Action $a -Trigger $t -Principal $p -Description 'Uploads attendance punches from all biometric devices every minute.' -Force | Out-Null"
if errorlevel 1 goto failed

schtasks.exe /Run /TN "%TASK_NAME%" >nul 2>&1
echo.
echo SUCCESS: All configured biometric devices now use one Windows service.
echo Put each device export in its matching outbox folder.
pause
exit /b 0

:failed
echo.
echo ERROR: Multi-device service setup failed. Review the message above.
pause
exit /b 1
