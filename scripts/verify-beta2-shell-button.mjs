import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createDesktopLab, delay } from './desktop-transition-lab.mjs';
import { attachTransitionTransport } from './channel-transition-ui-transport.mjs';
import { startGitHubTransferObserver } from './fixtures/beta2-public-transfer-observer.mjs';
import supervisor from '../electron/services/shell-update-files.js';

const source = '0.0.15-beta.1';
const target = '0.0.15-beta.2';
const native = '0.0.14';
const debugPort = 19237;
const [
  manifestName, manifestSignature, canonicalName, pointerName, pointerSignature, binaryName,
] = ['shell-manifest.json', 'shell-manifest.sig', 'shell-delta.zip', 'shell-binary.json',
  'shell-binary.signature', 'shell-binary.bin'];
const assetNames = [manifestName, manifestSignature, canonicalName, pointerName, pointerSignature, binaryName];
const publisher = 'ABDO-TECK/pos-desktop-updates';
const pin = '203a7c26c9fb2d11d07deff9c7423bd2bae76832a5ae422db39ec6ce93cf74e6';
const loginSelector = 'Boolean(document.querySelector("input[type=email]"))';
const settingsSelector = 'Boolean(document.querySelector("a[href=\'/settings\']"))';
const read = file => JSON.parse(fs.readFileSync(file, 'utf8'));
const hash = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
const digest = file => hash(fs.readFileSync(file));
const write = (file, data) => fs.writeFileSync(file, JSON.stringify(data, null, 2) + '\n');

function optionalJson(file) {
  try { return read(file); }
  catch (error) {
    if (error.code !== 'ENOENT' && !(error instanceof SyntaxError)) throw error;
    return null;
  }
}

function verifySignedAssets(installed, assets, mode) {
  const file = name => path.join(assets, name);
  const key = crypto.createPublicKey(fs.readFileSync(path.join(installed,
    'resources/app.asar.unpacked/backend/certs/update_public_key.pem')));
  assert.equal(hash(key.export({ type: 'spki', format: 'der' })), pin, 'The installed update key differs from the production pin.');
  const signed = (payload, signature) => {
    const bytes = fs.readFileSync(file(payload));
    const encoded = fs.readFileSync(file(signature), 'ascii').trim();
    assert.match(encoded, /^[A-Za-z0-9+/]+={0,2}$/);
    assert.ok(crypto.verify('sha256', bytes, key, Buffer.from(encoded, 'base64')), 'Invalid production signature for ' + payload);
    return JSON.parse(bytes);
  };
  const manifest = signed(manifestName, manifestSignature);
  const pointer = signed(pointerName, pointerSignature);
  assert.equal(manifest.format, 2);
  assert.equal(manifest.operation, 'shell_delta');
  assert.equal(manifest.purpose, 'regular');
  assert.equal(manifest.from_version, source);
  assert.equal(manifest.version, target);
  assert.equal(manifest.from_native_version, native);
  assert.equal(manifest.native_version, native);
  assert.equal(manifest.from_channel, 'beta');
  assert.equal(manifest.channel, 'beta');
  assert.equal(pointer.format, 1);
  const manifestHash = digest(file(manifestName));
  assert.equal(pointer.manifest_sha256, manifestHash);
  assert.match(pointer.sha256, /^[a-f0-9]{64}$/);
  assert.match(manifest.package.sha256, /^[a-f0-9]{64}$/);
  const overhead = fs.statSync(file(pointerName)).size + fs.statSync(file(pointerSignature)).size;
  const total = pointer.size + overhead;
  assert.ok(Number.isSafeInteger(pointer.size) && pointer.size > 0);
  assert.ok(Number.isSafeInteger(manifest.package.size) && total < manifest.package.size);
  if (mode === 'staged') {
    for (const [name, expected] of [[canonicalName, manifest.package], [binaryName, pointer]]) {
      assert.equal(fs.statSync(file(name)).size, expected.size);
      assert.equal(digest(file(name)), expected.sha256);
    }
  } else {
    const publicRelease = read(file('public-shell-assets.json'));
    assert.equal(publicRelease.tag, 'v' + target);
    for (const [name, expected] of [[canonicalName, manifest.package], [binaryName, pointer]]) {
      const actual = publicRelease.assets.find(asset => asset.name === name);
      assert.equal(actual?.size, expected.size);
      assert.equal(actual?.digest, 'sha256:' + expected.sha256);
    }
  }
  return { manifest, pointer, overhead, total, manifestHash };
}

