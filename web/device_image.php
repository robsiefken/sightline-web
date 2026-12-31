<?php
// Device images for the PHP site: same search order and matching rules as core/server device-image.ts.
// Looks up a product photo by manufacturer and model (Brave if a key is set, then Openverse,
// then Wikimedia Commons), checks that the result really names the model, and caches the pick
// in assets.device_image. A failed lookup is remembered for a short time so pages do not
// call the providers again and again.

declare(strict_types=1);

const DEVICE_IMAGE_OPENVERSE_URL = 'https://api.openverse.org/v1/images/';
const DEVICE_IMAGE_BRAVE_URL = 'https://api.search.brave.com/res/v1/images/search';
const DEVICE_IMAGE_COMMONS_URL = 'https://commons.wikimedia.org/w/api.php';
const DEVICE_IMAGE_TIMEOUT_SECONDS = 8;
const DEVICE_IMAGE_DEFAULT_FAILURE_TTL_MS = 600000;

function device_image_env(string $name): string
{
    $value = getenv($name);
    return is_string($value) ? trim($value) : '';
}

function device_image_failure_ttl_ms(): int
{
    $raw = device_image_env('SIGHTLINE_DEVICE_IMAGE_FAILURE_TTL_MS');
    if ($raw !== '' && is_numeric($raw) && (float) $raw > 0) {
        return (int) max(1000, min(3600000, round((float) $raw)));
    }
    return DEVICE_IMAGE_DEFAULT_FAILURE_TTL_MS;
}

/** Search key for an asset. Null unless both manufacturer and model are present. */
function device_image_key(?string $manufacturer, ?string $model): ?string
{
    $maker = trim((string) $manufacturer);
    $name = trim((string) $model);
    if ($maker === '' || $name === '') {
        return null;
    }
    $key = strtolower((string) preg_replace('/\s+/', ' ', "$maker $name"));
    return $key !== '' ? $key : null;
}

function device_image_tokens(string $value): array
{
    $parts = preg_split('/[^a-z0-9]+/', strtolower($value)) ?: [];
    return array_values(array_filter($parts, fn (string $t): bool => strlen($t) >= 2));
}

function device_image_token_set(string $value): array
{
    $parts = preg_split('/[^a-z0-9]+/', strtolower($value)) ?: [];
    $set = [];
    foreach ($parts as $token) {
        if ($token !== '') {
            $set[$token] = true;
        }
    }
    return $set;
}

function device_image_maker_tokens(string $value): array
{
    $base = device_image_tokens($value);
    $expanded = array_fill_keys($base, true);
    $groups = [['hp', 'hpe', 'hewlett', 'packard']];
    foreach ($groups as $group) {
        if (array_intersect($base, $group)) {
            foreach ($group as $alias) {
                $expanded[$alias] = true;
            }
        }
    }
    return array_keys($expanded);
}

/**
 * Pick an image result that names the exact model tokens and the manufacturer.
 * Returns a DeviceImage-shaped array or null.
 */
function select_device_image(array $results, string $manufacturer, string $model): ?array
{
    $modelTokens = device_image_tokens($model);
    if (!$modelTokens) {
        return null;
    }
    $makerTokens = device_image_maker_tokens($manufacturer);
    $candidates = [];
    foreach (array_values($results) as $order => $row) {
        if (!is_array($row)) {
            continue;
        }
        $url = is_string($row['url'] ?? null) ? trim($row['url']) : '';
        if (preg_match('#^https?://#i', $url) !== 1 || preg_match('/\.svg(?:\?|$)/i', $url) === 1) {
            continue;
        }
        $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
        $sourceUrl = is_string($row['foreign_landing_url'] ?? null) && preg_match('#^https?://#i', $row['foreign_landing_url']) === 1
            ? $row['foreign_landing_url'] : null;
        $creator = $row['creator'] ?? null;
        $author = is_string($creator) && trim($creator) !== '' ? trim($creator) : null;
        $haystack = device_image_token_set("$title $url " . ($sourceUrl ?? '') . ' ' . ($author ?? ''));
        foreach ($modelTokens as $token) {
            if (!isset($haystack[$token])) {
                continue 2;
            }
        }
        if ($makerTokens) {
            $makerMatch = false;
            foreach ($makerTokens as $token) {
                if (isset($haystack[$token])) {
                    $makerMatch = true;
                    break;
                }
            }
            if (!$makerMatch) {
                continue;
            }
        }
        $width = is_numeric($row['width'] ?? null) && (int) $row['width'] > 0 ? (int) $row['width'] : null;
        $height = is_numeric($row['height'] ?? null) && (int) $row['height'] > 0 ? (int) $row['height'] : null;
        $score = count($modelTokens) * 2;
        if ($width !== null && $height !== null && $width >= 300 && $height >= 200) {
            $score += 1;
        }
        if ($sourceUrl !== null && $makerTokens) {
            $sourceTokens = device_image_token_set($sourceUrl);
            foreach ($makerTokens as $token) {
                if (isset($sourceTokens[$token])) {
                    $score += 1;
                    break;
                }
            }
        }
        $license = is_string($row['license'] ?? null) && trim($row['license']) !== '' ? trim($row['license']) : null;
        $licenseVersion = is_string($row['license_version'] ?? null) && trim($row['license_version']) !== '' ? trim($row['license_version']) : null;
        $candidates[] = [
            'score' => $score,
            'order' => $order,
            'image' => [
                'url' => $url,
                'title' => $title !== '' ? $title : trim("$manufacturer $model"),
                'sourceUrl' => $sourceUrl,
                'author' => $author,
                'license' => $license,
                'licenseVersion' => $licenseVersion,
                'width' => $width,
                'height' => $height,
            ],
        ];
    }
    if (!$candidates) {
        return null;
    }
    usort($candidates, fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: $a['order'] <=> $b['order']);
    return $candidates[0]['image'];
}

