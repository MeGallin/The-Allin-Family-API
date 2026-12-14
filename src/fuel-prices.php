<?php

declare(strict_types=1);

function fuelSearchInput(array $body): array
{
    if (array_key_exists('useWeatherTown', $body)) {
        $fuel = $body['fuel'] ?? null;
        if (
            $body['useWeatherTown'] !== true ||
            array_diff(array_keys($body), ['useWeatherTown', 'fuel', 'radiusMiles']) ||
            !in_array($fuel, ['E10', 'B7_STANDARD', 'both'], true)
        ) {
            throw new HttpError(400, 'Choose a Weather town fuel search and fuel grade.', 'validation_error');
        }
        return [
            'useWeatherTown' => true,
            'fuel' => $fuel,
            'radiusMiles' => fuelSearchRadius($body['radiusMiles'] ?? null),
        ];
    }
    $postcode = $body['postcode'] ?? null;
    $fuel = array_key_exists('fuel', $body) ? $body['fuel'] : 'E10';
    if (
        array_diff(array_keys($body), ['postcode', 'fuel', 'radiusMiles']) || !is_string($postcode) ||
        strlen(trim($postcode)) > 12 || !in_array($fuel, ['E10', 'B7_STANDARD'], true)
    ) {
        throw new HttpError(400, 'Enter a UK postcode and choose petrol or diesel.', 'validation_error');
    }
    $postcode = strtoupper(preg_replace('/\s+/', '', trim($postcode)));
    if (!preg_match('/^(?:GIR0AA|[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2})$/D', $postcode)) {
        throw new HttpError(400, 'Enter a valid UK postcode.', 'validation_error');
    }
    $input = ['postcode' => $postcode, 'fuel' => $fuel];
    if (array_key_exists('radiusMiles', $body)) {
        $input['radiusMiles'] = fuelSearchRadius($body['radiusMiles']);
    }
    return $input;
}

function fuelSearchRadius(mixed $radius): int
{
    if (!in_array($radius, [1, 3, 5, 10, 20], true)) {
        throw new HttpError(400, 'Choose a radius of 1, 3, 5, 10 or 20 miles.', 'validation_error');
    }
    return $radius;
}

/** Fixed provider, TLS only, no redirects/retries, bounded body and total time. */
function fuelPostcodeCoordinates(string $postcode): array
{
    if (!function_exists('curl_init')) {
        throw new HttpError(503, 'Postcode lookup is temporarily unavailable.', 'fuel_unavailable');
    }
    $curl = curl_init('https://api.postcodes.io/postcodes/' . rawurlencode($postcode));
    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'AllinFamily/1.0 (Fuel Prices)',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 65536) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    try {
        if (curl_exec($curl) === false) {
            throw new HttpError(503, 'Postcode lookup is temporarily unavailable.', 'fuel_unavailable');
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status === 404) {
            throw new HttpError(404, 'That postcode was not found.', 'postcode_not_found');
        }
        if ($status !== 200) {
            throw new HttpError(503, 'Postcode lookup is temporarily unavailable.', 'fuel_unavailable');
        }
        $value = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
        return fuelPostcodeResult($value, $postcode);
    } catch (JsonException | UnexpectedValueException $error) {
        throw new HttpError(503, 'Postcode lookup is temporarily unavailable.', 'fuel_unavailable');
    } finally {
        curl_close($curl);
    }
}

function fuelPostcodeResult(mixed $value, string $postcode): array
{
    $point = is_array($value) ? ($value['result'] ?? null) : null;
    if (
        !is_array($point) || ($value['status'] ?? null) !== 200 ||
        !is_string($point['postcode'] ?? null) ||
        strtoupper(preg_replace('/\s+/', '', $point['postcode'])) !== $postcode
    ) {
        throw new UnexpectedValueException('Invalid postcode result identity.');
    }
    return fuelCoordinates($point);
}

function fuelCoordinates(array $point): array
{
    if (
        !fuelSnapshotNumber($point['latitude'] ?? null, -90, 90) ||
        !fuelSnapshotNumber($point['longitude'] ?? null, -180, 180)
    ) {
        throw new UnexpectedValueException('Invalid postcode coordinates.');
    }
    return ['latitude' => (float) $point['latitude'], 'longitude' => (float) $point['longitude']];
}

function fuelMissingSnapshot(array $config, float $now): void
{
    $path = fuelSnapshotPath($config) . '.status.json';
    if (is_file($path) && !is_link($path)) {
        try {
            $raw = file_get_contents($path, false, null, 0, 1025);
            if ($raw !== false && strlen($raw) <= 1024) {
                $status = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                $updated = fuelSnapshotInstant($status['updatedAt'] ?? null);
                if (
                    ($status['schema'] ?? null) === 1 && ($status['state'] ?? null) === 'refreshing' &&
                    $updated <= $now && $now - $updated < 300
                ) {
                    throw new HttpError(
                        503,
                        'Fuel prices are warming up. Please try again shortly.',
                        'fuel_warming_up'
                    );
                }
            }
        } catch (JsonException | UnexpectedValueException $error) {
            // Invalid status cannot make stale prices usable or disclose storage details.
        }
    }
    throw new HttpError(503, 'Fuel prices are temporarily unavailable. Please try again.', 'fuel_unavailable');
}

