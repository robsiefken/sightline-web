<?php
// SSH inventory collector for the PHP site (same probes and field mapping as core/server ssh.ts).
// Uses the bundled phpseclib 3 library in vendor/phpseclib, so it works without the ssh2
// PHP extension or an ssh binary. Read-only shell utilities only.

declare(strict_types=1);

require_once __DIR__ . '/phpseclib_autoload.php';

const SSH_COLLECT_SCRIPT = <<<'SH'
echo "###OS"; ( . /etc/os-release 2>/dev/null && printf "%s\n" "$PRETTY_NAME" ) || { sw_vers -productName 2>/dev/null; sw_vers -productVersion 2>/dev/null; }
echo "###HOST"; hostname 2>/dev/null || uname -n
echo "###UNAME"; uname -srm 2>/dev/null
echo "###CPU"; lscpu 2>/dev/null | sed -n 's/^Model name[[:space:]]*:[[:space:]]*//p' | head -n 1; sysctl -n machdep.cpu.brand_string 2>/dev/null
echo "###CORES"; nproc 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null
echo "###MEM"; (awk '/^MemTotal:/{print $2*1024}' /proc/meminfo 2>/dev/null || sysctl -n hw.memsize 2>/dev/null)
echo "###DISK"; df -B1 / 2>/dev/null | awk 'NR==2{print $2}'
echo "###VENDOR"; cat /sys/class/dmi/id/sys_vendor 2>/dev/null || true
echo "###PRODUCT"; cat /sys/class/dmi/id/product_name 2>/dev/null || true
echo "###SERIAL"; (cat /sys/class/dmi/id/product_serial 2>/dev/null | tr -d '\n'; echo)
echo "###END"
SH;

/** Build the SSH connection settings from a credentials row. */
function ssh_config_from_credential(array $row): array
{
    $meta = json_dec($row['meta'] ?? '', []);
    if (!is_array($meta)) {
        $meta = [];
    }
    $plain = decrypt_secret((string) ($row['secret_encrypted'] ?? ''));
    $secret = json_dec($plain, []);
    if (!is_array($secret)) {
        $secret = [];
    }
    return [
        'username' => (string) ($row['username'] ?? ''),
        'password' => (string) ($secret['password'] ?? ''),
        'privateKey' => (string) ($secret['privateKey'] ?? ''),
        'passphrase' => (string) ($secret['passphrase'] ?? ''),
        'port' => (int) ($meta['port'] ?? 22) ?: 22,
    ];
}

/** Accept pasted keys with escaped newlines or base64 wrapping (same as the Node collector). */
function ssh_normalize_private_key(string $raw): string
{
    $key = trim($raw);
    if (str_contains($key, '\\n')) {
        $key = str_replace('\\n', "\n", $key);
    }
    if (!str_contains($key, '-----BEGIN')) {
        $decoded = base64_decode($key, true);
        if (is_string($decoded) && str_contains($decoded, '-----BEGIN')) {
            $key = $decoded;
        }
    }
    return str_ends_with($key, "\n") ? $key : $key . "\n";
}

/**
 * Open an SSH session and run one command.
 * Returns [output, null] on success or [null, error message] on failure.
 */
