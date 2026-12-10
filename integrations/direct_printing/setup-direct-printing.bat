@echo off
chcp 65001 >nul
setlocal EnableExtensions DisableDelayedExpansion

net session >nul 2>&1
if errorlevel 1 (
    echo Requesting Administrator permission...
    powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -ArgumentList @('%~1') -Verb RunAs"
    exit /b 0
)

set "DEFAULT_URL=https://md-89.com/z-b/"
set "APP_URL=%~1"
if not defined APP_URL (
    echo.
    echo ==========================================================
    echo   Zuhur Baghdad - Windows Default Printer Setup
    echo ==========================================================
    echo.
    set /p "APP_URL=System URL [%DEFAULT_URL%]: "
)
if not defined APP_URL set "APP_URL=%DEFAULT_URL%"

set "BROWSER_EXE="
if exist "%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe" set "BROWSER_EXE=%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
if not defined BROWSER_EXE if exist "%ProgramFiles%\Microsoft\Edge\Application\msedge.exe" set "BROWSER_EXE=%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"
if not defined BROWSER_EXE if exist "%LocalAppData%\Microsoft\Edge\Application\msedge.exe" set "BROWSER_EXE=%LocalAppData%\Microsoft\Edge\Application\msedge.exe"

if not defined BROWSER_EXE (
    echo ERROR: Microsoft Edge was not found.
    echo Install or update Microsoft Edge, then run this setup again.
    pause
    exit /b 1
)

echo [1/5] Reading Windows default printer...
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$p=Get-CimInstance Win32_Printer|Where-Object Default|Select-Object -First 1;if(-not $p){Write-Host 'ERROR: No Windows default printer is configured.' -ForegroundColor Red;exit 1};Write-Host ('Default printer: '+$p.Name) -ForegroundColor Green;try{$c=Get-PrintConfiguration -PrinterName $p.Name -ErrorAction Stop;Write-Host ('Paper size: '+$c.PaperSize);Write-Host ('Color: '+$c.Color)}catch{Write-Host 'Paper settings are managed by the printer driver.'}"
if errorlevel 1 (
    echo Configure a Windows default printer first, then run this setup again.
    pause
    exit /b 1
)

echo [2/5] Enabling Microsoft Edge silent printing policy...
reg.exe add "HKLM\SOFTWARE\Policies\Microsoft\Edge" /v SilentPrintingEnabled /t REG_DWORD /d 1 /f >nul
if errorlevel 1 (
    echo ERROR: Silent printing policy could not be saved.
    pause
    exit /b 1
)

set "INSTALL_DIR=%LocalAppData%\ZuhurBaghdad\DirectPrinting"
set "PROFILE_DIR=%INSTALL_DIR%\BrowserProfile"
if not exist "%INSTALL_DIR%" mkdir "%INSTALL_DIR%"
if not exist "%PROFILE_DIR%" mkdir "%PROFILE_DIR%"

echo [3/5] Creating the dedicated system shortcut...
set "ZUHUR_BROWSER=%BROWSER_EXE%"
set "ZUHUR_URL=%APP_URL%"
set "ZUHUR_PROFILE=%PROFILE_DIR%"
set "ZUHUR_INSTALL=%INSTALL_DIR%"
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference='Stop';$desktop=[Environment]::GetFolderPath('Desktop');$shortcut=Join-Path $desktop 'Zuhur Baghdad - Direct Printing.lnk';$shell=New-Object -ComObject WScript.Shell;$link=$shell.CreateShortcut($shortcut);$link.TargetPath=$env:ZUHUR_BROWSER;$link.Arguments='--kiosk --kiosk-printing --no-first-run --no-default-browser-check --disable-session-crashed-bubble --user-data-dir="'+$env:ZUHUR_PROFILE+'" "'+$env:ZUHUR_URL+'"';$link.WorkingDirectory=Split-Path $env:ZUHUR_BROWSER;$link.IconLocation=$env:ZUHUR_BROWSER+',0';$link.Description='Zuhur Baghdad direct printing through the Windows default printer';$link.Save();[IO.File]::WriteAllText((Join-Path $env:ZUHUR_INSTALL 'system-url.txt'),$env:ZUHUR_URL,(New-Object Text.UTF8Encoding($false)))"
if errorlevel 1 (
    echo ERROR: The desktop shortcut could not be created.
    pause
    exit /b 1
)

echo [4/5] Refreshing Edge policy...
"%BROWSER_EXE%" --refresh-platform-policy >nul 2>&1

echo [5/5] Verifying the registry policy...
reg.exe query "HKLM\SOFTWARE\Policies\Microsoft\Edge" /v SilentPrintingEnabled | findstr /I "0x1" >nul
if errorlevel 1 (
    echo ERROR: Silent printing verification failed.
    pause
    exit /b 1
)

echo.
echo SUCCESS: Direct printing is enabled.
echo Windows remains responsible for the printer and paper defaults.
echo The system does not select a printer or a paper size.
echo.
echo IMPORTANT: Close all Microsoft Edge windows once before the first test.
echo Then open: Zuhur Baghdad - Direct Printing
echo Press Alt+F4 to close the dedicated full-screen window.
echo.
set /p "RESTART_EDGE=Close Edge and open the direct-printing system now? [Y/N]: "
if /I "%RESTART_EDGE%"=="Y" (
    taskkill.exe /IM msedge.exe /F >nul 2>&1
    timeout.exe /t 2 /nobreak >nul
    start "" "%BROWSER_EXE%" --kiosk --kiosk-printing --no-first-run --no-default-browser-check --disable-session-crashed-bubble --user-data-dir="%PROFILE_DIR%" "%APP_URL%"
)
pause
exit /b 0
