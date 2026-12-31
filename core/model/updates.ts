// Shared update check types. Every form returns this same shape from
// GET /api/updates/status and POST /api/updates/check.

export interface UpdateStatus {
  /** The installed app version, such as 1.0.0. */
  currentVersion: string;
  /** The newest release version on GitHub, or null when there is no release. */
  latestVersion: string | null;
  updateAvailable: boolean;
  releaseName: string | null;
  /** Release page link on GitHub. */
  releaseUrl: string;
  /** Download link for the release asset when there is one, otherwise the release page. */
  downloadUrl: string | null;
  publishedAt: string | null;
  notes: string | null;
  /** Public GitHub repo in owner/name form. */
  repo: string;
  /** Time of the last successful or failed check. */
  checkedAt: string | null;
  error?: string;
  /** Number of days between automatic checks. 7 = once a week. */
  intervalDays: number;
}
