$ErrorActionPreference = 'Stop'
Push-Location (Split-Path -Parent $PSScriptRoot)
try {
    $checks = @(
        { composer lint },
        { composer analyse },
        { composer test },
        { npm.cmd run lint:accounting },
        { npm.cmd run lint:storefront },
        { npm.cmd run build:accounting },
        { npm.cmd run build:storefront },
        { composer audit --locked },
        { npm.cmd audit --omit=dev --audit-level=info }
    )
    $failed = 0
    foreach ($check in $checks) {
        & $check
        if ($LASTEXITCODE -ne 0) { $failed = 1 }
    }
    exit $failed
} finally {
    Pop-Location
}