function makeStagedProvider(lab, assets, trace) {
  const fixture = path.join(lab, 'shell-provider.json');
  const localFiles = {};
  const tag = 'v' + target;
  const base = 'https://api.github.com/repos/' + publisher + '/releases';
  const candidate = {
    tag_name: tag, name: 'POS Desktop v' + target, draft: false, prerelease: true,
    body: 'Signed staged Windows release', published_at: '2026-12-02T00:00:00Z',
    html_url: 'https://github.com/' + publisher + '/releases/tag/' + tag,
    assets: assetNames.map(name => {
      const filename = path.join(assets, name);
      const url = 'https://github.com/' + publisher + '/releases/download/' + tag + '/' + name;
      localFiles[url] = filename;
      return { name, size: fs.statSync(filename).size, browser_download_url: url, state: 'uploaded' };
    }),
  };
  write(fixture, { mode: 'shell', trace, assets: localFiles, responses: {
    [base + '?per_page=100&page=1']: [candidate],
    [base + '/tags/' + tag]: candidate,
    'https://api.github.com/repos/ABDO-TECK/pos-desktop/releases?per_page=100&page=1': [],
  } });
  const ini = path.join(lab, 'shell-fixture-ini');
  fs.mkdirSync(ini);
  const transport = fileURLToPath(new URL('./fixtures/channel-transition-transport.php', import.meta.url)).replaceAll('\\', '/');
  fs.writeFileSync(path.join(ini, 'fixture.ini'), 'auto_prepend_file = "' + transport + '"\n', 'utf8');
  return { fixture, env: { PHP_INI_SCAN_DIR: ini, POS_TRANSITION_FIXTURE: fixture } };
}

function signedInventory(installed, assets, role, expected) {
  const helper = fileURLToPath(new URL('./verify-beta2-shell-inventory.php', import.meta.url));
  const result = JSON.parse(execFileSync('php', [helper, installed, path.join(assets, manifestName), role],
    { encoding: 'utf8', timeout: 90_000, windowsHide: true }));
  assert.equal(result.digest_matches, true, 'The installed managed tree differs from the signed inventory.');
  assert.equal(result.inventory_sha256, expected);
  return result;
}

function observeRendererRequests(app, records) {
  const active = new Map();
  const fields = ['status', 'job_id', 'id', 'ok', 'update_type', 'current_version', 'latest_version',
    'target_version', 'has_update', 'channel', 'errorCode', 'reason_code', 'handoff_version',
    'requires_desktop_handoff', 'shell_transport', 'shell_transport_bytes'];
  const pick = data => Object.fromEntries(fields.filter(key => ['string', 'number', 'boolean'].includes(typeof data?.[key]))
    .map(key => [key, data[key]]));
  app.onEvent((event, data) => {
    if (event === 'Network.requestWillBeSent') {
      const url = new URL(data.request.url);
      if (!/\/(?:updates\/(?:check|apply|rollback)|update\/jobs\/\d+)$/.test(url.pathname) ||
          data.request.method === 'OPTIONS') return;
      const record = { route: url.pathname, method: data.request.method,
        background: url.searchParams.get('background') === 'true' };
      if (record.route.endsWith('/apply')) {
        try {
          const body = JSON.parse(data.request.postData);
          record.shell_version = body.shell_version;
          record.background = body.background === true || record.background;
        } catch { /* Require a valid shell version at assertion time. */ }
      }
      records.push(record);
      active.set(data.requestId, record);
      return;
    }
    const record = active.get(data.requestId);
    if (!record) return;
    if (event === 'Network.responseReceived') record.http_status = data.response.status;
    if (event === 'Network.loadingFailed') { record.failed = true; active.delete(data.requestId); }
    if (event !== 'Network.loadingFinished') return;
    active.delete(data.requestId);
    app.call('Network.getResponseBody', { requestId: data.requestId }).then(({ body, base64Encoded }) => {
      if (base64Encoded || body.length > 200_000) return;
      const parsed = JSON.parse(body);
      record.envelope = pick(parsed);
      record.data = pick(parsed.data);
      record.result = pick(parsed.data?.result);
    }).catch(() => {});
  });
  return app.call('Network.enable');
}

