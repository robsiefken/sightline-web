// Shared IPv4 target parsing: host, CIDR block and a.b.c.d-a.b.c.e range.

function ipToInt(ip: string): number | null {
  const parts = ip.split('.');
  if (parts.length !== 4) return null;
  let value = 0;
  for (const part of parts) {
    if (!/^\d{1,3}$/.test(part)) return null;
    const n = Number(part);
    if (n < 0 || n > 255) return null;
    value = value * 256 + n;
  }
  return value;
}

function intToIp(value: number): string {
  return [24, 16, 8, 0].map((shift) => Math.floor(value / 2 ** shift) % 256).join('.');
}

export interface TargetExpansion {
  targets: string[];
  kind: 'cidr' | 'range' | 'host' | 'hostname';
  label: string;
}

export function expandTargets(raw: string): TargetExpansion {
  const target = raw.trim();
  if (!target) throw new Error('Enter an IPv4 address, range or CIDR block, for example 192.168.10.0/24.');

  let first = 0;
  let last = 0;
  let kind: 'cidr' | 'range' | 'host' = 'host';

  if (target.includes('/')) {
    const [ip, prefixRaw] = target.split('/');
    const base = ipToInt(ip);
    const prefix = Number(prefixRaw);
    if (base === null || !Number.isInteger(prefix) || prefix < 8 || prefix > 32) {
      throw new Error('Invalid CIDR block. Example: 192.168.10.0/24.');
    }
    const size = 2 ** (32 - prefix);
    first = base - (base % size) + (prefix <= 30 ? 1 : 0);
    last = base - (base % size) + size - (prefix <= 30 ? 2 : 1);
    kind = 'cidr';
  } else if (target.includes('-')) {
    const [startRaw, endRaw] = target.split('-').map((s) => s.trim());
    let endIp = endRaw;
    if (startRaw.includes('.') && endRaw && !endRaw.includes('.')) {
      const parts = startRaw.split('.');
      parts[3] = endRaw;
      endIp = parts.join('.');
    }
    const start = ipToInt(startRaw);
    const end = ipToInt(endIp);
    if (start === null || end === null || end < start) throw new Error('Invalid IP range. Example: 192.168.10.20-192.168.10.60.');
    first = start;
    last = end;
    kind = 'range';
  } else {
    const value = ipToInt(target);
    if (value === null) throw new Error('Invalid IPv4 address. Example: 192.168.10.25.');
    first = value;
    last = value;
  }

  if (last < first) throw new Error('The target range contains no usable host addresses.');
  const targets: string[] = [];
  for (let v = first; v <= last; v += 1) targets.push(intToIp(v));
  return { targets, kind, label: target };
}

