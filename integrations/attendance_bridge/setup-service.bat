@echo off
chcp 65001 >nul
setlocal EnableExtensions DisableDelayedExpansion
cd /d "%~dp0"

set "TASK_NAME=ZuhurBaghdadAttendanceBridge"
set "ACTION=%~1"
if not defined ACTION goto menu
if /I "%ACTION%"=="install" goto require_admin
if /I "%ACTION%"=="remove" goto require_admin
if /I "%ACTION%"=="status" goto status
if /I "%ACTION%"=="run" goto run_once
if /I "%ACTION%"=="test" goto test_connection
goto usage

:menu
echo.
echo ==========================================================
echo   Zuhur Baghdad - Windows Attendance Bridge Service
echo ==========================================================
echo   1. Install or update service
echo   2. Test API connection
echo   3. Run synchronization now
echo   4. Show service status
echo   5. Remove service
echo   0. Exit
echo.
set /p "MENU_CHOICE=Choose: "
if "%MENU_CHOICE%"=="1" set "ACTION=install"& goto require_admin
if "%MENU_CHOICE%"=="2" goto test_connection
if "%MENU_CHOICE%"=="3" goto run_once
if "%MENU_CHOICE%"=="4" goto status
if "%MENU_CHOICE%"=="5" set "ACTION=remove"& goto require_admin
exit /b 0

:require_admin
net session >nul 2>&1
if errorlevel 1 (
    echo Requesting Administrator permission...
    powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -ArgumentList '%ACTION%' -Verb RunAs"
    exit /b 0
)
if /I "%ACTION%"=="install" goto install
if /I "%ACTION%"=="remove" goto remove
exit /b 1

:install
echo.
echo [1/5] Detecting PHP...
set "PHP_EXE="
if exist "%~dp0php\php.exe" set "PHP_EXE=%~dp0php\php.exe"
if not defined PHP_EXE if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
if not defined PHP_EXE if exist "C:\php\php.exe" set "PHP_EXE=C:\php\php.exe"
if not defined PHP_EXE for /d %%P in ("C:\laragon\bin\php\php-*") do if exist "%%~fP\php.exe" set "PHP_EXE=%%~fP\php.exe"
for /f "delims=" %%P in ('where php.exe 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%P"
if not defined PHP_EXE (
    set /p "PHP_EXE=Enter full path to php.exe: "
)
if not exist "%PHP_EXE%" (
    echo ERROR: php.exe was not found.
    pause
    exit /b 1
)
"%PHP_EXE%" -m | findstr /I /X "curl" >nul
if errorlevel 1 (
    echo ERROR: PHP cURL extension is not enabled.
    echo Enable extension=curl in php.ini, then run this file again.
    pause
    exit /b 1
)

echo [2/5] Attendance API configuration...
set /p "API_URL=API URL ending with events.php: "
set /p "DEVICE_TOKEN=Device Token from the system: "
set /p "DEVICE_CODE=Device code, for example BAGHDAD-PC-01: "
if not defined API_URL goto invalid_input
if not defined DEVICE_TOKEN goto invalid_input
if not defined DEVICE_CODE goto invalid_input

set "BRIDGE_ROOT=%~dp0"
set "BRIDGE_API=%API_URL%"
set "BRIDGE_TOKEN=%DEVICE_TOKEN%"
set "BRIDGE_DEVICE=%DEVICE_CODE%"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$c=[ordered]@{api_url=$env:BRIDGE_API;token=$env:BRIDGE_TOKEN;device_code=$env:BRIDGE_DEVICE;outbox_directory=(Join-Path $env:BRIDGE_ROOT 'outbox');archive_directory=(Join-Path $env:BRIDGE_ROOT 'archive');timeout_seconds=45};$j=$c|ConvertTo-Json;[IO.File]::WriteAllText((Join-Path $env:BRIDGE_ROOT 'config.json'),$j,(New-Object Text.UTF8Encoding($false)))"
if errorlevel 1 (
    echo ERROR: Could not write config.json.
    pause
    exit /b 1
)
(echo %PHP_EXE%)>"%~dp0php-path.txt"
if not exist "%~dp0outbox" mkdir "%~dp0outbox"
if not exist "%~dp0archive" mkdir "%~dp0archive"
if not exist "%~dp0logs" mkdir "%~dp0logs"
icacls "%~dp0config.json" /inheritance:r /grant:r "*S-1-5-18:F" "%USERDOMAIN%\%USERNAME%:F" >nul 2>&1

echo [3/5] Testing secure API connection...
call :ping_api
if errorlevel 1 (
    echo ERROR: API connection failed. Service was not installed.
    echo Check URL, Token, HTTPS certificate, and internet connection.
    pause
    exit /b 1
)

echo [4/5] Registering Windows scheduled service...
set "BRIDGE_VBS=%~dp0run-hidden.vbs"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$a=New-ScheduledTaskAction -Execute 'wscript.exe' -Argument ('\"'+$env:BRIDGE_VBS+'\"') -WorkingDirectory $env:BRIDGE_ROOT;$t=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650);$p=New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest;Register-ScheduledTask -TaskName '%TASK_NAME%' -Action $a -Trigger $t -Principal $p -Description 'Uploads attendance punches to Zuhur Baghdad every minute.' -Force | Out-Null"
if errorlevel 1 (
    echo ERROR: Could not register Windows task.
    pause
    exit /b 1
)

echo [5/5] Starting service...
schtasks.exe /Run /TN "%TASK_NAME%" >nul 2>&1
echo.
echo SUCCESS: Attendance Bridge is installed and runs every minute.
echo Outbox: %~dp0outbox
echo Archive: %~dp0archive
echo Log:     %~dp0logs\bridge.log
echo.
pause
exit /b 0

:ping_api
if not exist "%~dp0config.json" exit /b 1
set "BRIDGE_CONFIG=%~dp0config.json"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$c=Get-Content -Raw -LiteralPath $env:BRIDGE_CONFIG|ConvertFrom-Json;$u=$c.api_url -replace 'events\.php(?:\?.*)?$','ping.php';$h=@{Authorization=('Bearer '+$c.token)};$r=Invoke-RestMethod -Method Get -Uri $u -Headers $h -TimeoutSec 30;if(-not $r.ok){exit 1};Write-Host ('Connected: '+$r.device_code+' - '+$r.server_time)"
exit /b %errorlevel%

:test_connection
call :ping_api
if errorlevel 1 (
    echo API connection failed.
) else (
    echo API connection is working.
)
pause
exit /b %errorlevel%

:run_once
call "%~dp0run-bridge.bat" console
pause
exit /b %errorlevel%

:status
schtasks.exe /Query /TN "%TASK_NAME%" /V /FO LIST
pause
exit /b %errorlevel%

:remove
schtasks.exe /Delete /TN "%TASK_NAME%" /F >nul 2>&1
if errorlevel 1 (
    echo Service is not installed or could not be removed.
) else (
    echo Attendance Bridge service was removed.
)
echo Configuration and attendance files were not deleted.
pause
exit /b 0

:invalid_input
echo ERROR: All configuration values are required.
pause
exit /b 1

:usage
echo Usage: setup-service.bat install ^| test ^| run ^| status ^| remove
pause
exit /b 1
