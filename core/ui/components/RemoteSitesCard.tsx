import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Copy, KeyRound, Play, RadioTower, Trash2 } from 'lucide-react';
import { apiDelete, apiGet, apiPost, formatDateTime, timeAgo } from '../lib/api';
import { Field, InlineNotice, Modal, Spinner } from './ui';
import { useAppActions } from '../lib/app-context';

interface SiteCommand {
  id: string;
  siteId: string;
  type: string;
  label: string;
  payload: Record<string, unknown>;
  status: 'queued' | 'delivered' | 'completed' | 'failed';
  createdAt: string;
  deliveredAt: string | null;
  completedAt: string | null;
  result: string | null;
  error: string | null;
}

interface SyncStatus {
  lastSyncAt?: string;
  ok?: boolean;
  message?: string;
  localSiteName?: string | null;
  platform?: string | null;
  agentVersion?: string | null;
  assetCount?: number;
}

interface RemoteSite {
  siteId: string;
  siteName: string;
  keyPrefix: string | null;
  hasKey: boolean;
  lastSeenAt: string | null;
  agentVersion: string | null;
  lastIp: string | null;
  lastError: string | null;
  assetsWithIp: number;
  queuedCount: number;
  syncStatus: SyncStatus | null;
  recentCommands: SiteCommand[];
}

interface NewKey {
  siteId: string;
  siteName: string;
  key: string;
  keyPrefix: string;
}

const COMMAND_TYPES: { value: string; label: string; hint: string }[] = [
  { value: 'check_status', label: 'Check status', hint: 'Ping every asset with an IP address at this site from the site app.' },
  { value: 'ping', label: 'Ping host', hint: 'Ping one private host from the site app.' },
  { value: 'run_scan', label: 'Run scan', hint: 'Start a live scan on the site app. Private targets only.' },
  { value: 'update_app', label: 'Update app', hint: 'Download the latest Windows portable app release, install it on the site app and restart it. Run a sync on the site app to start.' },
];

const PROFILE_OPTIONS = [
  { value: 'quick', label: 'Quick sweep' },
  { value: 'deep', label: 'Deep inventory' },
  { value: 'windows-wmi', label: 'Windows fleet' },
  { value: 'network-snmp', label: 'Network gear' },
  { value: 'linux-ssh', label: 'Linux servers' },
  { value: 'lldp', label: 'LLDP topology' },
  { value: 'custom', label: 'Custom' },
];

const STATUS_PILL: Record<SiteCommand['status'], string> = {
  queued: 'pill pill--neutral',
  delivered: 'pill pill--info',
  completed: 'pill pill--success',
  failed: 'pill pill--danger',
};

function commandDetail(command: SiteCommand): string {
  if (command.type === 'ping') return typeof command.payload.host === 'string' ? command.payload.host : '';
  if (command.type === 'run_scan') {
    const target = typeof command.payload.target === 'string' ? command.payload.target : '';
    const profile = typeof command.payload.profile === 'string' ? command.payload.profile : '';
    return target ? `${target}${profile ? ` · ${profile}` : ''}` : '';
  }
  if (command.type === 'update_app') return 'Latest release from GitHub';
  return 'Site assets with an IP';
}

/**
 * Remote sites card for the PHP web version. Shows the Windows portable app
 * instances that sync with this web version, manages site keys,
 * and queues commands for a site. The site app runs them on its next sync.
 */
