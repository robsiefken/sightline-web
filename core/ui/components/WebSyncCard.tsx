import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { CheckCircle2, Globe, RefreshCw, Trash2 } from 'lucide-react';
import type { Site } from '../../model/types';
import { apiGet, apiPost, apiPut, formatDateTime, timeAgo } from '../lib/api';
import { Field, InlineNotice, Spinner } from './ui';

interface SyncLast {
  at: string;
  ok: boolean;
  message: string;
  siteName?: string;
  created?: number;
  updated?: number;
  commandsRun?: number;
}

interface SyncSettings {
  webUrl: string;
  siteId: string | null;
  siteName: string | null;
  siteKeySet: boolean;
  siteKeyPrefix: string | null;
  syncIntervalMinutes: number;
  configured: boolean;
  lastSync: SyncLast | null;
  pendingResults: number;
}

interface SyncNowResult {
  ok: boolean;
  message: string;
  settings: SyncSettings;
}

const FREQUENCIES: { value: number; label: string }[] = [
  { value: 0, label: 'Off (manual sync only)' },
  { value: 5, label: 'Every 5 minutes' },
  { value: 15, label: 'Every 15 minutes' },
  { value: 30, label: 'Every 30 minutes' },
  { value: 60, label: 'Every hour' },
  { value: 240, label: 'Every 4 hours' },
  { value: 1440, label: 'Every day' },
];

/**
 * Web sync settings for the Node app and the portable app.
 * The app keeps all data in its local database. With a web URL, site key and
 * local site set, it syncs only that site's assets and runs commands queued on
 * the PHP web version for that site.
 */