async function waitFor(description, predicate, timeout = 90_000) {
  const deadline = Date.now() + timeout;
  do {
    const result = await predicate();
    if (result) return result;
    await delay(100);
  } while (Date.now() < deadline);
  throw new Error('Timed out waiting for ' + description);
}

async function clickButton(app, label) {
  const locator = '[...document.querySelectorAll("button")].find(button => !button.disabled && button.textContent.trim() === ' +
    JSON.stringify(label) + ')';
  await app.until('Boolean(' + locator + ')', 'enabled button ' + label);
  await app.evaluate('(' + locator + ').scrollIntoView({block:"center",inline:"center"})');
  const point = await waitFor('visible button ' + label, () => app.evaluate('(() => {' +
    'const button = ' + locator + '; if (!button) return null; const bounds = button.getBoundingClientRect();' +
    'const x = bounds.left + bounds.width / 2, y = bounds.top + bounds.height / 2;' +
    'return button.contains(document.elementFromPoint(x, y)) ? {x,y} : null;})()'));
  await app.call('Input.dispatchMouseEvent', { type: 'mousePressed', button: 'left', clickCount: 1, ...point });
  await app.call('Input.dispatchMouseEvent', { type: 'mouseReleased', button: 'left', clickCount: 1, ...point });
}

function probeRuntime(config, installed, storage, desktopPid) {
  const ports = read(path.join(config, 'runtime_ports.json'));
  for (const value of [ports.apiPort, ports.mysqlPort, desktopPid ?? debugPort]) assert.ok(Number.isSafeInteger(value) && value > 0);
  const query = [
    "$ErrorActionPreference = 'Stop'",
    'function Owner([int] $port) {',
    '  $owners = @(Get-NetTCPConnection -LocalPort $port -State Listen | Select-Object -ExpandProperty OwningProcess -Unique)',
    '  if ($owners.Count -ne 1) { throw "Expected one listener on port $port." }',
    '  return $owners[0]',
    '}',
    '$processes = foreach ($id in @(' + (desktopPid ?? '(Owner ' + debugPort + ')') + ', (Owner ' +
      ports.apiPort + '), (Owner ' + ports.mysqlPort + '))) {',
    '  $proc = Get-CimInstance Win32_Process -Filter "ProcessId = $id"',
    '  $runtime = Get-Process -Id $id',
    '  [ordered]@{ pid = $id; exe = $proc.ExecutablePath; started_at = $proc.CreationDate.ToUniversalTime().ToString("o");',
    '    window = $runtime.MainWindowHandle -ne 0; command = $proc.CommandLine }',
    '}',
    'ConvertTo-Json -InputObject @($processes) -Compress',
  ].join('\n');
  const [desktop, php, database] = JSON.parse(execFileSync('pwsh', ['-NoProfile', '-NonInteractive', '-Command', query],
    { encoding: 'utf8', windowsHide: true, timeout: 30_000 }));
  assert.equal(desktop.exe.toLowerCase(), path.join(installed, 'POS Desktop.exe').toLowerCase());
  assert.ok(desktop.window, 'The installed desktop owns no visible main window.');
  assert.equal(php.exe.toLowerCase(), path.join(installed, 'resources/portable/php/php.exe').toLowerCase());
  assert.match(php.command, /backend\.phar/i);
  assert.ok(database.exe.toLowerCase().startsWith(path.join(installed, 'resources/portable/mysql/bin').toLowerCase() + path.sep));
  assert.match(database.exe, /\\(?:mysqld|mariadbd)\.exe$/i);
  assert.ok(database.command.toLowerCase().includes(path.join(storage, 'mysql_data').toLowerCase()));
  for (const proc of [desktop, php, database]) delete proc.command;
  const api = new URL(ports.apiBaseUrl);
  assert.equal(api.hostname, '127.0.0.1');
  assert.equal(Number(api.port), ports.apiPort);
  return { desktop, php, database, api };
}

