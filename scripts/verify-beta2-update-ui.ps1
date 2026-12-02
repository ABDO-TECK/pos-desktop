[CmdletBinding()]
param(
    [Parameter(Mandatory)] [ValidateSet('source', 'staged', 'live')] [string] $Mode,
    [string] $CandidateAssets,
    [string] $SourceAssets
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
if (-not $IsWindows -or $env:GITHUB_ACTIONS -cne 'true' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted') {
    throw 'Run installed acceptance only on GitHub-hosted Windows Actions.'
}
if ($env:UPDATE_PRIVATE_KEY -or $env:SOURCE_PRIVATE_SIGNING_KEY) {
    throw 'Installed acceptance runs without access to update signing keys.'
}
if ($Mode -ceq 'staged' -and -not $CandidateAssets) {
    throw 'Staged acceptance requires the already signed candidate assets.'
}

$repository = 'ABDO-TECK/pos-desktop-updates'
$sourceTag = 'v0.0.15-beta.1'
$targetTag = 'v0.0.15-beta.2'
$sourceUrl = "https://github.com/$repository/releases/download/$sourceTag"
$pins = [ordered]@{
    'channel-transitions.json' = '0e3618a219722502f43f8cc11f4c93e9595e0cdb9eaf437689e5ae9a8b52c1df'
    'channel-transitions.sig' = '5647f244bde6a293ea9f5582f8406de718018e4ffee2765674c44e16280f94a3'
    'deployment-inventory.json' = 'ba6de0fb58dfd2acac121314c761eea797fb6b46871e2c48bf85d46339517cbe'
    'transition-0.0.14-to-beta-0.0.15-beta.1-delta.json' = 'a9f1cea2d61e8fdf595d75b8899a8dd4fa994a3b940358e3974967dfc4788464'
    'transition-0.0.14-to-beta-0.0.15-beta.1-delta.sig' = '63f6578b2b9836060cbcd74dbfd3ac59a44d5f1539948823818ba5b1855a078b'
    'transition-0.0.14-to-beta-0.0.15-beta.1-delta.zip' = 'e7d96987da2e65636ce8052a4d6e8b78bf6133a973273e1931a8a9478f553607'
    'transition-0.0.14-to-beta-0.0.15-beta.1-full.json' = 'eb662a8e45bd6f0e2086ecb4df7a3e4e88cb140785b760fdc700f32a54722fc5'
    'transition-0.0.14-to-beta-0.0.15-beta.1-full.sig' = '1febe0a24c4f637d7466252f3a3f78ce4f2235cdb6fa19ba31b57163eb3cfbfd'
    'transition-0.0.14-to-beta-0.0.15-beta.1-full.zip' = '38a28fc01817d7acd15ac67b0bf99d2a82276865833e9760edbc1f7e913b4bf6'
}
$source = Join-Path $env:RUNNER_TEMP "beta2-published-source-$Mode"
New-Item -ItemType Directory -Path $source | Out-Null
if ($SourceAssets) { $SourceAssets = (Resolve-Path -LiteralPath $SourceAssets).Path }
foreach ($name in $pins.Keys) {
    $destination = Join-Path $source $name
    if ($SourceAssets -and (Test-Path -LiteralPath (Join-Path $SourceAssets $name) -PathType Leaf)) {
        Copy-Item -LiteralPath (Join-Path $SourceAssets $name) -Destination $destination
    } else {
        Invoke-WebRequest -Uri "$sourceUrl/$name" -OutFile $destination -TimeoutSec 300 -MaximumRetryCount 2 -RetryIntervalSec 3
    }
    if ((Get-FileHash -LiteralPath $destination).Hash.ToLowerInvariant() -cne $pins[$name]) {
        throw "Beta 1 source asset differs from the pinned public release. Asset $name."
    }
}

if ($Mode -ceq 'live') {
    # Candidate evidence uses the four signed public sidecars and the public
    # release asset records. The application downloads its own inputs later.
    $suppliedAssets = $CandidateAssets
    $CandidateAssets = Join-Path $env:RUNNER_TEMP 'beta2-published-target'
    New-Item -ItemType Directory -Path $CandidateAssets | Out-Null
    $headers = @{ Accept = 'application/vnd.github+json' }
    if ($env:GH_TOKEN) { $headers.Authorization = "Bearer $env:GH_TOKEN" }
    $release = Invoke-RestMethod -Uri "https://api.github.com/repos/$repository/releases/tags/$targetTag" -Headers $headers -TimeoutSec 45
    if ($release.draft -or -not $release.prerelease -or $release.tag_name -cne $targetTag) {
        throw 'Expected the published Beta 2 prerelease.'
    }
    $small = @('shell-manifest.json', 'shell-manifest.sig', 'shell-binary.json', 'shell-binary.signature')
    $records = foreach ($name in ($small + 'shell-delta.zip' + 'shell-binary.bin')) {
        $asset = @($release.assets | Where-Object { $_.name -ceq $name })
        $url = "https://github.com/$repository/releases/download/$targetTag/$name"
        if ($asset.Count -ne 1 -or $asset[0].state -cne 'uploaded' -or $asset[0].size -le 0 -or
            $asset[0].digest -cnotmatch '^sha256:[a-f0-9]{64}$' -or $asset[0].browser_download_url -cne $url) {
            throw "Beta 2 public release metadata invalid for $name."
        }
        if ($name -cin $small) {
            $destination = Join-Path $CandidateAssets $name
            Invoke-WebRequest -Uri $url -OutFile $destination -TimeoutSec 90 -MaximumRetryCount 2 -RetryIntervalSec 3
            if ((Get-Item -LiteralPath $destination).Length -ne $asset[0].size -or
                'sha256:' + (Get-FileHash -LiteralPath $destination).Hash.ToLowerInvariant() -cne $asset[0].digest) {
                throw "Beta 2 public sidecar bytes differ from release metadata for $name."
            }
            if ($suppliedAssets -and (Get-FileHash -LiteralPath (Join-Path $suppliedAssets $name)).Hash -cne
                (Get-FileHash -LiteralPath $destination).Hash) {
                throw "Beta 2 public sidecar bytes differ from the accepted candidate for $name."
            }
        }
        [ordered]@{ id = $asset[0].id; name = $name; size = $asset[0].size; digest = $asset[0].digest; url = $url }
    }
    [ordered]@{ release_id = $release.id; tag = $targetTag; assets = @($records) } | ConvertTo-Json -Depth 5 |
        Set-Content -LiteralPath (Join-Path $CandidateAssets 'public-shell-assets.json') -Encoding utf8NoBOM
}

$parameters = @{ Mode = "beta2-$Mode"; ReleaseAssets = $source }
if ($CandidateAssets) { $parameters.CandidateAssets = $CandidateAssets }
& "$PSScriptRoot/verify-beta15-channel-ui.ps1" @parameters
