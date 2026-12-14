<?php

declare(strict_types=1);

/** Private storage only; searches never create directories or invoke the importer. */
function fuelSnapshotPath(array $config, bool $createDirectory = false): string
{
    $path = trim($config['FUEL_FINDER_SNAPSHOT_FILE'] ?? '');
    $path = str_replace('\\', '/', $path);
    if (
        $path === '' || str_contains($path, "\0") || str_contains($path, '://') ||
        !preg_match('~^(?:[A-Za-z]:/|/)~', $path) || str_starts_with($path, '//')
    ) {
        throw new HttpError(503, 'Fuel prices are not configured.', 'fuel_not_configured');
    }
    $directory = dirname($path);
    $cursor = $directory;
    while (!is_dir($cursor)) {
        if (is_link($cursor) || dirname($cursor) === $cursor) {
            throw new HttpError(503, 'Fuel storage is unavailable.', 'fuel_not_configured');
        }
        $cursor = dirname($cursor);
    }
    $check = $cursor;
    while (dirname($check) !== $check) {
        if (is_link($check)) {
            throw new HttpError(503, 'Fuel storage is unavailable.', 'fuel_not_configured');
        }
        $check = dirname($check);
    }
    // Keep snapshots out of web roots, even if a host's dotfile policy changes.
    $canonical = str_replace('\\', '/', (string) realpath($cursor));
    $candidate = strtolower($canonical . substr($directory, strlen($cursor)) . '/');
    $apiRoot = strtolower(str_replace('\\', '/', (string) realpath(dirname(__DIR__))) . '/');
    if (
        str_starts_with($candidate, $apiRoot) ||
        preg_match('~/(?:htdocs|public_html|wwwroot)(?:/|$)~i', $candidate)
    ) {
        throw new HttpError(503, 'Fuel storage must be private.', 'fuel_not_configured');
    }
    if (!is_dir($directory)) {
        if (!$createDirectory || !mkdir($directory, 0700, true)) {
            throw new HttpError(503, 'Fuel storage is unavailable.', 'fuel_not_configured');
        }
    }
    if (is_link($path) || !is_dir($directory)) {
        throw new HttpError(503, 'Fuel storage is unavailable.', 'fuel_not_configured');
    }
    return str_replace('\\', '/', (string) realpath($directory)) . '/' . basename($path);
}

function fuelSnapshotInstant(mixed $value): float
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3,6}Z$/D', $value)) {
        throw new UnexpectedValueException('Invalid fuel timestamp.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
        throw new UnexpectedValueException('Invalid fuel timestamp.');
    }
    return (float) $date->format('U.u');
}

function fuelSnapshotNumber(mixed $value, float $minimum, float $maximum): bool
{
    return (is_int($value) || is_float($value)) && is_finite((float) $value) &&
        $value >= $minimum && $value <= $maximum;
}

/** Validate the entire versioned snapshot before any result is served or published. */
function fuelSnapshotValidate(array $snapshot, float $now): array
{
    if (
        ($snapshot['schema'] ?? null) !== 1 || array_diff(array_keys($snapshot), ['schema', 'checkedAt', 'stations']) ||
        !is_array($snapshot['stations'] ?? null) ||
        count($snapshot['stations']) < 1 || count($snapshot['stations']) > 20000 ||
        array_keys($snapshot['stations']) !== range(0, count($snapshot['stations']) - 1) ||
        fuelSnapshotInstant($snapshot['checkedAt'] ?? null) > $now
    ) {
        throw new UnexpectedValueException('Invalid fuel snapshot.');
    }
    $ids = [];
    foreach ($snapshot['stations'] as $station) {
        if (!is_array($station)) {
            throw new UnexpectedValueException('Invalid fuel station.');
        }
        foreach (['id' => 200, 'name' => 200, 'postcode' => 12] as $field => $maximum) {
            $text = $station[$field] ?? null;
            if (
                !is_string($text) || trim($text) === '' || strlen($text) > $maximum ||
                preg_match('//u', $text) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $text)
            ) {
                throw new UnexpectedValueException('Invalid fuel station text.');
            }
        }
        if (
            isset($ids[$station['id']]) ||
            array_diff(array_keys($station), ['id', 'name', 'postcode', 'latitude', 'longitude', 'prices']) ||
            !fuelSnapshotNumber($station['latitude'] ?? null, -90, 90) ||
            !fuelSnapshotNumber($station['longitude'] ?? null, -180, 180) ||
            !is_array($station['prices'] ?? null) || count($station['prices']) < 1 ||
            array_diff(array_keys($station['prices']), ['E10', 'B7_STANDARD'])
        ) {
            throw new UnexpectedValueException('Invalid fuel station fields.');
        }
        $ids[$station['id']] = true;
        foreach ($station['prices'] as $price) {
            if (
                !is_array($price) || array_diff(array_keys($price), ['pencePerLitre', 'effectiveAt']) ||
                !fuelSnapshotNumber($price['pencePerLitre'] ?? null, 50, 500) ||
                fuelSnapshotInstant($price['effectiveAt'] ?? null) > $now
            ) {
                throw new UnexpectedValueException('Invalid fuel price.');
            }
        }
    }
    return $snapshot;
}

function fuelSnapshotRead(array $config, float $now): ?array
{
    $path = fuelSnapshotPath($config);
    if (!is_file($path)) {
        return null;
    }
    $stream = @fopen($path, 'rb');
    if (!$stream) {
        return null;
    }
    try {
        $raw = stream_get_contents($stream, 8000001);
        if ($raw === false || strlen($raw) > 8000000) {
            return null;
        }
        $snapshot = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        return is_array($snapshot) ? fuelSnapshotValidate($snapshot, $now) : null;
    } catch (JsonException | UnexpectedValueException $error) {
        return null;
    } finally {
        fclose($stream);
    }
}
