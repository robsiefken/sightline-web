<?php
// Read-only network tools that run from the PHP server.
// Local-network discovery (ping status, LLDP) for sites runs on the Windows portable app at the site.

declare(strict_types=1);

function parse_ping_output(string $output): array
{
    $text = str_replace("\r", '', $output);
    $sent = preg_match('/Sent\s*=\s*(\d+)/i', $text, $m) === 1 ? (int) $m[1] : (preg_match('/(\d+)\s+packets transmitted/i', $text, $m) === 1 ? (int) $m[1] : 0);
    $received = preg_match('/Received\s*=\s*(\d+)/i', $text, $m) === 1 ? (int) $m[1] : (preg_match('/(\d+)\s+(?:packets\s+)?received/i', $text, $m) === 1 ? (int) $m[1] : 0);
    $loss = preg_match('/\(([\d.]+)%\s+loss\)/i', $text, $m) === 1 ? (float) $m[1] : (preg_match('/([\d.]+)%\s+packet loss/i', $text, $m) === 1 ? (float) $m[1] : ($sent > 0 ? round((($sent - $received) / $sent) * 100) : 0));
    $min = null;
    $avg = null;
    $max = null;
    if (preg_match('/Minimum\s*=\s*(\d+)\s*ms,\s*Maximum\s*=\s*(\d+)\s*ms,\s*Average\s*=\s*(\d+)\s*ms/i', $text, $m) === 1) {
        $min = (float) $m[1];
        $max = (float) $m[2];
        $avg = (float) $m[3];
    } elseif (preg_match('/(?:rtt|round-trip)\s+min\/avg\/max(?:\/mdev|\/stddev)?\s*=\s*([\d.]+)\/([\d.]+)\/([\d.]+)/i', $text, $m) === 1) {
        $min = (float) $m[1];
        $avg = (float) $m[2];
        $max = (float) $m[3];
    }
    return ['sent' => $sent, 'received' => $received, 'lossPercent' => $loss, 'minMs' => $min, 'avgMs' => $avg, 'maxMs' => $max];
}

function handle_tool_dns(): void
{
    require_permission('inventory.view');
    $host = str_field(read_json_body()['host'] ?? '', 253);
    if ($host === '') {
        throw new HttpError(400, 'Enter a host name or IP address.');
    }
    $host = rtrim($host, '.');
    if (!is_valid_host_target($host)) {
        throw new HttpError(400, 'Enter a valid host name or IPv4 address.');
    }
    $started = microtime(true);
    $addresses = [];
    $reverse = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $family = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 4 : 6;
        $addresses[] = ['address' => $host, 'family' => $family];
        $name = @gethostbyaddr($host);
        if (is_string($name) && $name !== $host) {
            $reverse[] = $name;
        }
        json_out(['ok' => true, 'host' => $host, 'addresses' => $addresses, 'reverse' => $reverse, 'durationMs' => (int) round((microtime(true) - $started) * 1000)]);
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (is_array($records)) {
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $addresses[] = ['address' => $record['ip'], 'family' => 4];
            } elseif (!empty($record['ipv6'])) {
                $addresses[] = ['address' => $record['ipv6'], 'family' => 6];
            }
        }
    }
    if (!$addresses) {
        $ips = @gethostbynamel($host);
        if ($ips) {
            foreach ($ips as $ip) {
                $addresses[] = ['address' => $ip, 'family' => 4];
            }
        }
    }
    $durationMs = (int) round((microtime(true) - $started) * 1000);
    if (!$addresses) {
        json_out(['ok' => false, 'host' => $host, 'addresses' => [], 'reverse' => [], 'durationMs' => $durationMs, 'error' => "Could not resolve $host."]);
    }
    json_out(['ok' => true, 'host' => $host, 'addresses' => $addresses, 'reverse' => [], 'durationMs' => $durationMs]);
}

