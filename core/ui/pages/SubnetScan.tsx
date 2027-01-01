import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { ArrowDownToLine, CheckCircle2, Clock, Eye, Play, Radar, RefreshCw, ShieldCheck, Trash2, XCircle } from 'lucide-react';
import type { Credential, SubnetScan as SubnetScanRecord, SubnetScanDevice } from '../../model/types';
import { ASSET_TYPE_LABELS, apiDelete, apiGet, apiPost, formatDuration, formatTime, pluralize, timeAgo } from '../lib/api';
import { EmptyState, Field, InlineNotice, PageSkeleton, Spinner, cx } from '../components/ui';
import { useAppActions, useCapabilities } from '../lib/app-context';

const STATUS_META: Record<SubnetScanRecord['status'], { label: string; cls: string }> = {
  queued: { label: 'Queued', cls: 'info' },
  running: { label: 'Running', cls: 'running' },
  completed: { label: 'Completed', cls: 'ok' },
  failed: { label: 'Failed', cls: 'failed' },
};

function isActive(scan: SubnetScanRecord | null): boolean {
  return scan?.status === 'queued' || scan?.status === 'running';
}

function DeviceRow({ device }: { device: SubnetScanDevice }) {
  const identity = [
    [device.manufacturer, device.model].filter(Boolean).join(' '),
    device.serial ? `Serial ${device.serial}` : '',
    device.firmware ? `Firmware ${device.firmware}` : '',
  ].filter(Boolean);
  const system = [
    [device.os, device.osVersion].filter(Boolean).join(' '),
    device.notes.trim(),
  ].filter(Boolean);
  return (
    <tr>
      <td>
        <div className="history-name">
          <span>
            <strong>{device.hostname}</strong>
            <small>{[device.ip ?? 'No IP address', device.mac].filter(Boolean).join(' · ')}</small>
          </span>
        </div>
      </td>
      <td><span className="pill pill--neutral">{ASSET_TYPE_LABELS[device.type] ?? device.type}</span></td>
      <td>
        {identity.length > 0 ? identity.map((line) => <div key={line}>{line}</div>) : <span className="page-sub">No hardware details</span>}
      </td>
      <td>
        {system.length > 0
          ? system.map((line) => <div key={line} className={line === device.notes.trim() ? 'page-sub' : undefined}>{line}</div>)
          : <span className="page-sub">No system details</span>}
      </td>
      <td>
        {device.openPorts.length > 0
          ? <div className="row-actions">{device.openPorts.map((port) => <span className="pill pill--neutral mono" key={`${port.protocol}-${port.port}`}>{port.port}/{port.protocol}{port.product ? ` · ${port.product}` : ''}</span>)}</div>
          : <span className="page-sub">No probed ports open</span>}
      </td>
      <td>
        <div>{device.sources.map((source) => source.toUpperCase()).join(', ') || '—'}</div>
        {device.lldpLinks.length > 0 && (
          <div className="page-sub">
            {device.lldpLinks.map((link) => `${link.localPort} → ${link.neighbor}${link.neighborPort ? ` (${link.neighborPort})` : ''}`).join('; ')}
          </div>
        )}
      </td>
    </tr>
  );
}

