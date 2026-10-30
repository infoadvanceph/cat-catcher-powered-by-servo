# Start the NEW FinderPaws copy only, using its own database and web port.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$project = $PSScriptRoot
$php = 'C:\xampp\php\php.exe'
if (-not (Test-Path -LiteralPath $php)) { throw "XAMPP PHP not found at $php" }
if (-not (Test-Path -LiteralPath (Join-Path $project 'router.php'))) { throw 'Run this script from the brand-new FinderPaws folder.' }
$env:FINDERPAWS_DB_HOST = '127.0.0.1'
$env:FINDERPAWS_DB_PORT = '3306'
$env:FINDERPAWS_DB_NAME = 'finderpaws_system_v2'
Set-Location -LiteralPath $project
Write-Host 'Brand-new FinderPaws web server: http://localhost:8001/frontend/login.html'
Write-Host 'First-time sender setup: http://localhost:8001/frontend/email-setup.html'
Write-Host 'MariaDB must be running separately on 127.0.0.1:3306.'
Write-Host 'Press Ctrl+C to stop ONLY this PHP website server.'
& $php -S localhost:8001 router.php