function ssh_exec_command(string $host, array $cfg, string $command, int $timeoutMs = 15000): array
{
    $port = (int) ($cfg['port'] ?? 22) ?: 22;
    $username = (string) ($cfg['username'] ?? '');
    if ($username === '') {
        return [null, 'SSH username is missing from the credential profile.'];
    }
    $timeoutSeconds = max(1, (int) ceil($timeoutMs / 1000));
    $ssh = null;
    try {
        $ssh = new \phpseclib3\Net\SSH2($host, $port, $timeoutSeconds);
        $ssh->setTimeout($timeoutSeconds);
        $privateKey = trim((string) ($cfg['privateKey'] ?? ''));
        if ($privateKey !== '') {
            $passphrase = (string) ($cfg['passphrase'] ?? '');
            $key = \phpseclib3\Crypt\PublicKeyLoader::loadPrivateKey(ssh_normalize_private_key($privateKey), $passphrase !== '' ? $passphrase : false);
            $loggedIn = $ssh->login($username, $key);
        } else {
            $loggedIn = $ssh->login($username, (string) ($cfg['password'] ?? ''));
        }
        if (!$loggedIn) {
            return [null, "SSH authentication failed for $username@$host"];
        }
        $output = $ssh->exec($command);
        if ($output === false) {
            if (method_exists($ssh, 'isTimeout') && $ssh->isTimeout()) {
                return [null, "SSH session to $host timed out after $timeoutMs ms"];
            }
            $error = method_exists($ssh, 'getLastError') ? trim((string) $ssh->getLastError()) : '';
            return [null, "SSH command on $host failed" . ($error !== '' ? ": $error" : '.')];
        }
        return [(string) $output, null];
    } catch (\Throwable $e) {
        $message = trim($e->getMessage());
        if (preg_match('/auth|login|password|credential|key/i', $message) === 1 && preg_match('/failed|invalid|denied|unsupported|error/i', $message) === 1) {
            return [null, "SSH authentication failed for $username@$host"];
        }
        return [null, "SSH connection to $host:$port failed: " . ($message !== '' ? $message : 'unknown error')];
    } finally {
        if ($ssh instanceof \phpseclib3\Net\SSH2) {
            try {
                $ssh->disconnect();
            } catch (\Throwable $ignored) {
                // The session may already be closed.
            }
        }
    }
}

/** Split the probe output into the ### markers. */
function ssh_parse_sections(string $output): array
{
    $sections = [];
    $current = '';
    foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
        if (preg_match('/^###([A-Z]+)\s*$/', $line, $m) === 1) {
            $current = $m[1];
            $sections[$current] = $sections[$current] ?? '';
        } elseif ($current !== '') {
            $sections[$current] .= $line . "\n";
        }
    }
    foreach ($sections as $key => $text) {
        $sections[$key] = trim($text);
    }
    return $sections;
}

function ssh_parse_os(string $raw): array
{
    $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw) ?: []), fn (string $l): bool => $l !== ''));
    $text = $lines[0] ?? '';
    if ($text === '') {
        return ['os' => null, 'osVersion' => null];
    }
    if (preg_match('/^macOS$/i', $text) === 1 && isset($lines[1])) {
        return ['os' => 'macOS', 'osVersion' => $lines[1]];
    }
    if (preg_match('/^macOS/i', $text) === 1 && preg_match('/\d/', $text) === 1) {
        return ['os' => 'macOS', 'osVersion' => trim((string) preg_replace('/^macOS\s*/i', '', $text))];
    }
    $patterns = [
        ['/^Ubuntu\s+(.+)$/i', 'Ubuntu'],
        ['/^Debian(?:\s+GNU\/Linux)?\s+(.+)$/i', 'Debian'],
        ['/^Amazon Linux\s+(.+)$/i', 'Amazon Linux'],
        ['/^Red Hat Enterprise Linux\s+(.+)$/i', 'Red Hat Enterprise Linux'],
        ['/^Rocky Linux\s+(.+)$/i', 'Rocky Linux'],
        ['/^AlmaLinux\s+(.+)$/i', 'AlmaLinux'],
        ['/^Fedora Linux\s+(.+)$/i', 'Fedora Linux'],
        ['/^CentOS Linux\s+(.+)$/i', 'CentOS Linux'],
        ['/^Alpine Linux\s+(.+)$/i', 'Alpine Linux'],
        ['/^openSUSE\s+(.+)$/i', 'openSUSE'],
        ['/^SLES\s+(.+)$/i', 'SUSE Linux Enterprise'],
    ];
    foreach ($patterns as [$pattern, $name]) {
        if (preg_match($pattern, $text, $m) === 1) {
            $version = trim((string) preg_replace('/\s*\(.*?\)\s*/', ' ', $m[1] ?? ''));
            return ['os' => $name, 'osVersion' => $version !== '' ? $version : null];
        }
    }
    return ['os' => mb_substr($text, 0, 48), 'osVersion' => $lines[1] ?? null];
}

function ssh_clean_vendor(string $raw): ?string
{
    $value = trim($raw);
    $value = trim((string) preg_replace('/\s+(Inc\.?|Corporation|Corp\.?|Ltd\.?|LLC|Company)$/i', '', $value));
    if ($value === '' || preg_match('/to be filled|system manufacturer|default string|none/i', $value) === 1) {
        return null;
    }
    $map = [
        ['/^dell/i', 'Dell'], ['/^hewlett[- ]packard|^hp$/i', 'HP'], ['/^hpe$/i', 'HPE'], ['/^lenovo/i', 'Lenovo'],
        ['/^apple/i', 'Apple'], ['/^framework/i', 'Framework'], ['/^supermicro/i', 'Supermicro'], ['/^asustek|^asustor/i', 'ASUS'],
    ];
    foreach ($map as [$pattern, $name]) {
        if (preg_match($pattern, $value) === 1) {
            return $name;
        }
    }
    return mb_substr($value, 0, 48);
}

