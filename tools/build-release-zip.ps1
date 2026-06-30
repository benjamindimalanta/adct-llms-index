# Build adct-llms-index zip for License Hub /releases/
# Usage: .\tools\build-release-zip.ps1

param(
    [string]$Version = (Select-String -Path (Join-Path $PSScriptRoot "..\adct-llm-index.php") -Pattern "define\(\s*'ADCT_LLMS_VERSION',\s*'([^']+)'" | ForEach-Object { $_.Matches.Groups[1].Value })
)

$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent $PSScriptRoot
$PluginDir = $Root
$OutDir = Join-Path (Split-Path -Parent $Root) "adct-license-hub\public\releases"
$Staging = Join-Path $env:TEMP "adct-llms-zip-staging"
$StagingPlugin = Join-Path $Staging "adct-llms-index"
$VersionedZip = Join-Path $OutDir "adct-llms-index-$Version.zip"
$CanonicalZip = Join-Path $OutDir "adct-llms-index.zip"
$Slug = "adct-llms-index"

function Write-ZipWithForwardSlashes {
    param(
        [Parameter(Mandatory = $true)][string]$SourceDirectory,
        [Parameter(Mandatory = $true)][string]$DestinationZip,
        [string]$EntryPrefix = ""
    )

    if (Test-Path $DestinationZip) {
        Remove-Item -Force $DestinationZip
    }

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem

    $zip = [System.IO.Compression.ZipFile]::Open(
        $DestinationZip,
        [System.IO.Compression.ZipArchiveMode]::Create
    )

    try {
        Get-ChildItem -Path $SourceDirectory -Recurse -File | ForEach-Object {
            $relative = $_.FullName.Substring($SourceDirectory.Length).TrimStart('\', '/').Replace('\', '/')
            if ($EntryPrefix) {
                $relative = ($EntryPrefix.TrimEnd('/') + '/' + $relative)
            }
            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $zip,
                $_.FullName,
                $relative,
                [System.IO.Compression.CompressionLevel]::Optimal
            ) | Out-Null
        }
    }
    finally {
        $zip.Dispose()
    }
}

if (-not (Test-Path $PluginDir)) {
    throw "Plugin folder not found: $PluginDir"
}

Write-Host "Building adct-llms-index-$Version.zip from $PluginDir"
Write-Host "  (forward-slash paths only; includes commercial/)"

if (Test-Path $Staging) { Remove-Item -Recurse -Force $Staging }
New-Item -ItemType Directory -Path $StagingPlugin -Force | Out-Null

robocopy $PluginDir $StagingPlugin /E /XD .git tools dist /XF *.zip build-org-zip.ps1 build-release-zip.ps1 adct-llm-index.php /NFL /NDL /NJH /NJS /nc /ns /np | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed with exit code $LASTEXITCODE" }

$OrgMain = Join-Path $Root "adct-llm-index.php"
$HubMain = Join-Path $StagingPlugin "adct-llms-index.php"
Copy-Item -Path $OrgMain -Destination $HubMain -Force

New-Item -ItemType Directory -Path $OutDir -Force | Out-Null
foreach ($zip in @($VersionedZip, $CanonicalZip)) {
    if (Test-Path $zip) { Remove-Item -Force $zip }
}

Write-ZipWithForwardSlashes -SourceDirectory $StagingPlugin -DestinationZip $VersionedZip -EntryPrefix $Slug
Copy-Item $VersionedZip $CanonicalZip -Force
Remove-Item -Recurse -Force $Staging

Add-Type -AssemblyName System.IO.Compression.FileSystem
$z = [System.IO.Compression.ZipFile]::OpenRead($CanonicalZip)

$required = @(
    "$Slug/$Slug.php",
    "$Slug/commercial/bootstrap.php",
    "$Slug/commercial/class-adct-llms-license.php",
    "$Slug/commercial/class-adct-llms-updater.php",
    "$Slug/includes/class-adct-llms-install-repair.php"
)

foreach ($path in $required) {
    $found = $z.Entries | Where-Object { ($_.FullName -replace '\\', '/') -eq $path }
    if (-not $found) {
        $z.Dispose()
        throw "Zip verification failed: missing $path"
    }
}

$forbiddenNested = "$Slug/$Slug/$Slug.php"
foreach ($entry in $z.Entries) {
    $name = $entry.FullName -replace '\\', '/'
    if ($name -match '\\') {
        $z.Dispose()
        throw "Zip verification failed: backslash in path $name"
    }
    if ($name -eq $forbiddenNested -or $name -like "$Slug/$Slug/*") {
        $z.Dispose()
        throw "Zip verification failed: nested folder path $name"
    }
}

$z.Dispose()

Write-Host ""
Write-Host "SUCCESS - commercial release zip:"
Write-Host "  $CanonicalZip"
Write-Host ""
Write-Host "Path inside zip MUST be: $Slug/$Slug.php"
Write-Host "Next: bump lib/update-manifest.ts, deploy adct-license-hub to Vercel"
