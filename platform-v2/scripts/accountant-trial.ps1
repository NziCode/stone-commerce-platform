param([switch]$Reset, [switch]$NoBrowser, [switch]$Presentation)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$root = (Get-Location).Path
$port = 8765
$connection = [Net.Sockets.TcpClient]::new()
try {
    try { $connection.Connect('127.0.0.1', $port) } catch [Net.Sockets.SocketException] {}
    if ($connection.Connected) { throw 'Port 8765 is already in use. Close the trial console before starting or resetting.' }
} finally { $connection.Dispose() }

function New-TrialDirectory([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { New-Item -ItemType Directory -Path $Path | Out-Null }
    $item = Get-Item -LiteralPath $Path -Force
    if (-not $item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw "Expected a normal local directory: $Path"
    }
}

$tools = Join-Path $root '.tools'
New-TrialDirectory $tools
$env:ACCOUNTANT_TRIAL_PROFILE = if ($Presentation) { 'presentation' } else { 'trial' }
$stateName = if ($Presentation) { 'accountant-presentation' } else { 'accountant-trial' }
$state = Join-Path $tools $stateName
New-TrialDirectory $state
foreach ($relative in 'storage','storage/framework','storage/framework/cache','storage/framework/cache/data',
    'storage/framework/sessions','storage/framework/views','storage/logs','browser') {
    New-TrialDirectory (Join-Path $state $relative)
}
foreach ($name in 'trial.sqlite','trial.sqlite-wal','trial.sqlite-shm','trial.sqlite-journal','app-key','launch.lock',
    'cache-config.php','cache-services.php','cache-packages.php','cache-events.php','cache-routes.php') {
    $path = Join-Path $state $name
    if (Test-Path -LiteralPath $path) {
        $item = Get-Item -LiteralPath $path -Force
        if ($item.PSIsContainer -or $item.LinkType -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "Expected an ordinary trial file: $path"
        }
    }
}

$lock = [IO.File]::Open((Join-Path $state 'launch.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    if (-not (Test-Path 'vendor/autoload.php')) { throw 'The local Composer vendor directory is required.' }
    $php = $null
    foreach ($candidate in @((Get-Command php.exe -ErrorAction SilentlyContinue).Source, 'C:/xampp/php/php.exe')) {
        if (-not $candidate -or -not (Test-Path -LiteralPath $candidate)) { continue }
        $modules = & $candidate -m
        $version = & $candidate -r 'echo PHP_VERSION_ID;'
        if ([int]$version -ge 80200 -and @('pdo_sqlite','intl','bcmath','mbstring','SimpleXML').Where({ $_ -notin $modules }).Count -eq 0) {
            $php = $candidate
            break
        }
    }
    if (-not $php) { throw 'PHP 8.2+ needs pdo_sqlite, intl, bcmath, mbstring and SimpleXML.' }

    if ($Reset) {
        & $php scripts/accountant-trial.php reset
        if ($LASTEXITCODE) { throw 'Trial database reset failed.' }
        Write-Host 'Trial records reset. Start again with Start-Accountant-Trial.cmd.'
        return
    }

    $node = (Get-Command node.exe -ErrorAction SilentlyContinue).Source
    $bundled = Join-Path $tools 'node-v22.24.0-win-x64/node.exe'
    if (Test-Path -LiteralPath $bundled) { $node = $bundled }
    if (-not $node -or -not (Test-Path 'node_modules/next/dist/bin/next')) { throw 'Node 22 and the installed local npm dependencies are required.' }
    if ((& $node --version) -notmatch '^v22\.') { throw 'The trial build requires Node 22.' }
    $oldApi = $env:NEXT_PUBLIC_ACCOUNTING_API
    $oldTelemetry = $env:NEXT_TELEMETRY_DISABLED
    $oldTrialBuild = $env:ACCOUNTANT_TRIAL_BUILD
    try {
        New-TrialDirectory (Join-Path $root 'apps/accounting/.trial-out')
        $env:NEXT_PUBLIC_ACCOUNTING_API = '/api/v1'
        $env:NEXT_TELEMETRY_DISABLED = '1'
        $env:ACCOUNTANT_TRIAL_BUILD = '1'
        & $node node_modules/next/dist/bin/next build apps/accounting --turbopack
        if ($LASTEXITCODE) { throw 'The offline panel build failed.' }
    } finally {
        $env:NEXT_PUBLIC_ACCOUNTING_API = $oldApi
        $env:NEXT_TELEMETRY_DISABLED = $oldTelemetry
        $env:ACCOUNTANT_TRIAL_BUILD = $oldTrialBuild
    }
    if ($Presentation) {
        & $php scripts/accountant-trial.php start --presentation
    } else {
        & $php scripts/accountant-trial.php start
    }
    if ($LASTEXITCODE) { throw 'Trial database preparation failed.' }
    $router = Join-Path $PSScriptRoot 'accountant-trial.php'
    $browserJob = $null
    try {
        Write-Host 'Trial panel http://localhost:8765/   Keep this console open. Press Ctrl+C to stop.'
        if (-not $NoBrowser) {
            $browser = @('C:/Program Files/Google/Chrome/Application/chrome.exe',
                'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
                'C:/Program Files/Microsoft/Edge/Application/msedge.exe') |
                Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
            if ($browser) {
                $profile = Join-Path $state 'browser'
                $browserJob = Start-Job -ArgumentList $browser,$profile -ScriptBlock {
                    param($exe, $directory)
                    for ($i = 0; $i -lt 60; $i++) {
                        & curl.exe --noproxy '*' --fail --silent --output NUL 'http://localhost:8765/'
                        if ($LASTEXITCODE -eq 0) {
                            Start-Process -FilePath $exe -ArgumentList "--user-data-dir=`"$directory`" --incognito --no-first-run --disable-background-networking --proxy-server=127.0.0.1:9 http://localhost:8765/"
                            break
                        }
                        Start-Sleep -Milliseconds 250
                    }
                }
            } else {
                Write-Host 'Chrome or Edge was not found. Open the local URL above in your browser.'
            }
        }
        & $php -S '127.0.0.1:8765' $router
    } finally {
        if ($browserJob) { Remove-Job -Job $browserJob -Force }
    }
} finally { $lock.Dispose() }