function handle_tool_port(): void
{
    require_permission('inventory.view');
    $body = read_json_body();
    $host = str_field($body['host'] ?? '', 253);
    if ($host === '') {
        throw new HttpError(400, 'Enter a host name or IP address.');
    }
    if (!is_valid_host_target($host)) {
        throw new HttpError(400, 'Enter a valid host name or IPv4 address.');
    }
    $port = $body['port'] ?? null;
    if (!is_numeric($port) || (float) $port != (int) $port || (int) $port < 1 || (int) $port > 65535) {
        throw new HttpError(400, 'Port must be a whole number from 1 to 65535.');
    }
    $port = (int) $port;
    $started = microtime(true);
    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($host, $port, $errno, $errstr, 3);
    $durationMs = (int) round((microtime(true) - $started) * 1000);
    if ($fp) {
        fclose($fp);
        json_out(['ok' => true, 'host' => $host, 'port' => $port, 'open' => true, 'durationMs' => $durationMs]);
    }
    $reason = $errstr !== '' ? $errstr : 'Connection failed.';
    if (stripos($reason, 'refused') !== false) {
        $reason = 'Connection refused. The port is closed or no service listens on it.';
    } elseif (stripos($reason, 'timed out') !== false) {
        $reason = 'Connection timed out after 3 seconds.';
    }
    json_out(['ok' => false, 'host' => $host, 'port' => $port, 'open' => false, 'durationMs' => $durationMs, 'error' => $reason]);
}

function handle_tool_ping(): void
{
    require_permission('inventory.view');
    $host = str_field(read_json_body()['host'] ?? '', 253);
    $host = trim($host, '[]');
    $host = rtrim($host, '.');
    if ($host === '') {
        throw new HttpError(400, 'Enter a host name or IP address.');
    }
    if (!is_valid_host_target($host)) {
        throw new HttpError(400, 'Enter a valid host name or IPv4 address.');
    }
    $started = microtime(true);
    if (!function_exists('exec')) {
        json_out(['ok' => false, 'host' => $host, 'sent' => 0, 'received' => 0, 'lossPercent' => 0, 'minMs' => null, 'avgMs' => null, 'maxMs' => null, 'durationMs' => 0, 'raw' => '', 'error' => 'The ping command is not available on the Sightline server.']);
    }
    $isWindows = strtoupper(substr(PHP_OS_FAMILY, 0, 3)) === 'WIN';
    $args = $isWindows ? '-n 4 -w 1000 ' : '-c 4 -n -W 1 ';
    $prefix = $isWindows ? '' : (trim((string) @shell_exec('command -v timeout')) !== '' ? 'timeout 15 ' : '');
    $lines = [];
    $code = 0;
    @exec($prefix . 'ping ' . $args . escapeshellarg($host) . ' 2>&1', $lines, $code);
    $raw = trim(implode("\n", $lines));
    if (strlen($raw) > 8000) {
        $raw = substr($raw, 0, 8000) . '…';
    }
    $stats = parse_ping_output($raw);
    $durationMs = (int) round((microtime(true) - $started) * 1000);
    if ($stats['received'] > 0) {
        json_out(array_merge($stats, ['ok' => true, 'host' => $host, 'durationMs' => $durationMs, 'raw' => $raw]));
    }
    $error = "No reply from $host. The host may be off, or a firewall may block ICMP echo requests.";
    if (preg_match('/operation not permitted|permission denied/i', $raw) === 1) {
        $error = 'The ping command is not permitted on the Sightline server.';
    } elseif ($raw === '') {
        $error = 'The ping command is not available on the Sightline server.';
    } elseif ($stats['sent'] === 0) {
        $first = trim(strtok($raw, "\n") ?: '');
        $error = 'Could not run ping. ' . $first;
    }
    json_out(array_merge($stats, ['ok' => false, 'host' => $host, 'durationMs' => $durationMs, 'raw' => $raw, 'error' => $error]));
}

