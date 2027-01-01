<?php
// Direct in-browser updates from the public GitHub repository.
// The update page downloads the latest branch archive on the server, unpacks it
// with ZipArchive when it is available (or pure PHP when it is missing), backs up
// replaced files, copies the new files and applies the database schema. config/
// and logs/ stay untouched.

declare(strict_types=1);

function web_update_repo(): string
{
    $repo = getenv('SIGHTLINE_UPDATE_REPO');
    return is_string($repo) && trim($repo) !== '' ? trim($repo) : SIGHTLINE_UPDATE_REPO;
}

function web_update_branch(): string
{
    $branch = getenv('SIGHTLINE_UPDATE_BRANCH');
    return is_string($branch) && trim($branch) !== '' ? trim($branch) : 'main';
}

function web_update_api_base(): string
{
    return rtrim((string) (getenv('SIGHTLINE_UPDATE_API_BASE') ?: 'https://api.github.com'), '/');
}

function web_update_github_headers(): array
{
    $headers = [
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Sightline-Web-Updater',
    ];
    $token = getenv('SIGHTLINE_GITHUB_TOKEN');
    if (is_string($token) && trim($token) !== '') {
        $headers[] = 'Authorization: Bearer ' . trim($token);
    }
    return $headers;
}

/** Fetch JSON from GitHub. Returns [status, data|null, error|null]. */
function web_update_http_json(string $url, int $timeoutSeconds = 8): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
        CURLOPT_USERAGENT => 'Sightline-Web-Updater',
        CURLOPT_HTTPHEADER => web_update_github_headers(),
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $errMsg = $errno ? curl_error($ch) : '';
    $status = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($errno) {
        return [0, null, 'Could not reach GitHub. ' . $errMsg];
    }
    if ($status === 404) {
        return [404, null, 'GitHub could not find the repository or branch.'];
    }
    if ($status === 403) {
        return [403, null, 'GitHub refused the request (HTTP 403). The public rate limit may be reached. Try again later.'];
    }
    if ($status < 200 || $status >= 300) {
        return [$status, null, "GitHub returned HTTP $status."];
    }
    $data = json_decode(is_string($body) ? $body : '', true);
    if (!is_array($data)) {
        return [$status, null, 'GitHub returned an unexpected reply.'];
    }
    return [$status, $data, null];
}

/** Latest commit on the update branch. Throws RuntimeException on failure. */
function web_update_fetch_latest_commit(int $timeoutSeconds = 8): array
{
    $repo = web_update_repo();
    $branch = web_update_branch();
    $url = web_update_api_base() . '/repos/' . $repo . '/commits/' . rawurlencode($branch);
    [$status, $data, $error] = web_update_http_json($url, $timeoutSeconds);
    if ($error !== null) {
        throw new RuntimeException($error);
    }
    $sha = is_string($data['sha'] ?? null) ? strtolower(trim($data['sha'])) : '';
    if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
        throw new RuntimeException('GitHub did not return a valid commit for ' . $repo . ' branch ' . $branch . '.');
    }
    $message = '';
    if (is_array($data['commit'] ?? null)) {
        $raw = $data['commit']['message'] ?? '';
        $message = is_string($raw) ? trim(strtok($raw, "\r\n") ?: '') : '';
    }
    $committedAt = is_string($data['commit']['author']['date'] ?? null) ? $data['commit']['author']['date'] : null;
    $htmlUrl = is_string($data['html_url'] ?? null) && $data['html_url'] !== ''
        ? $data['html_url']
        : 'https://github.com/' . $repo . '/commit/' . $sha;
    return [
        'sha' => $sha,
        'shortSha' => substr($sha, 0, 7),
        'message' => mb_substr($message, 0, 240),
        'committedAt' => $committedAt,
        'url' => $htmlUrl,
        'repo' => $repo,
        'branch' => $branch,
        'checkedAt' => gmdate('Y-m-d\TH:i:s') . '.000Z',
    ];
}

