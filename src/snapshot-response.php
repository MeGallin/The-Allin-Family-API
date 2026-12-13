<?php

declare(strict_types=1);

/** The caller authenticates first. Only commit-ordered domains may skip rebuilding. */
function familySnapshotResponse(PDO $db, array $user, string $domain, callable $snapshot): void
{
    if (in_array($domain, ['memory', 'poll', 'widget', 'personal_note'], true)) {
        // Audit IDs are allocated before commit, so MAX(id) can miss a later commit.
        // Hash the exact body sent, including time-dependent projections (poll cutoff).
        $encoded = json_encode($snapshot(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $etag = '"' . hash('sha256', 'snapshot-body-v1:' . $domain . ':' . $user['id'] . ':' . $encoded) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $encoded;
        }
        return;
    }
    // Calendar/Shopping audit allocation is serialized through home_recap_clock.
    $query = $db->prepare('SELECT COALESCE(MAX(id),0) FROM activity_events WHERE entity_type=?');
    $query->execute([$domain]);
    $revision = (string)$query->fetchColumn();
    // Nickname/account edits affect projected author names and visible permissions.
    $profiles = $db->query(
        'SELECT COUNT(*) AS people,COALESCE(SUM(profile_version),0) AS revision FROM users'
    )->fetch();
    $etag = '"' . hash(
        'sha256',
        'snapshot-v1:' . $domain . ':' . $user['id'] . ':' . $revision .
        ':' . $profiles['people'] . ':' . $profiles['revision']
    ) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: no-store');
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        return;
    }
    jsonResponse($snapshot());
}