function parse_traceroute_output(string $output): array
{
    $hops = [];
    foreach (explode("\n", str_replace("\r", '', $output)) as $rawLine) {
        $line = rtrim($rawLine);
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\s*(\d+)\s+(.+)$/', $line, $m) !== 1) {
            continue;
        }
        $hop = (int) $m[1];
        foreach ($hops as $existing) {
            if ($existing['hop'] === $hop) {
                continue 2;
            }
        }
        $rest = $m[2];
        $times = [];
        $rest = preg_replace_callback('/(<\s*1|\d+(?:\.\d+)?)\s*ms/i', function (array $mm) use (&$times): string {
            $cleaned = preg_replace('/\s+/', '', $mm[1]) ?? '';
            $times[] = $cleaned === '<1' ? 0.5 : (float) $cleaned;
            return ' ';
        }, $rest) ?? $rest;
        $rest = str_replace('*', ' ', $rest);
        $rest = preg_replace('/Request timed out\.?|Transmit failed\.?|General failure\.?/i', ' ', $rest) ?? $rest;
        $host = null;
        if (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $rest, $ipMatch) === 1) {
            $host = $ipMatch[0];
        } else {
            foreach (preg_split('/\s+/', trim($rest)) ?: [] as $token) {
                if ($token !== '' && $token[0] !== '!' && preg_match('/^[a-z0-9.-]+$/i', $token) === 1) {
                    $host = $token;
                    break;
                }
            }
        }
        $timedOut = $times === [];
        $hops[] = ['hop' => $hop, 'host' => $timedOut ? null : $host, 'timesMs' => $times ?: [null], 'geo' => null];
    }
    return $hops;
}

function can_lookup_ip_geo(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || is_private_ipv4($ip)) {
        return false;
    }
    [$a, $b] = array_map('intval', explode('.', $ip));
    if ($a === 0 || $a >= 224 || ($a === 192 && $b === 0) || ($a === 203 && $b === 0)) {
        return false;
    }
    return !($a === 198 && ($b === 18 || $b === 19 || $b === 51));
}

function parse_geo_response($data): ?array
{
    if (!is_array($data) || (($data['success'] ?? true) === false)) {
        return null;
    }
    $latitude = isset($data['latitude']) && is_numeric($data['latitude']) ? (float) $data['latitude'] : null;
    $longitude = isset($data['longitude']) && is_numeric($data['longitude']) ? (float) $data['longitude'] : null;
    if ($latitude === null || $longitude === null) {
        return null;
    }
    if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        return null;
    }
    $connection = is_array($data['connection'] ?? null) ? $data['connection'] : [];
    $text = static function ($value): ?string {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    };
    return [
        'latitude' => $latitude,
        'longitude' => $longitude,
        'city' => $text($data['city'] ?? null),
        'region' => $text($data['region'] ?? null),
        'country' => $text($data['country'] ?? null),
        'countryCode' => $text($data['country_code'] ?? null),
        'isp' => $text($connection['isp'] ?? null),
        'org' => $text($connection['org'] ?? null),
    ];
}

function add_hop_geolocation(array $hops): array
{
    $hosts = [];
    foreach ($hops as $hop) {
        $hopHost = $hop['host'] ?? null;
        if (is_string($hopHost) && can_lookup_ip_geo($hopHost)) {
            $hosts[strtolower($hopHost)] = true;
        }
    }
    $geoByHost = [];
    if ($hosts !== [] && function_exists('curl_multi_init')) {
        $base = rtrim((string) (getenv('SIGHTLINE_IPWHO_BASE_URL') ?: 'https://ipwho.is'), '/');
        $multi = curl_multi_init();
        $handles = [];
        foreach (array_keys($hosts) as $ip) {
            $ch = curl_init($base . '/' . rawurlencode($ip) . '?fields=success,country,country_code,region,city,latitude,longitude,connection');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_USERAGENT => 'Sightline-NetworkTools/1.0',
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$ip] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.5);
            }
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $ip => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($ch);
            if ($code >= 200 && $code < 300 && is_string($body)) {
                $parsed = parse_geo_response(json_dec($body, null));
                if ($parsed !== null) {
                    $geoByHost[$ip] = $parsed;
                }
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
    }
    foreach ($hops as $index => $hop) {
        $hopHost = is_string($hop['host'] ?? null) ? strtolower($hop['host']) : '';
        $hops[$index]['geo'] = $hopHost !== '' ? ($geoByHost[$hopHost] ?? null) : null;
    }
    return $hops;
}

