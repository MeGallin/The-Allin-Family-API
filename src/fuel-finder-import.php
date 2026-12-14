<?php

declare(strict_types=1);

/** Credentials are loaded only by the nominated CLI importer, never the web configuration. */
function fuelImportConfiguration(string $environmentFile): array
{
    $configuration = loadConfiguration($environmentFile);
    $private = is_file($environmentFile) ? @parse_ini_file($environmentFile, false, INI_SCANNER_RAW) : [];
    if ($private === false) {
        throw new RuntimeException('Fuel configuration unavailable.');
    }
    foreach (['FUEL_FINDER_CLIENT_ID', 'FUEL_FINDER_CLIENT_SECRET'] as $key) {
        $value = getenv($key);
        $configuration[$key] = trim($value === false ? (string)($private[$key] ?? '') : $value);
    }
    return $configuration;
}

/** Fixed-government transport: no redirects, bounded body/time and no response diagnostics. */
function fuelImportHttp(string $method, string $url, array $headers, ?string $body, int $timeoutMs): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Fuel transport unavailable.');
    }
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Fuel transport unavailable.');
    }
    $response = '';
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'AllinFamily/1.0 (Fuel Finder importer)',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > 4000000) {
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    try {
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Fuel transport unavailable.');
        }
        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $response];
    } finally {
        curl_close($curl);
    }
}

/** Injectable transport/clock keep unit checks entirely offline. */
function fuelImportRequest(
    callable $transport,
    callable $clock,
    float $deadline,
    string $path,
    ?array $credentials = null,
    ?string $token = null
): ?array {
    $remaining = $deadline - $clock();
    if ($remaining <= 0) {
        throw new RuntimeException('Fuel import deadline reached.');
    }
    $headers = ['Accept: application/json'];
    $body = null;
    if ($credentials !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($credentials, JSON_THROW_ON_ERROR);
    } else {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $response = $transport(
        $credentials === null ? 'GET' : 'POST',
        'https://www.fuel-finder.service.gov.uk/api/v1/' . $path,
        $headers,
        $body,
        max(1, (int)min(15000, floor($remaining * 1000)))
    );
    if ($clock() >= $deadline) {
        throw new RuntimeException('Fuel import deadline reached.');
    }
    if (!is_array($response) || !is_int($response['status'] ?? null) || !is_string($response['body'] ?? null)) {
        throw new RuntimeException('Invalid fuel response.');
    }
    if (strlen($response['body']) > 4000000) {
        throw new RuntimeException('Fuel response exceeds its limit.');
    }
    if ($credentials === null && $response['status'] === 404) {
        return null;
    }
    if ($response['status'] !== 200) {
        throw new RuntimeException('Fuel provider unavailable.');
    }
    $shape = json_decode($response['body'], false, 32, JSON_THROW_ON_ERROR);
    if (($credentials === null && !is_array($shape)) || ($credentials !== null && !is_object($shape))) {
        throw new RuntimeException('Invalid fuel response.');
    }
    $value = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($value)) {
        throw new RuntimeException('Invalid fuel response.');
    }
    if (str_starts_with($path, 'pfs/fuel-prices?')) {
        foreach ($shape as $index => $record) {
            if (is_object($record) && isset($record->fuel_prices) && !is_array($record->fuel_prices)) {
                $value[$index]['fuel_prices'] = null;
            }
        }
    }
    return $value;
}

/** A short page is not an end marker; only 404 after usable records ends a feed. */
function fuelImportFeed(
    string $path,
    string $token,
    callable $transport,
    callable $clock,
    float $deadline,
    callable $consume
): void {
    $total = 0;
    for ($batch = 1; $batch <= 40; $batch++) {
        $rows = fuelImportRequest($transport, $clock, $deadline, $path . '?batch-number=' . $batch, null, $token);
        if ($rows === null && $total > 0) {
            return;
        }
        if (!is_array($rows) || !$rows || array_keys($rows) !== range(0, count($rows) - 1) || count($rows) > 500) {
            throw new RuntimeException('Invalid fuel page.');
        }
        $usable = 0;
        foreach ($rows as $row) {
            if ($consume($row)) {
                $usable++;
            }
        }
        if ($usable === 0) {
            throw new RuntimeException('No usable fuel records.');
        }
        $total += $usable;
    }
    throw new RuntimeException('Fuel pagination limit reached.');
}

