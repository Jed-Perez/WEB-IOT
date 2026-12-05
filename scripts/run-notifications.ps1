$ErrorActionPreference = 'Stop'
$projectPath = Split-Path -Parent $PSScriptRoot
$phpPath = Join-Path (Split-Path -Parent (Split-Path -Parent $projectPath)) 'php\php.exe'
if (-not (Test-Path -LiteralPath $phpPath)) {
    $phpPath = (Get-Command php -ErrorAction Stop).Source
}
Set-Location -LiteralPath $projectPath
& $phpPath (Join-Path $projectPath 'spark') greenpulse:notifications
exit $LASTEXITCODE