function traceroute_reached(array $hops, string $host, array $targetAddresses): bool
{
    $lastHop = $hops !== [] ? $hops[count($hops) - 1] : null;
    $lastHost = strtolower((string) ($lastHop['host'] ?? ''));
    return $lastHost !== '' && ($lastHost === strtolower($host) || in_array($lastHost, $targetAddresses, true));
}

function handle_tool_traceroute(): void
{
    require_permission('inventory.view');
    $host = trim(rtrim(str_field(read_json_body()['host'] ?? '', 253), '.'), '[]');
    if ($host === '') {
        throw new HttpError(400, 'Enter a host name or IP address.');
    }
    if (!is_valid_host_target($host)) {
        throw new HttpError(400, 'Enter a valid host name or IPv4 address.');
    }
    $started = microtime(true);
    if (!function_exists('exec')) {
        json_out(['ok' => false, 'host' => $host, 'hops' => [], 'reached' => false, 'durationMs' => 0, 'raw' => '', 'error' => 'The traceroute command is not available on the Sightline server.']);
    }
    $targetAddresses = [];
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $targetAddresses[] = strtolower($host);
    } elseif (is_valid_hostname($host)) {
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                $targetAddresses[] = strtolower((string) $ip);
            }
        }
    }
    $isWindows = strtoupper(substr(PHP_OS_FAMILY, 0, 3)) === 'WIN';
    $cmd = $isWindows ? 'tracert -d -h 15 -w 1000 ' : (trim((string) @shell_exec('command -v traceroute')) !== '' ? 'traceroute -n -q 1 -m 15 -w 2 ' : '');
    $raw = '';
    if ($cmd !== '') {
        $lines = [];
        $code = 0;
        @exec($cmd . escapeshellarg($host) . ' 2>&1', $lines, $code);
        $raw = trim(implode("\n", $lines));
    }
    if (strlen($raw) > 8000) {
        $raw = substr($raw, 0, 8000) . '…';
    }
    $hops = add_hop_geolocation(parse_traceroute_output($raw));
    $reached = traceroute_reached($hops, $host, $targetAddresses);
    $durationMs = (int) round((microtime(true) - $started) * 1000);
    if ($reached) {
        json_out(['ok' => true, 'host' => $host, 'hops' => $hops, 'reached' => true, 'durationMs' => $durationMs, 'raw' => $raw]);
    }
    $error = "The trace did not reach $host within 15 hops.";
    if ($cmd === '') {
        $error = 'The traceroute command is not available on the Sightline server.';
    } elseif ($hops === []) {
        if (preg_match('/operation not permitted|permission denied/i', $raw) === 1) {
            $error = 'The traceroute command is not permitted on the Sightline server.';
        } elseif (preg_match('/not recognized|command not found|no such file/i', $raw) === 1) {
            $error = 'The traceroute command is not available on the Sightline server.';
        } else {
            $error = $raw !== '' ? ('Could not trace the route to ' . $host . '.') : "Could not trace the route to $host.";
        }
    }
    json_out(['ok' => false, 'host' => $host, 'hops' => $hops, 'reached' => false, 'durationMs' => $durationMs, 'raw' => $raw, 'error' => $error]);
}