async function verifyHealth(runtime, version) {
  const response = await fetch(new URL('/api/health', runtime.api), { signal: AbortSignal.timeout(10_000) });
  assert.equal(response.status, 200);
  const health = await response.json();
  assert.equal(health.status, 'ok');
  assert.equal(health.version, version);
}

async function observeBusinessRow(runtime, auth, markerName) {
  const headers = { Origin: 'app://pos-app', 'Content-Type': 'application/json' };
  const login = await fetch(new URL('/api/v1/login', runtime.api), {
    method: 'POST', headers, body: JSON.stringify(auth), signal: AbortSignal.timeout(10_000),
  });
  assert.equal(login.status, 200, 'Login to the installed API failed.');
  const cookies = login.headers.getSetCookie().map(header => header.split(';', 1)[0]);
  assert.ok(cookies.some(cookie => cookie.startsWith('pos_token=')));
  const response = await fetch(new URL('/api/v1/categories?limit=100', runtime.api), {
    headers: { Origin: headers.Origin, Cookie: cookies.join('; ') }, signal: AbortSignal.timeout(10_000),
  });
  assert.equal(response.status, 200);
  const result = await response.json();
  const rows = result.data.filter(row => row.name === markerName);
  assert.equal(rows.length, 1);
  return rows[0].id;
}

function terminalReceipt(stateRoot) {
  if (!fs.existsSync(stateRoot)) return null;
  const receipts = fs.readdirSync(stateRoot, { withFileTypes: true })
    .filter(entry => entry.isDirectory() && supervisor.VALID_OPERATION.test(entry.name))
    .map(entry => optionalJson(supervisor.operationPaths(stateRoot, entry.name).receipt)).filter(Boolean);
  assert.ok(receipts.length <= 1, 'Multiple terminal supervisor receipts in the isolated Beta 2 lab.');
  return receipts[0] ?? null;
}

