import type { UpdateStatus } from '../model/updates';

// Shared update check logic. Each form calls checkForUpdate() with its own
// public repo and installed version. The check never installs an update.

export const APP_VERSION = '1.1.0';
export const UPDATE_INTERVAL_DAYS = 7;
export const UPDATE_CHECK_INTERVAL_MS = UPDATE_INTERVAL_DAYS * 24 * 60 * 60 * 1000;
export const DEFAULT_UPDATE_REPO = 'robsiefken/sightline-web';

interface GitHubReleaseAsset {
  name?: unknown;
  browser_download_url?: unknown;
}

export interface GitHubReleaseData {
  tag_name?: unknown;
  name?: unknown;
  html_url?: unknown;
  body?: unknown;
  published_at?: unknown;
  draft?: unknown;
  prerelease?: unknown;
  assets?: unknown;
}

export interface ReleaseInfo {
  version: string;
  name: string | null;
  releaseUrl: string;
  downloadUrl: string | null;
  publishedAt: string | null;
  notes: string | null;
}

/** Parse "v1.2.3" or "1.2.3" into numeric parts. Returns null for other text. */
export function parseVersion(value: string): number[] | null {
  const match = /^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/i.exec(value.trim());
  if (!match) return null;
  return [Number(match[1]), Number(match[2] ?? 0), Number(match[3] ?? 0)];
}

/** Return true when candidate is newer than current. */
export function isNewerVersion(candidate: string, current: string): boolean {
  const a = parseVersion(candidate);
  const b = parseVersion(current);
  if (!a || !b) return false;
  for (let i = 0; i < 3; i += 1) {
    if (a[i] !== b[i]) return a[i] > b[i];
  }
  return false;
}

/** Pick a download link: the first .zip or .exe release asset, else the release page. */
export function pickDownloadUrl(assets: unknown, releaseUrl: string): string {
  if (!Array.isArray(assets)) return releaseUrl;
  const items = assets as GitHubReleaseAsset[];
  for (const wanted of ['.zip', '.exe']) {
    const asset = items.find((item) => typeof item?.name === 'string' && item.name.toLowerCase().endsWith(wanted) && typeof item.browser_download_url === 'string');
    if (asset) return asset.browser_download_url as string;
  }
  return releaseUrl;
}

/** Turn a GitHub "latest release" JSON payload into display fields. */
export function parseRelease(data: unknown, repo: string): ReleaseInfo | null {
  if (!data || typeof data !== 'object') return null;
  const root = data as GitHubReleaseData;
  if (root.draft === true) return null;
  const tag = typeof root.tag_name === 'string' ? root.tag_name.trim() : '';
  if (!tag || !parseVersion(tag)) return null;
  const releaseUrl = typeof root.html_url === 'string' && root.html_url.trim()
    ? root.html_url.trim()
    : `https://github.com/${repo}/releases`;
  const name = typeof root.name === 'string' && root.name.trim() ? root.name.trim() : null;
  const notes = typeof root.body === 'string' && root.body.trim() ? root.body.trim().slice(0, 4000) : null;
  const publishedAt = typeof root.published_at === 'string' && root.published_at.trim() ? root.published_at.trim() : null;
  return {
    version: tag.replace(/^v/i, ''),
    name,
    releaseUrl,
    downloadUrl: pickDownloadUrl(root.assets, releaseUrl),
    publishedAt,
    notes,
  };
}

/** Build the status object for a release. */
export function buildUpdateStatus(options: {
  currentVersion: string;
  repo: string;
  release: ReleaseInfo | null;
  checkedAt: string | null;
  error?: string;
}): UpdateStatus {
  const { currentVersion, repo, release, checkedAt, error } = options;
  const releasesUrl = `https://github.com/${repo}/releases`;
  return {
    currentVersion,
    latestVersion: release?.version ?? null,
    updateAvailable: !!release && isNewerVersion(release.version, currentVersion),
    releaseName: release?.name ?? null,
    releaseUrl: release?.releaseUrl ?? releasesUrl,
    downloadUrl: release?.downloadUrl ?? (release ? releasesUrl : null),
    publishedAt: release?.publishedAt ?? null,
    notes: release?.notes ?? null,
    repo,
    checkedAt,
    ...(error ? { error } : {}),
    intervalDays: UPDATE_INTERVAL_DAYS,
  };
}

/** True when the last check is missing or older than the weekly interval. */
export function isUpdateCheckDue(lastCheckedAt: string | null | undefined, now = Date.now(), intervalMs = UPDATE_CHECK_INTERVAL_MS): boolean {
  if (!lastCheckedAt) return true;
  const time = Date.parse(lastCheckedAt);
  if (!Number.isFinite(time)) return true;
  return now - time >= intervalMs;
}

export type FetchLike = (url: string, init?: { headers?: Record<string, string>; signal?: AbortSignal }) => Promise<{
  ok: boolean;
  status: number;
  json: () => Promise<unknown>;
}>;

/** Ask GitHub for the latest release of a public repo. Never throws. */
export async function checkForUpdate(options: {
  currentVersion?: string;
  repo?: string;
  fetchImpl?: FetchLike;
  now?: Date;
  apiBase?: string;
} = {}): Promise<UpdateStatus> {
  const currentVersion = options.currentVersion ?? APP_VERSION;
  const repo = options.repo ?? DEFAULT_UPDATE_REPO;
  const checkedAt = (options.now ?? new Date()).toISOString();
  const fetchImpl = options.fetchImpl ?? (fetch as unknown as FetchLike);
  try {
    const base = (options.apiBase || 'https://api.github.com').replace(/\/+$/, '');
    const response = await fetchImpl(`${base}/repos/${repo}/releases/latest`, {
      headers: {
        Accept: 'application/vnd.github+json',
        'User-Agent': 'Sightline-UpdateCheck',
        'X-GitHub-Api-Version': '2022-11-28',
      },
    });
    if (response.status === 404) {
      return buildUpdateStatus({
        currentVersion, repo, release: null, checkedAt,
        error: `No published release was found for ${repo} yet.`,
      });
    }
    if (!response.ok) {
      return buildUpdateStatus({
        currentVersion, repo, release: null, checkedAt,
        error: `GitHub returned HTTP ${response.status} for the release check.`,
      });
    }
    const release = parseRelease(await response.json(), repo);
    if (!release) {
      return buildUpdateStatus({
        currentVersion, repo, release: null, checkedAt,
        error: `The latest release for ${repo} does not have a version tag, such as v1.0.0.`,
      });
    }
    return buildUpdateStatus({ currentVersion, repo, release, checkedAt });
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    return buildUpdateStatus({
      currentVersion, repo, release: null, checkedAt,
      error: `Could not reach GitHub to check for updates. ${message}`.trim(),
    });
  }
}
