import { execFile } from 'node:child_process';
import net from 'node:net';
import path from 'node:path';
import { isValidHostTarget } from '../model/network';

// Shared ICMP and TCP probe helpers used by the Node server, the portable app
// and the site agent. The target is always passed as a checked argument.

export interface CommandResult {
  stdout: string;
  stderr: string;
  error?: NodeJS.ErrnoException & { killed?: boolean; signal?: NodeJS.Signals | null };
  timedOut: boolean;
}

export function withTimeout<T>(promise: Promise<T>, ms: number, message: string): Promise<T> {
  let timer: NodeJS.Timeout | undefined;
  return Promise.race([
    promise,
    new Promise<never>((_, reject) => {
      timer = setTimeout(() => reject(new Error(message)), ms);
    }),
  ]).finally(() => { if (timer) clearTimeout(timer); });
}

export function normalizeHost(hostInput: string): string {
  const host = hostInput.trim().replace(/^\[|\]$/g, '').replace(/\.$/, '');
  if (!isValidHostTarget(host)) throw new Error('Enter a valid host name or IPv4 address.');
  return host;
}

export function runCommand(file: string, args: string[], timeoutMs: number): Promise<CommandResult> {
  return new Promise((resolve) => {
    execFile(file, args, {
      timeout: timeoutMs,
      windowsHide: true,
      maxBuffer: 256 * 1024,
      encoding: 'utf8',
    }, (error, stdout, stderr) => {
      const err = error as (NodeJS.ErrnoException & { killed?: boolean; signal?: NodeJS.Signals | null }) | null;
      resolve({
        stdout: stdout ?? '',
        stderr: stderr ?? '',
        error: err ?? undefined,
        timedOut: Boolean(err && (err.killed || err.signal === 'SIGTERM')),
      });
    });
  });
}

export function windowsSystemExe(name: string): string {
  const root = process.env.SystemRoot || process.env.WINDIR || 'C:\\Windows';
  return path.join(root, 'System32', `${name}.exe`);
}

export function combineOutput(stdout: string, stderr: string): string {
  const text = [stdout.trim(), stderr.trim()].filter(Boolean).join('\n').trim();
  return text.length > 8000 ? `${text.slice(0, 8000)}\n…` : text;
}

export function firstLine(...chunks: string[]): string {
  for (const chunk of chunks) {
    const line = chunk.split(/\r?\n/).map((item) => item.trim()).find(Boolean);
    if (line) return line;
  }
  return '';
}

