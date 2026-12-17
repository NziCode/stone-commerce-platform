$ErrorActionPreference = 'Stop'
& python (Join-Path $PSScriptRoot 'measure_home.py') @args
exit $LASTEXITCODE
