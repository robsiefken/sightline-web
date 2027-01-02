<?php
// Mock server for tests/smoke.php: GitHub release API, RDAP, and website targets.
// Run: php -S 127.0.0.1:<port> tests/mock-router.php

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$stateFile = getenv('MOCK_STATE') ?: sys_get_temp_dir() . '/sightline-mock-state';
$mode = is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : '';

if (str_starts_with($path, '/repos/robsiefken/sightline-web/commits/main')) {
    header('Content-Type: application/json');
    if ($mode === '500') {
        http_response_code(500);
        echo '{}';
        exit;
    }
    echo json_encode([
        'sha' => 'abcdef1234567890abcdef1234567890abcdef12',
        'html_url' => 'https://github.com/robsiefken/sightline-web/commit/abcdef1234567890abcdef1234567890abcdef12',
        'commit' => [
            'message' => "Latest web update from the mock server\n\nMore details.",
            'author' => ['date' => '2026-12-20T10:00:00Z'],
        ],
    ]);
    exit;
}
if (str_starts_with($path, '/repos/robsiefken/sightline-web/releases/latest')) {
    header('Content-Type: application/json');
    if ($mode === '404') {
        http_response_code(404);
        echo '{"message":"Not Found"}';
        exit;
    }
    if ($mode === '500') {
        http_response_code(500);
        echo '{}';
        exit;
    }
    echo json_encode([
        'tag_name' => 'v1.3.0',
        'name' => 'Sightline Web 1.3.0',
        'html_url' => 'https://github.com/robsiefken/sightline-web/releases/tag/v1.3.0',
        'body' => 'Release notes from the mock server.',
        'published_at' => '2026-12-01T00:00:00Z',
        'draft' => false,
        'assets' => [
            ['name' => 'sightline-web-1.3.0.zip', 'browser_download_url' => 'https://github.com/robsiefken/sightline-web/releases/download/v1.3.0/sightline-web-1.3.0.zip'],
        ],
    ]);
    exit;
}
if ($path === '/ok') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<html><head><title>OK</title></head><body>ok</body></html>';
    exit;
}
if ($path === '/down') {
    http_response_code(503);
    header('Content-Type: text/plain');
    echo 'down';
    exit;
}
if (str_starts_with($path, '/rdap/domain/example.com')) {
    header('Content-Type: application/rdap+json');
    echo json_encode([
        'ldhName' => 'EXAMPLE.COM',
        'status' => ['client transfer prohibited'],
        'events' => [
            ['eventAction' => 'registration', 'eventDate' => '1995-08-14T04:00:00Z'],
            ['eventAction' => 'expiration', 'eventDate' => '2027-08-13T04:00:00Z'],
            ['eventAction' => 'last changed', 'eventDate' => '2026-08-14T07:01:34Z'],
        ],
        'nameservers' => [['ldhName' => 'A.IANA-SERVERS.NET'], ['ldhName' => 'B.IANA-SERVERS.NET']],
        'entities' => [[
            'roles' => ['registrar'],
            'vcardArray' => ['vcard', [['fn', [], 'text', 'RESERVED-Internet Assigned Numbers Authority']]],
        ]],
    ]);
    exit;
}
if (preg_match('#^/ipwho/([0-9.]+)$#', $path, $m) === 1) {
    header('Content-Type: application/json');
    $geoByIp = [
        '8.8.8.8' => ['country' => 'United States', 'country_code' => 'US', 'region' => 'California', 'city' => 'Mountain View', 'latitude' => 37.4, 'longitude' => -122.1, 'connection' => ['isp' => 'Example ISP', 'org' => 'Example Org']],
        '1.1.1.1' => ['country' => 'Australia', 'country_code' => 'AU', 'region' => 'New South Wales', 'city' => 'Sydney', 'latitude' => -33.8688, 'longitude' => 151.2093, 'connection' => ['isp' => 'Example Cloud', 'org' => 'Example Cloud Org']],
    ];
    if (!isset($geoByIp[$m[1]])) {
        echo json_encode(['success' => false, 'message' => 'Reserved range']);
        exit;
    }
    echo json_encode(['success' => true] + $geoByIp[$m[1]]);
    exit;
}
if ($path === '/openverse') {
    // Mock device image search: one unrelated photo and one exact model match.
    header('Content-Type: application/json');
    echo json_encode([
        'results' => [
            ['title' => 'Generic office photo', 'url' => 'https://images.example.com/office.jpg', 'width' => 800, 'height' => 600],
            [
                'title' => 'Dell PowerEdge R650 front view',
                'url' => 'https://images.example.com/dell-poweredge-r650.jpg',
                'foreign_landing_url' => 'https://commons.example.com/wiki/Dell_PowerEdge_R650',
                'creator' => 'Test User',
                'license' => 'cc-by-sa',
                'license_version' => '4.0',
                'width' => 640,
                'height' => 480,
            ],
        ],
    ]);
    exit;
}
if ($path === '/commons') {
    header('Content-Type: application/json');
    echo json_encode(['query' => ['pages' => []]]);
    exit;
}
http_response_code(404);
header('Content-Type: application/json');
echo '{"error":"mock route not found"}';
