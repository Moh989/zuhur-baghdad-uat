@echo off
setlocal EnableExtensions

net session >nul 2>&1
if errorlevel 1 (
    powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b 0
)

reg.exe delete "HKLM\SOFTWARE\Policies\Microsoft\Edge" /v SilentPrintingEnabled /f >nul 2>&1
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$desktop=[Environment]::GetFolderPath('Desktop');$shortcut=Join-Path $desktop 'Zuhur Baghdad - Direct Printing.lnk';if(Test-Path -LiteralPath $shortcut){Remove-Item -LiteralPath $shortcut -Force}"

echo Direct printing was disabled and the Desktop shortcut was removed.
echo Restart Microsoft Edge to apply the change.
echo The separate browser profile was kept to preserve its login session.
pause
exit /b 0
