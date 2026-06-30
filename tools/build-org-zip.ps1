# Build WordPress.org submission zip (FREE edition only).
# Do NOT upload adct-license-hub/public/releases/adct-llms-index.zip — that is the commercial build.
# Usage: .\tools\build-org-zip.ps1

param(
    [string]$Version = (Select-String -Path (Join-Path $PSScriptRoot "..\adct-llm-index.php") -Pattern "define\(\s*'ADCT_LLMS_VERSION',\s*'([^']+)'" | ForEach-Object { $_.Matches.Groups[1].Value })
)

$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent $PSScriptRoot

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

$OrgSlug = "adct-llm-index"
$OutDir = Join-Path $Root "dist"
$Staging = Join-Path $env:TEMP "adct-llms-org-staging"
$StagingPlugin = Join-Path $Staging $OrgSlug
$ZipPath = Join-Path $OutDir "$OrgSlug-$Version-wporg.zip"
$MainFile = "$OrgSlug.php"

Write-Host "Building WordPress.org zip: $OrgSlug-$Version-wporg.zip"
Write-Host "  (excludes commercial/, tools/, and all hidden dotfiles)"

if (Test-Path $Staging) { Remove-Item -Recurse -Force $Staging }
New-Item -ItemType Directory -Path $StagingPlugin -Force | Out-Null

robocopy $Root $StagingPlugin /E /XD .git tools commercial dist /XF *.zip build-release-zip.ps1 build-org-zip.ps1 adct-llms-index.php .distignore .gitignore /NFL /NDL /NJH /NJS /nc /ns /np | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed with exit code $LASTEXITCODE" }

Get-ChildItem -Path $StagingPlugin -Force -File | Where-Object { $_.Name.StartsWith('.') } | Remove-Item -Force
Get-ChildItem -Path $StagingPlugin -Force -Directory | Where-Object { $_.Name.StartsWith('.') } | Remove-Item -Recurse -Force

if (-not (Test-Path (Join-Path $StagingPlugin $MainFile))) {
    throw "Missing main plugin file: $MainFile"
}

New-Item -ItemType Directory -Path $OutDir -Force | Out-Null
if (Test-Path $ZipPath) { Remove-Item -Force $ZipPath }

Write-ZipWithForwardSlashes -SourceDirectory $StagingPlugin -DestinationZip $ZipPath -EntryPrefix $OrgSlug

$uploadZip = Join-Path $OutDir "$OrgSlug.zip"
$stagingFlat = Join-Path $env:TEMP "adct-llms-playground-flat"
if (Test-Path $stagingFlat) { Remove-Item -Recurse -Force $stagingFlat }
New-Item -ItemType Directory -Path $stagingFlat -Force | Out-Null
robocopy $StagingPlugin $stagingFlat /E /NFL /NDL /NJH /NJS /nc /ns /np | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy flat staging failed with exit code $LASTEXITCODE" }
Write-ZipWithForwardSlashes -SourceDirectory $stagingFlat -DestinationZip $uploadZip
Remove-Item -Recurse -Force $stagingFlat
Remove-Item -Recurse -Force $Staging

$z = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
foreach ($entry in $z.Entries) {
    if ($entry.FullName -match '\\') {
        $z.Dispose()
        throw "Org zip verification failed: backslash in path $($entry.FullName)"
    }
    $name = $entry.FullName
    if ($name -match '^(commercial|tools)/' -or $name -match '/commercial/' -or $name -match '/tools/') {
        $z.Dispose()
        throw "Org zip verification failed: forbidden path $name"
    }
    $base = Split-Path -Leaf $name
    if ($base.StartsWith('.')) {
        $z.Dispose()
        throw "Org zip verification failed: hidden file $name"
    }
    if ($name -match 'class-adct-llms-updater\.php$') {
        $z.Dispose()
        throw "Org zip verification failed: custom updater must not be included ($name)"
    }
}
$mainEntry = $z.Entries | Where-Object { $_.FullName -eq "$OrgSlug/$MainFile" }
if (-not $mainEntry) {
    $z.Dispose()
    throw "Org zip verification failed: missing $OrgSlug/$MainFile"
}
$z.Dispose()

Write-Host ""
Write-Host "SUCCESS - upload THIS file to WordPress.org:"
Write-Host "  $ZipPath"
Write-Host ""
Write-Host "For Playground / manual upload on a CLEAN site (no existing $OrgSlug folder):"
Write-Host "  $uploadZip  (flat archive; filename must match slug so folder is $OrgSlug)"
Write-Host ""
Write-Host "After upload, the path MUST be:"
Write-Host "  wp-content/plugins/adct-llm-index/adct-llm-index.php"
Write-Host ""
Write-Host "WRONG (nested unzip):"
Write-Host "  wp-content/plugins/adct-llm-index/adct-llm-index/adct-llm-index.php"
Write-Host ""
Write-Host "Do NOT upload the commercial zip from license hub releases folder."
