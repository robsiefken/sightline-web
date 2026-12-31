// Shared asset online/offline check.
// The caller supplies the ping and TCP probe functions. This keeps the decision
// logic the same on the Node server, the portable app and the site agent.

export interface AssetProbeTarget {
  id: string;
  ip: string | null;
  isDemo: boolean;
}

export interface PingProbeResult {
  /** true when the host replied, false when the ping ran with no reply, null when ping could not run. */
  reachable: boolean | null;
  replyMs: number | null;
  error?: string;
}

export interface TcpProbeResult {
  /** true when a TCP port answered or refused, false when the network reports the host unreachable, null when probes cannot tell. */
  reachable: boolean | null;
}

export type ProbeSkipReason = 'demo' | 'no-ip';

export interface ReachabilityDecision {
  checked: boolean;
  reachable: boolean | null;
  replyMs: number | null;
  reason?: ProbeSkipReason;
  error?: string;
}

export type PingFn = (host: string) => Promise<PingProbeResult>;
export type TcpFallbackFn = (host: string) => Promise<TcpProbeResult>;

/**
 * Run one quick ping, then a TCP fallback when ICMP gives no answer or cannot run.
 * A refused TCP connection proves the host is up. An unreachable error proves it is down.
 * When neither probe can tell, the status stays unchanged.
 */
export async function checkAssetReachability(
  target: AssetProbeTarget,
  pingFn: PingFn,
  tcpFallbackFn: TcpFallbackFn,
): Promise<ReachabilityDecision> {
  if (target.isDemo) return { checked: false, reachable: null, replyMs: null, reason: 'demo' };
  if (!target.ip) return { checked: false, reachable: null, replyMs: null, reason: 'no-ip' };
  const ping = await pingFn(target.ip);
  let reachable = ping.reachable;
  let replyMs = ping.replyMs;
  let error = ping.error;
  if (reachable !== true) {
    // ICMP can be blocked, or the host may have no usable ping command. Try TCP before giving up.
    let tcp: TcpProbeResult = { reachable: null };
    try {
      tcp = await tcpFallbackFn(target.ip);
    } catch { /* treat as unknown */ }
    if (tcp.reachable === null) {
      return {
        checked: false,
        reachable: null,
        replyMs: null,
        error: ping.error ?? 'No ICMP reply and no TCP answer. The host may block probes, so the status is unchanged.',
      };
    }
    reachable = tcp.reachable;
    replyMs = null;
    error = undefined;
  }
  return {
    checked: reachable !== null,
    reachable,
    replyMs,
    ...(error ? { error } : {}),
  };
}

/** Map a probe decision to the status value to store, or null when the status should not change. */
export function assetStatusForReachability(reachable: boolean | null): 'online' | 'offline' | null {
  if (reachable === true) return 'online';
  if (reachable === false) return 'offline';
  return null;
}
