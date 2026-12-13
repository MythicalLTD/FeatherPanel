param(
    [ValidateSet('stable', 'dev')]
    [string]$Channel = 'stable'
)

$ErrorActionPreference = 'Stop'

$architecture = [System.Runtime.InteropServices.RuntimeInformation]::OSArchitecture.ToString()
$rid = switch ($architecture) {
    'X64' { 'win-x64' }
    'Arm64' { 'win-arm64' }
    'X86' { 'win-x86' }
    default { throw "No FeatherCLI binary for Windows $architecture." }
}

if ($Channel -eq 'dev') {
    $commandName = 'feathercli-dev'
    $release = 'download/featherpanel-nightly'
} else {
    $commandName = 'feathercli'
    $release = 'latest/download'
}

$binDir = Join-Path $env:LOCALAPPDATA 'FeatherCLI\bin'
New-Item -ItemType Directory -Force -Path $binDir | Out-Null
$destination = Join-Path $binDir "$commandName.exe"
$download = Join-Path $binDir ([System.IO.Path]::GetRandomFileName())

try {
    Invoke-WebRequest -UseBasicParsing -Uri "https://github.com/mythicalltd/featherpanel/releases/$release/feathercli-$rid.exe" -OutFile $download
    Move-Item -LiteralPath $download -Destination $destination -Force
} finally {
    if (Test-Path -LiteralPath $download) { Remove-Item -LiteralPath $download }
}

$userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
$entries = @($userPath -split ';' | Where-Object { $_ })
if ($entries -notcontains $binDir) {
    [Environment]::SetEnvironmentVariable('Path', (($entries + $binDir) -join ';'), 'User')
}
if (($env:Path -split ';') -notcontains $binDir) {
    $env:Path = "$env:Path;$binDir"
}

Write-Output "Installed $commandName at $destination."
