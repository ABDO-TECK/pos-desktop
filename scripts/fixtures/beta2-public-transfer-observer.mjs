import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { connect } from 'node:net';
import { once } from 'node:events';

// This CONNECT proxy preserves and counts the installed client's end-to-end
// TLS streams. It sees GitHub hostnames and byte counts, never HTTP or keys.
export async function startGitHubTransferObserver() {
  const hosts = new Set(['api.github.com', 'github.com', 'release-assets.githubusercontent.com',
    'objects.githubusercontent.com', 'ghcr.io']);
  const transfers = [];
  const sockets = new Set();
  let capture = false;
  const track = socket => {
    sockets.add(socket);
    socket.on('error', () => {});
    socket.once('close', () => sockets.delete(socket));
  };
  const proxy = createServer((_, response) => response.writeHead(403).end());
  proxy.on('connection', track);
  proxy.on('connect', (request, client, head) => {
    const [host, port] = request.url.split(':');
    if (port !== '443' || !hosts.has(host) || request.headers['proxy-authorization']) {
      client.end('HTTP/1.1 403 Forbidden\r\n\r\n');
      return;
    }
    const upstream = connect(443, host);
    track(upstream);
    const transfer = { host, received_bytes: 0, sent_bytes: head.length, connected: false, closed: false };
    if (capture) transfers.push(transfer);
    upstream.on('data', chunk => { transfer.received_bytes += chunk.length; });
    client.on('data', chunk => { transfer.sent_bytes += chunk.length; });
    client.on('close', () => { transfer.closed = true; upstream.destroy(); });
    upstream.on('error', () => client.destroy());
    upstream.on('close', () => client.end());
    upstream.once('connect', () => {
      transfer.connected = true;
      client.write('HTTP/1.1 200 Connection Established\r\n\r\n');
      if (head.length) upstream.write(head);
      client.pipe(upstream).pipe(client);
    });
  });
  proxy.listen(0, '127.0.0.1');
  await once(proxy, 'listening');
  const address = proxy.address();
  assert.ok(address && address.port);
  return {
    url: 'http://127.0.0.1:' + address.port,
    transfers,
    beginCapture() { capture = true; },
    close() {
      for (const socket of sockets) socket.destroy();
      proxy.close();
    },
  };
}
