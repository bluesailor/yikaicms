'use strict';
// Sealed outbound proxy for the disposable sites (https_proxy / http_proxy of their PHP servers).
//
// - CONNECT update.yikaicms.com:443 is answered by a local TLS server whose certificate is signed by a one-off test CA
//   (the site's PHP runs with curl.cainfo / openssl.cafile = that CA). The decrypted request goes to the isolated update
//   endpoint (copy of the real api/update code with a test signing key) with Host: update.yikaicms.com. Range is forwarded.
// - CONNECT down.yikai.cn:443 is answered by the same TLS server, but only for the language-pack index
//   (/soft/yikaicms/lang/index.json), which every successful update check refreshes. The index is built by run.js from
//   the local language-pack summary. Any other path on that host gets 404 and is recorded, so a pack download would show.
// - Every other CONNECT and every plain-HTTP proxy request is refused (403) and recorded, so a site under test cannot
//   reach any real service. The sites also run with allow_url_fopen=0, so the updater's stream path falls back to curl.
const http = require('node:http');
const https = require('node:https');
const fs = require('node:fs');

const UPDATE_HOST = 'update.yikaicms.com';
const DOWNLOAD_HOST = 'down.yikai.cn';
const LANG_INDEX_PATH = '/soft/yikaicms/lang/index.json';

/**
 * @param {{ key: string, cert: string, endpointPort: number, log: string, langIndex?: string|null }} options
 *   PEM key/cert for update.yikaicms.com and down.yikai.cn; langIndex is the body served at LANG_INDEX_PATH
 *   (null/undefined: that host is refused like any other)
 * @returns {Promise<{ port: number, close: () => Promise<void>, requests: () => object[] }>}
 */
async function startUpdateProxy({ key, cert, endpointPort, log, langIndex = null }) {
  const records = [];
  const record = (entry) => {
    const line = { t: Date.now(), ...entry };
    records.push(line);
    fs.appendFileSync(log, JSON.stringify(line) + '\n');
  };
  const served = new Set([UPDATE_HOST, ...(langIndex ? [DOWNLOAD_HOST] : [])]);

  // Decrypted side: forward to the isolated endpoint as the update server would see it.
  const tlsSide = https.createServer({ key, cert }, (req, res) => {
    const host = String(req.headers.host || '').split(':')[0];
    const reqPath = String(req.url).split('?')[0];
    if (host === DOWNLOAD_HOST) {
      const hit = req.method === 'GET' && reqPath === LANG_INDEX_PATH;
      record({ kind: 'tls', host, method: req.method, path: reqPath, range: req.headers.range || '', status: hit ? 200 : 404 });
      if (hit) { res.writeHead(200, { 'content-type': 'application/json' }); res.end(langIndex); } else { res.writeHead(404); res.end(); }
      return;
    }
    const headers = { ...req.headers, host: UPDATE_HOST };
    const upstream = http.request({ host: '127.0.0.1', port: endpointPort, method: req.method, path: req.url, headers }, (up) => {
      record({ kind: 'tls', host: UPDATE_HOST, method: req.method, path: reqPath, range: req.headers.range || '', status: up.statusCode });
      res.writeHead(up.statusCode || 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', (e) => {
      record({ kind: 'tls', host: UPDATE_HOST, method: req.method, path: reqPath, error: String(e.message) });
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
    if (!served.has(host) || port !== '443') {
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

module.exports = { startUpdateProxy, UPDATE_HOST, DOWNLOAD_HOST, LANG_INDEX_PATH };
