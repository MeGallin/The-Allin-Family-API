<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/fuel-snapshot.php';
require dirname(__DIR__) . '/src/fuel-finder-import.php';

$checks = 0;
$directory = str_replace('\\', '/', sys_get_temp_dir()) . '/allin-fuel-import-' . bin2hex(random_bytes(12));
mkdir($directory, 0700);
$files = [];
$now = 1797249600.0;
$check = static function (bool $value, string $message) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$station = static fn(string $id): array => [
    'node_id' => $id, 'trading_name' => 'Synthetic ' . $id,
    'location' => ['postcode' => 'SW1A 1AA', 'latitude' => 51.5, 'longitude' => -0.1],
    'temporary_closure' => false, 'permanent_closure' => false
];
$price = static fn(string $grade, float $value, string $at = '2026-12-14T10:00:00Z'): array => [
    'fuel_type' => $grade, 'price' => $value, 'price_change_effective_timestamp' => $at
];
$configuration = static function () use ($directory, &$files): array {
    $path = $directory . '/snapshot-' . count($files) . '.json';
    $files[] = $path;
    return ['FUEL_FINDER_SNAPSHOT_FILE' => $path,
        'FUEL_FINDER_CLIENT_ID' => 'synthetic-id', 'FUEL_FINDER_CLIENT_SECRET' => 'synthetic-secret'];
};
$pages = static fn(): array => [
    'oauth/generate_access_token' => ['data' => ['access_token' => 'synthetic-token']],
    'pfs?batch-number=1' => [$station('a')],
    'pfs?batch-number=2' => null,
    'pfs/fuel-prices?batch-number=1' => [['node_id' => 'a', 'fuel_prices' => [$price('E10', 145.9)]]],
    'pfs/fuel-prices?batch-number=2' => null
];
$run = static function (array $configuration, array $pages, float &$instant, array &$calls) use ($check): array {
    $transport = static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutMs
    ) use (
        $pages,
        &$calls,
        $check
): array {
        $prefix = 'https://www.fuel-finder.service.gov.uk/api/v1/';
        $check(str_starts_with($url, $prefix), 'Only the fixed government endpoint is requested.');
        $check($timeoutMs > 0 && $timeoutMs <= 15000, 'Each request is time bounded.');
        $path = substr($url, strlen($prefix));
        $calls[] = $path;
        $check(array_key_exists($path, $pages), 'No unexpected pagination or request.');
        if ($method === 'POST') {
            $check(json_decode((string)$body, true) === [
                'client_id' => 'synthetic-id', 'client_secret' => 'synthetic-secret'
            ], 'Token request has only synthetic server credentials.');
        } else {
            $check(
                in_array('Authorization: Bearer synthetic-token', $headers, true),
                'Feed uses bearer authentication.'
            );
        }
        $value = $pages[$path];
        if (is_array($value) && isset($value['testRaw'])) {
            return ['status' => $value['testStatus'] ?? 200, 'body' => $value['testRaw']];
        }
        return ['status' => $value === null ? 404 : 200,
            'body' => $value === null ? '' : json_encode($value, JSON_THROW_ON_ERROR)];
    };
    return fuelFinderRefresh($configuration, $transport, static function () use (&$instant): float {
        return $instant;
    });
};