function fuelDistanceMiles(array $point, array $station): float
{
    $latitude = deg2rad($point['latitude']);
    $other = deg2rad($station['latitude']);
    $delta = deg2rad($station['longitude'] - $point['longitude']);
    $a = sin(($other - $latitude) / 2) ** 2 + cos($latitude) * cos($other) * sin($delta / 2) ** 2;
    return 3958.7613 * 2 * asin(sqrt(min(1.0, max(0.0, $a))));
}

/** Pure lookup dependencies are injectable by synthetic tests, never by HTTP input. */
function fuelPricesSearch(array $config, array $body, ?callable $geocoder = null, ?callable $clock = null): array
{
    $input = fuelSearchInput($body);
    if (!isset($input['postcode'])) {
        throw new LogicException('Postcode required for postcode lookup.');
    }
    $location = static function () use ($input, $geocoder): array {
        try {
            return fuelCoordinates(($geocoder ?? 'fuelPostcodeCoordinates')($input['postcode']));
        } catch (UnexpectedValueException $error) {
            throw new HttpError(503, 'Postcode lookup is temporarily unavailable.', 'fuel_unavailable');
        }
    };
    return fuelPricesFromLocation($config, $input, $location, $clock);
}

/** Town and its coordinates come from the authenticated actor's stored Weather preferences. */
function fuelPricesForTown(array $config, array $input, ?array $town, ?callable $clock = null): array
{
    if ($town === null) {
        throw new HttpError(422, 'Choose a Weather town in your profile.', 'fuel_town_unset');
    }
    $location = static function () use ($town): array {
        try {
            return fuelCoordinates($town);
        } catch (UnexpectedValueException $error) {
            throw new HttpError(503, 'Weather town location is temporarily unavailable.', 'fuel_unavailable');
        }
    };
    return ['town' => ['id' => $town['id'], 'label' => $town['label']]] +
        fuelPricesFromLocation($config, $input, $location, $clock);
}

function fuelPricesFromLocation(array $config, array $input, callable $location, ?callable $clock): array
{
    $clock = $clock ?? static fn(): float => microtime(true);
    $snapshot = fuelSnapshotRead($config, $clock());
    if ($snapshot === null || $clock() - fuelSnapshotInstant($snapshot['checkedAt']) >= 3600) {
        fuelMissingSnapshot($config, $clock());
    }
    $point = $location();
    // A slow geocoder must not make a snapshot aged one hour appear usable.
    $age = $clock() - fuelSnapshotInstant($snapshot['checkedAt']);
    if ($age >= 3600) {
        fuelMissingSnapshot($config, $clock());
    }
    $metadata = ['checkedAt' => $snapshot['checkedAt'], 'stale' => $age >= 900];
    $fuel = $input['fuel'];
    $radius = $input['radiusMiles'] ?? null;
    return $metadata + ($fuel === 'both'
        ? ['lowest' => fuelLowestPrices($snapshot['stations'], $point, $radius)]
        : ['data' => fuelPriceRows($snapshot['stations'], $point, $fuel, $radius)]);
}

function fuelLowestPrices(array $stations, array $point, int $radius): array
{
    $lowest = ['E10' => null, 'B7_STANDARD' => null];
    foreach ($stations as $station) {
        if (fuelDistanceMiles($point, $station) > $radius) {
            continue;
        }
        foreach ($station['prices'] as $grade => $price) {
            if ($lowest[$grade] === null || $price['pencePerLitre'] < $lowest[$grade]) {
                $lowest[$grade] = $price['pencePerLitre'];
            }
        }
    }
    return $lowest;
}

function fuelPriceRows(array $stations, array $point, string $fuel, ?int $radius): array
{
    $rows = [];
    foreach ($stations as $station) {
        if (!isset($station['prices'][$fuel])) {
            continue;
        }
        $distance = fuelDistanceMiles($point, $station);
        if ($distance > ($radius ?? 10)) {
            continue;
        }
        $price = $station['prices'][$fuel];
        $row = [
            'id' => $station['id'], 'name' => $station['name'], 'postcode' => $station['postcode'],
            'distanceMiles' => $distance,
            'pencePerLitre' => $price['pencePerLitre'],
            'effectiveAt' => $price['effectiveAt'],
        ];
        if ($radius !== null) {
            $row['prices'] = $station['prices'];
        }
        $rows[] = $row;
    }
    usort($rows, static function (array $left, array $right) use ($radius): int {
        $byPrice = $radius === null ? $left['pencePerLitre'] <=> $right['pencePerLitre'] : 0;
        return $byPrice ?: ($left['distanceMiles'] <=> $right['distanceMiles']) ?: strcmp($left['id'], $right['id']);
    });
    if ($radius === null) {
        $rows = array_slice($rows, 0, 10);
    }
    $precision = $radius === null ? 1 : 4;
    foreach ($rows as &$row) {
        $row['distanceMiles'] = round($row['distanceMiles'], $precision);
    }
    unset($row);
    return $rows;
}