/** Latest commit with a short cache in app_settings. */
function web_update_latest(bool $force = false, int $timeoutSeconds = 8): array
{
    $cached = read_setting('web_update_check');
    if (!$force && is_array($cached) && is_string($cached['checkedAt'] ?? null)) {
        $time = strtotime($cached['checkedAt']);
        if ($time !== false && time() - $time < 300 && is_string($cached['sha'] ?? null)) {
            return $cached;
        }
    }
    $latest = web_update_fetch_latest_commit($timeoutSeconds);
    write_setting('web_update_check', $latest);
    return $latest;
}

function web_update_state(): ?array
{
    $state = read_setting('web_update_state');
    return is_array($state) ? $state : null;
}

/** Download a GitHub archive to a local file. Throws RuntimeException on failure. */
function web_update_download_archive(string $url, string $destPath, int $maxBytes = 41943040): int
{
    $fp = @fopen($destPath, 'wb');
    if ($fp === false) {
        throw new RuntimeException('Cannot write a temporary file for the update.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'Sightline-Web-Updater',
        CURLOPT_HTTPHEADER => web_update_github_headers(),
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $errMsg = $errno ? curl_error($ch) : '';
    $status = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
    curl_close($ch);
    fclose($fp);
    if ($errno || !$ok) {
        @unlink($destPath);
        throw new RuntimeException('Could not download the update from GitHub. ' . $errMsg);
    }
    if ($status < 200 || $status >= 300) {
        @unlink($destPath);
        throw new RuntimeException("GitHub returned HTTP $status for the update download.");
    }
    if ($size <= 0 || !is_file($destPath) || filesize($destPath) === 0) {
        @unlink($destPath);
        throw new RuntimeException('The update download from GitHub was empty.');
    }
    if ($size > $maxBytes || filesize($destPath) > $maxBytes) {
        @unlink($destPath);
        throw new RuntimeException('The update download from GitHub is too large.');
    }
    $magic = (string) file_get_contents($destPath, false, null, 0, 4);
    if ($magic !== "PK\x03\x04") {
        @unlink($destPath);
        throw new RuntimeException('The update download from GitHub is not a zip archive.');
    }
    return $size;
}

/**
 * Pick the single top-level folder that GitHub adds to branch archives.
 * Returns '' when the files do not share one top folder.
 */
function web_update_zip_prefix(array $names): string
{
    $first = null;
    $common = true;
    foreach ($names as $rawName) {
        if (str_ends_with($rawName, '/')) {
            continue;
        }
        $parts = explode('/', $rawName, 2);
        if (count($parts) < 2 || $parts[0] === '') {
            $common = false;
            break;
        }
        if ($first === null) {
            $first = $parts[0];
        } elseif ($parts[0] !== $first) {
            $common = false;
            break;
        }
    }
    return $common && $first !== null ? $first . '/' : '';
}

/**
 * Check one archive file name. Returns the safe relative name, or null when the
 * file is a folder entry, a hidden file, a protected folder or a symbolic link.
 * Throws RuntimeException for an unsafe path.
 */
function web_update_zip_safe_name(string $rawName, string $prefix, int $mode): ?string
{
    if (str_starts_with($rawName, $prefix)) {
        $name = substr($rawName, strlen($prefix));
    } elseif ($prefix !== '') {
        throw new RuntimeException('The update archive contains a file outside its top folder.');
    } else {
        $name = $rawName;
    }
    if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
        throw new RuntimeException('The update archive contains an unsafe file path.');
    }
    $parts = explode('/', $name);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new RuntimeException('The update archive contains an unsafe file path.');
        }
    }
    $top = strtolower($parts[0]);
    $protected = ['config', 'logs', 'storage', 'data', 'vendor_backup'];
    if ($top === '' || str_starts_with($top, '.') || in_array($top, $protected, true) || $mode === 0xA000) {
        return null;
    }
    return $name;
}

