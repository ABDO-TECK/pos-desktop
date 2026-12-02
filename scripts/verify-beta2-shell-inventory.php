<?php
declare(strict_types=1);

use App\Services\ManifestSignatureService;
use App\Services\ProductInventoryService;
use App\Services\ShellDeltaFileTransactionService;
use App\Services\ShellDeltaManifestService;

if (PHP_OS_FAMILY !== 'Windows' || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted' || $argc !== 4) {
    throw new RuntimeException('Inspect the disposable installation on GitHub-hosted Windows Actions.');
}

require_once __DIR__ . '/../backend/vendor/autoload.php';

[$script, $root, $reference, $role] = $argv;
$temp = ProductInventoryService::resolveAbsolutePath((string) getenv('RUNNER_TEMP'));
$resolveLabRoot = static function (string $directory) use ($temp): string {
    $root = ProductInventoryService::resolveAbsolutePath($directory);
    if (!is_dir($root) || !str_starts_with(strtolower($root), strtolower($temp . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('Expected a disposable product under the Actions runner lab.');
    }
    return $root;
};
$root = $resolveLabRoot($root);
$inventory = new ProductInventoryService();
[$version, $native] = match ($role) {
    'source', 'compare-source' => ['0.0.15-beta.1', '0.0.14'],
    'target' => ['0.0.15-beta.2', '0.0.14'],
    default => throw new InvalidArgumentException('Use source, target, or compare-source as the inventory role.'),
};
$actual = $inventory->buildInventory($root, $native);
$actualDigest = ShellDeltaManifestService::canonicalInventoryDigest($actual);

if ($role === 'compare-source') {
    $expected = $inventory->buildInventory($resolveLabRoot($reference), $native);
    $expectedDigest = ShellDeltaManifestService::canonicalInventoryDigest($expected);
} else {
    $reference = ProductInventoryService::resolveAbsolutePath($reference);
    if (basename($reference) !== ShellDeltaManifestService::MANIFEST_ASSET) {
        throw new InvalidArgumentException('Expected a canonical shell manifest.');
    }
    $signature = ProductInventoryService::resolveConfinedPath(dirname($reference), ShellDeltaManifestService::SIGNATURE_ASSET);
    $trust = ProductInventoryService::resolveConfinedPath($root, 'resources/app.asar.unpacked/backend/certs/update_public_key.pem');
    $service = new ShellDeltaManifestService(
        new ManifestSignatureService($trust, discoverDefaultKeys: false, enableLogging: false),
    );
    $verified = $service->verify((string) file_get_contents($reference), (string) file_get_contents($signature));
    if (!$verified['ok']) {
        throw new RuntimeException('Format 2 signature or descriptor failed verification: ' . $verified['reason_code']);
    }
    $descriptor = $verified['descriptor'];
    ShellDeltaFileTransactionService::enforceCorePolicyConstraints($descriptor);
    if ($descriptor['from_version'] !== '0.0.15-beta.1' || $descriptor['from_native_version'] !== '0.0.14'
        || $descriptor['version'] !== '0.0.15-beta.2' || $descriptor['native_version'] !== '0.0.14'
        || $descriptor['from_channel'] !== 'beta' || $descriptor['channel'] !== 'beta'
        || $descriptor['source_inventory']['native_shell']['sha256'] !== $descriptor['target_inventory']['native_shell']['sha256']) {
        throw new RuntimeException('The signed descriptor changes the retained shell or lacks the expected application progression.');
    }
    $expected = $descriptor[$role . '_inventory'];
    $expectedDigest = $descriptor[$role . '_inventory_sha256'];
}

$report = [
    'role' => $role,
    'application_version' => $actual['version'],
    'native_inventory_version' => $actual['native_version'],
    'inventory_sha256' => $actualDigest,
    'expected_inventory_sha256' => $expectedDigest,
    'native_shell_sha256' => $actual['native_shell']['sha256'],
    'managed_files' => count($actual['files']),
    'digest_matches' => $actual['version'] === $version && hash_equals($expectedDigest, $actualDigest),
];
if (!$report['digest_matches']) {
    $report['missing_paths'] = array_slice(array_keys(array_diff_key($expected['files'], $actual['files'])), 0, 30);
    $report['added_paths'] = array_slice(array_keys(array_diff_key($actual['files'], $expected['files'])), 0, 30);
    $report['changed_paths'] = array_slice(array_keys(array_filter(
        array_intersect_key($actual['files'], $expected['files']),
        static fn (array $entry, string $path): bool => $entry !== $expected['files'][$path],
        ARRAY_FILTER_USE_BOTH,
    )), 0, 30);
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($report['digest_matches'] ? 0 : 1);