function handle_tool_url(): void
{
    require_permission('inventory.view');
    $url = normalize_website_url(read_json_body()['url'] ?? '');
    $started = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'Sightline-NetworkTools/1.0',
        CURLOPT_HEADER => false,
        CURLOPT_NOBODY => false,
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $errorMsg = $errno ? curl_error($ch) : '';
    $status = $errno ? null : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $finalUrl = $errno ? null : (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $responseMs = (int) round((microtime(true) - $started) * 1000);
    curl_close($ch);
    $up = $errno === 0 && $status !== null && $status >= 200 && $status < 400;
    if ($up) {
        json_out(['ok' => true, 'url' => $url, 'finalUrl' => $finalUrl ?: $url, 'status' => $status, 'statusText' => null, 'up' => true, 'responseMs' => $responseMs, 'durationMs' => $responseMs]);
    }
    $error = $errno ? ($errorMsg !== '' ? $errorMsg : 'Could not connect to the URL.') : ('The URL returned HTTP ' . $status . '.');
    json_out(['ok' => false, 'url' => $url, 'finalUrl' => $finalUrl, 'status' => $status, 'statusText' => null, 'up' => false, 'responseMs' => $responseMs, 'durationMs' => $responseMs, 'error' => $error]);
}

function empty_whois_record(): array
{
    return ['name' => null, 'registrar' => null, 'createdAt' => null, 'updatedAt' => null, 'expiresAt' => null, 'statuses' => [], 'nameservers' => [], 'network' => null, 'country' => null];
}

function rdap_find_entity_name($entities, string $role): ?string
{
    if (!is_array($entities)) {
        return null;
    }
    foreach ($entities as $entity) {
        if (!is_array($entity)) {
            continue;
        }
        $roles = array_map(fn ($r): string => strtolower((string) $r), is_array($entity['roles'] ?? null) ? $entity['roles'] : []);
        if (in_array($role, $roles, true)) {
            $name = null;
            if (is_array($entity['vcardArray'][1] ?? null)) {
                foreach ($entity['vcardArray'][1] as $prop) {
                    if (is_array($prop) && ($prop[0] ?? '') === 'fn' && is_string($prop[3] ?? null) && trim($prop[3]) !== '') {
                        $name = trim($prop[3]);
                        break;
                    }
                }
            }
            if ($name === null) {
                $name = is_string($entity['handle'] ?? null) ? trim($entity['handle']) : null;
            }
            if ($name) {
                return $name;
            }
        }
        $nested = rdap_find_entity_name($entity['entities'] ?? null, $role);
        if ($nested) {
            return $nested;
        }
    }
    return null;
}

function rdap_event_date($events, array $actions): ?string
{
    if (!is_array($events)) {
        return null;
    }
    foreach ($events as $event) {
        if (!is_array($event)) {
            continue;
        }
        $action = strtolower((string) ($event['eventAction'] ?? ''));
        if (in_array($action, array_map('strtolower', $actions), true) && is_string($event['eventDate'] ?? null)) {
            return $event['eventDate'];
        }
    }
    return null;
}

function handle_tool_whois(): void
{
    require_permission('inventory.view');
    $raw = trim((string) (read_json_body()['query'] ?? ''));
    $raw = rtrim(trim($raw, '[]'), '.');
    if ($raw === '') {
        throw new HttpError(400, 'Enter a domain name or IP address.');
    }
    if (filter_var($raw, FILTER_VALIDATE_IP) !== false) {
        $type = 'ip';
        $query = strtolower($raw);
    } else {
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($raw) : $raw;
        if (!is_string($ascii) || !str_contains($ascii, '.') || !is_valid_hostname($ascii)) {
            throw new HttpError(400, 'Enter a valid domain name or IP address.');
        }
        $type = 'domain';
        $query = strtolower($ascii);
    }
    $started = microtime(true);
    $base = rtrim((string) (getenv('SIGHTLINE_RDAP_BASE_URL') ?: 'https://rdap.org'), '/');
    $ch = curl_init($base . '/' . $type . '/' . rawurlencode($query));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Accept: application/rdap+json'], CURLOPT_USERAGENT => 'Sightline-NetworkTools/1.0',
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $durationMs = (int) round((microtime(true) - $started) * 1000);
    if ($errno) {
        json_out(['ok' => false, 'query' => $query, 'type' => $type] + empty_whois_record() + ['durationMs' => $durationMs, 'error' => 'Could not reach the WHOIS service. Check that the Sightline server can access the internet.']);
    }
    if ($status === 404) {
        json_out(['ok' => false, 'query' => $query, 'type' => $type] + empty_whois_record() + ['durationMs' => $durationMs, 'error' => "No WHOIS record or RDAP service was found for $query."]);
    }
    if ($status < 200 || $status >= 300) {
        $error = $status === 429 ? 'The WHOIS service is busy. Try again later.' : "The WHOIS service returned HTTP $status.";
        json_out(['ok' => false, 'query' => $query, 'type' => $type] + empty_whois_record() + ['durationMs' => $durationMs, 'error' => $error]);
    }
    $data = json_dec(is_string($body) ? $body : '', null);
    if (!is_array($data)) {
        json_out(['ok' => false, 'query' => $query, 'type' => $type] + empty_whois_record() + ['durationMs' => $durationMs, 'error' => 'The WHOIS service returned an unexpected response.']);
    }
    $nameservers = [];
    if (is_array($data['nameservers'] ?? null)) {
        foreach ($data['nameservers'] as $ns) {
            if (is_array($ns) && is_string($ns['ldhName'] ?? null) && trim($ns['ldhName']) !== '') {
                $nameservers[] = strtolower(trim($ns['ldhName']));
            }
        }
    }
    $network = null;
    if (is_string($data['startAddress'] ?? null) && is_string($data['endAddress'] ?? null)) {
        $network = $data['startAddress'] . ' – ' . $data['endAddress'];
    } elseif (is_string($data['cidr0'] ?? null)) {
        $network = $data['cidr0'];
    } elseif (is_string($data['handle'] ?? null)) {
        $network = $data['handle'];
    }
    $record = [
        'name' => (is_string($data['ldhName'] ?? null) ? $data['ldhName'] : null) ?? (is_string($data['unicodeName'] ?? null) ? $data['unicodeName'] : null) ?? (is_string($data['name'] ?? null) ? $data['name'] : null) ?? (is_string($data['handle'] ?? null) ? $data['handle'] : null),
        'registrar' => $type === 'domain' ? rdap_find_entity_name($data['entities'] ?? null, 'registrar') : null,
        'createdAt' => rdap_event_date($data['events'] ?? null, ['registration']),
        'updatedAt' => rdap_event_date($data['events'] ?? null, ['last changed', 'last update', 'last update of rdap database']),
        'expiresAt' => rdap_event_date($data['events'] ?? null, ['expiration']),
        'statuses' => array_values(array_filter(is_array($data['status'] ?? null) ? $data['status'] : [], 'is_string')),
        'nameservers' => $nameservers,
        'network' => $network,
        'country' => is_string($data['country'] ?? null) ? $data['country'] : null,
    ];
    if (!$record['name'] && !$record['registrar'] && !$record['network'] && !$record['statuses']) {
        json_out(['ok' => false, 'query' => $query, 'type' => $type] + empty_whois_record() + ['durationMs' => $durationMs, 'error' => 'The WHOIS service returned an unexpected response.']);
    }
    json_out(['ok' => true, 'query' => $query, 'type' => $type] + $record + ['durationMs' => $durationMs]);
}

function handle_tool_ssh_credentials(): void
{
    require_permission('inventory.manage');
    json_out(['items' => []]);
}

function handle_tool_terminal_unavailable(): void
{
    require_permission('inventory.manage');
    throw new HttpError(501, 'Terminal sessions are not available on the PHP site. Use the Windows portable app for terminals.');
}