/** Write one staged update file. */
function web_update_zip_write_file(string $destDir, string $name, string $contents): void
{
    $target = $destDir . '/' . $name;
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create a folder for the update.');
    }
    if (@file_put_contents($target, $contents) === false) {
        throw new RuntimeException('Cannot write a file from the update archive.');
    }
    @chmod($target, 0644);
}

/** Check that the staged files look like the Sightline web app. */
function web_update_zip_check_staged(string $destDir, array $files): array
{
    foreach (['public/index.php', 'public/index.html', 'web/bootstrap.php', 'web/schema.sql'] as $required) {
        if (!is_file($destDir . '/' . $required)) {
            throw new RuntimeException('The GitHub archive does not look like the Sightline web app.');
        }
    }
    if (!$files) {
        throw new RuntimeException('The update archive has no files.');
    }
    return $files;
}

/**
 * Extract a zip archive with the ZipArchive extension. Returns the list of
 * relative file paths. Throws on a bad archive; does not fall back.
 */
function web_update_extract_zip_with_ziparchive(string $zipPath, string $destDir): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is not loaded.');
    }
    $zip = new ZipArchive();
    $flags = defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0;
    if ($zip->open($zipPath, $flags) !== true) {
        throw new RuntimeException('The update archive is not a valid zip file.');
    }
    try {
        $entryCount = (int) $zip->numFiles;
        if ($entryCount < 1 || $entryCount > 5000) {
            throw new RuntimeException('The update archive has an invalid number of files.');
        }
        $entries = [];
        $names = [];
        for ($i = 0; $i < $entryCount; $i++) {
            $info = $zip->statIndex($i);
            if (!is_array($info) || !isset($info['name']) || !is_string($info['name'])) {
                throw new RuntimeException('The update archive has a damaged file entry.');
            }
            $entries[] = ['index' => $i, 'info' => $info];
            $names[] = $info['name'];
        }
        $prefix = web_update_zip_prefix($names);
        $files = [];
        $totalOut = 0;
        foreach ($entries as $entry) {
            $index = $entry['index'];
            $info = $entry['info'];
            $rawName = $info['name'];
            if (str_ends_with($rawName, '/')) {
                continue;
            }
            $opsys = 0;
            $eattr = 0;
            $mode = 0;
            if (method_exists($zip, 'getExternalAttributesIndex') && $zip->getExternalAttributesIndex($index, $opsys, $eattr)) {
                $mode = ((int) $eattr >> 16) & 0xF000;
            }
            $name = web_update_zip_safe_name($rawName, $prefix, $mode);
            if ($name === null) {
                continue;
            }
            $size = isset($info['size']) ? (int) $info['size'] : -1;
            if ($size < 0) {
                throw new RuntimeException('The update archive has an invalid file size.');
            }
            if ($totalOut + $size > 83886080) {
                throw new RuntimeException('The update archive is too large to unpack.');
            }
            $out = $zip->getFromIndex($index);
            if ($out === false) {
                throw new RuntimeException('The update archive has a damaged compressed file.');
            }
            if (strlen($out) !== $size) {
                throw new RuntimeException('The update archive file size does not match.');
            }
            $totalOut += strlen($out);
            web_update_zip_write_file($destDir, $name, $out);
            $files[] = $name;
        }
    } finally {
        $zip->close();
    }
    return web_update_zip_check_staged($destDir, $files);
}

/**
 * Extract a zip archive. Uses ZipArchive when it exists, otherwise pure PHP.
 * Returns the list of relative file paths. GitHub archives have one top-level
 * folder; it is removed.
 */
function web_update_extract_zip(string $zipPath, string $destDir): array
{
    if (class_exists('ZipArchive')) {
        return web_update_extract_zip_with_ziparchive($zipPath, $destDir);
    }
    return web_update_extract_zip_pure_php($zipPath, $destDir);
}