try {
    // National pages must complete independently of their short sizes and return order.
    $config = $configuration();
    $input = $pages();
    $closed = $station('closed');
    $closed['temporary_closure'] = true;
    $bad = $station('bad');
    $bad['location']['latitude'] = '51.5';
    $input['pfs?batch-number=1'] = [$station('a'), $closed, $bad];
    $input['pfs?batch-number=2'] = [$station('d')];
    $input['pfs?batch-number=3'] = null;
    $input['pfs/fuel-prices?batch-number=1'] = [
        ['node_id' => 'd', 'fuel_prices' => [$price('E10', 151.0)]],
        ['node_id' => 'a', 'fuel_prices' => [$price('E10', 160.0), $price('B7_STANDARD', 155.0)]],
        ['node_id' => 'closed', 'fuel_prices' => [$price('E10', 100.0)]],
        ['node_id' => 'missing', 'fuel_prices' => [$price('E10', 50.0)]],
        ['fuel_prices' => [$price('E10', 50.0)]]
    ];
    $input['pfs/fuel-prices?batch-number=2'] = [
        ['node_id' => 'a', 'fuel_prices' => [
            $price('E10', 149.0, '2026-12-14T11:00:00.123456Z'),
            $price('E10', 150.0, '2026-12-14T12:00:00.123456+01:00'),
            $price('E10', 148.0, '2026-12-14T11:00:00.123457Z'),
            $price('E5', 55.0), $price('E10', 49.9), $price('E10', 501.0),
            $price('E10', 51.0, '2026-12-15T00:00:00Z'),
            $price('E10', 51.0, '2026-02-31T00:00:00Z')
        ]]
    ];
    $input['pfs/fuel-prices?batch-number=3'] = null;
    $calls = [];
    $result = $run($config, $input, $now, $calls);
    $check($result['state'] === 'ready' && $result['stationCount'] === 2, 'Only valid open joined stations publish.');
    $snapshot = fuelSnapshotRead($config, (int)$now);
    $check(array_column($snapshot['stations'], 'id') === ['a', 'd'], 'Join uses station IDs across shuffled batches.');
    $check($snapshot['stations'][0]['prices']['E10'] === [
        'pencePerLitre' => 148, 'effectiveAt' => '2026-12-14T11:00:00.123457Z'
    ], 'Repeated rows merge; newest fraction wins and equal instants retain first price.');
    $check(count($snapshot['stations'][0]['prices']) === 2, 'Only regular petrol and standard diesel remain.');
    $check(count($calls) === 7, 'Both short feeds continue until their own terminal 404.');
    $raw = file_get_contents($config['FUEL_FINDER_SNAPSHOT_FILE']);
    $check(
        !str_contains($raw, 'synthetic-token') && !str_contains($raw, 'synthetic-secret'),
        'Snapshot contains no authentication data.'
    );
    $calls = [];
    $check(
        $run($config, [], $now, $calls)['state'] === 'fresh' && $calls === [],
        'Fresh disk snapshot prevents provider calls.'
    );
    $now += 900;
    $calls = [];
    $check($run($config, $pages(), $now, $calls)['state'] === 'ready', 'Exactly 15 minutes triggers refresh.');

    // Every invalid/incomplete import preserves the previous complete bytes and backs off.
    $cases = [];
    $value = $pages();
    $value['oauth/generate_access_token'] = ['data' => ['access_token' => "bad\ntoken"]];
    $cases['header-unsafe token'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = null;
    $cases['initial 404'] = $value;
    $value = $pages();
    $value['pfs?batch-number=2'] = [];
    $cases['empty later page'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = ['a' => $station('a')];
    $cases['object page'] = $value;
    $value = $pages();
    $value['pfs?batch-number=2'] = [$station('a')];
    $cases['duplicate ID across pages'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = [['trading_name' => 'No ID']];
    $cases['missing forecourt ID'] = $value;
    $value = $pages();
    $value['pfs/fuel-prices?batch-number=1'] = [['fuel_prices' => []]];
    $cases['wholly unusable prices page'] = $value;
    $value = $pages();
    $value['pfs/fuel-prices?batch-number=1'] = [['node_id' => 'a', 'fuel_prices' => [$price('E5', 100.0)]]];
    $cases['no supported joined prices'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = ['testRaw' => 'upstream-private-body', 'testStatus' => 401];
    $cases['provider failure'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = ['testRaw' => str_repeat('x', 4000001)];
    $cases['response body limit'] = $value;
    $value = $pages();
    $value['pfs?batch-number=1'] = ['testRaw' => '{'];
    $cases['malformed JSON'] = $value;
    $value = $pages();
    $value['pfs/fuel-prices?batch-number=1'] = [
        'testRaw' => '[{"node_id":"a","fuel_prices":{"wrong":{"fuel_type":"E10","price":145.9,'
            . '"price_change_effective_timestamp":"2026-12-14T10:00:00Z"}}}]'
    ];
    $cases['object instead of nested fuel array'] = $value;
    $value = $pages();
    for ($batch = 1; $batch <= 40; $batch++) {
        $value['pfs?batch-number=' . $batch] = [$station('batch-' . $batch)];
    }
    $cases['pagination limit without terminator'] = $value;
    foreach ($cases as $label => $input) {
        $config = $configuration();
        $old = $snapshot;
        $old['checkedAt'] = gmdate('Y-m-d\TH:i:s.000\Z', (int)$now - 900);
        fuelImportWrite($config['FUEL_FINDER_SNAPSHOT_FILE'], $old, 8000000);
        $before = file_get_contents($config['FUEL_FINDER_SNAPSHOT_FILE']);
        $calls = [];
        $check($run($config, $input, $now, $calls)['state'] === 'failed', $label . ' rejects complete import.');
        $check(
            file_get_contents($config['FUEL_FINDER_SNAPSHOT_FILE']) === $before,
            $label . ' preserves old snapshot.'
        );
        $calls = [];
        $now += 59;
        $check(
            $run($config, [], $now, $calls)['state'] === 'backoff' && !$calls,
            'Failure backoff survives new invocation.'
        );
        $now += 1;
        $calls = [];
        $check($run($config, $pages(), $now, $calls)['state'] === 'ready', 'Exactly 60 seconds permits recovery.');
        $check(!glob($config['FUEL_FINDER_SNAPSHOT_FILE'] . '.*.tmp'), 'No task temporary snapshot remains.');
    }

    $config = $configuration();
    $lock = fopen($config['FUEL_FINDER_SNAPSHOT_FILE'] . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $calls = [];
        $check(
            $run($config, [], $now, $calls)['state'] === 'busy' && !$calls,
            'Second writer cannot start authentication.'
        );
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    $calls = [];
    $check($run($config, $pages(), $now, $calls)['state'] === 'ready', 'Lock is released for following writer.');

    $config = $configuration();
    $deadlineCalls = 0;
    $transport = static function () use (&$now, &$deadlineCalls): array {
        $deadlineCalls++;
        $now += 300;
        return ['status' => 200, 'body' => '{"data":{"access_token":"synthetic-token"}}'];
    };
    $clock = static function () use (&$now): float {
        return $now;
    };
    $check(
        fuelFinderRefresh($config, $transport, $clock)['state'] === 'failed' && $deadlineCalls === 1,
        'Delayed token response crossing whole-import deadline prevents any feed request.'
    );
    $check(!is_file($config['FUEL_FINDER_SNAPSHOT_FILE']), 'Deadline cannot publish a partial snapshot.');

    $config = $configuration();
    $before = '{"complete":"existing"}';
    file_put_contents($config['FUEL_FINDER_SNAPSHOT_FILE'], $before);
    foreach ([2, 8000000] as $limit) {
        $failed = false;
        try {
            fuelImportWrite($config['FUEL_FINDER_SNAPSHOT_FILE'], ['body' => str_repeat('x', $limit + 1)], $limit);
        } catch (RuntimeException $error) {
            $failed = true;
        }
        $check(
            $failed && file_get_contents($config['FUEL_FINDER_SNAPSHOT_FILE']) === $before,
            'Oversized publication leaves old bytes intact.'
        );
        $check(!glob($config['FUEL_FINDER_SNAPSHOT_FILE'] . '.*.tmp'), 'Oversize rejection leaves no temporary file.');
    }

    $config = $configuration();
    $config['FUEL_FINDER_CLIENT_SECRET'] = ' ';
    $calls = [];
    $check(
        $run($config, [], $now, $calls)['state'] === 'not_configured' && !$calls,
        'Missing credentials cannot begin or create a snapshot.'
    );

    $file = $directory . '/synthetic.env';
    file_put_contents($file, "FUEL_FINDER_CLIENT_ID=\"synthetic id\"\n"
        . "FUEL_FINDER_CLIENT_SECRET=\" ;#=quoted secret \"\n");
    // No process environment credentials are read in this check: inspect the same INI grammar used by the CLI.
    $parsed = parse_ini_file($file, false, INI_SCANNER_RAW);
    $check(
        $parsed['FUEL_FINDER_CLIENT_ID'] === 'synthetic id'
            && trim($parsed['FUEL_FINDER_CLIENT_SECRET']) === ';#=quoted secret',
        'Quoted private dotenv values preserve punctuation and trim outer whitespace.'
    );

    echo json_encode(['passed' => $checks, 'providerCalls' => 0], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    foreach ($files as $path) {
        foreach ([$path, $path . '.lock', $path . '.status.json'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
    if (is_file($directory . '/synthetic.env')) {
        unlink($directory . '/synthetic.env');
    }
    rmdir($directory);
}
