<?php

declare(strict_types=1);

// Synthetic two-connection writer only; never load the family .env or admin credentials.
require dirname(__DIR__, 2) . '/src/bootstrap.php';
require dirname(__DIR__, 2) . '/src/database.php';
$root = dirname(__DIR__, 2);
$config = json_decode(file_get_contents($root . '/.local/regression/fixture.json'), true, 32, JSON_THROW_ON_ERROR);
$run = $argv[1] ?? '';
$domain = $argv[2] ?? '';
$mode = $argv[3] ?? '';
if (
    $config['APP_ENV'] !== 'test' || $config['DB_HOST'] !== '127.0.0.1' ||
    $config['DB_PORT'] !== '3307' || $config['DB_NAME'] !== 'theallinfamily_regression_test' ||
    !hash_equals($config['TEST_RUN_ID'], $run) ||
    !in_array($domain, ['memory', 'poll', 'widget', 'personal_note'], true) ||
    !in_array($mode, ['hold', 'commit'], true)
) {
    throw new RuntimeException('Only the owned disposable snapshot fixture is permitted.');
}
$db = connectDatabase($config);
if (!hash_equals($run, (string) $db->query('SELECT run_id FROM regression_fixture_marker')->fetchColumn())) {
    throw new RuntimeException('Snapshot fixture ownership mismatch.');
}
$owner = $config['TEST_USERS']['owner']['id'];
$title = 'Snapshot ' . $domain . ' ' . $mode;
$key = bin2hex(random_bytes(32));
$db->beginTransaction();
try {
    switch ($domain) {
        case 'memory':
            $db->prepare('INSERT INTO memories
                (title,story,created_by,updated_by,created_at,updated_at,request_key)
                VALUES (?,\'Synthetic\',?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?)')
                ->execute([$title, $owner, $owner, $key]);
            break;
        case 'poll':
            $db->prepare('INSERT INTO polls
                (title,created_by,updated_by,created_at,updated_at,request_key,closes_at)
                VALUES (?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?,DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY))')
                ->execute([$title, $owner, $owner, $key]);
            break;
        case 'widget':
            $db->prepare('INSERT INTO family_widgets(owner_id,title,created_at,updated_at,request_key)
                VALUES (?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?)')->execute([$owner, $title, $key]);
            break;
        case 'personal_note':
            $db->prepare('INSERT INTO personal_notes
                (owner_id,title,body,note_date,created_at,updated_at,request_key)
                VALUES (?,?,\'Synthetic\',\'2026-12-13\',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?)')
                ->execute([$owner, $title, $key]);
            break;
    }
    $id = $db->lastInsertId();
    if ($domain === 'personal_note') {
        $db->prepare('INSERT INTO personal_note_history(note_id,owner_id,action,occurred_at)
            VALUES (?,?,\'created\',UTC_TIMESTAMP(6))')->execute([$id, $owner]);
    } else {
        $db->prepare('INSERT INTO activity_events(entity_type,entity_id,action,actor_id,actor_name,occurred_at)
            VALUES (?,?,\'created\',?,\'Synthetic owner\',UTC_TIMESTAMP(6))')->execute([$domain, $id, $owner]);
    }
    $audit = (int) $db->lastInsertId();
    if ($mode === 'hold') {
        echo json_encode(['ready' => true, 'audit' => $audit], JSON_THROW_ON_ERROR) . "\n";
        flush();
        stream_set_timeout(STDIN, 15);
        if (trim((string) fgets(STDIN)) !== 'commit') {
            throw new RuntimeException('Snapshot writer release missing; rollback.');
        }
    }
    $db->commit();
    echo json_encode(['committed' => true, 'audit' => $audit], JSON_THROW_ON_ERROR) . "\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}