function device_image_normalize_brave(array $data): array
{
    $results = is_array($data['results'] ?? null) ? $data['results'] : [];
    $out = [];
    foreach ($results as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $properties = is_array($entry['properties'] ?? null) ? $entry['properties'] : [];
        $thumbnail = is_array($entry['thumbnail'] ?? null) ? $entry['thumbnail'] : [];
        $metaUrl = is_array($entry['meta_url'] ?? null) ? $entry['meta_url'] : [];
        $sourceUrl = null;
        if (is_string($entry['url'] ?? null) && preg_match('#^https?://#i', $entry['url']) === 1) {
            $sourceUrl = $entry['url'];
        } elseif (is_string($metaUrl['url'] ?? null) && preg_match('#^https?://#i', $metaUrl['url']) === 1) {
            $sourceUrl = $metaUrl['url'];
        }
        $domain = null;
        if (is_string($metaUrl['hostname'] ?? null) && $metaUrl['hostname'] !== '') {
            $domain = $metaUrl['hostname'];
        } elseif (is_string($entry['source'] ?? null) && $entry['source'] !== '') {
            $domain = $entry['source'];
        }
        $out[] = [
            'title' => is_string($entry['title'] ?? null) ? $entry['title'] : '',
            'url' => is_string($properties['url'] ?? null) && $properties['url'] !== '' ? $properties['url'] : ($thumbnail['src'] ?? ''),
            'foreign_landing_url' => $sourceUrl,
            'creator' => $domain,
            'license' => null,
            'license_version' => null,
            'width' => $properties['width'] ?? $thumbnail['width'] ?? null,
            'height' => $properties['height'] ?? $thumbnail['height'] ?? null,
        ];
    }
    return $out;
}

function device_image_strip_html($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $text = preg_replace('/<[^>]*>/', ' ', $value) ?? '';
    $text = str_replace(['&amp;', '&quot;', '&#39;'], ['&', '"', "'"], $text);
    $text = trim((string) preg_replace('/\s+/', ' ', $text));
    return $text !== '' ? $text : null;
}

function device_image_normalize_commons(array $data): array
{
    $pages = $data['query']['pages'] ?? null;
    if (!is_array($pages)) {
        return [];
    }
    $out = [];
    foreach ($pages as $page) {
        if (!is_array($page)) {
            continue;
        }
        $info = is_array($page['imageinfo'] ?? null) && is_array($page['imageinfo'][0] ?? null) ? $page['imageinfo'][0] : [];
        $meta = is_array($info['extmetadata'] ?? null) ? $info['extmetadata'] : [];
        $title = trim((string) preg_replace('/^File:/i', '', (string) ($page['title'] ?? '')));
        $out[] = [
            'title' => $title,
            'url' => is_string($info['url'] ?? null) ? $info['url'] : '',
            'foreign_landing_url' => is_string($info['descriptionurl'] ?? null) ? $info['descriptionurl'] : null,
            'creator' => device_image_strip_html($meta['Artist']['value'] ?? null),
            'license' => device_image_strip_html($meta['LicenseShortName']['value'] ?? null),
            'license_version' => null,
            'width' => $info['width'] ?? null,
            'height' => $info['height'] ?? null,
        ];
    }
    return $out;
}