function verifyTransport(mode, signed, record, stagedTrace, observer, state, publicRelease, applyTransferStart) {
  const { manifest, pointer, overhead, total } = signed;
  assert.equal(record.shell_transport, 'binary_delta');
  assert.equal(record.shell_transport_bytes, total);
  const samples = state.filter(item => item.state === 'downloading');
  assert.ok(samples.every(item => item.total_bytes === pointer.size), 'The downloader announced a non-binary transfer.');
  const transport = {
    selection: record.shell_transport, binary_payload_asset: binaryName, binary_payload_bytes: pointer.size,
    binary_payload_sha256: pointer.sha256, binary_pointer_sha256: pointer.sha256,
    binary_overhead_bytes: overhead, binary_total_bytes: total, canonical_format2_zip_bytes: manifest.package.size,
    canonical_format2_zip_sha256: manifest.package.sha256, savings_bytes: manifest.package.size - total,
    savings_percent: 100 * (manifest.package.size - total) / manifest.package.size,
    canonical_zip_requested: false,
  };
  if (mode === 'staged') {
    const transfers = fs.readFileSync(stagedTrace, 'utf8').trim().split('\n').map(JSON.parse);
    const payload = transfers.find(entry => entry.asset === binaryName && entry.bytes === pointer.size &&
      entry.sha256 === pointer.sha256);
    assert.ok(payload, 'The installed apply worker did not receive the complete signed binary asset.');
    for (const sidecar of [manifestName, manifestSignature, pointerName, pointerSignature]) {
      assert.ok(transfers.some(entry => entry.asset === sidecar && entry.bytes > 0), 'Missing signed sidecar ' + sidecar);
    }
    assert.ok(!transfers.some(entry => entry.asset === canonicalName), 'The apply worker requested the canonical ZIP.');
    return { ...transport, proof: 'staged_release_io', fixture_transfers: transfers };
  }
  const transfers = observer.transfers.map((transfer, index) => ({
    ...transfer, phase: index < applyTransferStart ? 'check' : 'apply',
  })).filter(transfer => transfer.connected);
  const assetHosts = ['release-assets.githubusercontent.com', 'objects.githubusercontent.com'];
  const assetTransfers = transfers.filter(transfer => assetHosts.includes(transfer.host));
  assert.ok(transfers.some(transfer => transfer.host === 'api.github.com' && transfer.received_bytes > 0));
  const receivedBytes = entries => entries.reduce((sum, transfer) => sum + transfer.received_bytes, 0);
  const githubWireBytes = receivedBytes(transfers);
  assert.ok(githubWireBytes < manifest.package.size,
    'The observed GitHub connections received at least as many bytes as the canonical ZIP.');
  // Each update asset uses a fresh cURL handle. Allow for TLS, HTTP headers
  // and framing while keeping the signed binary and sidecar sizes distinct.
  const maxWireOverhead = 16 * 1024 + Math.ceil(pointer.size * 0.02);
  const fitsBody = (wireBytes, bodyBytes) =>
    wireBytes >= bodyBytes && wireBytes <= bodyBytes + maxWireOverhead;
  const sidecarSizes = [manifestName, manifestSignature, pointerName, pointerSignature]
    .map(name => publicRelease.assets.find(asset => asset.name === name).size);
  const binaryTunnels = assetTransfers.filter(transfer => transfer.phase === 'apply' &&
    fitsBody(transfer.received_bytes, pointer.size) &&
    sidecarSizes.every(size => !fitsBody(transfer.received_bytes, size)));
  assert.equal(binaryTunnels.length, 1,
    'Expected one live apply tunnel matching the signed binary size and distinct from the sidecars.');
  // CONNECT exposes host and wire bytes. The correlated product job supplies
  // asset identity and signed-body verification, including the fallback decision.
  return { ...transport, proof: 'public_tls_wire_and_product_job', public_release: publicRelease,
    binary_candidate_tls_connection: binaryTunnels[0], binary_candidate_tls_overhead_limit_bytes: maxWireOverhead,
    asset_tls_received_bytes: receivedBytes(assetTransfers), github_tls_received_bytes: githubWireBytes,
    tls_connections: transfers };
}

