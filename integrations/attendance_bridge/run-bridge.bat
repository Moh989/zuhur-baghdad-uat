@echo off
setlocal EnableExtensions DisableDelayedExpansion
cd /d "%~dp0"
if not exist "%~dp0logs" mkdir "%~dp0logs"
if not exist "%~dp0php-path.txt" (
    echo [%date% %time%] php-path.txt is missing. Run setup-service.bat.>>"%~dp0logs\bridge.log"
    exit /b 1
)
set /p "PHP_EXE="<"%~dp0php-path.txt"
if not exist "%PHP_EXE%" (
    echo [%date% %time%] php.exe not found: %PHP_EXE%>>"%~dp0logs\bridge.log"
    exit /b 1
)
if /I "%~1"=="console" (
    "%PHP_EXE%" "%~dp0bridge.php"
) else (
    "%PHP_EXE%" "%~dp0bridge.php" >>"%~dp0logs\bridge.log" 2>&1
)
exit /b %errorlevel%
