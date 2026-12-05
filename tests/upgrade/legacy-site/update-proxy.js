'use strict';
// Sealed outbound proxy for the disposable sites (https_proxy / http_proxy of their PHP servers).
//
// - CONNECT update.yikaicms.com:443 is answered by a local TLS server whose certificate is signed by a one-off test CA
//   (the site's PHP runs with curl.cainfo / openssl.cafile = that CA). The decrypted request goes to the isolated update
//   endpoint (copy of the real api/update code with a test signing key) with Host: update.yikaicms.com. Range is forwarded.
// - Every other CONNECT and every plain-HTTP proxy request is refused (403) and recorded, so a site under test cannot
//   reach any real service. The sites also run with allow_url_fopen=0, so the updater's stream path falls back to curl.
const http = require('node:http');
const https = require('node:https');
const fs = require('node:fs');

const UPDATE_HOST = 'update.yikaicms.com';

/**
 * @param {{ key: string, cert: string, endpointPort: number, log: string }} options PEM key/cert for update.yikaicms.com
 * @returns {Promise<{ port: number, close: () => Promise<void>, requests: () => object[] }>}
 */
async function startUpdateProxy({ key, cert, endpointPort, log }) {
  const records = [];
  const record = (entry) => {
    const line = { t: Date.now(), ...entry };
    records.push(line);
    fs.appendFileSync(log, JSON.stringify(line) + '\n');
  };

  // Decrypted side: forward to the isolated endpoint as the update server would see it.
  const tlsSide = https.createServer({ key, cert }, (req, res) => {
    const headers = { ...req.headers, host: UPDATE_HOST };
    const upstream = http.request({ host: '127.0.0.1', port: endpointPort, method: req.method, path: req.url, headers }, (up) => {
      record({ kind: 'tls', method: req.method, path: req.url.split('?')[0], range: req.headers.range || '', status: up.statusCode });
      res.writeHead(up.statusCode || 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', (e) => {
      record({ kind: 'tls', method: req.method, path: req.url.split('?')[0], error: String(e.message) });
      res.writeHead(502); res.end();
    });
    req.pipe(upstream);
  });
  tlsSide.on('tlsClientError', (e) => record({ kind: 'tls-error', error: String(e.message).slice(0, 200) }));

  const proxy = http.createServer((req, res) => {
    // Plain-HTTP proxying (http_proxy): nothing under test needs it.
    record({ kind: 'http', method: req.method, url: String(req.url).slice(0, 200), refused: true });
    res.writeHead(403); res.end();
  });
  proxy.on('connect', (req, socket, head) => {
    const [host, port] = String(req.url).split(':');
    if (host !== UPDATE_HOST || port !== '443') {
      record({ kind: 'connect', host, port, refused: true });
      socket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
      return;
    }
    record({ kind: 'connect', host, port });
    socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
    if (head && head.length) socket.unshift(head);
    tlsSide.emit('connection', socket);
  });
  proxy.on('clientError', (e, socket) => { try { socket.destroy(); } catch {} });
  await new Promise((resolve) => proxy.listen(0, '127.0.0.1', resolve));
  return {
    port: proxy.address().port,
    requests: () => records.slice(),
    close: () => new Promise((resolve) => { tlsSide.close(); proxy.close(() => resolve()); proxy.closeAllConnections && proxy.closeAllConnections(); }),
  };
}

module.exports = { startUpdateProxy, UPDATE_HOST };
