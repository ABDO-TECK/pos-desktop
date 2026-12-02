<?php
declare(strict_types=1);

use App\Services\ChannelTransitionManifestService;
use App\Services\ChannelTransitionReceiptService;
use App\Services\DeltaUpdateService;
use App\Services\ManifestSignatureService;
use App\Services\ProductInventoryService;
use App\Services\UpdateManifestService;

if (PHP_OS_FAMILY !== 'Windows' || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted' || $argc !== 4) {
    throw new RuntimeException('Reconstruct beta.1 only on GitHub-hosted Windows Actions.');
}

require_once __DIR__ . '/../backend/vendor/autoload.php';
require_once __DIR__ . '/deployment-inventory.php';

[$script, $coldInstall, $setupInventory, $assets] = $argv;
$coldInstall = ProductInventoryService::resolveAbsolutePath($coldInstall);
$temp = ProductInventoryService::resolveAbsolutePath((string) getenv('RUNNER_TEMP'));
if (!str_starts_with(strtolower($coldInstall), strtolower($temp . DIRECTORY_SEPARATOR))) {
    throw new RuntimeException('Expected a disposable source product inside the Actions lab.');
}

$root = $coldInstall . '/resources/app.asar.unpacked';
$assets = ProductInventoryService::resolveAbsolutePath($assets);
$read = static function (string $name): string {
    $raw = file_get_contents($name);
    if ($raw === false || $raw === '') {
        throw new RuntimeException('Could not read ' . basename($name) . '.');
    }
    return $raw;
};
$setupRaw = $read($setupInventory);
$betaRaw = $read($assets . '/deployment-inventory.json');
$source = json_decode($setupRaw, true, 64, JSON_THROW_ON_ERROR);
$target = json_decode($betaRaw, true, 64, JSON_THROW_ON_ERROR);
$receipt = new ChannelTransitionReceiptService($root, dirname($coldInstall));
if (!$receipt->verifyFiles($source, []) || deploymentFiles($root) !== $source['files']) {
    throw new RuntimeException('The cold Setup payload differs from its published application inventory.');
}

$shell = [];
foreach (['POS Desktop.exe', 'resources/app.asar'] as $relative) {
    $shell[$relative] = hash_file('sha256', ProductInventoryService::resolveConfinedPath($coldInstall, $relative));
}
$shellDigest = hash('sha256', json_encode($shell, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
$verifier = new ChannelTransitionManifestService(new ManifestSignatureService(
    $root . '/backend/certs/update_public_key.pem',
    discoverDefaultKeys: false,
    enableLogging: false,
));
$carrier = ['tag_name' => 'v0.0.15-beta.1', 'draft' => false];
$index = $verifier->verifyIndex(
    $read($assets . '/channel-transitions.json'),
    $read($assets . '/channel-transitions.sig'),
    $carrier,
);
if (!$index['ok']) {
    throw new RuntimeException('Published transition index: ' . $index['reason_code']);
}

$name = 'transition-0.0.14-to-beta-0.0.15-beta.1-delta';
$raw = $read($assets . '/' . $name . '.json');
$matching = array_values(array_filter(
    $index['index']['entries'],
    static fn (array $entry): bool => $entry['descriptor'] === $name . '.json',
));
if (count($matching) !== 1 || $matching[0]['signature'] !== $name . '.sig'
    || $matching[0]['descriptor_sha256'] !== hash('sha256', $raw)) {
    throw new RuntimeException('The published transition index does not bind the pinned descriptor.');
}
$result = $verifier->verify($raw, $read($assets . '/' . $name . '.sig'), $carrier, [
    'version' => '0.0.14',
    'channel' => 'stable',
    'shell_sha256' => $shellDigest,
    'inventory_sha256' => hash('sha256', $setupRaw),
    'inventory' => $source,
], [
    'version' => '0.0.15-beta.1',
    'channel' => 'beta',
    'repo' => 'pos-desktop-updates',
    'tag' => 'v0.0.15-beta.1',
    'inventory_sha256' => hash('sha256', $betaRaw),
    'inventory' => $target,
]);
if (!$result['ok']) {
    throw new RuntimeException('Published beta.1 transition: ' . $result['reason_code']);
}

$descriptor = $result['descriptor'];
$package = $descriptor['package'];
$zipPath = ProductInventoryService::resolveConfinedPath($assets, $name . '.zip');
if ($descriptor['type'] !== 'delta' || $package['asset'] !== $name . '.zip'
    || $package['size'] !== filesize($zipPath) || $package['sha256'] !== hash_file('sha256', $zipPath)) {
    throw new RuntimeException('The public beta.1 transition ZIP differs from the signed package.');
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('The public beta.1 transition ZIP cannot be read.');
}
try {
    $members = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $members[] = $zip->getNameIndex($i);
    }
    $expectedMembers = array_column($descriptor['files'], 'path');
    sort($members, SORT_STRING);
    sort($expectedMembers, SORT_STRING);
    if ($members !== $expectedMembers) {
        throw new RuntimeException('The beta.1 ZIP members differ from the signed delta inventory.');
    }
} finally {
    $zip->close();
}

$policy = new UpdateManifestService();
$staging = dirname($coldInstall) . '/transition-payload';
if (!mkdir($staging, 0700)) {
    throw new RuntimeException('Could not create cold transition staging.');
}
$extracted = (new DeltaUpdateService($policy, $root, dirname($coldInstall)))->extractZipToStaging($zipPath, $staging);
if (!$extracted['ok'] || !$policy->verifyStagedFiles($staging, $descriptor['files'])['ok']) {
    throw new RuntimeException('Extracted beta.1 artifacts failed signed verification.');
}
foreach ($descriptor['files'] as $file) {
    $relative = $file['path'];
    $stagedFile = ProductInventoryService::resolveConfinedPath($staging, $relative);
    $destination = ProductInventoryService::resolveConfinedPath($root, $relative, false);
    $parent = dirname($destination);
    if ((!is_dir($parent) && !mkdir($parent, 0700, true)) || !copy($stagedFile, $destination)) {
        throw new RuntimeException("Could not overlay beta.1 artifact {$relative}.");
    }
}
foreach ($descriptor['deleted_files'] as $relative) {
    $destination = ProductInventoryService::resolveConfinedPath($root, $relative);
    if (!unlink($destination)) {
        throw new RuntimeException("Could not remove signed predecessor artifact {$relative}.");
    }
}
if (!$receipt->verifyFiles($target, $descriptor['deleted_files']) || deploymentFiles($root) !== $target['files']) {
    throw new RuntimeException('Reconstructed beta.1 differs from the published target inventory.');
}

echo 'Reconstructed published beta.1 from the pinned Setup and signed forward transition.', PHP_EOL;
