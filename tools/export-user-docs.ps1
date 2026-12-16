# export-user-docs.ps1 — End-user + technical access/inbox guides as Word (.docx).
# Cover subtitle is driven by docs/docx/user-access-inbox-docs-version.json (see docs/17-…-Policy.md).
$ErrorActionPreference = 'Stop'
$root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
$docsDir = Join-Path $root 'docs'
$outDir  = Join-Path $docsDir 'docx'
$exporter = Join-Path $PSScriptRoot 'md-to-docx.php'
$manifestPath = Join-Path $outDir 'user-access-inbox-docs-version.json'

if (-not (Test-Path $outDir)) { New-Item -ItemType Directory -Path $outDir | Out-Null }
if (-not (Test-Path $manifestPath)) { throw "Missing version manifest: $manifestPath" }

$manifest = Get-Content -Raw -Path $manifestPath | ConvertFrom-Json
$ver = [string]$manifest.version
$released = [string]$manifest.released
$subtitle = "Version $ver · $released"

$pack = @(
    @{
        File = '15-MSS-CRM-End-User-Guide-Access-Inbox-SSO.md'
        Out  = '15-MSS-CRM-End-User-Guide-Access-Inbox-SSO.docx'
        Title = 'MSS-CRM — End-User Guide: Sign-in, Roles, Teams & Inbox'
        Subtitle = $subtitle
    },
    @{
        File = '16-MSS-CRM-Technical-Guide-Roles-Inbox-Provisioning.md'
        Out  = '16-MSS-CRM-Technical-Guide-Roles-Inbox-Provisioning.docx'
        Title = 'MSS-CRM — Technical Guide: Authentication, Provisioning, Inbox & Authorization'
        Subtitle = $subtitle
    }
)

foreach ($item in $pack) {
    $in = Join-Path $docsDir $item.File
    $out = Join-Path $outDir $item.Out
    if (-not (Test-Path $in)) { throw "Missing source: $in" }
    $args = @(
        "--in=$in",
        "--out=$out",
        "--title=$($item.Title)",
        "--subtitle=$($item.Subtitle)"
    )
    & php $exporter @args
    if ($LASTEXITCODE -ne 0) { throw "md-to-docx failed for $($item.File)" }
    Write-Host "Wrote $out ($subtitle)"
}

$combinedOut = Join-Path $outDir 'MSS-CRM-User-Access-Inbox-Guides.docx'
& php $exporter `
    --in=$(Join-Path $docsDir $pack[0].File) `
    --in=$(Join-Path $docsDir $pack[1].File) `
    --out=$combinedOut `
    --title='MSS-CRM — User & Technical Access Guides' `
    --subtitle="End-user + Technical · $subtitle"
if ($LASTEXITCODE -ne 0) { throw 'Combined docx export failed' }
Write-Host "Wrote $combinedOut ($subtitle)"
Write-Host "Manifest: user-access-inbox-docs-version.json v$ver"
Write-Host 'Done.'