/** Extract a zip archive with pure PHP when ZipArchive is missing. */
function web_update_extract_zip_pure_php(string $zipPath, string $destDir): array
{
    if (!function_exists('gzinflate')) {
        throw new RuntimeException('The PHP zlib extension is needed to unpack updates.');
    }
    $data = @file_get_contents($zipPath);
    if ($data === false || $data === '') {
        throw new RuntimeException('Cannot read the update archive.');
    }
    $len = strlen($data);
    $tailStart = max(0, $len - 65557);
    $tail = substr($data, $tailStart);
    $eocdPos = strrpos($tail, "PK\x05\x06");
    if ($eocdPos === false) {
        throw new RuntimeException('The update archive is not a valid zip file.');
    }
    $eocdPos += $tailStart;
    if ($eocdPos + 22 > $len) {
        throw new RuntimeException('The update archive is incomplete.');
    }
    $eocd = unpack('vdisk/vcddisk/ventriesdisk/ventries/Vcdsize/Vcdoffset', substr($data, $eocdPos + 4, 16));
    if ($eocd === false) {
        throw new RuntimeException('The update archive has a bad zip directory.');
    }
    $entryCount = (int) $eocd['entries'];
    $cdOffset = (int) $eocd['cdoffset'];
    if ($eocd['disk'] !== 0 || $eocd['cddisk'] !== 0 || $entryCount === 65535 || $cdOffset === 4294967295) {
        throw new RuntimeException('Multi-part or very large zip archives are not supported for updates.');
    }
    if ($entryCount < 1 || $entryCount > 5000 || $cdOffset < 0 || $cdOffset >= $len) {
        throw new RuntimeException('The update archive has an invalid number of files.');
    }

    $entries = [];
    $p = $cdOffset;
    for ($i = 0; $i < $entryCount; $i++) {
        if ($p + 46 > $len || substr($data, $p, 4) !== "PK\x01\x02") {
            throw new RuntimeException('The update archive has a damaged file list.');
        }
        $h = unpack(
            'vvm/vvn/vflags/vmethod/vmtime/vmdate/Vcrc/Vcomp/Vuncomp/vnlen/velen/vclen/vdisk/viattr/Veattr/Voffset',
            substr($data, $p + 4, 42)
        );
        if ($h === false) {
            throw new RuntimeException('The update archive has a damaged file entry.');
        }
        $name = substr($data, $p + 46, (int) $h['nlen']);
        if ($name === false) {
            throw new RuntimeException('The update archive has a damaged file name.');
        }
        $entries[] = [
            'name' => $name,
            'flags' => (int) $h['flags'],
            'method' => (int) $h['method'],
            'comp' => (int) $h['comp'],
            'uncomp' => (int) $h['uncomp'],
            'eattr' => (int) $h['eattr'],
            'offset' => (int) $h['offset'],
        ];
        $p += 46 + (int) $h['nlen'] + (int) $h['elen'] + (int) $h['clen'];
        if ($p > $len) {
            throw new RuntimeException('The update archive file list is incomplete.');
        }
    }

    $prefix = web_update_zip_prefix(array_column($entries, 'name'));
    $files = [];
    $totalOut = 0;
    foreach ($entries as $entry) {
        $rawName = $entry['name'];
        if (str_ends_with($rawName, '/')) {
            continue;
        }
        $mode = ($entry['eattr'] >> 16) & 0xF000;
        $name = web_update_zip_safe_name($rawName, $prefix, $mode);
        if ($name === null) {
            continue;
        }
        if ($entry['comp'] < 0 || $entry['uncomp'] < 0 || $entry['offset'] < 0 || $entry['offset'] + 30 > $len) {
            throw new RuntimeException('The update archive has an invalid file size or offset.');
        }
        if (substr($data, $entry['offset'], 4) !== "PK\x03\x04") {
            throw new RuntimeException('The update archive has a damaged local file header.');
        }
        $lh = unpack('vfnlen/velen', substr($data, $entry['offset'] + 26, 4));
        if ($lh === false) {
            throw new RuntimeException('The update archive has a damaged local file header.');
        }
        $dataStart = $entry['offset'] + 30 + (int) $lh['fnlen'] + (int) $lh['elen'];
        if ($dataStart + $entry['comp'] > $len) {
            throw new RuntimeException('The update archive is truncated.');
        }
        $compressed = substr($data, $dataStart, $entry['comp']);
        if ($entry['method'] === 0) {
            $out = $compressed;
        } elseif ($entry['method'] === 8) {
            $out = @gzinflate($compressed);
            if ($out === false) {
                throw new RuntimeException('The update archive has a damaged compressed file.');
            }
        } else {
            throw new RuntimeException('The update archive uses an unsupported compression method.');
        }
        if (strlen($out) !== $entry['uncomp']) {
            throw new RuntimeException('The update archive file size does not match.');
        }
        $totalOut += strlen($out);
        if ($totalOut > 83886080) {
            throw new RuntimeException('The update archive is too large to unpack.');
        }
        web_update_zip_write_file($destDir, $name, $out);
        $files[] = $name;
    }

    return web_update_zip_check_staged($destDir, $files);
}

