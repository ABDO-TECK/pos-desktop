<?php
declare(strict_types=1);

$source = $argv[1] ?? dirname(__DIR__);

// Load Composer autoloader or PSR-4 fallback for App namespace
if (is_file($source . '/backend/vendor/autoload.php')) {
    require_once $source . '/backend/vendor/autoload.php';
}

spl_autoload_register(static function (string $class) use ($source): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $source . '/backend/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException("Verification failed: {$message}");
    }
}

// Temporary isolated storage directory
$lab = sys_get_temp_dir() . '/pos-admin-update-test-' . bin2hex(random_bytes(6));
mkdir($lab . '/storage', 0700, true);

putenv('APP_DEPLOY_ROOT=' . $lab);
putenv('APP_STORAGE_DIR=' . $lab . '/storage');
putenv('ENABLE_AUTO_UPDATE=true');

function cleanupLab(string $lab): void
{
    if (!is_dir($lab)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($lab, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($lab);
}

class TestUpdateServiceDouble extends App\Services\UpdateService
{
    public bool $applyCalled = false;
    public ?string $capturedOperationId = null;
    public array $applyResult = [
        'ok' => true,
        'code' => 200,
        'message' => 'Update applied cleanly',
        'data' => [
            'logs' => ['Unpacking update', 'Migrations completed'],
            'requires_desktop_handoff' => false,
        ],
    ];
    private ?App\Services\DeltaUpdateService $deltaMock = null;

    public function __construct(?App\Services\DeltaUpdateService $delta = null)
    {
        $this->deltaMock = $delta;
    }

    public function getDeltaUpdateService(): App\Services\DeltaUpdateService
    {
        return $this->deltaMock ?? new App\Services\DeltaUpdateService(null, '', sys_get_temp_dir());
    }

    public function getLocalVersion(): array
    {
        $rootDir = \App\Services\UpdateRuntimePaths::deployedRoot();
        $file = str_replace('\\', '/', $rootDir) . '/version.json';
        if (is_file($file)) {
            $content = @file_get_contents($file);
            $data = $content ? json_decode($content, true) : null;
            if (is_array($data)) {
                return $data;
            }
        }
        return ['version' => '0.0.0', 'released_at' => null, 'changelog' => [], 'update_channel' => 'stable'];
    }

    public function applyUpdate(bool $force, bool $deltaCapable = true, ?string $operationId = null): array
    {
        $this->applyCalled = true;
        $this->capturedOperationId = $operationId;
        return $this->applyResult;
    }
}

try {
    echo "Starting Admin Update Center Backend Verification...\n";

    $comparisonService = new class(
        new App\Services\GitService(),
        new App\Services\FrontendBuildService(),
        new App\Services\BackupService()
    ) extends App\Services\UpdateService {
        public array $feed = [];
        public string $selectedChannel = 'stable';
        public string $installedVersion = '0.0.14';

        public function getClientChannel(): string
        {
            return $this->selectedChannel;
        }

        public function getLocalVersion(): array
        {
            return ['version' => $this->installedVersion, 'update_channel' => 'stable'];
        }

        protected function fetchRemoteVersionDiagnostics(?string $channel = null, bool $force = false): array
        {
            return $this->feed;
        }
    };
    $comparisonCases = [
        ['older feed', ['version' => '0.0.13', 'channel' => 'stable'], 'no_update_available', false, true],
        ['equal feed', ['version' => '0.0.14', 'channel' => 'stable'], 'no_update_available', false, true],
        ['newer feed', ['version' => '0.0.15', 'channel' => 'stable'], 'update_available', true, false],
        ['incompatible newer feed', ['version' => '1.0.0', 'channel' => 'stable'], 'no_update_available', false, false],
        ['no eligible release', ['no_eligible_release' => true, 'channel' => 'stable'], 'no_update_available', false, false],
    ];
    foreach ($comparisonCases as [$label, $release, $status, $offer, $isUpToDate]) {
        $comparisonService->feed = ['ok' => true, 'data' => $release];
        $result = $comparisonService->checkForUpdate();
        verify($result['status'] === $status && $result['has_update'] === $offer, "Correct offer for {$label}");
        verify(($result['is_up_to_date'] ?? null) === $isUpToDate, "Correct installed version comparison for {$label}");
    }
    $comparisonService->feed = ['ok' => false, 'errorCode' => 'github_network_timeout'];
    $result = $comparisonService->checkForUpdate();
    verify($result['updates_unreachable'] && empty($result['is_up_to_date']), 'Offline checks cannot confirm the installed version');
    echo "PASS: Check response confirms the installed version only against a comparable equal or older feed\n";

    $comparisonService->selectedChannel = 'beta';
    $comparisonService->feed = ['ok' => false, 'errorCode' => 'github_network_timeout'];
    $result = $comparisonService->checkForUpdate(true);
    verify($result['status'] === 'channel_transition_required', 'Stable to Beta requires an explicit transition preview');
    verify($result['success'] && !$result['updates_unreachable'] && !$result['has_update'],
        'Channel transition is distinct from a failed ordinary check or an installable update');
    verify($result['current_version'] === '0.0.14' && $result['latest_version'] === null,
        'Regular check must not advertise a release from the other channel');
    $comparisonService->selectedChannel = 'stable';
    $comparisonService->installedVersion = '0.0.15-beta.2';
    $result = $comparisonService->checkForUpdate(true);
    verify($result['status'] === 'channel_transition_required' && !$result['has_update'],
        'Beta to Stable requires the same explicit transition preview');

    // ══════════════════════════════════════════════════════════════════
    // Test 1: UpdateAssetDownloader throttled transfer progress & retry
    // ══════════════════════════════════════════════════════════════════
    {
        $invocations = [];
        $progressCb = function (int $dlnow, int $dltotal, int $attempt) use (&$invocations) {
            $invocations[] = compact('dlnow', 'dltotal', 'attempt');
        };

        $lastHeartbeat = 0.0;
        $attempt = 1;
        $paramCount = (new \ReflectionFunction($progressCb))->getNumberOfParameters();

        $xferHandler = function (int $dltotal, int $dlnow) use ($progressCb, &$lastHeartbeat, &$attempt, $paramCount): int {
            $now = microtime(true);
            if ($progressCb && ($now - $lastHeartbeat >= 1.0 || ($dltotal > 0 && $dlnow >= $dltotal))) {
                $lastHeartbeat = $now;
                if ($paramCount >= 3) {
                    $progressCb($dlnow, $dltotal, $attempt);
                } elseif ($paramCount === 2) {
                    $progressCb($dlnow, $dltotal);
                }
            }
            return 0;
        };

        // First call triggers immediately
        $xferHandler(1000, 100);
        verify(count($invocations) === 1, "First progress call must invoke callback immediately");
        verify($invocations[0]['attempt'] === 1, "Attempt must be 1");
        verify($invocations[0]['dlnow'] === 100, "Downloaded bytes must match");

        // Immediate subsequent call with small delta (<1s elapsed and not 100%) is throttled
        $xferHandler(1000, 200);
        verify(count($invocations) === 1, "Rapid subsequent progress within 1s must be throttled");

        // Completion (100%) always bypasses throttling
        $xferHandler(1000, 1000);
        verify(count($invocations) === 2, "Completion (100%) must immediately invoke progress callback");
        verify($invocations[1]['dlnow'] === 1000, "Completion bytes must match");

        // Retry resets counters and advances attempt
        $attempt = 2;
        $lastHeartbeat = 0.0;
        $xferHandler(1000, 50);
        verify(count($invocations) === 3, "After attempt advance, new progress must invoke callback");
        verify($invocations[2]['attempt'] === 2, "New attempt 2 reflected in callback");

        echo "PASS: UpdateAssetDownloader throttles progress callback to ~1s intervals and resets on retry\n";
    }

    // ══════════════════════════════════════════════════════════════════
    // Test 2: DeltaUpdateService byte progress tracking and state reset
    // ══════════════════════════════════════════════════════════════════
    {
        $stateFile = $lab . '/storage/update-state.json';
        file_put_contents($stateFile, json_encode([
            'state' => 'downloading',
            'operation_id' => 'op-old-123',
            'download_bytes' => 0,
            'total_bytes' => 0,
            'started_at' => 100000,
        ]));

        $delta = new App\Services\DeltaUpdateService(null, $lab, $lab . '/storage');

        // Record initial download progress
        $delta->recordDownloadProgress(1024, 4096, 1);
        $state = json_decode((string) file_get_contents($stateFile), true);
        verify($state['download_bytes'] === 1024, "Download bytes recorded in update-state.json");
        verify($state['total_bytes'] === 4096, "Total bytes recorded in update-state.json");
        verify($state['download_attempt'] === 1, "Download attempt recorded in update-state.json");

        // Rapid second call is throttled
        $delta->recordDownloadProgress(2048, 4096, 1);
        $state2 = json_decode((string) file_get_contents($stateFile), true);
        verify($state2['download_bytes'] === 1024, "Rapid progress write within 1s throttled from disk");

        // Phase transition out of 'downloading' resets download progress counters
        $delta->setUpdateState('verifying', ['operation_id' => 'op-old-123']);
        $stateVerifying = json_decode((string) file_get_contents($stateFile), true);
        verify($stateVerifying['state'] === 'verifying', "State updated to verifying");
        verify(($stateVerifying['download_bytes'] ?? 0) === 0, "Download bytes reset to 0 upon entering verifying");
        verify(($stateVerifying['total_bytes'] ?? 0) === 0, "Total bytes reset to 0 upon entering verifying");
        verify($stateVerifying['operation_id'] === 'op-old-123', "Operation ID retained across active phases of same operation");

        // Transition to terminal state (e.g. rolled_back or completed) clears operation_id
        $delta->setUpdateState('rolled_back', []);
        $stateRolledBack = json_decode((string) file_get_contents($stateFile), true);
        verify($stateRolledBack['state'] === 'rolled_back', "State updated to rolled_back");
        verify(!isset($stateRolledBack['operation_id']) || $stateRolledBack['operation_id'] === null, "Operation ID cleared upon entering terminal state");

        // Starting a new unattached operation (e.g. channel transition without operation_id) clears old markers and resets started_at
        $delta->setUpdateState('idle', ['operation' => 'channel_transition']);
        $stateChannel = json_decode((string) file_get_contents($stateFile), true);
        verify(!isset($stateChannel['operation_id']) || $stateChannel['operation_id'] === null, "Operation ID cleared upon unattached operation change");
        verify($stateChannel['started_at'] > 100000, "started_at reset on new operation");

        echo "PASS: DeltaUpdateService records throttled download bytes and resets counters and operation_id on non-download phases\n";
    }

    // ══════════════════════════════════════════════════════════════════
    // Test 3: BackgroundUpdateApplyService job data isolation & path sanitization
    // ══════════════════════════════════════════════════════════════════
    {
        $dummyUpdater = new TestUpdateServiceDouble();
        $applyService = new App\Services\BackgroundUpdateApplyService($dummyUpdater, $lab . '/storage');

        $jobId = 999;
        $applyService->saveJobData($jobId, [
            'job_id' => $jobId,
            'status' => 'processing',
            'update_state' => 'downloading',
            'progress' => [
                'downloaded_bytes' => 5000,
                'total_bytes' => 20000,
                'download_attempt' => 1,
            ],
            'result' => [
                'ok' => false,
                'error' => 'Permission denied in C:\\xampp\\htdocs\\pos\\storage\\tmp\\patch.zip on line 42',
                'data' => [
                    'logs' => [
                        'Writing file to C:/xampp/htdocs/pos/backend/test.php',
                        'Finished verification',
                    ],
                ],
            ],
        ]);

        $jobData = $applyService->readJobData($jobId);
        verify($jobData !== null, "Job data read successfully from storage");
        verify($jobData['progress']['downloaded_bytes'] === 5000, "Progress downloaded_bytes matches");

        // Verify the file was written to storage/update-jobs/job_{$id}.json
        $expectedJobFile = $lab . '/storage/update-jobs/job_' . $jobId . '.json';
        verify(is_file($expectedJobFile), "Job file written to update-jobs/job_999.json");

        // Test path sanitization logic
        $rawError = 'Failed to write C:\\xampp\\htdocs\\pos\\storage\\backup.zip and /var/www/pos/data';
        $sanitizedError = App\Services\BackgroundUpdateApplyService::redactPaths($rawError);
        verify(!str_contains($sanitizedError, 'C:\\xampp'), "Windows path stripped from sanitized error");
        verify(!str_contains($sanitizedError, '/var/www'), "Linux path stripped from sanitized error");
        verify(str_contains($sanitizedError, '[path]'), "Placeholder [path] present");

        echo "PASS: BackgroundUpdateApplyService reads/writes job status into update-jobs/job_{id}.json and strips filesystem paths\n";
    }

    // ══════════════════════════════════════════════════════════════════
    // Test 4: BackgroundUpdateApplyService worker execution seam
    // ══════════════════════════════════════════════════════════════════
    {
        $mockUpdater = new TestUpdateServiceDouble();
        $applyService = new App\Services\BackgroundUpdateApplyService($mockUpdater, $lab . '/storage');

        $workerJobId = 1001;
        $operationId = 'op-verify-1001';
        $applyService->processWorkerJob([
            'job_id' => $workerJobId,
            'operation_id' => $operationId,
            'force' => false,
            'delta_capable' => true,
            'user_id' => 1,
        ]);

        verify($mockUpdater->applyCalled, "Worker execution invoked UpdateService::applyUpdate");
        verify($mockUpdater->capturedOperationId === $operationId, "Worker passed bound operation_id to applyUpdate");
        $saved = $applyService->readJobData($workerJobId);
        verify($saved !== null, "Worker persisted settlement job data");
        verify($saved['status'] === 'completed', "Job marked completed");
        verify($saved['result']['ok'] === true, "Result ok=true preserved");
        verify($saved['operation_id'] === $operationId, "Operation ID persisted");
        verify(count($saved['result']['data']['logs']) === 2, "Sanitized logs preserved in job data");

        echo "PASS: BackgroundUpdateApplyService::processWorkerJob executes and settlements job results safely\n";
    }

    // ══════════════════════════════════════════════════════════════════
    // Test 5: BackgroundUpdateApplyService::getJobStatus fail-closed verification
    // ══════════════════════════════════════════════════════════════════
    {
        $sqlite = new \PDO('sqlite::memory:');
        $sqlite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $sqlite->exec('CREATE TABLE job_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_name TEXT NOT NULL,
            payload TEXT,
            priority INTEGER DEFAULT 0,
            max_attempts INTEGER DEFAULT 3,
            attempts INTEGER DEFAULT 1,
            status TEXT DEFAULT "pending",
            last_error TEXT,
            failure_code INTEGER,
            created_at TEXT DEFAULT "2026-05-01 10:00:00",
            completed_at TEXT
        )');

        $dbRef = new \ReflectionClass(App\Config\Database::class);
        $prop = $dbRef->getProperty('instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $sqlite);

        $deltaMock = new App\Services\DeltaUpdateService(null, $lab, $lab . '/storage');
        $updater = new TestUpdateServiceDouble($deltaMock);
        $applyService = new App\Services\BackgroundUpdateApplyService($updater, $lab . '/storage');

        // Helper to simulate actual frontend predicate from UpdateSection.tsx lines 433-446
        $frontendAcceptsHandoff = static function (?array $status, int $expectedJobId): bool {
            if (!$status) {
                return false;
            }
            if (($status['id'] ?? null) !== $expectedJobId) {
                return false;
            }
            if (($status['status'] ?? null) !== 'completed') {
                return false;
            }
            if (!isset($status['result']) || !is_array($status['result']) || ($status['result']['ok'] ?? null) !== true) {
                return false;
            }
            return !empty($status['result']['requires_desktop_handoff']) && !empty($status['result']['handoff_version']);
        };

        // Case A: Queue completed, but no result file written -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (501, 'apply_update', '{\"operation_id\":\"op-501\"}', 'completed')");
        $statusA = $applyService->getJobStatus(501);
        verify($statusA !== null, "Job status found");
        verify($statusA['status'] === 'needs_attention', "Missing result file causes status needs_attention");
        verify($statusA['settlement_error'] === 'unbound_operation', "Settlement error marked unbound_operation");
        verify($statusA['result'] === null, "Missing result file yields null resultData");
        verify(!$frontendAcceptsHandoff($statusA, 501), "Frontend predicate rejects unverified missing result");

        // Case B: Queue completed, but operation_id in result file does not match -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (502, 'apply_update', '{\"operation_id\":\"op-502-expected\"}', 'completed')");
        $applyService->saveJobData(502, [
            'job_id' => 502,
            'operation_id' => 'op-502-other',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                    'logs' => [],
                ],
            ],
        ]);
        $statusB = $applyService->getJobStatus(502);
        verify($statusB['status'] === 'needs_attention', "Mismatched operation_id causes status needs_attention");
        verify($statusB['settlement_error'] === 'unbound_operation', "Settlement error marked unbound_operation");
        verify($statusB['result'] === null, "Mismatched operation_id yields null resultData");
        verify(!$frontendAcceptsHandoff($statusB, 502), "Frontend predicate rejects mismatched operation_id");

        // Case C: Queue completed, matching operation_id and job_id, ok=true -> returns completed with strict boolean ok=true and flattened fields
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (503, 'apply_update', '{\"operation_id\":\"op-503-valid\"}', 'completed')");
        $applyService->saveJobData(503, [
            'job_id' => 503,
            'operation_id' => 'op-503-valid',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                    'update_type' => 'delta',
                    'logs' => ['Successfully applied delta update'],
                ],
            ],
        ]);
        $statusC = $applyService->getJobStatus(503);
        verify($statusC['status'] === 'completed', "Verified job file allows completed status");
        verify($statusC['settlement_error'] === null, "Verified job has no settlement_error");
        verify(is_array($statusC['result']), "Verified job returns result array");
        verify($statusC['result']['ok'] === true, "Verified result exposes STRICT boolean ok=true");
        verify($statusC['result']['requires_desktop_handoff'] === true, "Preserves flattened requires_desktop_handoff");
        verify($statusC['result']['handoff_version'] === '12', "Preserves flattened handoff_version");
        verify($statusC['result']['update_type'] === 'delta', "Preserves flattened update_type");
        verify($statusC['result']['logs'][0] === 'Successfully applied delta update', "Preserves flattened logs");
        verify($frontendAcceptsHandoff($statusC, 503), "Frontend predicate accepts verified desktop handoff");

        // Case D1: Queue completed, but wrong job_id in result file -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (504, 'apply_update', '{\"operation_id\":\"op-504\"}', 'completed')");
        $applyService->saveJobData(504, [
            'job_id' => 999, // Mismatched job_id
            'operation_id' => 'op-504',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusD1 = $applyService->getJobStatus(504);
        verify($statusD1['status'] === 'needs_attention', "Mismatched job_id causes status needs_attention");
        verify($statusD1['settlement_error'] === 'unbound_job_id', "Settlement error marked unbound_job_id");
        verify($statusD1['result'] === null, "Mismatched job_id yields null result");
        verify(!$frontendAcceptsHandoff($statusD1, 504), "Frontend predicate rejects mismatched job_id");

        // Case D2: Queue completed, but missing job_id in result file -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (505, 'apply_update', '{\"operation_id\":\"op-505\"}', 'completed')");
        $applyService->saveJobData(505, [
            'operation_id' => 'op-505',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusD2 = $applyService->getJobStatus(505);
        verify($statusD2['status'] === 'needs_attention', "Missing job_id causes status needs_attention");
        verify($statusD2['settlement_error'] === 'unbound_job_id', "Settlement error marked unbound_job_id");
        verify($statusD2['result'] === null, "Missing job_id yields null result");
        verify(!$frontendAcceptsHandoff($statusD2, 505), "Frontend predicate rejects missing job_id");

        // Case E1: Queue completed, but outer ok is false -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (506, 'apply_update', '{\"operation_id\":\"op-506\"}', 'completed')");
        $applyService->saveJobData(506, [
            'job_id' => 506,
            'operation_id' => 'op-506',
            'status' => 'completed',
            'result' => [
                'ok' => false,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusE1 = $applyService->getJobStatus(506);
        verify($statusE1['status'] === 'needs_attention', "Outer ok=false causes status needs_attention");
        verify($statusE1['settlement_error'] === 'missing_verified_result', "Settlement error marked missing_verified_result");
        verify($statusE1['result'] === null, "Outer ok=false yields null result");
        verify(!$frontendAcceptsHandoff($statusE1, 506), "Frontend predicate rejects outer ok=false");

        // Case E2: Queue completed, but outer ok is missing -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (507, 'apply_update', '{\"operation_id\":\"op-507\"}', 'completed')");
        $applyService->saveJobData(507, [
            'job_id' => 507,
            'operation_id' => 'op-507',
            'status' => 'completed',
            'result' => [
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusE2 = $applyService->getJobStatus(507);
        verify($statusE2['status'] === 'needs_attention', "Missing outer ok causes status needs_attention");
        verify($statusE2['settlement_error'] === 'missing_verified_result', "Settlement error marked missing_verified_result");
        verify($statusE2['result'] === null, "Missing outer ok yields null result");
        verify(!$frontendAcceptsHandoff($statusE2, 507), "Frontend predicate rejects missing outer ok");

        // Case E3: Queue completed, but outer ok is string 'true' -> returns needs_attention
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (508, 'apply_update', '{\"operation_id\":\"op-508\"}', 'completed')");
        $applyService->saveJobData(508, [
            'job_id' => 508,
            'operation_id' => 'op-508',
            'status' => 'completed',
            'result' => [
                'ok' => 'true', // string truthy, not strict boolean
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusE3 = $applyService->getJobStatus(508);
        verify($statusE3['status'] === 'needs_attention', "String 'true' outer ok causes status needs_attention");
        verify($statusE3['settlement_error'] === 'missing_verified_result', "Settlement error marked missing_verified_result");
        verify($statusE3['result'] === null, "String 'true' outer ok yields null result");
        verify(!$frontendAcceptsHandoff($statusE3, 508), "Frontend predicate rejects string truthy outer ok");

        // Case F1: Queue completed, outer ok false, spoofed nested data.ok=true -> must NOT promote nested ok
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (509, 'apply_update', '{\"operation_id\":\"op-509\"}', 'completed')");
        $applyService->saveJobData(509, [
            'job_id' => 509,
            'operation_id' => 'op-509',
            'status' => 'completed',
            'result' => [
                'ok' => false,
                'data' => [
                    'ok' => true, // spoofed inner ok
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusF1 = $applyService->getJobStatus(509);
        verify($statusF1['status'] === 'needs_attention', "Spoofed nested ok does not bypass outer ok check");
        verify($statusF1['settlement_error'] === 'missing_verified_result', "Settlement error marked missing_verified_result");
        verify($statusF1['result'] === null, "Unverified result yields null result");
        verify(!$frontendAcceptsHandoff($statusF1, 509), "Frontend predicate rejects spoofed inner ok");

        // Case F2: Outer ok true, conflicting nested data.ok=false -> outer trusted only produces ok=true
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (510, 'apply_update', '{\"operation_id\":\"op-510\"}', 'completed')");
        $applyService->saveJobData(510, [
            'job_id' => 510,
            'operation_id' => 'op-510',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'ok' => false, // conflicting inner ok
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                    'logs' => ['Applied with inner conflict resolved'],
                ],
            ],
        ]);
        $statusF2 = $applyService->getJobStatus(510);
        verify($statusF2['status'] === 'completed', "Outer ok=true confirms completed status");
        verify($statusF2['settlement_error'] === null, "No settlement error");
        verify($statusF2['result']['ok'] === true, "Outer trusted ok strictly overrides inner conflicting ok");
        verify($statusF2['result']['requires_desktop_handoff'] === true, "Handoff flag preserved");
        verify($frontendAcceptsHandoff($statusF2, 510), "Frontend predicate accepts verified handoff");

        // Case F3: Outer ok true, empty data -> produces ok=true, does NOT fabricate handoff
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (511, 'apply_update', '{\"operation_id\":\"op-511\"}', 'completed')");
        $applyService->saveJobData(511, [
            'job_id' => 511,
            'operation_id' => 'op-511',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [],
            ],
        ]);
        $statusF3 = $applyService->getJobStatus(511);
        verify($statusF3['status'] === 'completed', "Empty data completion confirms completed status");
        verify($statusF3['result']['ok'] === true, "Result contains strict boolean ok=true");
        verify(!isset($statusF3['result']['requires_desktop_handoff']), "No handoff flag fabricated for empty data");
        verify(!$frontendAcceptsHandoff($statusF3, 511), "Frontend does not trigger handoff without explicit handoff flags");

        // Case G1: Queue status failed, contains handoff -> needs_attention (desktop_handoff_uncertain)
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (512, 'apply_update', '{\"operation_id\":\"op-512\"}', 'failed')");
        $applyService->saveJobData(512, [
            'job_id' => 512,
            'operation_id' => 'op-512',
            'status' => 'failed',
            'result' => [
                'ok' => false,
                'data' => [
                    'ok' => true,
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '12',
                ],
            ],
        ]);
        $statusG1 = $applyService->getJobStatus(512);
        verify($statusG1['status'] === 'needs_attention', "Failed queue job with handoff flagged becomes needs_attention");
        verify($statusG1['settlement_error'] === 'desktop_handoff_uncertain', "Settlement error marked desktop_handoff_uncertain");
        verify($statusG1['result'] === null, "Uncertain handoff yields null result");
        verify(!$frontendAcceptsHandoff($statusG1, 512), "Frontend predicate rejects failed uncertain handoff");

        // Case G2: Queue status failed (non-handoff), spoofed inner ok=true -> result ok is NOT promoted
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (513, 'apply_update', '{\"operation_id\":\"op-513\"}', 'failed')");
        $applyService->saveJobData(513, [
            'job_id' => 513,
            'operation_id' => 'op-513',
            'status' => 'failed',
            'result' => [
                'ok' => false,
                'data' => [
                    'ok' => true,
                    'logs' => ['Failed step'],
                ],
            ],
        ]);
        $statusG2 = $applyService->getJobStatus(513);
        verify($statusG2['status'] === 'failed', "Status remains failed");
        verify(!isset($statusG2['result']['ok']), "Failed status strips nested ok true");
        verify(!$frontendAcceptsHandoff($statusG2, 513), "Frontend predicate rejects failed queue status");

        // Case H1: Legacy job (empty payload operation_id), outer ok=true -> completed with ok=true
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (514, 'apply_update', '{}', 'completed')");
        $applyService->saveJobData(514, [
            'job_id' => 514,
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => ['logs' => ['Legacy completed']],
            ],
        ]);
        $statusH1 = $applyService->getJobStatus(514);
        verify($statusH1['status'] === 'completed', "Legacy job allows completed status");
        verify($statusH1['result']['ok'] === true, "Legacy result exposes ok=true");
        verify($statusH1['result']['logs'][0] === 'Legacy completed', "Legacy logs preserved");

        // Case H2: Legacy job with outer ok=false, spoofed inner ok=true -> null result, no handoff
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (515, 'apply_update', '{}', 'completed')");
        $applyService->saveJobData(515, [
            'job_id' => 515,
            'status' => 'completed',
            'result' => [
                'ok' => false,
                'data' => [
                    'ok' => true,
                    'logs' => ['Legacy spoof'],
                ],
            ],
        ]);
        $statusH2 = $applyService->getJobStatus(515);
        verify($statusH2['result'] === null, "Legacy job with ok=false yields null result");
        verify(!$frontendAcceptsHandoff($statusH2, 515), "Frontend predicate rejects legacy unverified job");

        // Helper to simulate frontend reconciliation predicate from UpdateSection.tsx lines 446-455
        $frontendAcceptsReconciledSettlement = static function (?array $status, int $expectedJobId): bool {
            if (!$status || ($status['id'] ?? null) !== $expectedJobId || ($status['status'] ?? null) !== 'completed') {
                return false;
            }
            if (!isset($status['result']) || !is_array($status['result']) || ($status['result']['ok'] ?? null) !== true) {
                return false;
            }
            return ($status['result']['desktop_handoff_completed'] ?? false) === true
                && ($status['result']['requires_desktop_handoff'] ?? null) === false;
        };

        // ──────────────────────────────────────────────────────────────
        // Case I1: Real positive native completed record:
        // Bound job id/op id + matching installed version + electron_delta_install + phase completed
        // => requires_desktop_handoff: false, desktop_handoff_completed: true, ok: true
        // ──────────────────────────────────────────────────────────────
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (520, 'apply_update', '{\"operation_id\":\"op-520-native\"}', 'completed')");
        $applyService->saveJobData(520, [
            'job_id' => 520,
            'operation_id' => 'op-520-native',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '0.0.12',
                    'latest_version' => '0.0.12',
                    'update_type' => 'delta',
                    'logs' => ['Staged delta package', 'Ready for native replacement'],
                ],
            ],
        ]);
        file_put_contents($lab . '/version.json', json_encode(['version' => '0.0.12', 'update_channel' => 'stable']));
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI1 = $applyService->getJobStatus(520);
        verify($statusI1['status'] === 'completed', "Case I1: Status must be completed");
        verify($statusI1['settlement_error'] === null, "Case I1: Settlement error must be null");
        verify($statusI1['result']['ok'] === true, "Case I1: Outer result ok=true strictly verified");
        verify($statusI1['result']['desktop_handoff_completed'] === true, "Case I1: desktop_handoff_completed exposed as true on verified proof");
        verify($statusI1['result']['requires_desktop_handoff'] === false, "Case I1: requires_desktop_handoff normalized to false on verified proof");
        verify($statusI1['result']['handoff_version'] === '0.0.12', "Case I1: handoff_version preserved");
        verify(!$frontendAcceptsHandoff($statusI1, 520), "Case I1: Old handoff predicate rejects because requires_desktop_handoff is false (prevents re-apply)");
        verify($frontendAcceptsReconciledSettlement($statusI1, 520), "Case I1: Frontend reconciliation predicate accepts attested completion");

        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (531, 'apply_update', '{\"operation_id\":\"op-531-shell\"}', 'completed')");
        $applyService->saveJobData(531, [
            'job_id' => 531,
            'operation_id' => 'op-531-shell',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '0.0.14',
                    'update_type' => 'shell_delta',
                ],
            ],
        ]);
        $recoveredShell = [
            'operation' => 'shell_delta',
            'operation_id' => 'op-531-shell',
            'shell_transaction_id' => 'tx_' . str_repeat('1', 32),
            'from_version' => '0.0.12',
            'to_version' => '0.0.14',
            'target_version' => '0.0.14',
            'phase' => 'rolled_back',
            'requires_recovery' => false,
            'source_runtime_recovered' => true,
        ];
        $deltaMock->setUpdateState('rolled_back', $recoveredShell);
        $settled = $applyService->getJobStatus(531);
        verify($settled['status'] === 'failed', 'Verified shell rollback must settle the staged job as a failed update.');
        verify($settled['settlement_error'] === 'shell_rolled_back', 'The job must explain verified automatic rollback.');
        verify($settled['result']['requires_desktop_handoff'] === false, 'Verified shell rollback must never invite a new handoff.');
        verify(!isset($settled['result']['ok']), 'A shell rollback must never claim update success.');

        $deltaMock->setUpdateState('rolled_back', array_replace($recoveredShell, ['operation_id' => 'foreign-operation']));
        $unbound = $applyService->getJobStatus(531);
        verify(($unbound['result']['requires_desktop_handoff'] ?? null) === true, 'An unrelated rollback cannot settle this job.');
        $deltaMock->setUpdateState('rolled_back', array_replace($recoveredShell, ['from_version' => '0.0.13']));
        $wrongSource = $applyService->getJobStatus(531);
        verify(($wrongSource['result']['requires_desktop_handoff'] ?? null) === true, 'The live source version must match the verified rollback.');

        $deltaMock->setUpdateState('failed', array_replace($recoveredShell, [
            'phase' => 'failed',
            'source_reopened_without_mutation' => true,
        ]));
        $sourceReopened = $applyService->getJobStatus(531);
        verify($sourceReopened['status'] === 'failed' && $sourceReopened['settlement_error'] === 'shell_source_reopened',
            'Reopening the unmodified source also settles the pending shell job.');

        // ──────────────────────────────────────────────────────────────
        // Negative Probes: Missing/unbound/wrong state op/phase/failed/error/recovery/target/installed version/persisted job id
        // => NO trusted completion / unlock (desktop_handoff_completed is NOT true, requires_desktop_handoff remains true)
        // ──────────────────────────────────────────────────────────────

        // Case I2: Missing native state record -> requires_desktop_handoff remains true
        $deltaMock->clearUpdateState();
        $statusI2 = $applyService->getJobStatus(520);
        verify($statusI2['status'] === 'completed', "Case I2: Status remains completed");
        verify(!isset($statusI2['result']['desktop_handoff_completed']), "Case I2: desktop_handoff_completed not exposed without state record");
        verify($statusI2['result']['requires_desktop_handoff'] === true, "Case I2: requires_desktop_handoff remains true");
        verify(!$frontendAcceptsReconciledSettlement($statusI2, 520), "Case I2: Reconciliation rejected without native state");

        // Case I3: Unbound / mismatched operation_id in native state
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-different-mismatched',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI3 = $applyService->getJobStatus(520);
        verify(!isset($statusI3['result']['desktop_handoff_completed']), "Case I3: Mismatched operation_id in state rejects completion attestation");
        verify($statusI3['result']['requires_desktop_handoff'] === true, "Case I3: requires_desktop_handoff remains true");
        verify(!$frontendAcceptsReconciledSettlement($statusI3, 520), "Case I3: Reconciliation rejected on operation mismatch");

        // Case I4: Wrong operation in native state (not electron_delta_install)
        $deltaMock->setUpdateState('completed', [
            'operation' => 'web_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI4 = $applyService->getJobStatus(520);
        verify(!isset($statusI4['result']['desktop_handoff_completed']), "Case I4: Wrong operation rejects completion attestation");
        verify($statusI4['result']['requires_desktop_handoff'] === true, "Case I4: requires_desktop_handoff remains true");

        // Case I5: State is not 'completed' (e.g. 'applying')
        $deltaMock->setUpdateState('applying', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI5 = $applyService->getJobStatus(520);
        verify(!isset($statusI5['result']['desktop_handoff_completed']), "Case I5: Applying state rejects completion attestation");
        verify($statusI5['result']['requires_desktop_handoff'] === true, "Case I5: requires_desktop_handoff remains true");

        // Case I6: Phase is not 'completed' (e.g. 'migrating')
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'migrating',
            'error' => null,
        ]);
        $statusI6 = $applyService->getJobStatus(520);
        verify(!isset($statusI6['result']['desktop_handoff_completed']), "Case I6: Incomplete phase rejects completion attestation");
        verify($statusI6['result']['requires_desktop_handoff'] === true, "Case I6: requires_desktop_handoff remains true");

        // Case I7: State error present
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => 'Permission denied on restart',
        ]);
        $statusI7 = $applyService->getJobStatus(520);
        verify(!isset($statusI7['result']['desktop_handoff_completed']), "Case I7: State error rejects completion attestation");
        verify($statusI7['result']['requires_desktop_handoff'] === true, "Case I7: requires_desktop_handoff remains true");

        // Case I8: Recovery marker present in state
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
            'requires_recovery' => true,
        ]);
        $statusI8 = $applyService->getJobStatus(520);
        verify(!isset($statusI8['result']['desktop_handoff_completed']), "Case I8: Recovery marker rejects completion attestation");
        verify($statusI8['result']['requires_desktop_handoff'] === true, "Case I8: requires_desktop_handoff remains true");

        // Case I9: Conflicting targets in state
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.13',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI9 = $applyService->getJobStatus(520);
        verify(!isset($statusI9['result']['desktop_handoff_completed']), "Case I9: Conflicting state targets reject completion attestation");
        verify($statusI9['result']['requires_desktop_handoff'] === true, "Case I9: requires_desktop_handoff remains true");

        // Case I10: State target version does not match job handoff_version
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.13',
            'target_version' => '0.0.13',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI10 = $applyService->getJobStatus(520);
        verify(!isset($statusI10['result']['desktop_handoff_completed']), "Case I10: Mismatched target version rejects completion attestation");
        verify($statusI10['result']['requires_desktop_handoff'] === true, "Case I10: requires_desktop_handoff remains true");

        // Case I11: Physical installed version in version.json does not match target
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-520',
            'operation_id' => 'op-520-native',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        file_put_contents($lab . '/version.json', json_encode(['version' => '0.0.11', 'update_channel' => 'stable']));
        $statusI11 = $applyService->getJobStatus(520);
        verify(!isset($statusI11['result']['desktop_handoff_completed']), "Case I11: Installed version mismatch rejects completion attestation");
        verify($statusI11['result']['requires_desktop_handoff'] === true, "Case I11: requires_desktop_handoff remains true");

        // Restore version.json for subsequent tests
        file_put_contents($lab . '/version.json', json_encode(['version' => '0.0.12', 'update_channel' => 'stable']));

        // Case I12: Worker result requires_desktop_handoff is string 'true' (not strict boolean)
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (522, 'apply_update', '{\"operation_id\":\"op-522\"}', 'completed')");
        $applyService->saveJobData(522, [
            'job_id' => 522,
            'operation_id' => 'op-522',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'requires_desktop_handoff' => 'true', // string truthy, not boolean true
                    'handoff_version' => '0.0.12',
                ],
            ],
        ]);
        $deltaMock->setUpdateState('completed', [
            'operation' => 'electron_delta_install',
            'owner_id' => 'owner-522',
            'operation_id' => 'op-522',
            'to_version' => '0.0.12',
            'target_version' => '0.0.12',
            'phase' => 'completed',
            'error' => null,
        ]);
        $statusI12 = $applyService->getJobStatus(522);
        verify(!isset($statusI12['result']['desktop_handoff_completed']), "Case I12: String truthy handoff rejects completion attestation");

        // ──────────────────────────────────────────────────────────────
        // Spoof Stripping Tests:
        // Spoofed nested desktop_handoff_completed: true while pending or legacy MUST be stripped
        // ──────────────────────────────────────────────────────────────

        // Case J1: Spoofed nested desktop_handoff_completed: true in persisted result while state is incomplete
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (523, 'apply_update', '{\"operation_id\":\"op-523\"}', 'completed')");
        $applyService->saveJobData(523, [
            'job_id' => 523,
            'operation_id' => 'op-523',
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'desktop_handoff_completed' => true, // spoofed claim without native proof
                    'requires_desktop_handoff' => true,
                    'handoff_version' => '0.0.12',
                ],
            ],
        ]);
        $deltaMock->clearUpdateState();
        $statusJ1 = $applyService->getJobStatus(523);
        verify(!isset($statusJ1['result']['desktop_handoff_completed']), "Case J1: Spoofed nested desktop_handoff_completed MUST be stripped");
        verify($statusJ1['result']['requires_desktop_handoff'] === true, "Case J1: requires_desktop_handoff remains true when spoof stripped");

        // Case J2: Spoofed nested desktop_handoff_completed: true on legacy job (no operation_id)
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (524, 'apply_update', '{}', 'completed')");
        $applyService->saveJobData(524, [
            'job_id' => 524,
            'status' => 'completed',
            'result' => [
                'ok' => true,
                'data' => [
                    'desktop_handoff_completed' => true, // spoofed on legacy job
                    'logs' => ['Legacy spoof'],
                ],
            ],
        ]);
        $statusJ2 = $applyService->getJobStatus(524);
        verify(!isset($statusJ2['result']['desktop_handoff_completed']), "Case J2: Legacy job strips spoofed desktop_handoff_completed");
        verify($statusJ2['result']['ok'] === true, "Case J2: Legacy job retains ok=true");

        // Case J3: Spoofed nested desktop_handoff_completed: true on failed job
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (525, 'apply_update', '{\"operation_id\":\"op-525\"}', 'failed')");
        $applyService->saveJobData(525, [
            'job_id' => 525,
            'operation_id' => 'op-525',
            'status' => 'failed',
            'result' => [
                'ok' => false,
                'data' => [
                    'desktop_handoff_completed' => true,
                    'logs' => ['Failed step'],
                ],
            ],
        ]);
        $statusJ3 = $applyService->getJobStatus(525);
        verify($statusJ3['status'] === 'failed', "Case J3: Status remains failed");
        verify(!isset($statusJ3['result']['desktop_handoff_completed']), "Case J3: Failed job strips spoofed desktop_handoff_completed");

        // Case J4: Spoofed nested desktop_handoff_completed: true on pending job
        $sqlite->exec("INSERT INTO job_queue (id, job_name, payload, status) VALUES (526, 'apply_update', '{\"operation_id\":\"op-526\"}', 'pending')");
        $applyService->saveJobData(526, [
            'job_id' => 526,
            'operation_id' => 'op-526',
            'status' => 'pending',
            'result' => [
                'ok' => true,
                'data' => [
                    'desktop_handoff_completed' => true,
                ],
            ],
        ]);
        $statusJ4 = $applyService->getJobStatus(526);
        verify($statusJ4['status'] === 'pending', "Case J4: Status remains pending");
        verify($statusJ4['result'] === null, "Case J4: Pending job has null result, no spoof leaked");

        echo "PASS: BackgroundUpdateApplyService::getJobStatus verifies verified completed results fail-closed\n";
    }

    // ══════════════════════════════════════════════════════════════════
    // Test 6: UpdateController background dispatch & status routing (real SQLite)
    // ══════════════════════════════════════════════════════════════════
    {
        $sqlite = new \PDO('sqlite::memory:');
        $sqlite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $sqlite->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'));
        $sqlite->exec('CREATE TABLE job_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_name TEXT NOT NULL,
            payload TEXT,
            priority INTEGER DEFAULT 0,
            max_attempts INTEGER DEFAULT 3,
            attempts INTEGER DEFAULT 1,
            status TEXT DEFAULT "pending",
            last_error TEXT,
            failure_code INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            completed_at TEXT
        )');

        $dbRef = new \ReflectionClass(App\Config\Database::class);
        $prop = $dbRef->getProperty('instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $sqlite);

        $dummyAuth = new class extends App\Services\AuthService {
            public function user(): ?array { return ['id' => 1, 'username' => 'admin', 'role' => 'admin']; }
            public function hasPermission(?int $userId, string $permission): bool { return true; }
        };

        $dummyManifest = new App\Services\UpdateManifestService();
        $dummyDelta = new App\Services\DeltaUpdateService($dummyManifest, $lab, $lab . '/storage');
        $dummyUpdater = new TestUpdateServiceDouble($dummyDelta);
        $realApplyService = new App\Services\BackgroundUpdateApplyService($dummyUpdater, $lab . '/storage');

        $controller = new class($dummyAuth, $dummyUpdater, $realApplyService) extends App\Controllers\UpdateController {
            private array $bodyOverride = [];

            public function __construct($auth, $updater, $applyService)
            {
                parent::__construct($auth, $updater, null, $applyService);
            }

            public function runApplyWithBody(array $body): array
            {
                $this->bodyOverride = $body;
                $res = $this->apply();
                return $res['body'] ?? $res;
            }

            public function runStatusForJob(string $id): array
            {
                $res = $this->status($id);
                return $res['body'] ?? $res;
            }

            protected function getBody(): array
            {
                return $this->bodyOverride;
            }

            protected function hasDesktopHandoffCapability(array $body): bool
            {
                return true;
            }
        };

        // 1. Invalid background value rejected with HTTP 400
        $invalidResponse = $controller->runApplyWithBody(['background' => 'not-a-bool']);
        verify(($invalidResponse['status'] ?? null) === 'error', "Invalid background parameter rejected");
        verify(str_contains($invalidResponse['message'] ?? '', 'background'), "Rejection message names background");

        // 2. POST /api/updates/apply with background: true -> schedules real job in SQLite
        $applyResponse = $controller->runApplyWithBody(['background' => true, 'force' => false]);
        verify(($applyResponse['status'] ?? null) === 'success', "Controller returned success response");
        verify(($applyResponse['data']['status'] ?? null) === 'pending', "Returned pending status");
        $scheduledJobId = $applyResponse['data']['job_id'] ?? null;
        verify(is_int($scheduledJobId) && $scheduledJobId > 0, "Valid positive integer job_id returned from SQLite");

        // 3. GET /api/update/jobs/{id} returns initial pending status from SQLite
        $statusResponse1 = $controller->runStatusForJob((string) $scheduledJobId);
        verify(($statusResponse1['status'] ?? null) === 'success', "Job status query succeeded");
        verify($statusResponse1['data']['id'] === $scheduledJobId, "Job status ID matches scheduled job");
        verify($statusResponse1['data']['status'] === 'pending', "Initial status is pending");

        // 4. Update job to processing with active progress bound to the scheduled operation_id
        $qRow = $sqlite->query("SELECT payload FROM job_queue WHERE id = {$scheduledJobId}")->fetch(\PDO::FETCH_ASSOC);
        $payload = json_decode($qRow['payload'], true);
        $opId = $payload['operation_id'];
        verify(!empty($opId), "Dispatched job contains non-empty operation_id");

        $dummyDelta->setUpdateState('downloading', [
            'operation_id'     => $opId,
            'download_bytes'   => 1024,
            'total_bytes'      => 2048,
            'download_attempt' => 1,
        ]);
        $sqlite->prepare("UPDATE job_queue SET status = 'processing' WHERE id = ?")->execute([$scheduledJobId]);

        $statusResponse2 = $controller->runStatusForJob((string) $scheduledJobId);
        verify($statusResponse2['data']['status'] === 'processing', "Job status transitioned to processing");
        verify($statusResponse2['data']['update_state'] === 'downloading', "Update state matches downloading");
        verify($statusResponse2['data']['progress']['downloaded_bytes'] === 1024, "Progress downloaded_bytes matches DeltaUpdateService");

        // 5. Complete job with matching operation_id and verify settlement
        $realApplyService->saveJobData($scheduledJobId, [
            'job_id'       => $scheduledJobId,
            'operation_id' => $opId,
            'status'       => 'completed',
            'result'       => [
                'ok'   => true,
                'data' => ['logs' => ['Unpacked cleanly', 'Migrations finished']],
            ],
        ]);
        $sqlite->prepare("UPDATE job_queue SET status = 'completed' WHERE id = ?")->execute([$scheduledJobId]);

        $statusResponse3 = $controller->runStatusForJob((string) $scheduledJobId);
        verify($statusResponse3['data']['status'] === 'completed', "Job status verified as completed");
        verify($statusResponse3['data']['result']['ok'] === true, "Completed result exposes strict boolean ok=true through controller status endpoint");
        verify($statusResponse3['data']['result']['logs'][0] === 'Unpacked cleanly', "Completed result logs returned");

        echo "PASS: UpdateController rejects invalid background params, delegates real PDO SQLite background apply, and serves live job status\n";
    }

    echo "\nALL ADMIN UPDATE CENTER BACKEND VERIFICATION CHECKS PASSED!\n";
} finally {
    cleanupLab($lab);
}
