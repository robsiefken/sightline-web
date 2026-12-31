<?php
// Weekly update check against the app's own public GitHub releases.
// It never installs an update. The Settings page can check now.

declare(strict_types=1);

function update_repo(): string
{
    $repo = getenv('SIGHTLINE_UPDATE_REPO');
    return is_string($repo) && trim($repo) !== '' ? trim($repo) : SIGHTLINE_UPDATE_REPO;
}

function parse_release_version(string $value): ?array
{
    if (preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/i', trim($value), $m) !== 1) {
        return null;
    }
    return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
}

function is_newer_version(string $candidate, string $current): bool
{
    $a = parse_release_version($candidate);
    $b = parse_release_version($current);
    if (!$a || !$b) {
        return false;
    }
    for ($i = 0; $i < 3; $i++) {
        if ($a[$i] !== $b[$i]) {
            return $a[$i] > $b[$i];
        }
    }
    return false;
}

function pick_download_url($assets, string $releaseUrl): string
{
    if (!is_array($assets)) {
        return $releaseUrl;
    }
    foreach (['.zip', '.exe'] as $wanted) {
        foreach ($assets as $asset) {
            if (is_array($asset) && is_string($asset['name'] ?? null) && str_ends_with(strtolower($asset['name']), $wanted) && is_string($asset['browser_download_url'] ?? null)) {
                return $asset['browser_download_url'];
            }
        }
    }
    return $releaseUrl;
}

function build_update_status(string $repo, ?array $release, ?string $checkedAt, ?string $error = null): array
{
    $releasesUrl = "https://github.com/$repo/releases";
    $status = [
        'currentVersion' => SIGHTLINE_VERSION,
        'latestVersion' => $release['version'] ?? null,
        'updateAvailable' => $release !== null && is_newer_version($release['version'], SIGHTLINE_VERSION),
        'releaseName' => $release['name'] ?? null,
        'releaseUrl' => $release['releaseUrl'] ?? $releasesUrl,
        'downloadUrl' => $release['downloadUrl'] ?? ($release ? $releasesUrl : null),
        'publishedAt' => $release['publishedAt'] ?? null,
        'notes' => $release['notes'] ?? null,
        'repo' => $repo,
        'checkedAt' => $checkedAt,
        'intervalDays' => SIGHTLINE_UPDATE_INTERVAL_DAYS,
    ];
    if ($error !== null && $error !== '') {
        $status['error'] = $error;
    }
    return $status;
}

/** Fetch the latest release from GitHub. Returns [status, release|null, error|null]. */
function fetch_latest_release(string $repo, int $timeoutSeconds = 5): array
{
    $base = rtrim((string) (getenv('SIGHTLINE_UPDATE_API_BASE') ?: 'https://api.github.com'), '/');
    $url = "$base/repos/$repo/releases/latest";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
        CURLOPT_USERAGENT => 'Sightline-UpdateCheck',
        CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $errMsg = $errno ? curl_error($ch) : '';
    $status = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($errno) {
        return [0, null, 'Could not reach GitHub to check for updates. ' . $errMsg];
    }
    if ($status === 404) {
        return [404, null, "No published release was found for $repo yet."];
    }
    if ($status < 200 || $status >= 300) {
        return [$status, null, "GitHub returned HTTP $status for the release check."];
    }
    $data = json_dec(is_string($body) ? $body : '', null);
    if (!is_array($data)) {
        return [$status, null, "The latest release for $repo returned an unexpected reply."];
    }
    if (($data['draft'] ?? false) === true) {
        return [$status, null, "No published release was found for $repo yet."];
    }
    $tag = is_string($data['tag_name'] ?? null) ? trim($data['tag_name']) : '';
    if ($tag === '' || parse_release_version($tag) === null) {
        return [$status, null, "The latest release for $repo does not have a version tag, such as v1.0.0."];
    }
    $releaseUrl = is_string($data['html_url'] ?? null) && trim($data['html_url']) !== '' ? trim($data['html_url']) : "https://github.com/$repo/releases";
    $release = [
        'version' => preg_replace('/^v/i', '', $tag),
        'name' => is_string($data['name'] ?? null) && trim($data['name']) !== '' ? trim($data['name']) : null,
        'releaseUrl' => $releaseUrl,
        'downloadUrl' => pick_download_url($data['assets'] ?? null, $releaseUrl),
        'publishedAt' => is_string($data['published_at'] ?? null) && trim($data['published_at']) !== '' ? trim($data['published_at']) : null,
        'notes' => is_string($data['body'] ?? null) && trim($data['body']) !== '' ? mb_substr(trim($data['body']), 0, 4000) : null,
    ];
    return [$status, $release, null];
}

function update_check_due(?array $cached): bool
{
    if (!$cached || !is_string($cached['checkedAt'] ?? null) || $cached['checkedAt'] === '') {
        return true;
    }
    $time = strtotime($cached['checkedAt']);
    if ($time === false) {
        return true;
    }
    return (time() - $time) * 1000 >= SIGHTLINE_UPDATE_INTERVAL_MS;
}

/** Run the update check (or return the fresh cached result) and store it in app_settings. */
function run_update_check(bool $force = false, int $timeoutSeconds = 5): array
{
    $repo = update_repo();
    $cached = read_setting('update_check');
    if (!$force && is_array($cached) && !update_check_due($cached)) {
        return array_merge($cached, ['currentVersion' => SIGHTLINE_VERSION, 'repo' => $repo, 'intervalDays' => SIGHTLINE_UPDATE_INTERVAL_DAYS]);
    }
    $checkedAt = now_iso();
    [$statusCode, $release, $error] = fetch_latest_release($repo, $timeoutSeconds);
    $result = build_update_status($repo, $release, $checkedAt, $error);
    write_setting('update_check', $result);
    return $result;
}

/** Called on app start (first auth/status request): check only when the weekly check is due. */
function maybe_weekly_update_check(): void
{
    if (getenv('SIGHTLINE_DISABLE_UPDATE_CHECK') === '1') {
        return;
    }
    $cached = read_setting('update_check');
    if (is_array($cached) && !update_check_due($cached)) {
        return;
    }
    $result = run_update_check(false, 3);
    if (!empty($result['updateAvailable'])) {
        error_log('[sightline] update-check: new version ' . $result['latestVersion'] . ' is available (installed ' . SIGHTLINE_VERSION . ')');
    }
}

function handle_updates_status(): void
{
    require_auth();
    $repo = update_repo();
    $cached = read_setting('update_check');
    if (!is_array($cached) || update_check_due($cached)) {
        try {
            $cached = run_update_check(false, 4);
        } catch (Throwable $e) {
            error_log('[sightline] update check failed: ' . $e->getMessage());
            $cached = build_update_status($repo, null, null, 'Could not check for updates right now.');
        }
    }
    json_out(array_merge($cached, ['currentVersion' => SIGHTLINE_VERSION, 'repo' => $repo, 'intervalDays' => SIGHTLINE_UPDATE_INTERVAL_DAYS]));
}

function handle_updates_check(): void
{
    require_auth();
    json_out(run_update_check(true, 6));
}
