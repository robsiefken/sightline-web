<?php
// Direct checks for the traceroute reached check and ipwho.is geolocation parsing.
// Called by tests/smoke.php; functions come from web/bootstrap.php (includes web/tools.php).

declare(strict_types=1);

function smoke_test_traceroute_checks(string $mockUrl): void
{
    global $root;
    require_once $root . '/web/bootstrap.php';
    $hops = parse_traceroute_output("traceroute to cnn.com (151.101.1.67), 15 hops max\n 1  192.168.1.1  1.2 ms\n 2  *\n 3  151.101.1.67  12.4 ms\n");
    check('traceroute parser reads hops and keeps timeout hops empty', count($hops) === 3 && $hops[1]['host'] === null && ($hops[2]['timesMs'][0] ?? 0) === 12.4, json_encode($hops));
    check('traceroute reached check matches the target resolved IP', traceroute_reached($hops, 'cnn.com', ['151.101.1.67']) === true);
    check('traceroute reached check matches an IP host directly', traceroute_reached($hops, '151.101.1.67', []) === true);
    check('traceroute reached check fails when the last hop times out', traceroute_reached(parse_traceroute_output(" 1  192.168.1.1  1.2 ms\n 2  *\n"), 'cnn.com', ['151.101.1.67']) === false);
    check('traceroute reached check fails for a different last hop', traceroute_reached($hops, 'example.com', ['93.184.216.34']) === false);
    $geo = parse_geo_response([
        'success' => true, 'country' => 'United States', 'country_code' => 'US', 'region' => 'California', 'city' => 'Mountain View',
        'latitude' => 37.4, 'longitude' => -122.1, 'connection' => ['isp' => 'Example ISP', 'org' => 'Example Org'],
    ]);
    check('geolocation parser keeps map and provider fields', is_array($geo) && ($geo['latitude'] ?? 0) === 37.4 && ($geo['longitude'] ?? 0) === -122.1 && ($geo['city'] ?? '') === 'Mountain View' && ($geo['countryCode'] ?? '') === 'US' && ($geo['isp'] ?? '') === 'Example ISP' && ($geo['org'] ?? '') === 'Example Org', json_encode($geo));
    check('geolocation parser rejects failed and out-of-range replies', parse_geo_response(['success' => false]) === null && parse_geo_response(['success' => true, 'latitude' => 120, 'longitude' => 0]) === null && parse_geo_response('bad') === null);
    check('geolocation skips private and reserved IP addresses', can_lookup_ip_geo('192.168.1.1') === false && can_lookup_ip_geo('198.51.100.1') === false && can_lookup_ip_geo('8.8.8.8') === true);
    $previous = getenv('SIGHTLINE_IPWHO_BASE_URL');
    putenv('SIGHTLINE_IPWHO_BASE_URL=' . $mockUrl . '/ipwho');
    try {
        $located = add_hop_geolocation([
            ['hop' => 1, 'host' => '192.168.1.1', 'timesMs' => [1.0], 'geo' => null],
            ['hop' => 2, 'host' => '8.8.8.8', 'timesMs' => [9.5], 'geo' => null],
            ['hop' => 3, 'host' => '1.1.1.1', 'timesMs' => [20.0], 'geo' => null],
        ]);
    } finally {
        putenv($previous === false ? 'SIGHTLINE_IPWHO_BASE_URL' : 'SIGHTLINE_IPWHO_BASE_URL=' . $previous);
    }
    check('geolocation adds locations from the ipwho mock for public hops', ($located[0]['geo'] ?? null) === null && ($located[1]['geo']['city'] ?? '') === 'Mountain View' && ($located[1]['geo']['latitude'] ?? 0) === 37.4 && ($located[2]['geo']['city'] ?? '') === 'Sydney' && ($located[2]['geo']['latitude'] ?? 0) === -33.8688, json_encode($located));
}