export function toNumber(value: string | undefined): number | null {
  if (value === undefined) return null;
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

export interface PingStats {
  sent: number;
  received: number;
  lossPercent: number;
  minMs: number | null;
  avgMs: number | null;
  maxMs: number | null;
}

export function parsePingOutput(output: string): PingStats {
  const text = output.replace(/\r/g, '');
  const sentMatch = /Sent\s*=\s*(\d+)/i.exec(text) ?? /(\d+)\s+packets transmitted/i.exec(text);
  const receivedMatch = /Received\s*=\s*(\d+)/i.exec(text) ?? /(\d+)\s+(?:packets\s+)?received/i.exec(text);
  const lossMatch = /\(([\d.]+)%\s+loss\)/i.exec(text) ?? /([\d.]+)%\s+packet loss/i.exec(text);
  const winRtt = /Minimum\s*=\s*(\d+)\s*ms,\s*Maximum\s*=\s*(\d+)\s*ms,\s*Average\s*=\s*(\d+)\s*ms/i.exec(text);
  const unixRtt = /(?:rtt|round-trip)\s+min\/avg\/max(?:\/mdev|\/stddev)?\s*=\s*([\d.]+)\/([\d.]+)\/([\d.]+)/i.exec(text);
  const sent = sentMatch ? Number(sentMatch[1]) : 0;
  const received = receivedMatch ? Number(receivedMatch[1]) : 0;
  const lossPercent = lossMatch ? Number(lossMatch[1]) : (sent > 0 ? Math.round(((sent - received) / sent) * 100) : 0);
  if (winRtt) {
    return { sent, received, lossPercent, minMs: Number(winRtt[1]), avgMs: Number(winRtt[3]), maxMs: Number(winRtt[2]) };
  }
  if (unixRtt) {
    return { sent, received, lossPercent, minMs: toNumber(unixRtt[1]), avgMs: toNumber(unixRtt[2]), maxMs: toNumber(unixRtt[3]) };
  }
  return { sent, received, lossPercent, minMs: null, avgMs: null, maxMs: null };
}

export function pingBinary(): string {
  return process.platform === 'win32' ? windowsSystemExe('ping') : 'ping';
}

export function pingArgs(count: number, host: string): string[] {
  return process.platform === 'win32'
    ? ['-n', String(count), '-w', '1000', host]
    : process.platform === 'darwin'
      ? ['-c', String(count), '-n', '-W', '1000', host]
      : ['-c', String(count), '-n', '-W', '1', host];
}

export interface QuickPingResult {
  /** true when the host replied, false when the ping ran with no reply, null when ping could not run. */
  reachable: boolean | null;
  replyMs: number | null;
  error?: string;
}

/** Send one ICMP echo with a short wait for a quick up or down check. */
export async function quickPing(hostInput: string): Promise<QuickPingResult> {
  let host: string;
  try {
    host = normalizeHost(hostInput);
  } catch (err) {
    return { reachable: null, replyMs: null, error: err instanceof Error ? err.message : 'Enter a valid host name or IPv4 address.' };
  }
  const result = await runCommand(pingBinary(), pingArgs(1, host), 4000);
  const raw = combineOutput(result.stdout, result.stderr);
  const stats = parsePingOutput(`${result.stdout}\n${result.stderr}`);
  if (result.error?.code === 'ENOENT') {
    return { reachable: null, replyMs: null, error: 'The ping command is not available on the Sightline server.' };
  }
  if (stats.received > 0) {
    return { reachable: true, replyMs: stats.avgMs ?? stats.minMs ?? null };
  }
  if (stats.sent === 0) {
    const error = /operation not permitted|permission denied/i.test(raw)
      ? 'The ping command is not permitted on the Sightline server.'
      : `Could not run ping. ${firstLine(result.stderr, result.stdout)}`;
    return { reachable: null, replyMs: null, error };
  }
  return { reachable: false, replyMs: null };
}

export interface QuickTcpResult {
  /** true when a TCP port answered or refused, false when the network reports the host unreachable, null when probes cannot tell. */
  reachable: boolean | null;
}

export const QUICK_TCP_FALLBACK_PORTS = [80, 443, 22, 445, 3389, 9100, 631, 8080];

/** Check a few TCP ports when ICMP gets no reply. A connection or refusal proves the host is up. */
export function quickTcpReachable(hostInput: string, ports: number[] = QUICK_TCP_FALLBACK_PORTS, timeoutMs = 800): Promise<QuickTcpResult> {
  let host: string;
  try {
    host = normalizeHost(hostInput);
  } catch {
    return Promise.resolve({ reachable: null });
  }
  if (!ports.length) return Promise.resolve({ reachable: null });
  return new Promise((resolve) => {
    const sockets: net.Socket[] = [];
    let pending = ports.length;
    let unreachable = false;
    let settled = false;
    const finish = (reachable: boolean | null) => {
      if (settled) return;
      settled = true;
      for (const socket of sockets) socket.destroy();
      resolve({ reachable });
    };
    const fail = () => {
      pending -= 1;
      if (pending === 0) finish(unreachable ? false : null);
    };
    for (const port of ports) {
      const socket = net.connect({ host, port });
      sockets.push(socket);
      let socketDone = false;
      const miss = () => {
        if (socketDone) return;
        socketDone = true;
        socket.destroy();
        fail();
      };
      socket.setTimeout(timeoutMs, miss);
      socket.once('connect', () => finish(true));
      socket.once('error', (err: NodeJS.ErrnoException) => {
        if (socketDone) return;
        const code = err.code ?? '';
        if (code === 'ECONNREFUSED' || code === 'ECONNRESET') {
          finish(true);
          return;
        }
        if (code === 'EHOSTUNREACH' || code === 'ENETUNREACH') unreachable = true;
        miss();
      });
    }
  });
}