export async function verifyShellButton({ mode, lab, installed, candidateAssets, evidence, diagnostics, config, storage,
  auth, markerName, summary, screenshotFile }) {
  assert.ok(!process.env.POS_TRANSITION_FIXTURE, 'The installed witness inherited a release fixture.');
  const signed = verifySignedAssets(installed, candidateAssets, mode);
  summary.manifest_sha256 = signed.manifestHash;
  summary.production_key_spki_sha256 = pin;
  const publicAssets = mode === 'live' ? read(path.join(candidateAssets, 'public-shell-assets.json')) : null;
  const stagePath = path.join(storage, 'update_staging', target, 'shell-delta');
  assert.equal(fs.existsSync(stagePath), false, 'The regular update already has a staging directory.');
  const stateRoot = supervisor.stateLocation(supervisor.canonical(installed), supervisor.canonical(process.env.LOCALAPPDATA));
  assert.equal(terminalReceipt(stateRoot), null);
  const sourceInventory = signedInventory(installed, candidateAssets, 'source', signed.manifest.source_inventory_sha256);
  const uninstaller = path.join(installed, 'Uninstall POS Desktop.exe');
  const uninstallHash = digest(uninstaller);
  const stateSamples = [];
  const recordedRequests = [];
  summary.regular_update_requests = recordedRequests;
  summary.download_states = stateSamples;
  const stagedTrace = path.join(diagnostics, 'shell-transport.jsonl');
  const staged = mode === 'staged' ? makeStagedProvider(lab, candidateAssets, stagedTrace) : null;
  const observer = mode === 'live' ? await startGitHubTransferObserver() : null;
  const app = createDesktopLab(installed, diagnostics, staged ? staged.env : {
    HTTPS_PROXY: observer.url, NO_PROXY: 'localhost,127.0.0.1',
  });
  let control;
  let recorder;
  async function screenshot(name) {
    await app.screenshot(name);
    fs.copyFileSync(path.join(diagnostics, name + '.png'), path.join(evidence, name + '.png'));
  }
  try {
    await app.start(debugPort);
    if (await app.evaluate(loginSelector)) await app.login(auth.email, auth.password);
    await app.until(settingsSelector, 'existing Beta 1 user workspace');
    assert.equal(await app.evaluate('window.electronAPI.getVersion()'), native);
    assert.equal((await app.evaluate('window.posRuntime.getDeltaCapability()')).shellDelta, true);
    const before = probeRuntime(config, installed, storage);
    await verifyHealth(before, source);
    const marker = await app.evaluate('(async () => {' +
      'const r = await fetch(new URL("/api/v1/categories?limit=100",window.API_BASE_URL),{credentials:"include",cache:"no-store"});' +
      'return {status:r.status,row:(await r.json()).data.find(row=>row.name===' + JSON.stringify(markerName) + ')};})()');
    assert.equal(marker.status, 200);
    assert.equal(marker.row?.id, summary.business_record_id);
    summary.source = { app: source, native, inventory_sha256: sourceInventory.inventory_sha256,
      managed_files: sourceInventory.managed_files, business_record_id: marker.row.id,
      processes: { desktop: before.desktop, php: before.php, database: before.database } };
    if (staged) {
      control = await attachTransitionTransport({ ui: app, application: installed, storage, evidence: diagnostics,
        fixture: staged.fixture, auth, checkOnly: true,
        backendEnvironment: { POS_SHELL_DELTA_HANDOFF: '1', POS_SHELL_DELTA_NATIVE_VERSION: native } });
    }

    await observeRendererRequests(app, recordedRequests);
    observer?.beginCapture();
    await app.system();
    const checkCount = recordedRequests.length;
    await clickButton(app, 'التحقق من التحديثات');
    const check = await waitFor('the normal check button to find the signed Beta 2 shell release', () => recordedRequests
      .slice(checkCount).find(item => item.route.endsWith('/check') && item.http_status === 200 &&
        item.data?.current_version === source && item.data?.latest_version === target &&
        item.data?.update_type === 'shell_delta' && item.data?.has_update === true && item.background === false),
    180_000);
    summary.check = check;
    await app.until('document.body.innerText.includes("v' + target + '") && ' +
      'document.body.innerText.includes("تحديث ملفات تطبيق سطح المكتب")', 'signed Beta 2 shell offer');
    await screenshot('beta2-offer');
    await control?.close();
    control = undefined;

    const stateFile = path.join(storage, 'update-state.json');
    recorder = setInterval(() => {
      const state = optionalJson(stateFile);
      if (state?.to_version !== target || state.state !== 'downloading') return;
      const sample = { state: state.state, total_bytes: state.total_bytes, downloaded_bytes: state.download_bytes,
        download_attempt: state.download_attempt };
      const last = stateSamples.at(-1);
      if (last?.total_bytes !== sample.total_bytes || last?.downloaded_bytes !== sample.downloaded_bytes) {
        stateSamples.push(sample);
      }
    }, 50);
    await clickButton(app, 'تثبيت التحديث الآن');
    const applyTransferStart = observer?.transfers.length;
    summary.apply_tls_connection_start_index = applyTransferStart;
    await clickButton(app, 'تأكيد');

    // No update or health signal is sent by the witness after confirmation.
    const receipt = await waitFor('the automatic native restart receipt', () => {
      const terminal = terminalReceipt(stateRoot);
      if (terminal) return terminal;
      const rejected = recordedRequests.find(record => record.route.endsWith('/apply') && record.http_status >= 400 ||
        /\/jobs\/\d+$/.test(record.route) && ['failed', 'needs_attention'].includes(record.data?.status));
      assert.ok(!rejected, 'The installed updater rejected the regular shell update: ' + JSON.stringify(rejected));
      return null;
    }, 480_000);
    clearInterval(recorder);
    summary.supervisor = receipt;
    assert.equal(receipt.outcome, 'completed', 'Native supervisor did not commit the candidate.');
    assert.equal(receipt.source_version, source);
    assert.equal(receipt.target_version, target);
    assert.equal(receipt.source_pid, before.desktop.pid);
    assert.ok(Number.isSafeInteger(receipt.candidate_pid) && receipt.candidate_pid > 0 && receipt.candidate_pid !== before.desktop.pid);
    assert.match(receipt.database_backup_sha256, /^[a-f0-9]{64}$/);
    assert.equal(receipt.candidate_health?.window_visible, true);
    assert.ok(['workspace', 'sign-in', 'password-change'].includes(receipt.candidate_health.ui));
    assert.equal(receipt.candidate_health.version, target);
    assert.equal(receipt.candidate_health.native_version, native);
    assert.equal(receipt.candidate_health.php, true);
    assert.equal(receipt.candidate_health.database, true);

    const applications = recordedRequests.filter(record => record.route.endsWith('/apply') && record.method === 'POST');
    assert.equal(applications.length, 1, 'The Update Center must submit one regular background apply.');
    assert.ok(!recordedRequests.some(record => record.route.endsWith('/rollback')));
    assert.equal(applications[0].shell_version, target);
    assert.equal(applications[0].background, true);
    assert.equal(applications[0].http_status, 200);
    const jobId = applications[0].data?.job_id;
    assert.ok(Number.isSafeInteger(jobId) && jobId > 0);
    summary.apply_job_id = jobId;
    const job = read(path.join(storage, 'update-jobs', 'job_' + jobId + '.json'));
    assert.equal(job.job_id, jobId);
    assert.equal(job.status, 'completed');
    assert.equal(job.result.ok, true);
    assert.equal(job.result.data.handoff_version, target);
    assert.equal(job.result.data.requires_desktop_handoff, true);
    const ready = recordedRequests.find(record => record.route.endsWith('/update/jobs/' + jobId) &&
      record.result?.requires_desktop_handoff === true && record.result?.shell_transport === 'binary_delta');
    assert.ok(ready, 'The installed renderer did not receive the correlated binary update ready state.');
    assert.equal(ready.result.shell_transport_bytes, job.result.data.shell_transport_bytes);
    summary.transport = verifyTransport(mode, signed, job.result.data, stagedTrace, observer, stateSamples, publicAssets,
      applyTransferStart);

    const after = probeRuntime(config, installed, storage, receipt.candidate_pid);
    for (const name of ['desktop', 'php', 'database']) {
      assert.notEqual(after[name].pid, before[name].pid, name + ' PID did not change.');
      assert.ok(Date.parse(after[name].started_at) > Date.parse(before[name].started_at), name + ' did not restart.');
    }
    await verifyHealth(after, target);
    const rowId = await observeBusinessRow(after, auth, markerName);
    assert.equal(rowId, summary.business_record_id);
    const targetInventory = signedInventory(installed, candidateAssets, 'target', signed.manifest.target_inventory_sha256);
    assert.equal(targetInventory.native_shell_sha256, sourceInventory.native_shell_sha256);
    assert.equal(digest(uninstaller), uninstallHash);
    summary.target = { app: target, native: receipt.candidate_health.native_version,
      inventory_sha256: targetInventory.inventory_sha256, managed_files: targetInventory.managed_files,
      business_record_id: rowId, health: 'ok', processes: { desktop: after.desktop, php: after.php, database: after.database } };
    summary.regular_update_completed = true;
    write(screenshotFile, summary);
  } catch (error) {
    const state = optionalJson(path.join(storage, 'update-state.json'));
    const active = optionalJson(path.join(stateRoot, 'active.json'));
    summary.failure_state = { state: state?.state, phase: state?.phase, reason: state?.reason_code,
      from_version: state?.from_version, to_version: state?.to_version, supervisor_phase: active?.phase,
      source_pid: active?.sourcePid, candidate_pid: active?.candidatePid };
    await screenshot('beta2-failure').catch(() => {});
    throw error;
  } finally {
    clearInterval(recorder);
    if (observer) {
      if (!summary.transport) summary.public_tls_connections = observer.transfers;
      observer.close();
    }
    await control?.close();
    await app.stop();
  }
}