function fuelImportCoordinate(mixed $value, float $limit): bool
{
    return (is_int($value) || is_float($value)) && is_finite((float)$value) && abs($value) <= $limit;
}

/** Reject loose PHP date normalisation and retain subsecond precision when ranking prices. */
function fuelImportEffective(mixed $value, float $now): ?DateTimeImmutable
{
    if (
        !is_string($value) || !preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',
            $value
        )
    ) {
        return null;
    }
    try {
        $instant = new DateTimeImmutable($value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            ($errors && ($errors['warning_count'] || $errors['error_count']))
            || (float)$instant->format('U.u') > $now
        ) {
            return null;
        }
        return $instant->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable $error) {
        return null;
    }
}

function fuelImportCollect(array $credentials, callable $transport, callable $clock, float $deadline): array
{
    $response = fuelImportRequest($transport, $clock, $deadline, 'oauth/generate_access_token', $credentials);
    $token = $response['data']['access_token'] ?? null;
    if (!is_string($token) || $token === '' || strlen($token) > 4096 || preg_match('/\s/', $token)) {
        throw new RuntimeException('Invalid fuel authentication response.');
    }
    $seen = [];
    $stations = [];
    $consumeStation = static function (mixed $row) use (&$seen, &$stations): bool {
        $id = is_array($row) ? ($row['node_id'] ?? null) : null;
        if (!is_string($id) || trim($id) === '' || strlen($id) > 200 || isset($seen[$id])) {
            throw new RuntimeException('Missing or duplicate forecourt identifier.');
        }
        $seen[$id] = true;
        $location = $row['location'] ?? null;
        $name = is_string($row['trading_name'] ?? null) ? trim($row['trading_name']) : '';
        $postcode = is_array($location) && is_string($location['postcode'] ?? null) ? trim($location['postcode']) : '';
        if (
            !is_bool($row['temporary_closure'] ?? null) || !is_bool($row['permanent_closure'] ?? null)
            || $row['temporary_closure'] || $row['permanent_closure']
            || $name === '' || strlen($name) > 200 || $postcode === '' || strlen($postcode) > 12
            || preg_match('/[\x00-\x1f\x7f]/', $name . $postcode)
            || !is_array($location) || !fuelImportCoordinate($location['latitude'] ?? null, 90)
            || !fuelImportCoordinate($location['longitude'] ?? null, 180)
        ) {
            return true;
        }
        $stations[$id] = ['id' => $id, 'name' => $name, 'postcode' => $postcode,
            'latitude' => $location['latitude'], 'longitude' => $location['longitude'], 'prices' => []];
        return true;
    };
    fuelImportFeed('pfs', $token, $transport, $clock, $deadline, $consumeStation);
    fuelImportFeed(
        'pfs/fuel-prices',
        $token,
        $transport,
        $clock,
        $deadline,
        static function (mixed $row) use (&$stations, $clock): bool {
            $id = is_array($row) ? ($row['node_id'] ?? null) : null;
            if (!is_string($id) || trim($id) === '' || !is_array($row['fuel_prices'] ?? null)) {
                return false;
            }
            if (!isset($stations[$id])) {
                return true;
            }
            foreach ($row['fuel_prices'] as $entry) {
                if (!is_array($entry) || !in_array($entry['fuel_type'] ?? null, ['E10', 'B7_STANDARD'], true)) {
                    continue;
                }
                $price = $entry['price'] ?? null;
                $effective = fuelImportEffective($entry['price_change_effective_timestamp'] ?? null, $clock());
                if (!fuelImportCoordinate($price, 500) || $price < 50 || $effective === null) {
                    continue;
                }
                $grade = $entry['fuel_type'];
                $previous = $stations[$id]['prices'][$grade] ?? null;
                if ($previous !== null && new DateTimeImmutable($previous['effectiveAt']) >= $effective) {
                    continue;
                }
                $stations[$id]['prices'][$grade] = ['pencePerLitre' => $price,
                    'effectiveAt' => $effective->format('Y-m-d\TH:i:s.u\Z')];
            }
            return true;
        }
    );
    if ($clock() >= $deadline) {
        throw new RuntimeException('Fuel import deadline reached.');
    }
    $stations = array_values(array_filter($stations, static fn(array $station): bool => $station['prices'] !== []));
    $snapshot = ['schema' => 1, 'checkedAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int)$clock()), 'stations' => $stations];
    return fuelSnapshotValidate($snapshot, $clock());
}

/** Exclusive temporary file, flush and same-directory rename; never truncate the current snapshot. */
function fuelImportWrite(string $path, array $value, int $limit): void
{
    $body = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (strlen($body) > $limit || is_link($path)) {
        throw new RuntimeException('Fuel snapshot write refused.');
    }
    $temporary = $path . '.' . bin2hex(random_bytes(12)) . '.tmp';
    $stream = @fopen($temporary, 'xb');
    if (!$stream) {
        throw new RuntimeException('Fuel snapshot write unavailable.');
    }
    try {
        @chmod($temporary, 0600);
        try {
            $written = 0;
            while ($written < strlen($body)) {
                $count = fwrite($stream, substr($body, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Fuel snapshot write unavailable.');
                }
                $written += $count;
            }
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Fuel snapshot flush unavailable.');
            }
        } finally {
            fclose($stream);
        }
        if (!@rename($temporary, $path)) {
            throw new RuntimeException('Fuel snapshot replacement unavailable.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/** One nominated CLI writer; visitor routes never invoke this operation. */
function fuelFinderRefresh(array $configuration, ?callable $transport = null, ?callable $clock = null): array
{
    $clientId = trim($configuration['FUEL_FINDER_CLIENT_ID'] ?? '');
    $clientSecret = trim($configuration['FUEL_FINDER_CLIENT_SECRET'] ?? '');
    if ($clientId === '' || $clientSecret === '') {
        return ['state' => 'not_configured'];
    }
    $clock = $clock ?? static fn(): float => microtime(true);
    $transport = $transport ?? 'fuelImportHttp';
    $path = fuelSnapshotPath($configuration, true);
    if (is_link($path . '.lock') || is_link($path . '.status.json')) {
        throw new RuntimeException('Fuel storage refused.');
    }
    $lock = @fopen($path . '.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('Fuel storage unavailable.');
    }
    @chmod($path . '.lock', 0600);
    $owned = false;
    try {
        $owned = flock($lock, LOCK_EX | LOCK_NB);
        if (!$owned) {
            return ['state' => 'busy'];
        }
        $now = (int)$clock();
        $snapshot = fuelSnapshotRead($configuration, $clock());
        if ($snapshot !== null && $now - (new DateTimeImmutable($snapshot['checkedAt']))->getTimestamp() < 900) {
            return ['state' => 'fresh'];
        }
        $raw = @file_get_contents($path . '.status.json', false, null, 0, 4097);
        $status = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        $updated = is_array($status) ? fuelImportEffective($status['updatedAt'] ?? null, $now) : null;
        if (
            ($status['schema'] ?? null) === 1 && ($status['state'] ?? null) === 'failed'
            && $updated !== null && $now - $updated->getTimestamp() < 60
        ) {
            return ['state' => 'backoff'];
        }
        try {
            fuelImportWrite($path . '.status.json', [
                'schema' => 1, 'state' => 'refreshing', 'updatedAt' => gmdate('Y-m-d\TH:i:s.000\Z', $now)
            ], 4096);
            $snapshot = fuelImportCollect(
                ['client_id' => $clientId, 'client_secret' => $clientSecret],
                $transport,
                $clock,
                $clock() + 300
            );
            fuelImportWrite($path, $snapshot, 8000000);
        } catch (Throwable $error) {
            try {
                fuelImportWrite($path . '.status.json', [
                    'schema' => 1, 'state' => 'failed', 'updatedAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int)$clock())
                ], 4096);
            } catch (Throwable $statusError) {
                // Preserve the safe primary outcome; never expose transport errors or credentials.
            }
            return ['state' => 'failed'];
        }
        // Snapshot publication is authoritative even if optional status persistence fails.
        try {
            fuelImportWrite($path . '.status.json', [
                'schema' => 1, 'state' => 'ready', 'updatedAt' => $snapshot['checkedAt']
            ], 4096);
        } catch (Throwable $statusError) {
            // A reader with a complete snapshot does not depend on this marker.
        }
        return ['state' => 'ready', 'checkedAt' => $snapshot['checkedAt'],
            'stationCount' => count($snapshot['stations'])];
    } finally {
        if ($owned) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);
    }
}