export function WebSyncCard() {
  const [settings, setSettings] = useState<SyncSettings | null>(null);
  const [sites, setSites] = useState<Site[]>([]);
  const [webUrl, setWebUrl] = useState('');
  const [siteId, setSiteId] = useState('');
  const [interval, setInterval] = useState(0);
  const [siteKey, setSiteKey] = useState('');
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [syncing, setSyncing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);

  const applySettings = useCallback((next: SyncSettings) => {
    setSettings(next);
    setWebUrl(next.webUrl);
    setSiteId(next.siteId ?? '');
    setInterval(next.syncIntervalMinutes);
  }, []);

  const load = useCallback(() => {
    setError(null);
    Promise.all([
      apiGet<SyncSettings>('/api/sync/settings'),
      apiGet<{ items: Site[] }>('/api/sites'),
    ])
      .then(([syncSettings, siteRes]) => {
        applySettings(syncSettings);
        setSites(siteRes.items);
      })
      .catch((err) => setError(err instanceof Error ? err.message : 'Could not load web sync settings.'))
      .finally(() => setLoading(false));
  }, [applySettings]);

  useEffect(() => {
    load();
  }, [load]);

  async function save(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError(null);
    setNotice(null);
    try {
      const payload: Record<string, unknown> = {
        webUrl: webUrl.trim(),
        siteId: siteId || null,
        syncIntervalMinutes: interval,
      };
      if (siteKey.trim()) payload.siteKey = siteKey.trim();
      const next = await apiPut<SyncSettings>('/api/sync/settings', payload);
      applySettings(next);
      setSiteKey('');
      setNotice({ tone: 'success', text: next.configured ? 'Web sync settings saved. The app syncs with the web version at the set frequency.' : 'Web sync settings saved. Sync stays off until a web URL, site key and local site are set.' });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not save web sync settings.');
    } finally {
      setSaving(false);
    }
  }

  async function removeKey() {
    if (!settings || !window.confirm('Remove the site key from this app? Sync stops until you enter a new key.')) return;
    setSaving(true);
    setError(null);
    setNotice(null);
    try {
      const next = await apiPut<SyncSettings>('/api/sync/settings', { clearSiteKey: true });
      applySettings(next);
      setSiteKey('');
      setNotice({ tone: 'success', text: 'Site key removed. Local data stays in the local database.' });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not remove the site key.');
    } finally {
      setSaving(false);
    }
  }

  async function syncNow() {
    setSyncing(true);
    setError(null);
    setNotice(null);
    try {
      const result = await apiPost<SyncNowResult>('/api/sync/now', {});
      applySettings(result.settings);
      setNotice({ tone: result.ok ? 'success' : 'error', text: result.message });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not sync with the web version.');
    } finally {
      setSyncing(false);
    }
  }

  if (loading) {
    return (
      <section>
        <div className="section-head"><div><h2 className="section-title">Web sync</h2></div></div>
        <div className="card table-card"><div style={{ padding: '16px 18px' }}><Spinner size={14} /> Loading web sync settings…</div></div>
      </section>
    );
  }

  const frequencyOptions = FREQUENCIES.some((option) => option.value === interval)
    ? FREQUENCIES
    : [...FREQUENCIES, { value: interval, label: `Every ${interval} minutes` }];

  return (
    <section>
      <div className="section-head">
        <div>
          <h2 className="section-title">Web sync</h2>
          <p className="page-sub">Optional link to the PHP web version. This app keeps all data in its local database and works without it. With a web URL, site key and sync frequency set, it syncs only the chosen site&apos;s assets to the web version and runs commands queued there for that site.</p>
        </div>
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void syncNow(); }} disabled={!settings?.configured || syncing || saving} title={settings?.configured ? 'Sync now' : 'Add a web URL, site key and site first'}>
          {syncing ? <><Spinner size={14} /> Syncing…</> : <><RefreshCw size={14} /> Sync now</>}
        </button>
      </div>
      <div className="card table-card">
        <form onSubmit={(event) => { void save(event); }} style={{ padding: '16px 18px', display: 'grid', gap: 12 }}>
          {error && <InlineNotice tone="error">{error}</InlineNotice>}
          {notice && <InlineNotice tone={notice.tone}>{notice.text}</InlineNotice>}
          {settings && (
            <div className="page-sub" style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <Globe size={14} />
              {settings.configured
                ? <span><b>Sync is on</b> for {settings.siteName ?? 'this site'}{settings.syncIntervalMinutes > 0 ? ` · every ${settings.syncIntervalMinutes} minute${settings.syncIntervalMinutes === 1 ? '' : 's'}` : ' · manual sync only'}.</span>
                : <span><b>Sync is off.</b> You can use this app fully offline with local data only.</span>}
              {settings.pendingResults > 0 && <span>· {settings.pendingResults} command result{settings.pendingResults === 1 ? '' : 's'} waiting to send.</span>}
            </div>
          )}
          <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))' }}>
            <Field label="Web version URL" hint="Optional. Example: https://sightline.example.com">
              <input className="input" type="url" value={webUrl} onChange={(e) => setWebUrl(e.target.value)} placeholder="https://sightline.example.com" maxLength={500} />
            </Field>
            <Field label="Local site for web sync" hint="Only assets assigned to this site sync with the web version.">
              <select className="input" value={siteId} onChange={(e) => setSiteId(e.target.value)}>
                <option value="">Not set</option>
                {sites.map((site) => <option key={site.id} value={site.id}>{site.name}</option>)}
              </select>
            </Field>
            <Field label="Site key" hint={settings?.siteKeySet ? 'A key is saved. Leave this blank to keep it.' : 'Create a site key on the web version under Settings → Remote sites.'}>
              <input className="input" type="password" autoComplete="off" value={siteKey} onChange={(e) => setSiteKey(e.target.value)} placeholder={settings?.siteKeySet ? `${settings.siteKeyPrefix ?? 'sk_'}… (saved)` : 'sk_…'} maxLength={200} />
            </Field>
            <Field label="Sync frequency" hint="Optional. Off means manual sync only. Local data always stays in the local database.">
              <select className="input" value={interval} onChange={(e) => setInterval(Number(e.target.value))}>
                {frequencyOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
              </select>
            </Field>
          </div>
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <button type="submit" className="btn btn--primary btn--sm" disabled={saving}>
              {saving ? <><Spinner size={14} /> Saving…</> : <><CheckCircle2 size={14} /> Save sync settings</>}
            </button>
            {settings?.siteKeySet && (
              <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void removeKey(); }} disabled={saving}>
                <Trash2 size={14} /> Remove key
              </button>
            )}
          </div>
          {settings?.lastSync && (
            <div className="page-sub">
              Last sync: {settings.lastSync.ok ? 'OK' : 'Failed'} · <span title={formatDateTime(settings.lastSync.at)}>{timeAgo(settings.lastSync.at)}</span> · {settings.lastSync.message}
            </div>
          )}
        </form>
      </div>
    </section>
  );
}
