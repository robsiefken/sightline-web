import { useCallback, useEffect, useState } from 'react';
import { Download, RefreshCw } from 'lucide-react';
import type { UpdateStatus } from '../../model/updates';
import { apiGet, apiPost, formatDateTime, timeAgo } from '../lib/api';
import { useCapabilities } from '../lib/app-context';
import { InlineNotice, Spinner } from './ui';

/** Settings card that checks the app's public GitHub repo for a new release. */
export function UpdateCheckCard() {
  const capabilities = useCapabilities();
  const canUpdateOnServer = capabilities.form === 'php';
  const [status, setStatus] = useState<UpdateStatus | null>(null);
  const [loading, setLoading] = useState(true);
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    apiGet<UpdateStatus>('/api/updates/status')
      .then((result) => { if (active) setStatus(result); })
      .catch((err) => { if (active) setError(err instanceof Error ? err.message : 'Could not load the update status.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  const checkNow = useCallback(async () => {
    setChecking(true);
    setError(null);
    try {
      const result = await apiPost<UpdateStatus>('/api/updates/check', {});
      setStatus(result);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not check for updates.');
    } finally {
      setChecking(false);
    }
  }, []);

  const repoUrl = `https://github.com/${status?.repo ?? 'robsiefken/sightline-web'}/releases`;

  return (
    <section>
      <div className="section-head">
        <div>
          <h2 className="section-title">Updates</h2>
          <p className="page-sub">Sightline checks its public GitHub repo for a new release once a week on start.{canUpdateOnServer ? ' Use Update now to install the latest files.' : ''}</p>
        </div>
        <button type="button" className="btn btn--secondary btn--sm" onClick={() => { void checkNow(); }} disabled={checking || loading}>
          {checking ? <><Spinner size={14} /> Checking…</> : <><RefreshCw size={14} /> Check for updates</>}
        </button>
      </div>
      <div className="card table-card">
        <div style={{ padding: '16px 18px', display: 'grid', gap: 10 }}>
          {error && <InlineNotice tone="error">{error}</InlineNotice>}
          {loading ? (
            <span><Spinner size={14} /> Loading update status…</span>
          ) : status ? (
            <>
              <div>
                Installed version: <b>v{status.currentVersion}</b>
                {status.checkedAt && <span className="page-sub"> · Last checked {timeAgo(status.checkedAt)} ({formatDateTime(status.checkedAt)})</span>}
              </div>
              {status.updateAvailable && status.latestVersion ? (
                <div>
                  <InlineNotice tone="info">
                    Version <b>{status.latestVersion}</b> is available.
                    {status.releaseName ? ` ${status.releaseName}.` : ''} You have {status.currentVersion}.
                  </InlineNotice>
                  <div style={{ marginTop: 10, display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                    {canUpdateOnServer ? (
                      <a className="btn btn--primary btn--sm" href="/update.php">
                        <RefreshCw size={14} /> Update now
                      </a>
                    ) : status.downloadUrl && (
                      <a className="btn btn--primary btn--sm" href={status.downloadUrl} target="_blank" rel="noreferrer">
                        <Download size={14} /> Download version {status.latestVersion}
                      </a>
                    )}
                    <a className="btn btn--ghost btn--sm" href={status.releaseUrl} target="_blank" rel="noreferrer">Release notes</a>
                  </div>
                </div>
              ) : status.error ? (
                <InlineNotice tone="warn">{status.error} <a className="link-btn" href={repoUrl} target="_blank" rel="noreferrer">Open releases</a></InlineNotice>
              ) : (
                <div>You have the latest version{status.latestVersion ? ` (${status.latestVersion})` : ''}.</div>
              )}
            </>
          ) : null}
        </div>
      </div>
    </section>
  );
}
