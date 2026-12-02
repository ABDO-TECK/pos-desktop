[CmdletBinding()]
param(
    [Parameter(Mandatory)] [ValidateSet('Prepare', 'Sign')] [string] $Phase
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true

if (-not $IsWindows -or $env:GITHUB_ACTIONS -cne 'true' -or $env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or
    $env:GITHUB_REPOSITORY -cne 'ABDO-TECK/pos-desktop-updates') {
    throw 'Build and sign beta.2 only in the GitHub-hosted Windows release workflow.'
}
if ($env:SOURCE_SHA -cnotmatch '^[a-f0-9]{40}$' -or (git rev-parse HEAD) -cne $env:SOURCE_SHA) {
    throw 'The source checkout differs from the reviewed release SHA.'
}
if (($Phase -ceq 'Sign') -ne [bool]$env:UPDATE_PRIVATE_KEY) {
    throw 'The production signing key is required only during signing.'
}

$setupVersion = '0.0.14'
$sourceVersion = '0.0.15-beta.1'
$targetVersion = '0.0.15-beta.2'
$sourceTag = "v$sourceVersion"
$targetTag = "v$targetVersion"
$sourceCommit = '1cade27190cc7ed81456a86a174fc6f35f46ae62'
$setupCommit = 'cee698f8b5d2cb8577a485f9a07330184986e9a5'
$setupHash = 'd496b8224159cc29224b761334b57e64a699d380568a1fa408bf3958fb8fdc50'
$setupInventoryHash = '1d65fabbc8ec83c7786bb94fd530f587e5065a6bd0b78139ac4a4f63af7fa0fd'
$betaInventoryHash = 'ba6de0fb58dfd2acac121314c761eea797fb6b46871e2c48bf85d46339517cbe'
$metadata = Get-Content -LiteralPath 'version.json' -Raw | ConvertFrom-Json
$packageVersion = (Get-Content -LiteralPath 'package.json' -Raw | ConvertFrom-Json).version
if ($metadata.version -cne $targetVersion -or $metadata.application_version -cne $targetVersion -or
    $metadata.installer_version -cne $setupVersion -or $packageVersion -cne $setupVersion -or
    $metadata.channel -cne 'beta' -or $metadata.update_channel -cne 'beta' -or $metadata.release_type -cne 'delta' -or
    @($metadata.delta_baseline_tags).Count -ne 1 -or $metadata.delta_baseline_tags[0] -cne $sourceTag) {
    throw 'Expected beta.2 application metadata targeting the published beta.1 with the original Setup shell.'
}
git merge-base --is-ancestor $sourceCommit HEAD
$unexpected = @(git diff --name-only $sourceCommit HEAD -- electron build package.json package-lock.json scripts/desktop-runtime.json database)
if ($unexpected.Count) {
    throw "The candidate changes retained shell or data inputs: $($unexpected -join ', ')."
}

$sourceRepository = (Get-Location).Path
$baseline = Join-Path $env:RUNNER_TEMP 'setup14-shell'
$publishedSetup = Join-Path $baseline 'source'
$setupInventory = Join-Path $baseline 'deployment-inventory.json'
$labName = 'shell-release-a44773e9675841a3be53781c0c4d2ffb'
$lab = Join-Path $env:RUNNER_TEMP $labName
$betaAssets = Join-Path $lab 'beta1-assets'
$sourceRoot = Join-Path $lab 'source/installed-payload'
$targetRoot = Join-Path $lab 'target/win-unpacked'
$targetApp = Join-Path $targetRoot 'resources/app.asar.unpacked'
$installedSource = Join-Path $env:RUNNER_TEMP 'beta2-channel-source/installed'
$assets = Join-Path $sourceRepository 'release-assets'
$evidence = Join-Path $lab 'evidence'
$sourceContract = Join-Path $lab 'source-contract.json'
$targetContract = Join-Path $lab 'target-contract.json'
$forward = "transition-$setupVersion-to-beta-$sourceVersion"

function Get-Sha256([string] $Path) {
    (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant()
}

function Save-PinnedBetaAssets {
    $repository = 'ABDO-TECK/pos-desktop-updates'
    $headers = @{ Accept = 'application/vnd.github+json'; 'X-GitHub-Api-Version' = '2022-11-28' }
    if ($env:GH_TOKEN) { $headers.Authorization = "Bearer $env:GH_TOKEN" }
    $release = Invoke-RestMethod -Uri "https://api.github.com/repos/$repository/releases/tags/$sourceTag" -Headers $headers -TimeoutSec 40
    if ($release.id -ne 460797291 -or $release.draft -or -not $release.prerelease -or $release.tag_name -cne $sourceTag) {
        throw 'Expected the exact published beta.1 prerelease.'
    }
    $pinned = [ordered]@{
        'deployment-inventory.json' = $betaInventoryHash
        'channel-transitions.json' = '0e3618a219722502f43f8cc11f4c93e9595e0cdb9eaf437689e5ae9a8b52c1df'
        'channel-transitions.sig' = '5647f244bde6a293ea9f5582f8406de718018e4ffee2765674c44e16280f94a3'
        "$forward-delta.json" = 'a9f1cea2d61e8fdf595d75b8899a8dd4fa994a3b940358e3974967dfc4788464'
        "$forward-delta.sig" = '63f6578b2b9836060cbcd74dbfd3ac59a44d5f1539948823818ba5b1855a078b'
        "$forward-delta.zip" = 'e7d96987da2e65636ce8052a4d6e8b78bf6133a973273e1931a8a9478f553607'
        "$forward-full.json" = 'eb662a8e45bd6f0e2086ecb4df7a3e4e88cb140785b760fdc700f32a54722fc5'
        "$forward-full.sig" = '1febe0a24c4f637d7466252f3a3f78ce4f2235cdb6fa19ba31b57163eb3cfbfd'
        "$forward-full.zip" = '38a28fc01817d7acd15ac67b0bf99d2a82276865833e9760edbc1f7e913b4bf6'
    }
    foreach ($name in $pinned.Keys) {
        $url = "https://github.com/$repository/releases/download/$sourceTag/$name"
        $entry = @($release.assets | Where-Object { $_.name -ceq $name })
        $hash = $pinned[$name]
        if ($entry.Count -ne 1 -or $entry[0].digest -cne "sha256:$hash" -or
            $entry[0].browser_download_url -cne $url -or $entry[0].state -cne 'uploaded' -or $entry[0].size -le 0) {
            throw "Public beta.1 metadata differs for $name."
        }
        $destination = Join-Path $betaAssets $name
        Invoke-WebRequest -Uri $url -OutFile $destination -TimeoutSec 240
        if ((Get-Sha256 $destination) -cne $hash -or (Get-Item -LiteralPath $destination).Length -ne $entry[0].size) {
            throw "Public beta.1 asset differs from the pinned bytes: $name."
        }
    }
}

if ($Phase -ceq 'Prepare') {
    node scripts/release-metadata.mjs $targetTag
    node scripts/validate-release-source.mjs --mode working-tree
    npm --prefix frontend run typecheck
    npm run frontend:build
    npm run build:phar
    php scripts/verify-phar-runtime.php

    if (-not (Test-Path -LiteralPath $publishedSetup -PathType Container)) {
        & "$PSScriptRoot/verify-setup13-shell-baseline.ps1" -BinaryAcceptance
    }
    if ((Get-Sha256 (Join-Path $baseline 'POS-Desktop-Setup-0.0.14.exe')) -cne $setupHash -or
        (Get-Sha256 $setupInventory) -cne $setupInventoryHash) {
        throw 'The input Setup or deployment inventory differs from the pinned stable release.'
    }
    New-Item -ItemType Directory -Path $lab | Out-Null
    New-Item -ItemType Directory -Path $betaAssets, $evidence, (Split-Path $sourceRoot), (Split-Path $targetRoot) | Out-Null
    Copy-Item -LiteralPath $publishedSetup -Destination $sourceRoot -Recurse
    Save-PinnedBetaAssets
    php scripts/prepare-beta2-source.php $sourceRoot $setupInventory $betaAssets

    Copy-Item -LiteralPath $sourceRoot -Destination $targetRoot -Recurse
    $dist = (Resolve-Path -LiteralPath (Join-Path $targetApp 'frontend/dist')).Path
    $targetBoundary = (Resolve-Path -LiteralPath $targetRoot).Path.TrimEnd('\') + '\'
    if (-not $dist.StartsWith($targetBoundary, [StringComparison]::OrdinalIgnoreCase) -or
        ((Get-Item -LiteralPath $dist).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw 'The candidate frontend directory escapes the disposable target payload.'
    }
    Remove-Item -LiteralPath $dist -Recurse -Force
    Copy-Item -LiteralPath 'frontend/dist' -Destination $dist -Recurse
    foreach ($relative in @('version.json', 'backend/backend.phar')) {
        Copy-Item -LiteralPath $relative -Destination (Join-Path $targetApp $relative)
    }
    & (Join-Path $PSHOME 'pwsh.exe') -NoProfile -File "$PSScriptRoot/verify-setup13-shell-data.ps1" -Profile release -ReleaseLab $labName
    $signedContract = (Get-Content -LiteralPath (Join-Path $betaAssets "$forward-delta.json") -Raw | ConvertFrom-Json).data_compatibility
    $profile = Get-Content -LiteralPath $sourceContract -Raw | ConvertFrom-Json
    foreach ($field in @('format', 'metadata_migration', 'schema_sha256', 'ledger_sha256')) {
        if ($profile.$field -cne $signedContract.$field) { throw "The beta.1 database contract differs for $field." }
    }
    if ((Get-Sha256 $sourceContract) -cne (Get-Sha256 $targetContract)) {
        throw 'The actual packaged beta.1 and beta.2 database contracts differ.'
    }
    return
}

$privateKey = $env:UPDATE_PRIVATE_KEY
Remove-Item Env:UPDATE_PRIVATE_KEY
php scripts/verify-beta2-shell-inventory.php $installedSource $sourceRoot compare-source |
    Set-Content -LiteralPath (Join-Path $evidence 'installed-beta1-inventory.json') -Encoding utf8NoBOM

$keyPath = Join-Path $lab 'signing.pem'
$built = Join-Path $lab 'signed-packages'
$phpRoot = Join-Path $sourceRoot 'resources/portable/php'
$php = Join-Path $phpRoot 'php.exe'
$extensions = @('-n', '-d', "extension_dir=$phpRoot/ext", '-d', 'extension=openssl', '-d', 'extension=zip')
$sourceTrust = Join-Path $sourceRoot 'resources/app.asar.unpacked/backend/certs/update_public_key.pem'
$targetTrust = Join-Path $targetApp 'backend/certs/update_public_key.pem'
if ((Get-Sha256 $sourceTrust) -cne (Get-Sha256 $targetTrust)) { throw 'The production update trust differs between products.' }
$verifyTrust = @'
$private = openssl_pkey_get_private((string) file_get_contents($argv[1]));
$public = openssl_pkey_get_public((string) file_get_contents($argv[2]));
exit($private && $public && openssl_pkey_get_details($private)['key'] === openssl_pkey_get_details($public)['key'] ? 0 : 1);
'@
try {
    [IO.File]::WriteAllText($keyPath, $privateKey)
    & $php @extensions -r $verifyTrust -- $keyPath $sourceTrust
    & $php @extensions scripts/build-shell-delta.php --source-root $sourceRoot --target-root $targetRoot `
        --source-native-version $setupVersion --target-native-version $setupVersion `
        --source-data-contract $sourceContract --target-data-contract $targetContract `
        --private-key $keyPath --output-dir $built
} finally {
    if (Test-Path -LiteralPath $keyPath) { Remove-Item -LiteralPath $keyPath -Force }
}

$manifest = Join-Path $built 'shell-manifest.json'
php scripts/verify-beta2-shell-inventory.php $installedSource $manifest source |
    Set-Content -LiteralPath (Join-Path $evidence 'signed-source-inventory.json') -Encoding utf8NoBOM
php scripts/verify-beta2-shell-inventory.php $targetRoot $manifest target |
    Set-Content -LiteralPath (Join-Path $evidence 'signed-target-inventory.json') -Encoding utf8NoBOM
$canonicalNames = @('shell-manifest.json', 'shell-manifest.sig', 'shell-delta.zip')
$binaryNames = @('shell-binary.json', 'shell-binary.signature', 'shell-binary.bin')
foreach ($name in ($canonicalNames + $binaryNames)) {
    $file = Join-Path $built $name
    if (-not (Test-Path -LiteralPath $file -PathType Leaf) -or (Get-Item -LiteralPath $file).Length -le 0) {
        throw "The exact production pair failed to produce required release asset $name."
    }
}
$wholeBytes = (Get-Item -LiteralPath (Join-Path $built 'shell-delta.zip')).Length
$binaryBytes = ($binaryNames | ForEach-Object { (Get-Item -LiteralPath (Join-Path $built $_)).Length } | Measure-Object -Sum).Sum
if ($binaryBytes -ge $wholeBytes) { throw 'The signed binary transport is not smaller than the signed whole-file ZIP.' }
New-Item -ItemType Directory -Path $assets | Out-Null
foreach ($name in ($canonicalNames + $binaryNames)) {
    Copy-Item -LiteralPath (Join-Path $built $name) -Destination (Join-Path $assets $name)
}
php scripts/build-deployment-inventory.php "--root=$targetApp" "--source-root=$sourceRepository" "--output=$assets/deployment-inventory.json"

[ordered]@{
    format = 1
    tag = $targetTag
    source_repository = 'ABDO-TECK/pos-desktop'
    source_sha = $env:SOURCE_SHA
    baseline_beta_tag = $sourceTag
    baseline_beta_source_sha = $sourceCommit
    baseline_beta_inventory_sha256 = $betaInventoryHash
    setup_tag = "v$setupVersion"
    setup_source_sha = $setupCommit
    setup_sha256 = $setupHash
    setup_inventory_sha256 = $setupInventoryHash
    updates_workflow_sha = $env:GITHUB_SHA
    stage_run_id = $env:GITHUB_RUN_ID
} | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $assets 'source-provenance.json') -Encoding utf8NoBOM

[ordered]@{
    canonical_zip_bytes = $wholeBytes
    signed_binary_asset_bytes = $binaryBytes
    difference_bytes = $wholeBytes - $binaryBytes
} | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $evidence 'package-byte-counts.json') -Encoding utf8NoBOM
