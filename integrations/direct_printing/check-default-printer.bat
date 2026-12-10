@echo off
chcp 65001 >nul
setlocal EnableExtensions

echo ==========================================================
echo   Zuhur Baghdad - Default Printer Check
echo ==========================================================
echo.
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$p=Get-CimInstance Win32_Printer|Where-Object Default|Select-Object -First 1;if(-not $p){Write-Host 'No Windows default printer is configured.' -ForegroundColor Red;exit 1};Write-Host ('Default printer: '+$p.Name) -ForegroundColor Green;Write-Host ('Port: '+$p.PortName);Write-Host ('Driver: '+$p.DriverName);try{$c=Get-PrintConfiguration -PrinterName $p.Name -ErrorAction Stop;Write-Host ('Paper size: '+$c.PaperSize);Write-Host ('Duplex: '+$c.DuplexingMode);Write-Host ('Color: '+$c.Color)}catch{Write-Host 'Paper configuration is provided directly by the printer driver.'};$policy=(Get-ItemProperty -Path 'HKLM:\SOFTWARE\Policies\Microsoft\Edge' -Name SilentPrintingEnabled -ErrorAction SilentlyContinue).SilentPrintingEnabled;Write-Host ('Edge silent printing: '+$(if($policy -eq 1){'Enabled'}else{'Disabled'}))"
echo.
pause
exit /b 0
