// Minimal SSH server for tests/smoke.php.
// Accepts password "smoke-pass" for user "inventory", answers exec with a POSIX probe fixture,
// and prints "PORT <n>" on stdout when ready. Needs the ssh2 package (SIGHTLINE_SSH2_MODULE).
'use strict';

const crypto = require('node:crypto');
const ssh2Path = process.env.SIGHTLINE_SSH2_MODULE || 'ssh2';
const { Server } = require(ssh2Path);

// ECDSA host key: phpseclib 3 negotiates ecdsa-sha2-nistp256 without extra settings.
const { privateKey } = crypto.generateKeyPairSync('ec', {
  namedCurve: 'prime256v1',
  privateKeyEncoding: { type: 'sec1', format: 'pem' },
  publicKeyEncoding: { type: 'spki', format: 'pem' },
});

const FIXTURE = [
  '###OS',
  'Ubuntu 24.04.1 LTS',
  '###HOST',
  'lt-smoke-01',
  '###UNAME',
  'Linux 6.8.0-45-generic x86_64',
  '###CPU',
  'Intel(R) Core(TM) i7-10700 CPU @ 2.90GHz',
  '###CORES',
  '8',
  '###MEM',
  '17179869184',
  '###DISK',
  '512110190592',
  '###VENDOR',
  'Dell Inc.',
  '###PRODUCT',
  'OptiPlex 7080',
  '###SERIAL',
  'SMOKE1234',
  '###END',
  '',
].join('\n');

const server = new Server({ hostKeys: [privateKey] }, (client) => {
  client.on('authentication', (ctx) => {
    if (ctx.method === 'password' && ctx.username === 'inventory' && ctx.password === 'smoke-pass') {
      ctx.accept();
    } else {
      // Advertise password auth so the client tries it after the initial "none" probe.
      ctx.reject(['password']);
    }
  });
  client.on('ready', () => {
    client.on('session', (accept) => {
      const session = accept();
      session.on('exec', (acceptExec, _reject, info) => {
        const stream = acceptExec();
        const command = (info && info.command) || '';
        if (command.includes('###')) {
          stream.write(FIXTURE);
        } else {
          // Credential test: short uname probe.
          stream.write('Linux 6.8.0-45-generic x86_64\n');
        }
        stream.exit(0);
        stream.end();
      });
    });
  });
  client.on('error', () => {});
});

server.on('error', (err) => {
  console.error('mock ssh server error: ' + err.message);
  process.exit(1);
});

server.listen(0, '127.0.0.1', () => {
  console.log('PORT ' + server.address().port);
});
