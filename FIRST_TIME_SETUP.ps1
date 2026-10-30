# FinderPaws brand-new installation: creates schema on a separate blank DB,
# then creates exactly one initial admin on explicit consent. Does not clear old data.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$project = $PSScriptRoot
# Pin this installer to the separate blank database; never inherit an older project name.
$env:FINDERPAWS_DB_HOST = '127.0.0.1'
$env:FINDERPAWS_DB_PORT = '3306'
$env:FINDERPAWS_DB_NAME = 'finderpaws_system_v2'
$php = 'C:\xampp\php\php.exe'
if (-not (Test-Path -LiteralPath $php)) { throw "XAMPP PHP not found: $php" }
if (-not (Test-Path -LiteralPath (Join-Path $project 'backend\create_first_admin.php'))) { throw 'Missing first-time setup PHP file.' }

Write-Host ''
Write-Host '==== FinderPaws BRAND-NEW FIRST INSTALL ====' -ForegroundColor Cyan
Write-Host 'Database: finderpaws_system_v2 (separate from your previous finderpaws DB)'
Write-Host 'No existing accounts or records will be imported.'
Write-Host 'Your old FinderPaws files and databases will NOT be deleted.'
Write-Host 'Keep your clean MariaDB server running on 127.0.0.1:3306.'
Write-Host 'DO NOT use RESET_FINDERPAWS.ps1 for this new installation.'
$consent = Read-Host 'Type NEW to prepare the clean database and create your FIRST admin'
if ($consent -cne 'NEW') { throw 'Cancelled; no database setup attempted.' }

Write-Host 'Checking and creating blank schema (no default account)...'
& $php (Join-Path $project 'backend\setup_database.php')
if ($LASTEXITCODE -ne 0) { throw 'Database setup failed. No administrator was created.' }

$username = (Read-Host 'First admin username (3-20 letters/numbers/._-)').Trim()
$name = (Read-Host 'Administrator display name').Trim()
$email = (Read-Host 'Administrator email address').Trim().ToLowerInvariant()

function Convert-SecureText([Security.SecureString]$secure) {
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
}

$passwordSecure = Read-Host 'Create admin password (at least 10 characters)' -AsSecureString
$confirmSecure = Read-Host 'Confirm admin password' -AsSecureString
$password = Convert-SecureText $passwordSecure
$confirmed = Convert-SecureText $confirmSecure
try {
    if ($password -cne $confirmed) { throw 'Passwords did not match. No account was created.' }
    if ([Text.Encoding]::UTF8.GetByteCount($password) -gt 72 -or $password.Length -lt 10) {
        throw 'Password must be at least 10 characters and no more than 72 UTF-8 bytes.'
    }
    Write-Host 'Review username and email; your password will NOT be shown.'
    Write-Host "Username: $username"
    Write-Host "Email: $email"
    $answer = Read-Host 'Type CREATE to make the first admin (one-time only)'
    if ($answer -cne 'CREATE') { throw 'Cancelled; no administrator was created.' }

    $json = @{username=$username;name=$name;email=$email;password=$password} | ConvertTo-Json -Compress
    $OutputEncoding = New-Object System.Text.UTF8Encoding($false)
    $json | & $php (Join-Path $project 'backend\create_first_admin.php') '--initialize-blank-finderpaws'
    if ($LASTEXITCODE -ne 0) { throw 'First admin creation did not complete. See error above.' }
    Write-Host 'Next: start PHP with C:\xampp\php\php.exe -S localhost:8001 router.php'
    Write-Host 'Then open http://localhost:8001/frontend/email-setup.html'
} finally {
    Remove-Variable password,confirmed,passwordSecure,confirmSecure,json -ErrorAction SilentlyContinue
}
