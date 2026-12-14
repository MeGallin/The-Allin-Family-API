<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 2) . '/bin/common.php';
require dirname(__DIR__, 2) . '/src/activity.php';
require dirname(__DIR__, 2) . '/src/widgets.php';
require dirname(__DIR__, 2) . '/src/widget-decisions.php';
require dirname(__DIR__, 2) . '/src/fuel-widget.php';

$run = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$directory = dirname(__DIR__, 2) . '/.local/regression';
$fixture = $directory . '/fixture.json';
if (
    !preg_match('/^[a-f0-9]{48}$/D', $run) || !in_array($mode, ['seed', 'hold', 'a', 'b'], true) ||
    is_link(dirname($directory)) || is_link($directory) || is_link($fixture) || !is_file($fixture)
) {
    throw new RuntimeException('Only the owned disposable Fuel Prices fixture is permitted.');
}
$config = json_decode(file_get_contents($fixture), true, 32, JSON_THROW_ON_ERROR);
if (
    $config['APP_ENV'] !== 'test' || $config['DB_HOST'] !== '127.0.0.1' ||
    $config['DB_PORT'] !== '3307' || $config['DB_NAME'] !== 'theallinfamily_regression_test' ||
    $config['DB_USER'] !== 'allinfamily_regression' || !hash_equals($config['TEST_RUN_ID'], $run)
) {
    throw new RuntimeException('Unexpected Fuel Prices fixture database.');
}
$db = connectDatabase($config);
if (!hash_equals($run, (string) $db->query('SELECT run_id FROM regression_fixture_marker')->fetchColumn())) {
    throw new RuntimeException('Fuel Prices fixture ownership mismatch.');
}
$owner = $config['TEST_USERS']['owner']['id'];
$query = $db->prepare('SELECT * FROM users WHERE id = ?');
$query->execute([$owner]);
$user = $query->fetch();
if (!$user || $user['username'] !== 'regression_owner') {
    throw new RuntimeException('Unexpected Fuel Prices fixture actor.');
}
$connection = (int) $db->query('SELECT CONNECTION_ID()')->fetchColumn();

if ($mode === 'seed') {
    $query = $db->prepare('SELECT COUNT(*) FROM family_widgets WHERE owner_id = ? AND deleted_at IS NULL');
    $query->execute([$owner]);
    if ((int) $query->fetchColumn() !== 0) {
        throw new RuntimeException('Expected an empty active installation set.');
    }
    $insert = $db->prepare("INSERT INTO family_widgets
        (owner_id, kind, title, visibility, request_key, created_at, updated_at)
        VALUES (?, 'dinner-spinner', ?, 'private', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))");
    for ($index = 1; $index <= 29; $index++) {
        $insert->execute([$owner, 'Synthetic installation ' . $index, bin2hex(random_bytes(32))]);
    }
    exit;
}

$marker = static fn(string $label): string => $directory . '/fuel-race-' . $run . '-' . $label;
$wait = static function (array $labels) use ($marker): void {
    $deadline = microtime(true) + 8;
    foreach ($labels as $label) {
        do {
            clearstatcache(true, $marker($label));
            if (is_file($marker($label))) {
                break;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Fuel installation race barrier timed out.');
            }
            usleep(10000);
        } while (true);
    }
};

if ($mode === 'hold') {
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lock->execute([$owner]);
        $lock->closeCursor();
        writePrivateFile($marker('hold'), $run);
        $wait(['a', 'b']);
        // Both independent writers have reached the owner-row boundary.
        usleep(250000);
        $db->commit();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    echo json_encode(['connection' => $connection], JSON_THROW_ON_ERROR);
    exit;
}

$key = $argv[3] ?? '';
if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $key)) {
    throw new RuntimeException('Expected a synthetic UUIDv4 request key.');
}
$wait(['hold']);
$start = microtime(true);
writePrivateFile($marker($mode), $run);
$result = mutateWidget($db, $user, 'add', [
    'kind' => 'fuel-prices',
    'title' => 'Fuel Prices',
    'visibility' => 'private',
    'requestKey' => $key,
]);
$own = array_values(array_filter(
    $result['widgets'],
    static fn(array $widget): bool => $widget['owner']['id'] === $owner
));
$fuel = array_values(array_filter($own, static fn(array $widget): bool => $widget['kind'] === 'fuel-prices'));
echo json_encode([
    'connection' => $connection,
    'waitMilliseconds' => (int) ((microtime(true) - $start) * 1000),
    'count' => count($own),
    'widgetIds' => array_column($fuel, 'id'),
    'visibility' => array_column($fuel, 'visibility'),
], JSON_THROW_ON_ERROR);