/** Fetch JSON with curl. Returns null on timeout, transport error, non-2xx status or bad JSON. */
function device_image_fetch_json(string $url, array $headers = []): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => DEVICE_IMAGE_TIMEOUT_SECONDS,
        CURLOPT_USERAGENT => 'SightlineInventory/1.0 (device image lookup)',
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($raw) || $status < 200 || $status >= 300) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** Add query parameters to a configured search URL. Returns null for an invalid URL. */
function device_image_url(string $base, array $params): ?string
{
    if (!filter_var($base, FILTER_VALIDATE_URL)) {
        return null;
    }
    $separator = str_contains($base, '?') ? '&' : '?';
    return $base . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function device_image_search_brave(string $apiKey, string $key, string $manufacturer, string $model): ?array
{
    $base = device_image_env('SIGHTLINE_BRAVE_IMAGE_SEARCH_URL') ?: DEVICE_IMAGE_BRAVE_URL;
    $url = device_image_url($base, ['q' => $key, 'count' => '20', 'safesearch' => 'strict', 'search_lang' => 'en']);
    if ($url === null) {
        return null;
    }
    $data = device_image_fetch_json($url, ['X-Subscription-Token: ' . $apiKey]);
    return $data ? select_device_image(device_image_normalize_brave($data), $manufacturer, $model) : null;
}

function device_image_search_openverse(string $key, string $manufacturer, string $model): ?array
{
    $base = device_image_env('SIGHTLINE_DEVICE_IMAGE_SEARCH_URL') ?: DEVICE_IMAGE_OPENVERSE_URL;
    $url = device_image_url($base, ['q' => $key, 'page_size' => '20']);
    if ($url === null) {
        return null;
    }
    $data = device_image_fetch_json($url);
    if (!$data) {
        return null;
    }
    $results = is_array($data['results'] ?? null) ? $data['results'] : [];
    return select_device_image($results, $manufacturer, $model);
}

function device_image_search_commons(string $key, string $manufacturer, string $model): ?array
{
    $base = device_image_env('SIGHTLINE_COMMONS_IMAGE_SEARCH_URL') ?: DEVICE_IMAGE_COMMONS_URL;
    $url = device_image_url($base, [
        'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrsearch' => $key,
        'gsrnamespace' => '6', 'gsrlimit' => '20', 'prop' => 'imageinfo', 'iiprop' => 'url|size|extmetadata',
    ]);
    if ($url === null) {
        return null;
    }
    $data = device_image_fetch_json($url);
    return $data ? select_device_image(device_image_normalize_commons($data), $manufacturer, $model) : null;
}

/** Find a product photo for a manufacturer and model. */
function find_device_image(?string $manufacturer, ?string $model): ?array
{
    $key = device_image_key($manufacturer, $model);
    if ($key === null) {
        return null;
    }
    $maker = (string) $manufacturer;
    $modelName = (string) $model;
    $braveKey = device_image_env('SIGHTLINE_BRAVE_SEARCH_API_KEY');
    if ($braveKey !== '') {
        $image = device_image_search_brave($braveKey, $key, $maker, $modelName);
        if ($image) {
            return $image;
        }
    }
    $image = device_image_search_openverse($key, $maker, $modelName);
    if ($image) {
        return $image;
    }
    return device_image_search_commons($key, $maker, $modelName);
}

/** GET /api/assets/{id}/device-image */
function handle_asset_device_image(string $id): void
{
    require_permission('inventory.view');
    $row = get_asset_row($id);
    if (!$row) {
        throw new HttpError(404, 'Asset not found.');
    }
    $key = device_image_key($row['manufacturer'] ?? null, $row['model'] ?? null);
    if ($key === null || !function_exists('curl_init')) {
        json_out(['image' => null]);
        return;
    }
    $cached = json_dec($row['device_image'] ?? null, null);
    if (is_array($cached) && ($cached['key'] ?? '') === $key && is_string($cached['url'] ?? null) && $cached['url'] !== '') {
        $image = $cached;
        unset($image['key']);
        json_out(['image' => $image]);
        return;
    }
    $failKey = 'device_image_fail_' . $id;
    $nowMs = (int) floor(microtime(true) * 1000);
    $fail = read_setting($failKey);
    if (is_array($fail) && ($fail['key'] ?? '') === $key && (int) ($fail['expiresAt'] ?? 0) > $nowMs) {
        json_out(['image' => null]);
        return;
    }
    $image = find_device_image($row['manufacturer'] ?? null, $row['model'] ?? null);
    if ($image) {
        q('UPDATE assets SET device_image = ? WHERE id = ?', [json_enc(['key' => $key] + $image), $id]);
        write_setting($failKey, null);
        json_out(['image' => $image]);
        return;
    }
    write_setting($failKey, ['key' => $key, 'expiresAt' => $nowMs + device_image_failure_ttl_ms()]);
    json_out(['image' => null]);
}
