'use strict';
// 本地假 SMTP（只听 127.0.0.1，不转发、不连外网），给 MySQL 夹具这类非浏览器测试用。
//   node fake-smtp-sink.js <state-dir>
// <state-dir>/mode   reject | accept（每次到密码一步现读）：reject 回 535，accept 收下
// <state-dir>/delay  可选，收下一封信后回 250 前等待的毫秒数（让并发重试真正重叠）
// <state-dir>/port   启动后写入实际端口
// <state-dir>/events.jsonl  每次拒收 / 收信追加一行 {event, rcpt, subject, at}
const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');

const dir = process.argv[2];
if (!dir || !fs.existsSync(dir)) throw new Error('State directory required');
const read = (name, fallback) => { try { return fs.readFileSync(path.join(dir, name), 'utf8').trim(); } catch { return fallback; } };
const record = (event) => fs.appendFileSync(path.join(dir, 'events.jsonl'), JSON.stringify({ ...event, at: Date.now() }) + '\n');

const server = net.createServer((socket) => {
  let buffer = '';
  let state = 'command';
  let rcpt = '';
  let data = [];
  socket.setEncoding('latin1');
  socket.on('error', () => {});
  socket.write('220 local-fake-smtp ESMTP\r\n');
  socket.on('data', (chunk) => {
    buffer += chunk;
    for (let index = buffer.indexOf('\r\n'); index >= 0; index = buffer.indexOf('\r\n')) {
      const line = buffer.slice(0, index);
      buffer = buffer.slice(index + 2);
      if (state === 'data') {
        if (line === '.') {
          state = 'command';
          const encoded = (data.join('\n').match(/^Subject: =\?UTF-8\?B\?([^?]*)\?=/m) || [])[1] || '';
          record({ event: 'message', rcpt, subject: Buffer.from(encoded, 'base64').toString('utf8') });
          data = [];
          setTimeout(() => socket.write('250 2.0.0 queued\r\n'), Number(read('delay', '0')) || 0);
        } else {
          data.push(line);
        }
        continue;
      }
      if (state === 'user') { state = 'pass'; socket.write('334 UGFzc3dvcmQ6\r\n'); continue; }
      if (state === 'pass') {
        state = 'command';
        if (read('mode', 'reject') !== 'accept') { record({ event: 'rejected' }); socket.end('535 5.7.8 local fake SMTP rejects this attempt\r\n'); }
        else socket.write('235 2.7.0 accepted\r\n');
        continue;
      }
      const verb = line.slice(0, 4).toUpperCase();
      if (verb === 'EHLO' || verb === 'HELO') socket.write('250-local-fake-smtp\r\n250 AUTH LOGIN\r\n');
      else if (line.toUpperCase() === 'AUTH LOGIN') { state = 'user'; socket.write('334 VXNlcm5hbWU6\r\n'); }
      else if (verb === 'MAIL') socket.write('250 ok\r\n');
      else if (verb === 'RCPT') { rcpt = (line.match(/<([^>]*)>/) || [])[1] || ''; socket.write('250 ok\r\n'); }
      else if (verb === 'DATA') { state = 'data'; socket.write('354 go ahead\r\n'); }
      else if (verb === 'QUIT') socket.end('221 bye\r\n');
      else socket.write('500 unknown\r\n');
    }
  });
});
server.listen(0, '127.0.0.1', () => fs.writeFileSync(path.join(dir, 'port'), String(server.address().port)));