/** Turn probe output into asset fields. Returns null when the host is not a POSIX shell host. */
function ssh_facts_from_output(string $host, string $output): ?array
{
    $sections = ssh_parse_sections($output);
    if (($sections['HOST'] ?? '') === '' && ($sections['OS'] ?? '') === '') {
        return null;
    }
    $osInfo = ssh_parse_os($sections['OS'] ?? '');
    $hostnameParts = explode("\n", $sections['HOST'] ?? '');
    $hostname = trim($hostnameParts[0] ?? '');
    if ($hostname === '') {
        $hostname = $host;
    }
    $memBytes = (float) (explode(' ', (string) ($sections['MEM'] ?? ''))[0] ?? 0);
    $diskBytes = (float) (explode(' ', (string) ($sections['DISK'] ?? ''))[0] ?? 0);
    $cores = (float) (explode(' ', (string) ($sections['CORES'] ?? ''))[0] ?? 0);
    $cpu = null;
    foreach (explode("\n", $sections['CPU'] ?? '') as $line) {
        $line = trim($line);
        if ($line !== '') {
            $cpu = $line;
            break;
        }
    }
    $vendor = ssh_clean_vendor($sections['VENDOR'] ?? '');
    $productLines = explode("\n", $sections['PRODUCT'] ?? '');
    $product = trim($productLines[0] ?? '');
    $serialRaw = trim(explode("\n", $sections['SERIAL'] ?? '')[0] ?? '');
    $serial = $serialRaw !== '' && preg_match('/to be filled|default string|not specified|none/i', $serialRaw) !== 1 ? $serialRaw : null;
    $isWorkstation = preg_match('/^(ws|mac|lab|lt|desktop|nb)-/i', $hostname) === 1
        || preg_match('/macbook|mac mini|imac|thinkpad|latitude|elitebook|probook/i', $product) === 1;
    $type = $isWorkstation ? 'workstation' : 'server';
    $isMac = preg_match('/^macOS$/i', $osInfo['os'] ?? '') === 1 || preg_match('/macbook|imac|mac mini/i', $product) === 1;
    return [
        'hostname' => $hostname,
        'ip' => $host,
        'type' => $type,
        'manufacturer' => $vendor ?? ($isMac ? 'Apple' : null),
        'model' => $product !== '' ? $product : null,
        'serial' => $serial,
        'os' => $osInfo['os'],
        'os_version' => $osInfo['osVersion'],
        'cpu_model' => $cpu,
        'cpu_cores' => $cores > 0 ? (int) $cores : null,
        'memory_gb' => $memBytes > 0 ? round(($memBytes / (1024 ** 3)) * 2) / 2 : null,
        'disk_gb' => $diskBytes > 0 ? round($diskBytes / (1024 ** 3)) : null,
        'sources' => ['ssh'],
    ];
}

/** Collect inventory facts from a host. Throws on connection or authentication errors. */
function ssh_collect(string $host, array $cfg): ?array
{
    [$output, $error] = ssh_exec_command($host, $cfg, SSH_COLLECT_SCRIPT, 15000);
    if ($error !== null) {
        throw new RuntimeException($error);
    }
    return ssh_facts_from_output($host, (string) $output);
}

/** Credential test: open a session and print the remote kernel. */
function ssh_test_connection(string $host, array $cfg): array
{
    $started = microtime(true);
    [$output, $error] = ssh_exec_command($host, $cfg, 'uname -srm 2>/dev/null || echo unknown', 8000);
    if ($error !== null) {
        return ['ok' => false, 'message' => $error];
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    $firstLine = trim(explode("\n", (string) $output)[0] ?? '');
    return [
        'ok' => true,
        'message' => "SSH handshake succeeded as {$cfg['username']} in $ms ms · remote: " . ($firstLine !== '' ? $firstLine : 'shell ready'),
    ];
}