export function RemoteSitesCard() {
  const { can } = useAppActions();
  const canManageAll = can('users.manage');
  const [items, setItems] = useState<RemoteSite[] | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);
  const [newKey, setNewKey] = useState<NewKey | null>(null);
  const [copied, setCopied] = useState<string | null>(null);
  const [queueSite, setQueueSite] = useState<RemoteSite | null>(null);
  const [commandType, setCommandType] = useState('check_status');
  const [host, setHost] = useState('');
  const [target, setTarget] = useState('');
  const [profile, setProfile] = useState('quick');
  const [queueBusy, setQueueBusy] = useState(false);
  const [queueError, setQueueError] = useState<string | null>(null);

  const load = useCallback(() => {
    apiGet<{ items: RemoteSite[] }>('/api/agents')
      .then((res) => setItems(res.items))
      .catch(() => setItems(null));
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const recentCommands = useMemo(() => {
    if (!items) return [];
    const all: { siteName: string; command: SiteCommand }[] = [];
    for (const site of items) {
      for (const command of site.recentCommands ?? []) all.push({ siteName: site.siteName, command });
    }
    all.sort((a, b) => (a.command.createdAt < b.command.createdAt ? 1 : a.command.createdAt > b.command.createdAt ? -1 : 0));
    return all.slice(0, 12);
  }, [items]);

  if (!items) return null;

  async function createKey(site: RemoteSite) {
    setBusy(site.siteId);
    setError(null);
    setCopied(null);
    setNotice(null);
    try {
      const res = await apiPost<NewKey>(`/api/sites/${site.siteId}/agent-key`, {});
      setNewKey(res);
      load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not create the site key.');
    } finally {
      setBusy(null);
    }
  }

  async function revokeKey(site: RemoteSite) {
    if (!window.confirm(`Revoke the site key for ${site.siteName}? The site app stops syncing with this site until you add a new key.`)) return;
    setBusy(site.siteId);
    setError(null);
    setNotice(null);
    try {
      await apiDelete(`/api/sites/${site.siteId}/agent-key`);
      if (newKey?.siteId === site.siteId) setNewKey(null);
      load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not revoke the site key.');
    } finally {
      setBusy(null);
    }
  }

  async function copy(text: string, label: string) {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(label);
      window.setTimeout(() => setCopied(null), 2000);
    } catch { /* the value stays visible so the user can copy it by hand */ }
  }

  function openQueue(site: RemoteSite) {
    setQueueSite(site);
    setCommandType('check_status');
    setHost('');
    setTarget('');
    setProfile('quick');
    setQueueError(null);
  }

  async function submitQueue(event: FormEvent) {
    event.preventDefault();
    if (!queueSite) return;
    setQueueBusy(true);
    setQueueError(null);
    setNotice(null);
    try {
      const payload: Record<string, unknown> = {};
      if (commandType === 'ping') payload.host = host.trim();
      if (commandType === 'run_scan') {
        payload.target = target.trim();
        payload.profile = profile;
      }
      await apiPost('/api/site-commands', { siteId: queueSite.siteId, type: commandType, payload });
      setNotice({ tone: 'success', text: `Command queued for ${queueSite.siteName}. The site app runs it on its next sync.` });
      setQueueSite(null);
      load();
    } catch (err) {
      setQueueError(err instanceof Error ? err.message : 'Could not queue the command.');
    } finally {
      setQueueBusy(false);
    }
  }

  async function cancelCommand(command: SiteCommand) {
    setError(null);
    setNotice(null);
    try {
      await apiDelete(`/api/site-commands/${command.id}`);
      load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not cancel the command.');
    }
  }

  const siteUrl = typeof window !== 'undefined' ? window.location.origin : 'https://sightline.example.com';
  const activeType = COMMAND_TYPES.find((item) => item.value === commandType) ?? COMMAND_TYPES[0];

  return (
    <section>
      <div className="section-head">
        <div>
          <h2 className="section-title">Remote sites</h2>
          <p className="page-sub">{canManageAll
            ? 'The Windows portable app is the site agent. It runs at a site and keeps its own local database. Create a site key, then enter this web URL, the key and the site in that app under Settings → Web sync. The app syncs only its own site&apos;s assets and runs commands queued here for that site.'
            : 'These are the remote sites assigned to your account. You can create or revoke site keys and queue or cancel commands for these sites.'}</p>
        </div>
      </div>
      <div className="card table-card">
        <div style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
          {error && <InlineNotice tone="error">{error}</InlineNotice>}
          {notice && <InlineNotice tone={notice.tone}>{notice.text}</InlineNotice>}
          {newKey && (
            <InlineNotice tone="success">
              <div style={{ display: 'grid', gap: 6 }}>
                <div><b>Site key for {newKey.siteName}.</b> Copy it now. It is not shown again.</div>
                <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                  <code style={{ wordBreak: 'break-all' }}>{newKey.key}</code>
                  <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void copy(newKey.key, 'key'); }}>
                    <Copy size={14} /> {copied === 'key' ? 'Copied' : 'Copy key'}
                  </button>
                </div>
                <div className="page-sub">In the Windows portable app for {newKey.siteName}, open <b>Settings → Web sync</b> and enter these values:</div>
                <pre style={{ margin: 0, whiteSpace: 'pre-wrap' }}>{`Web version URL: ${siteUrl}\nSite key: ${newKey.key}\nLocal site for web sync: ${newKey.siteName}`}</pre>
                <div className="page-sub">Set a sync frequency if the app should sync by itself, or use <b>Sync now</b>. The app needs the web URL and the site key; sync frequency is optional.</div>
              </div>
            </InlineNotice>
          )}
          {items.length === 0 ? (
            <div className="page-sub">{canManageAll ? 'No sites yet. Add a site above, then come back to create its key.' : 'No remote sites are assigned to your account. Ask a Super Admin to assign sites to your user.'}</div>
          ) : (
            <div className="table-scroll">
              <table className="data-table">
                <thead>
                  <tr><th>Site</th><th>Site key</th><th>Site app</th><th>Last sync</th><th>Assets with IP</th><th aria-label="Actions" /></tr>
                </thead>
                <tbody>
                  {items.map((site) => {
                    const sync = site.syncStatus;
                    const appLabel = [sync?.localSiteName, sync?.platform, sync?.agentVersion ? `v${sync.agentVersion}` : ''].filter(Boolean).join(' · ');
                    return (
                      <tr key={site.siteId}>
                        <td>
                          <div className="site-cell">
                            <span className="site-cell__icon"><RadioTower size={15} /></span>
                            <div><strong>{site.siteName}</strong><small>{site.hasKey ? (site.queuedCount > 0 ? `${site.queuedCount} queued command${site.queuedCount === 1 ? '' : 's'}` : 'Site app') : 'No key'}</small></div>
                          </div>
                        </td>
                        <td>
                          {site.hasKey
                            ? <span className="pill pill--info"><KeyRound size={12} /> {site.keyPrefix}…</span>
                            : <span className="pill pill--neutral">No key</span>}
                        </td>
                        <td>
                          {appLabel
                            ? <span title={sync?.message ?? ''}>{appLabel}</span>
                            : <span className="page-sub">Not connected</span>}
                        </td>
                        <td>
                          {sync?.lastSyncAt ? (
                            <span className="time-cell" title={formatDateTime(sync.lastSyncAt)}>
                              {timeAgo(sync.lastSyncAt)}{sync.ok === false ? ' · failed' : ''}
                            </span>
                          ) : site.lastSeenAt ? (
                            <span className="time-cell" title={formatDateTime(site.lastSeenAt)}>{timeAgo(site.lastSeenAt)}</span>
                          ) : <span className="page-sub">Never</span>}
                        </td>
                        <td>{site.assetsWithIp}</td>
                        <td>
                          <div className="row-actions">
                            <button type="button" className="btn btn--secondary btn--sm" onClick={() => { openQueue(site); }} disabled={!site.hasKey} title={site.hasKey ? 'Queue a command for this site' : 'Create a site key first'}>
                              <Play size={13} /> Queue command
                            </button>
                            <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void createKey(site); }} disabled={busy === site.siteId}>
                              {busy === site.siteId ? <Spinner size={13} /> : <KeyRound size={13} />} {site.hasKey ? 'New key' : 'Create key'}
                            </button>
                            {site.hasKey && (
                              <button type="button" className="icon-btn icon-btn--sm" onClick={() => { void revokeKey(site); }} disabled={busy === site.siteId} title="Revoke site key" aria-label={`Revoke key for ${site.siteName}`}>
                                <Trash2 size={14} />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}

          {recentCommands.length > 0 && (
            <div style={{ display: 'grid', gap: 8 }}>
              <h3 className="section-title" style={{ fontSize: '1rem' }}>Recent site commands</h3>
              <div className="table-scroll">
                <table className="data-table">
                  <thead>
                    <tr><th>Site</th><th>Command</th><th>Status</th><th>Queued</th><th>Result</th><th aria-label="Actions" /></tr>
                  </thead>
                  <tbody>
                    {recentCommands.map(({ siteName, command }) => (
                      <tr key={command.id}>
                        <td>{siteName}</td>
                        <td><strong>{command.label}</strong><div className="page-sub">{commandDetail(command)}</div></td>
                        <td><span className={STATUS_PILL[command.status]}>{command.status}</span></td>
                        <td><span className="time-cell" title={formatDateTime(command.createdAt)}>{timeAgo(command.createdAt)}</span></td>
                        <td>{command.result ?? command.error ?? <span className="page-sub">{command.status === 'queued' ? 'Waiting for the site app' : command.status === 'delivered' ? 'Running on the site app' : ''}</span>}</td>
                        <td>
                          {command.status === 'queued' && (
                            <button type="button" className="icon-btn icon-btn--sm" onClick={() => { void cancelCommand(command); }} title="Cancel queued command" aria-label="Cancel queued command">
                              <Trash2 size={14} />
                            </button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </div>
      </div>

      <Modal
        open={queueSite !== null}
        onClose={() => setQueueSite(null)}
        title="Queue a site command"
        subtitle={queueSite ? `The site app for ${queueSite.siteName} runs this on its next sync.` : undefined}
        icon={<Play size={18} />}
        size="sm"
      >
        <form onSubmit={(event) => { void submitQueue(event); }} style={{ display: 'grid', gap: 12 }}>
          {queueError && <InlineNotice tone="error">{queueError}</InlineNotice>}
          <Field label="Command">
            <select className="input" value={commandType} onChange={(e) => setCommandType(e.target.value)}>
              {COMMAND_TYPES.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
            </select>
          </Field>
          <div className="page-sub">{activeType.hint}</div>
          {commandType === 'ping' && (
            <Field label="Host" hint="Private IPv4 address, loopback or a hostname that resolves on the site network." required>
              <input className="input" value={host} onChange={(e) => setHost(e.target.value)} placeholder="e.g. 10.20.30.2" maxLength={253} required />
            </Field>
          )}
          {commandType === 'run_scan' && (
            <>
              <Field label="Target" hint="Private IPv4 address, range, CIDR block or hostname. Other targets are refused." required>
                <input className="input" value={target} onChange={(e) => setTarget(e.target.value)} placeholder="e.g. 192.168.10.0/24" maxLength={253} required />
              </Field>
              <Field label="Profile">
                <select className="input" value={profile} onChange={(e) => setProfile(e.target.value)}>
                  {PROFILE_OPTIONS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                </select>
              </Field>
            </>
          )}
          <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end' }}>
            <button type="button" className="btn btn--ghost" onClick={() => setQueueSite(null)} disabled={queueBusy}>Cancel</button>
            <button type="submit" className="btn btn--primary" disabled={queueBusy}>
              {queueBusy ? <><Spinner size={14} /> Queueing…</> : <><Play size={14} /> Queue command</>}
            </button>
          </div>
        </form>
      </Modal>
    </section>
  );
}
