<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/fuel-snapshot.php';
require dirname(__DIR__) . '/src/fuel-prices.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$fails = static function (callable $action, string $code) use ($check): void {
    try {
        $action();
    } catch (HttpError $error) {
        $check($error->errorCode === $code, 'Unexpected controlled error code.');
        return;
    }
    throw new RuntimeException('Expected a controlled error.');
};
$directory = sys_get_temp_dir() . '/allin-fuel-unit-' . bin2hex(random_bytes(12));
mkdir($directory, 0700);
$config = ['FUEL_FINDER_SNAPSHOT_FILE' => $directory . '/snapshot.json'];
$now = 1797250000.0;
$iso = static fn(float $instant): string => gmdate('Y-m-d\TH:i:s.000\Z', (int) $instant);
$base = [
    'schema' => 1, 'checkedAt' => $iso($now),
    'stations' => [[
        'id' => 'near', 'name' => 'Synthetic Near', 'postcode' => 'SW1A 1AA', 'latitude' => 0.01, 'longitude' => 0,
        'prices' => [
            'E10' => ['pencePerLitre' => 145.9, 'effectiveAt' => $iso($now - 60)],
            'B7_STANDARD' => ['pencePerLitre' => 150.1, 'effectiveAt' => $iso($now - 60)],
        ],
    ]],
];
$save = static function (array $snapshot) use ($config): void {
    file_put_contents($config['FUEL_FINDER_SNAPSHOT_FILE'], json_encode($snapshot, JSON_THROW_ON_ERROR));
};
$geocoder = static function (string $postcode) use ($check): array {
    $check($postcode === 'SW1A1AA', 'Postcode must be normalized before the single lookup.');
    return ['latitude' => 0, 'longitude' => 0];
};
$clock = static fn(): float => $now;
try {
    $resolved = fuelPostcodeResult([
        'status' => 200, 'result' => ['postcode' => 'SW1A 1AA', 'latitude' => 51.5, 'longitude' => -0.1],
    ], 'SW1A1AA');
    $check($resolved['latitude'] === 51.5, 'Geocoder accepts matching canonical postcode identity.');
    foreach (
        [['status' => 200, 'result' => ['postcode' => 'GU1 1AA', 'latitude' => 51.5, 'longitude' => -0.1]],
        ['status' => 404, 'result' => null], ['status' => 200, 'result' => ['postcode' => 'SW1A1AA']]] as $badResult
    ) {
        try {
            fuelPostcodeResult($badResult, 'SW1A1AA');
            throw new RuntimeException('Malformed/mismatching geocoder result must reject.');
        } catch (UnexpectedValueException $error) {
            $check(true, 'Malformed/mismatching geocoder result rejected.');
        }
    }
    $input = ['postcode' => ' sw1a 1aa '];
    $save($base);
    $fresh = fuelPricesSearch($config, $input, $geocoder, $clock);
    $check($fresh['checkedAt'] === $base['checkedAt'] && !$fresh['stale'], 'Fresh snapshot metadata.');
    $check($fresh['data'][0]['pencePerLitre'] === 145.9, 'Pence per litre retained.');
    $check($fresh['data'][0]['effectiveAt'] !== $fresh['checkedAt'], 'Price and snapshot times stay distinct.');
    $check(
        array_keys($fresh) === ['checkedAt', 'stale', 'data'],
        'Public response excludes coordinates/search/credentials.'
    );
    $diesel = fuelPricesSearch($config, $input + ['fuel' => 'B7_STANDARD'], $geocoder, $clock);
    $check($diesel['data'][0]['pencePerLitre'] === 150.1, 'Diesel grade is independent.');

    $many = $base;
    $many['stations'] = [];
    for ($index = 0; $index < 12; $index++) {
        $station = $base['stations'][0];
        $station['id'] = (string) $index;
        $station['latitude'] = 0.01 + $index * 0.001;
        $station['prices']['E10']['pencePerLitre'] = 160 - $index;
        $many['stations'][] = $station;
    }
    $save($many);
    $ranked = fuelPricesSearch($config, $input, $geocoder, $clock)['data'];
    $check(count($ranked) === 10 && $ranked[0]['id'] === '11', 'Cheapest first and at most ten.');
    $quickscan = fuelPricesSearch($config, $input + ['radiusMiles' => 3], $geocoder, $clock)['data'];
    $check(array_column($quickscan, 'id') === array_map('strval', range(0, 11)), 'All matches nearest first.');
    $check($quickscan[0]['distanceMiles'] === 0.6909, 'Radius results retain four decimal places of precision.');
    $check(
        $quickscan[0]['prices'] === $many['stations'][0]['prices'],
        'Radius results include both available grades with their original price times.'
    );
    $check(
        array_keys($ranked[0]) === ['id', 'name', 'postcode', 'distanceMiles', 'pencePerLitre', 'effectiveAt'] &&
        $ranked[0]['distanceMiles'] === 1.5,
        'Legacy result still has the same fields and one-decimal distance.'
    );
    $tie = $base;
    $tie['stations'][] = array_replace($base['stations'][0], ['id' => 'farther', 'latitude' => 0.03]);
    $save($tie);
    $check(
        fuelPricesSearch($config, $input, $geocoder, $clock)['data'][0]['id'] === 'near',
        'Equal price nearest first.'
    );
    $outside = $base;
    $outside['stations'][0]['latitude'] = 0.16; // About eleven straight-line miles from latitude zero.
    $save($outside);
    $check(fuelPricesSearch($config, $input, $geocoder, $clock)['data'] === [], 'Outside ten miles is excluded.');

    $boundaries = $base;
    $boundaries['stations'] = [];
    $positions = [
        ['near-z', 0.0144730], ['near-a', 0.0144730], ['outside-one', 0.0144734],
        ['inside-three', 0.04], ['inside-five', 0.07], ['inside-ten', 0.14], ['inside-twenty', 0.28],
        ['outside-twenty', 0.29],
    ];
    foreach ($positions as [$id, $latitude]) {
        $station = array_replace($base['stations'][0], ['id' => $id, 'latitude' => $latitude]);
        unset($station['prices']['B7_STANDARD']);
        $boundaries['stations'][] = $station;
    }
    $dieselOnly = array_replace($base['stations'][0], ['id' => 'diesel-only', 'latitude' => 0]);
    unset($dieselOnly['prices']['E10']);
    $boundaries['stations'][] = $dieselOnly;
    $save($boundaries);
    $expected = ['near-a', 'near-z', 'outside-one', 'inside-three', 'inside-five', 'inside-ten', 'inside-twenty'];
    foreach ([1 => 2, 3 => 4, 5 => 5, 10 => 6, 20 => 7] as $radius => $count) {
        $results = fuelPricesSearch($config, $input + ['radiusMiles' => $radius], $geocoder, $clock)['data'];
        $check(array_column($results, 'id') === array_slice($expected, 0, $count), 'Correct matches for each radius.');
        $check(array_keys($results[0]['prices']) === ['E10'], 'Missing grades are omitted.');
    }
    $check(
        $results[1]['distanceMiles'] === 1.0 && $results[2]['distanceMiles'] === 1.0,
        'The cutoff uses full precision before rounding. Equal raw distances sort by stable ID.'
    );
    $results = fuelPricesSearch(
        $config,
        $input + ['fuel' => 'B7_STANDARD', 'radiusMiles' => 20],
        $geocoder,
        $clock
    )['data'];
    $check(
        array_column($results, 'id') === ['diesel-only'] && $results[0]['prices'] === $dieselOnly['prices'] &&
        $results[0]['pencePerLitre'] === 150.1 && $results[0]['effectiveAt'] === $iso($now - 60),
        'Diesel membership and existing row fields match the selected grade.'
    );
    $empty = $base;
    unset($empty['stations'][0]['prices']['E10']);
    $save($empty);
    $check(
        fuelPricesSearch($config, $input, $geocoder, $clock)['data'] === [],
        'No selected grade is a successful empty search.'
    );

    foreach ([899 => false, 900 => true, 3599 => true] as $age => $stale) {
        $aged = $base;
        $aged['checkedAt'] = $iso($now - $age);
        $save($aged);
        $check(fuelPricesSearch($config, $input, $geocoder, $clock)['stale'] === $stale, 'Exact freshness boundary.');
    }
    $town = ['id' => 1, 'label' => 'Synthetic town', 'latitude' => 0, 'longitude' => 0, 'timeZone' => 'Europe/London'];
    $townRequest = fuelSearchInput(['useWeatherTown' => true, 'fuel' => 'both', 'radiusMiles' => 1]);
    $townResult = fuelPricesForTown($config, $townRequest, $town, $clock);
    $check($townResult['stale'], 'Weather town shares snapshot stale handling.');
    $check(
        $townResult['lowest'] === ['E10' => 145.9, 'B7_STANDARD' => 150.1],
        'Weather town reads the same usable price snapshot for both grades.'
    );
    $check(
        $townResult['town'] === ['id' => 1, 'label' => 'Synthetic town'],
        'Weather town projection omits coordinates and zone.'
    );
    $fails(static fn() => fuelPricesForTown($config, $townRequest, null, $clock), 'fuel_town_unset');
    $invalidTown = array_replace($town, ['latitude' => 'wrong']);
    $fails(static fn() => fuelPricesForTown($config, $townRequest, $invalidTown, $clock), 'fuel_unavailable');
    $aged['checkedAt'] = $iso($now - 3600);
    $save($aged);
    $fails(static fn() => fuelPricesForTown($config, $townRequest, $town, $clock), 'fuel_unavailable');
    $neverLookup = static function (): array {
        throw new RuntimeException('No geocoder on unusable snapshot.');
    };
    $fails(static fn() => fuelPricesSearch($config, $input, $neverLookup, $clock), 'fuel_unavailable');
    $save($base);
    $instant = $now + 3599;
    $advance = static function () use (&$instant): array {
        $instant += 1;
        return ['latitude' => 0, 'longitude' => 0];
    };
    $movingClock = static function () use (&$instant): float {
        return $instant;
    };
    $fails(static fn() => fuelPricesSearch($config, $input, $advance, $movingClock), 'fuel_unavailable');

    $fails(static fn() => fuelPricesSearch([], $input, $neverLookup, $clock), 'fuel_not_configured');
    foreach ([null, '5', 5.0, 2, 21, true, []] as $radius) {
        $fails(
            static fn() => fuelPricesSearch([], $input + ['radiusMiles' => $radius], $neverLookup, $clock),
            'validation_error'
        );
    }
    foreach (
        [['postcode' => 'https://bad.invalid'], ['postcode' => 'SW1A1AA', 'fuel' => 'E5'],
        ['postcode' => 'SW1A1AA', 'url' => 'https://bad.invalid'], ['postcode' => ['SW1A1AA']]] as $bad
    ) {
        $fails(static fn() => fuelPricesSearch($config, $bad, $neverLookup, $clock), 'validation_error');
    }
    $save($base);
    $fails(static fn() => fuelPricesSearch($config, $input, static function (): array {
        throw new HttpError(404, 'Unknown postcode.', 'postcode_not_found');
    }, $clock), 'postcode_not_found');
    $fails(
        static fn() => fuelPricesSearch($config, $input, static fn(): array => ['latitude' => 'bad'], $clock),
        'fuel_unavailable'
    );

    foreach (['future', 'corrupt', 'price', 'duplicate', 'secret'] as $case) {
        $broken = $base;
        if ($case === 'future') {
            $broken['checkedAt'] = $iso($now + 1);
        }
        if ($case === 'price') {
            $broken['stations'][0]['prices']['E10']['pencePerLitre'] = 501;
        }
        if ($case === 'duplicate') {
            $broken['stations'][] = $broken['stations'][0];
        }
        if ($case === 'secret') {
            $broken['token'] = 'synthetic-never-published';
        }
        $save($broken);
        if ($case === 'corrupt') {
            file_put_contents($config['FUEL_FINDER_SNAPSHOT_FILE'], '{');
        }
        $fails(static fn() => fuelPricesSearch($config, $input, $neverLookup, $clock), 'fuel_unavailable');
    }
    unlink($config['FUEL_FINDER_SNAPSHOT_FILE']);
    $status = ['schema' => 1, 'state' => 'refreshing', 'updatedAt' => $iso($now)];
    file_put_contents($config['FUEL_FINDER_SNAPSHOT_FILE'] . '.status.json', json_encode($status));
    $fails(static fn() => fuelPricesSearch($config, $input, $neverLookup, $clock), 'fuel_warming_up');
    $status['updatedAt'] = $iso($now - 300);
    file_put_contents($config['FUEL_FINDER_SNAPSHOT_FILE'] . '.status.json', json_encode($status));
    $fails(static fn() => fuelPricesSearch($config, $input, $neverLookup, $clock), 'fuel_unavailable');
    echo "Fuel search synthetic checks: $checks passed; no provider/network/database calls.\n";
} finally {
    foreach ([$config['FUEL_FINDER_SNAPSHOT_FILE'], $config['FUEL_FINDER_SNAPSHOT_FILE'] . '.status.json'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($directory);
}