/** Read SIGHTLINE_VERSION from a staged copy of bootstrap.php. */
function web_update_staged_version(string $stageDir): ?string
{
    $file = $stageDir . '/web/bootstrap.php';
    if (!is_file($file)) {
        return null;
    }
    $text = (string) @file_get_contents($file);
    if (preg_match('/const\s+SIGHTLINE_VERSION\s*=\s*[\'"]([^\'"]+)[\'"]/', $text, $m) === 1) {
        return $m[1];
    }
    return null;
}

/** Copy one file through a temp file in the same folder so a partial write cannot show. */
function web_update_copy_file(string $src, string $dest): void
{
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create folder ' . $dir . '. Check the folder permissions on the server.');
    }
    $tmp = $dest . '.update-' . bin2hex(random_bytes(4)) . '.tmp';
    if (!@copy($src, $tmp)) {
        throw new RuntimeException('Cannot write ' . $dest . '. Check the file permissions on the server.');
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot replace ' . $dest . '. Check the file permissions on the server.');
    }
}

/** Restore backed-up files and remove files that were new. Returns a list of errors. */
function web_update_restore(string $root, string $backupDir, array $backedUp, array $created): array
{
    $errors = [];
    foreach ($backedUp as $rel) {
        if (!@copy($backupDir . '/' . $rel, $root . '/' . $rel)) {
            $errors[] = $rel;
        }
    }
    foreach ($created as $rel) {
        $target = $root . '/' . $rel;
        if (is_file($target)) {
            @unlink($target);
        }
    }
    return $errors;
}

/**
 * Copy staged files into the app folder with a backup. Runs $afterFiles (schema)
 * inside the same try block. On a failure, restored old files and throws.
 */
function web_update_install_files(string $stageDir, array $files, string $root, string $workDir, ?callable $afterFiles = null): array
{
    $backupDir = $workDir . '/backup';
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
        throw new RuntimeException('Cannot create a backup folder for the update.');
    }
    $backedUp = [];
    $created = [];
    $written = 0;
    try {
        foreach ($files as $rel) {
            $src = $stageDir . '/' . $rel;
            if (!is_file($src)) {
                continue;
            }
            $dest = $root . '/' . $rel;
            if (is_file($dest)) {
                $backupFile = $backupDir . '/' . $rel;
                $backupParent = dirname($backupFile);
                if (!is_dir($backupParent) && !@mkdir($backupParent, 0700, true) && !is_dir($backupParent)) {
                    throw new RuntimeException('Cannot create the backup folder for the update.');
                }
                if (!@copy($dest, $backupFile)) {
                    throw new RuntimeException('Cannot back up ' . $rel . ' before the update.');
                }
                $backedUp[] = $rel;
            } else {
                $created[] = $rel;
            }
            web_update_copy_file($src, $dest);
            $written++;
        }
        if ($afterFiles !== null) {
            $afterFiles();
        }
    } catch (Throwable $e) {
        $restoreErrors = web_update_restore($root, $backupDir, $backedUp, $created);
        $message = $e->getMessage();
        if ($restoreErrors) {
            $message .= ' Some old files could not be restored: ' . implode(', ', array_slice($restoreErrors, 0, 5));
        } else {
            $message .= ' The old files were restored.';
        }
        throw new RuntimeException($message, 0, $e);
    }
    return ['written' => $written, 'created' => $created];
}

