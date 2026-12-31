import { useCallback, useEffect, useState } from 'react';
import { Copy, KeyRound, RadioTower, Trash2 } from 'lucide-react';
import { apiDelete, apiGet, apiPost, formatDateTime, timeAgo } from '../lib/api';
import { InlineNotice, Spinner } from './ui';

interface AgentSite {
  siteId: string;
  siteName: string;
  keyPrefix: string | null;
  hasKey: boolean;
  lastSeenAt: string | null;
  agentVersion: string | null;
  lastIp: string | null;
  lastError: string | null;
  assetsWithIp: number;
}

interface NewKey {
  siteId: string;
  siteName: string;
  key: string;
  keyPrefix: string;
}

/**
 * Site agent keys for the PHP site. The endpoint only exists on the PHP form,
 * so the card stays hidden on the Node and portable apps.
 */
export function SiteAgentsCard() {
  const [items, setItems] = useState<AgentSite[] | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [newKey, setNewKey] = useState<NewKey | null>(null);
  const [copied, setCopied] = useState(false);

  const load = useCallback(() => {
    apiGet<{ items: AgentSite[] }>('/api/agents')
      .then((res) => setItems(res.items))
      .catch(() => setItems(null));
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  if (!items) return null;

  async function createKey(site: AgentSite) {
    setBusy(site.siteId);
    setError(null);
    setCopied(false);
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

  async function revokeKey(site: AgentSite) {
    if (!window.confirm(`Revoke the site key for ${site.siteName}? The agent at this site stops sending results until you add a new key.`)) return;
    setBusy(site.siteId);
    setError(null);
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

  async function copy(text: string) {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch { /* the key stays visible so the user can copy it by hand */ }
  }

  const siteUrl = typeof window !== 'undefined' ? window.location.origin : 'https://sightline.example.com';

  return (
    <section>
      <div className="section-head">
        <div>
          <h2 className="section-title">Site agents</h2>
          <p className="page-sub">A site agent is a small portable Windows app at each site. It runs ping and LLDP checks on that site network and sends the results here over HTTPS with the site key. Add a site above, then create a key for it.</p>
        </div>
      </div>
      <div className="card table-card">
        <div style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
          {error && <InlineNotice tone="error">{error}</InlineNotice>}
          {newKey && (
            <InlineNotice tone="success">
              <div style={{ display: 'grid', gap: 6 }}>
                <div><b>Site key for {newKey.siteName}.</b> Copy it now. It is not shown again.</div>
                <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                  <code style={{ wordBreak: 'break-all' }}>{newKey.key}</code>
                  <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void copy(newKey.key); }}>
                    <Copy size={14} /> {copied ? 'Copied' : 'Copy key'}
                  </button>
                </div>
                <div className="page-sub">Put these two values in <code>agent.config.json</code> beside <code>SightlineAgent.exe</code> at the site:</div>
                <pre style={{ margin: 0, whiteSpace: 'pre-wrap' }}>{`"siteUrl": "${siteUrl}",\n"siteKey": "${newKey.key}"`}</pre>
                <div className="page-sub">Then run <code>SightlineAgent.exe --once</code> to test. See robsiefken/sightline-agent for setup details.</div>
              </div>
            </InlineNotice>
          )}
          {items.length === 0 ? (
            <div className="page-sub">No sites yet. Add a site above, then come back to create its key.</div>
          ) : (
            <div className="table-scroll">
              <table className="data-table">
                <thead>
                  <tr><th>Site</th><th>Site key</th><th>Assets with IP</th><th>Last report</th><th aria-label="Actions" /></tr>
                </thead>
                <tbody>
                  {items.map((site) => (
                    <tr key={site.siteId}>
                      <td>
                        <div className="site-cell">
                          <span className="site-cell__icon"><RadioTower size={15} /></span>
                          <div><strong>{site.siteName}</strong><small>Agent site</small></div>
                        </div>
                      </td>
                      <td>
                        {site.hasKey
                          ? <span className="pill pill--info"><KeyRound size={12} /> {site.keyPrefix}…</span>
                          : <span className="pill pill--neutral">No key</span>}
                      </td>
                      <td>{site.assetsWithIp}</td>
                      <td>
                        {site.lastSeenAt ? (
                          <span className="time-cell" title={formatDateTime(site.lastSeenAt)}>
                            {timeAgo(site.lastSeenAt)}{site.agentVersion ? ` · v${site.agentVersion}` : ''}
                          </span>
                        ) : <span className="page-sub">Never</span>}
                      </td>
                      <td>
                        <div className="row-actions">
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
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>
    </section>
  );
}
