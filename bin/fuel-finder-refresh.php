<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/fuel-snapshot.php';
require dirname(__DIR__) . '/src/fuel-finder-import.php';

try {
    $configuration = fuelImportConfiguration(dirname(__DIR__) . '/.env');
    $result = fuelFinderRefresh($configuration);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(in_array($result['state'], ['failed', 'not_configured'], true) ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, "Fuel refresh unavailable; review the private configuration and worker setup.\n");
    exit(1);
}