/** Remove old hashed UI files that the new archive no longer uses. */
function web_update_clean_stale_assets(string $root, array $files): void
{
    $keep = [];
    foreach ($files as $rel) {
        if (preg_match('#^public/assets/(index-[A-Za-z0-9_-]+\.(?:js|css))$#', $rel, $m) === 1) {
            $keep[$m[1]] = true;
        }
    }
    $assetDir = $root . '/public/assets';
    if (!is_dir($assetDir)) {
        return;
    }
    foreach (scandir($assetDir) ?: [] as $name) {
        if (preg_match('/^index-[A-Za-z0-9_-]+\.(js|css)$/', $name) === 1 && !isset($keep[$name])) {
            @unlink($assetDir . '/' . $name);
        }
    }
}

function web_update_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            web_update_remove_dir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Check GitHub and install the latest files. Needs web/setup_web.php (schema helpers).
 * Throws RuntimeException on failure after restoring old files.
 */
function web_update_run(PDO $pdo, string $root): array
{
    $lockPath = sys_get_temp_dir() . '/sightline-update-' . md5($root) . '.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('Another update is already running. Wait a moment and try again.');
    }
    $workDir = sys_get_temp_dir() . '/sightline-update-' . bin2hex(random_bytes(8));
    try {
        if (!@mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            throw new RuntimeException('Cannot create a temporary folder for the update.');
        }
        $latest = web_update_fetch_latest_commit(10);
        $state = web_update_state();
        $archiveUrl = web_update_api_base() . '/repos/' . $latest['repo'] . '/zipball/' . rawurlencode($latest['sha']);
        $zipPath = $workDir . '/update.zip';
        web_update_download_archive($archiveUrl, $zipPath);
        $stageDir = $workDir . '/stage';
        if (!@mkdir($stageDir, 0700, true) && !is_dir($stageDir)) {
            throw new RuntimeException('Cannot create a temporary folder for the update.');
        }
        $files = web_update_extract_zip($zipPath, $stageDir);
        $newVersion = web_update_staged_version($stageDir);
        $schemaStatements = 0;
        $install = web_update_install_files($stageDir, $files, $root, $workDir, function () use ($pdo, $stageDir, &$schemaStatements): void {
            if (!function_exists('web_setup_apply_schema')) {
                throw new RuntimeException('web/setup_web.php is missing.');
            }
            $schemaStatements = web_setup_apply_schema($pdo, $stageDir . '/web/schema.sql');
            if (function_exists('web_setup_seed_defaults')) {
                web_setup_seed_defaults($pdo);
            }
        });
        web_update_clean_stale_assets($root, $files);
        $now = gmdate('Y-m-d\TH:i:s') . '.000Z';
        $newState = [
            'sha' => $latest['sha'],
            'shortSha' => $latest['shortSha'],
            'version' => $newVersion,
            'message' => $latest['message'],
            'committedAt' => $latest['committedAt'],
            'updatedAt' => $now,
            'previousSha' => is_array($state) ? ($state['sha'] ?? null) : null,
        ];
        try {
            write_setting('web_update_state', $newState);
            write_setting('web_update_check', $latest);
        } catch (Throwable $e) {
            error_log('[sightline] could not save update state: ' . $e->getMessage());
        }
        return [
            'ok' => true,
            'sha' => $latest['sha'],
            'shortSha' => $latest['shortSha'],
            'message' => $latest['message'],
            'committedAt' => $latest['committedAt'],
            'version' => $newVersion,
            'files' => $install['written'],
            'schemaStatements' => $schemaStatements,
            'updatedAt' => $now,
            'url' => $latest['url'],
        ];
    } finally {
        web_update_remove_dir($workDir);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
