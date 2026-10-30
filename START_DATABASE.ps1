# FinderPaws: initialize a NEW, separate MariaDB data folder once, then start it.
# Does not read/modify C:\xampp\mysql\data or C:\xampp\mysql\bin\my.ini.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$mysqlBase = 'C:\xampp\mysql'
$databaseData = Join-Path $mysqlBase 'data_finderpaws_system_v2'
$serverExe = Join-Path $mysqlBase 'bin\mysqld.exe'
$instanceMarker = Join-Path $databaseData 'finderpaws-instance.json'
$instanceConfig = Join-Path $databaseData 'my.ini'

try {
    if (-not (Test-Path -LiteralPath $serverExe -PathType Leaf)) {
        throw "MariaDB server executable not found: $serverExe"
    }
    # Refuse a second server on the application's existing port; never kill it.
    $probe = New-Object System.Net.Sockets.TcpClient
    try {
        $pending = $probe.BeginConnect('127.0.0.1', 3306, $null, $null)
        if ($pending.AsyncWaitHandle.WaitOne(800)) {
            try { $probe.EndConnect($pending) } catch { }
        }
        if ($probe.Connected) {
            throw 'Port 3306 already has a running server. Stop that server normally before using this separate instance; this script will not stop it.'
        }
    } finally { $probe.Close() }

    if (-not (Test-Path -LiteralPath $databaseData)) {
        $installerExe = Join-Path $mysqlBase 'bin\mysql_install_db.exe'
        if (-not (Test-Path -LiteralPath $installerExe -PathType Leaf)) {
            $installerExe = Join-Path $mysqlBase 'bin\mariadb-install-db.exe'
        }
        if (-not (Test-Path -LiteralPath $installerExe -PathType Leaf)) {
            throw 'The MariaDB initializer is missing from C:\xampp\mysql\bin. No data folder was changed. Send a listing of files containing install in that bin folder.'
        }
        Write-Host "Creating a NEW database-server data folder: $databaseData" -ForegroundColor Cyan
        Write-Host 'The existing XAMPP data folder and database records are preserved.'
        # Only a previously nonexistent directory is ever passed to the initializer.
        # The initializer bootstraps with --no-defaults and creates its own my.ini.
        & $installerExe "--datadir=$databaseData" '--port=3306'
        if ($LASTEXITCODE -ne 0) {
            throw 'New instance initialization failed. No old database was modified. Keep the output for diagnosis; do not delete any database files.'
        }
        if (-not (Test-Path -LiteralPath $instanceConfig -PathType Leaf) -or
            -not (Test-Path -LiteralPath (Join-Path $databaseData 'mysql') -PathType Container)) {
            throw 'The initializer did not produce the expected system tables/configuration. No server was started.'
        }
        @{purpose='FinderPawsLocalDatabase';version=1;dataDirectory=$databaseData} |
            ConvertTo-Json | Set-Content -LiteralPath $instanceMarker -Encoding UTF8
    } else {
        # Reuse only a folder successfully initialized by THIS launcher.
        # Never bootstrap or reset an existing directory, even if it looks empty.
        if (-not (Test-Path -LiteralPath $instanceMarker -PathType Leaf)) {
            throw "The target already exists without this launcher's ownership marker: $databaseData. It will not be initialized, deleted or overwritten. Send its file listing for review."
        }
        $marker = Get-Content -LiteralPath $instanceMarker -Raw | ConvertFrom-Json
        if ($marker.purpose -ne 'FinderPawsLocalDatabase' -or $marker.version -ne 1 -or
            $marker.dataDirectory -ne $databaseData) {
            throw 'Unexpected database ownership marker. No data was changed.'
        }
    }
    if (-not (Test-Path -LiteralPath $instanceConfig -PathType Leaf)) {
        throw 'The separate instance my.ini is missing. This launcher will not regenerate it over existing data.'
    }

    Write-Host ''
    Write-Host 'Starting FinderPaws MariaDB on 127.0.0.1:3306...' -ForegroundColor Cyan
    Write-Host 'Wait for ready for connections, then KEEP THIS WINDOW OPEN.'
    Write-Host 'Use another terminal for FIRST_TIME_SETUP.ps1 (once), then START_FINDERPAWS.ps1.'
    Write-Host 'Do not also press MySQL Start in XAMPP; that uses the older data folder.'
    # Read only the freshly generated configuration. Explicit data/engine paths
    # prevent reading old InnoDB files if this config is later edited by mistake.
    & $serverExe "--defaults-file=$instanceConfig" "--basedir=$mysqlBase" `
        "--datadir=$databaseData" "--innodb-data-home-dir=$databaseData" `
        "--innodb-log-group-home-dir=$databaseData" '--port=3306' `
        '--bind-address=127.0.0.1' '--max-allowed-packet=64M' '--console'
    if ($LASTEXITCODE -ne 0) {
        throw 'MariaDB stopped with an error. Send the console output; no old data was reset.'
    }
} catch {
    Write-Host ''
    Write-Host $_.Exception.Message -ForegroundColor Red
    exit 1
}