export function SubnetScan() {
  const { can, toast } = useAppActions();
  const capabilities = useCapabilities();
  const canRun = can('discovery.run') && capabilities.subnetScan;
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [history, setHistory] = useState<SubnetScanRecord[]>([]);
  const [selected, setSelected] = useState<SubnetScanRecord | null>(null);
  const [credentials, setCredentials] = useState<Credential[]>([]);
  const [target, setTarget] = useState('');
  const [snmpCredentialId, setSnmpCredentialId] = useState('');
  const [sshCredentialId, setSshCredentialId] = useState('');
  const [starting, setStarting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<string | null>(null);
  const logRef = useRef<HTMLDivElement>(null);

  const loadHistory = useCallback(async (selectLatest = false) => {
    try {
      const res = await apiGet<{ items: SubnetScanRecord[] }>('/api/subnet-scans');
      setHistory(res.items);
      setSelected((current) => {
        if (current) return res.items.find((item) => item.id === current.id) ?? current;
        return selectLatest ? res.items[0] ?? null : null;
      });
      setError(null);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not load subnet scans.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadHistory(true);
  }, [loadHistory]);

  useEffect(() => {
    apiGet<{ items: Credential[] }>('/api/credentials')
      .then((res) => setCredentials(res.items.filter((cred) => cred.protocol === 'snmp' || cred.protocol === 'ssh')))
      .catch(() => setCredentials([]));
  }, []);

  const selectedId = selected?.id ?? null;
  const selectedActive = isActive(selected);

  useEffect(() => {
    if (!selectedId || !selectedActive) return;
    let cancelled = false;
    const poll = async () => {
      try {
        const fresh = await apiGet<SubnetScanRecord>(`/api/subnet-scans/${selectedId}`);
        if (cancelled) return;
        setSelected(fresh);
        setHistory((prev) => prev.map((item) => (item.id === fresh.id ? fresh : item)));
      } catch {
        // The next poll tries again.
      }
    };
    const timer = window.setInterval(() => { void poll(); }, 900);
    return () => { cancelled = true; window.clearInterval(timer); };
  }, [selectedId, selectedActive]);

  useEffect(() => {
    if (logRef.current) logRef.current.scrollTop = logRef.current.scrollHeight;
  }, [selected?.id, selected?.logs.length]);

  const snmpProfiles = useMemo(() => credentials.filter((cred) => cred.protocol === 'snmp'), [credentials]);
  const sshProfiles = useMemo(() => credentials.filter((cred) => cred.protocol === 'ssh'), [credentials]);

  async function startScan(e: FormEvent) {
    e.preventDefault();
    setFormError(null);
    const value = target.trim();
    if (!value) { setFormError('Enter a subnet, for example 192.168.10.0/24.'); return; }
    setStarting(true);
    try {
      const res = await apiPost<{ scan: SubnetScanRecord }>('/api/subnet-scans', {
        target: value,
        snmpCredentialId: snmpCredentialId || undefined,
        sshCredentialId: sshCredentialId || undefined,
      });
      setSelected(res.scan);
      setHistory((prev) => [res.scan, ...prev.filter((item) => item.id !== res.scan.id)].slice(0, 20));
      toast(`Subnet investigation started for ${value}.`, 'success');
    } catch (err) {
      setFormError(err instanceof Error ? err.message : 'Could not start the subnet investigation.');
    } finally {
      setStarting(false);
    }
  }

  async function removeScan(scan: SubnetScanRecord) {
    setDeleting(scan.id);
    try {
      await apiDelete(`/api/subnet-scans/${scan.id}`);
      setHistory((prev) => prev.filter((item) => item.id !== scan.id));
      if (selected?.id === scan.id) setSelected(null);
      toast('Investigation removed.', 'success');
    } catch (err) {
      toast(err instanceof Error ? err.message : 'Could not remove the investigation.', 'error');
    } finally {
      setDeleting(null);
    }
  }

  if (loading) return <PageSkeleton rows={3} />;

  const meta = selected ? STATUS_META[selected.status] ?? STATUS_META.queued : null;

  return (
    <div className="page-stack discovery">
      <div className="page-head">
        <div>
          <div className="eyebrow">Discovery <span className="eyebrow__sep">/</span> Subnet investigation</div>
          <h1>Subnet scan</h1>
          <p className="page-sub">Scan a whole subnet and see which devices answer and what they report. This is for investigation only: devices found here never go into the asset inventory.</p>
        </div>
      </div>

      {!capabilities.subnetScan && (
        <InlineNotice tone="warn" icon={<Eye size={16} />}>
          Subnet scan is not available on this form. Use the Node app or portable app for read-only subnet investigation.
        </InlineNotice>
      )}
      {error && <InlineNotice tone="error">{error} <button className="link-btn" onClick={() => { void loadHistory(false); }}>Try again</button></InlineNotice>}

      {capabilities.subnetScan && (
        <section className="card">
          <div className="card__head">
            <div>
              <h2 className="card__title">New subnet investigation</h2>
              <p className="card__sub">Enter one subnet, for example 192.168.10.0/24. Sightline probes common TCP ports, asks SNMP and LLDP devices for details, and uses saved SNMP or SSH profiles when you select them. Up to 1024 addresses per scan.</p>
            </div>
            <span className="card__stamp"><ShieldCheck size={13} /> Read-only</span>
          </div>
          {canRun ? (
            <form className="tool-form" onSubmit={startScan} noValidate>
              <div className="form-grid form-grid--3">
                <Field label="Subnet (CIDR) or address range" required>
                  <input className="input mono" value={target} onChange={(e) => setTarget(e.target.value)} placeholder="192.168.10.0/24" maxLength={253} />
                </Field>
                <Field label="SNMP profile">
                  <select className="select" value={snmpCredentialId} onChange={(e) => setSnmpCredentialId(e.target.value)}>
                    <option value="">Automatic (first saved profile, or public)</option>
                    {snmpProfiles.map((cred) => <option key={cred.id} value={cred.id}>{cred.name}</option>)}
                  </select>
                </Field>
                <Field label="SSH profile">
                  <select className="select" value={sshCredentialId} onChange={(e) => setSshCredentialId(e.target.value)}>
                    <option value="">Automatic (first saved profile, or none)</option>
                    {sshProfiles.map((cred) => <option key={cred.id} value={cred.id}>{cred.name}</option>)}
                  </select>
                </Field>
              </div>
              <div className="row-actions">
                <button type="submit" className="btn btn--primary" disabled={starting}>
                  {starting ? <Spinner size={14} /> : <Play size={15} />} {starting ? 'Starting…' : 'Start subnet scan'}
                </button>
                {formError && <span className="form-error">{formError}</span>}
              </div>
            </form>
          ) : (
            <InlineNotice tone="neutral">Your role can view subnet scans but cannot start them.</InlineNotice>
          )}
        </section>
      )}

      {selected && (
        <section className="scan-console" aria-live="polite">
          <div className="scan-console__pattern" aria-hidden="true" />
          <div className="scan-console__head">
            <div className="scan-console__title">
              <span className="micro-label micro-label--light">{selectedActive ? 'Investigation in progress' : 'Selected investigation'}</span>
              <h2>{selected.target}</h2>
              <div className="scan-console__meta">
                <span className="mono">{pluralize(selected.totalTargets, 'address', 'addresses')}</span>
                <span className="pill pill--lime"><Eye size={12} /> Read-only</span>
              </div>
            </div>
            <div className="scan-console__head-right">
              {meta && (
                <span className={cx('scan-pill', `scan-pill--${meta.cls}`)}>
                  {selected.status === 'running' && <Spinner size={12} />}
                  {selected.status === 'completed' && <CheckCircle2 size={13} />}
                  {selected.status === 'failed' && <XCircle size={13} />}
                  {meta.label}
                </span>
              )}
              {!selectedActive && selected.devices.length > 0 && (
                <a className="btn btn--dark-ghost btn--sm" href={`/api/subnet-scans/${selected.id}/export.csv`} download>
                  <ArrowDownToLine size={13} /> Export CSV
                </a>
              )}
              {can('discovery.run') && !selectedActive && capabilities.subnetScan && (
                <button type="button" className="btn btn--dark-ghost btn--sm" onClick={() => { setTarget(selected.target); window.scrollTo({ top: 0, behavior: 'smooth' }); }}>
                  <RefreshCw size={13} /> Scan again
                </button>
              )}
            </div>
          </div>

          <div className="scan-console__progress">
            <div className="scan-console__phase">
              <span className="scan-console__phase-name">{selected.phase}</span>
              <span className="scan-console__percent mono">{selected.progress}%</span>
            </div>
            <div className={cx('progress', selected.status === 'running' && 'progress--running', selected.status === 'completed' && 'progress--done', selected.status === 'failed' && 'progress--failed')}>
              <span style={{ width: `${Math.max(selected.status === 'failed' ? 4 : 0, selected.progress)}%` }} />
            </div>
          </div>

          <div className="scan-console__stats">
            <div><span className="micro-label micro-label--light">Devices found</span><strong>{selected.devices.length}</strong></div>
            <div><span className="micro-label micro-label--light">Addresses</span><strong>{selected.totalTargets}</strong></div>
            <div><span className="micro-label micro-label--light">Duration</span><strong>{selected.durationMs !== null ? formatDuration(selected.durationMs) : selected.status === 'running' ? 'running…' : '—'}</strong></div>
            <div className="scan-console__stat-time"><span className="micro-label micro-label--light">Started</span><strong>{selected.startedAt ? timeAgo(selected.startedAt) : '—'}</strong></div>
          </div>

          {selected.error && <div className="scan-console__error">{selected.error}</div>}

          <div className="scan-logs" ref={logRef} aria-label="Investigation log">
            {selected.logs.length === 0 && <div className="scan-log scan-log--muted"><span className="scan-log__time mono">--:--:--</span><span>Waiting for the first probe result…</span></div>}
            {selected.logs.map((entry, index) => (
              <div className={cx('scan-log', `scan-log--${entry.level}`)} key={`${entry.t}-${index}`}>
                <span className="scan-log__time mono">{formatTime(entry.t)}</span>
                <span className="scan-log__marker" aria-hidden="true">{entry.level === 'success' ? '✓' : entry.level === 'warn' ? '!' : entry.level === 'error' ? '×' : '›'}</span>
                <span>{entry.message}</span>
              </div>
            ))}
            {selectedActive && <div className="scan-log scan-log--cursor"><span className="scan-log__time mono">{formatTime(new Date().toISOString())}</span><span className="cursor-bar" /></div>}
          </div>
        </section>
      )}

      {selected && (
        <section className="card table-card">
          <div className="card__head">
            <div>
              <h2 className="card__title">Devices on {selected.target}</h2>
              <p className="card__sub">What Sightline learned from TCP probes, SNMP, LLDP, SSH and reverse DNS. These devices are not in the inventory and cannot be added from this page.</p>
            </div>
            <span className="card__stamp"><Radar size={13} /> {pluralize(selected.devices.length, 'device')} found</span>
          </div>
          {selected.devices.length === 0 ? (
            <EmptyState
              icon={<Radar size={26} />}
              title={selectedActive ? 'Investigation in progress' : 'No devices found'}
              description={selectedActive ? 'Results appear when the scan finishes.' : selected.status === 'failed' ? 'The scan stopped before it found any devices.' : 'No hosts answered the probes. Check routing, VLAN access and firewall rules for this server.'}
            />
          ) : (
            <div className="table-scroll">
              <table className="data-table">
                <thead>
                  <tr><th>Device</th><th>Type</th><th>Hardware</th><th>System and notes</th><th>Open ports</th><th>Found by</th></tr>
                </thead>
                <tbody>
                  {selected.devices.map((device, index) => <DeviceRow key={`${device.ip ?? 'no-ip'}-${device.hostname}-${index}`} device={device} />)}
                </tbody>
              </table>
            </div>
          )}
        </section>
      )}

      <section className="card history-card">
        <div className="card__head">
          <div>
            <h2 className="card__title">Investigation history</h2>
            <p className="card__sub">Past subnet scans. Results stay here until you remove them and never change the inventory.</p>
          </div>
        </div>
        {history.length === 0 ? (
          <EmptyState icon={<Radar size={26} />} title="No subnet scans yet" description="Start a scan above to see which devices answer on a subnet." />
        ) : (
          <div className="table-scroll">
            <table className="data-table">
              <thead>
                <tr><th>Subnet</th><th>Status</th><th>Devices</th><th>Duration</th><th>Started</th><th aria-label="Actions" /></tr>
              </thead>
              <tbody>
                {history.map((scan) => {
                  const scanMeta = STATUS_META[scan.status] ?? STATUS_META.queued;
                  return (
                    <tr key={scan.id} className={cx('history-row', selected?.id === scan.id && 'history-row--active')}>
                      <td>
                        <button type="button" className="link-btn mono" onClick={() => setSelected(scan)}>{scan.target}</button>
                        <div className="page-sub">{pluralize(scan.totalTargets, 'address', 'addresses')}</div>
                      </td>
                      <td>
                        <span className={cx('pill', scan.status === 'completed' ? 'pill--success' : scan.status === 'failed' ? 'pill--danger' : scan.status === 'running' ? 'pill--amber' : 'pill--neutral')}>
                          {scanMeta.label}
                        </span>
                      </td>
                      <td><strong>{scan.devices.length}</strong></td>
                      <td>{scan.durationMs !== null ? formatDuration(scan.durationMs) : '—'}</td>
                      <td><span title={scan.createdAt}>{timeAgo(scan.createdAt)}</span></td>
                      <td>
                        <div className="row-actions">
                          <button type="button" className="btn btn--ghost btn--sm" onClick={() => setSelected(scan)}>View</button>
                          {can('discovery.run') && !isActive(scan) && (
                            <button type="button" className="btn btn--ghost btn--sm" onClick={() => { void removeScan(scan); }} disabled={deleting === scan.id} aria-label={`Remove investigation for ${scan.target}`}>
                              {deleting === scan.id ? <Spinner size={13} /> : <Trash2 size={13} />}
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
        <p className="page-sub"><Clock size={13} /> Subnet scans use read-only probes. They do not create assets, findings or scan candidates.</p>
      </section>
    </div>
  );
}
