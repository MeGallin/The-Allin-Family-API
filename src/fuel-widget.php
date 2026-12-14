<?php

declare(strict_types=1);

function requireFuelPricesInstallation(PDO $db, array $user): void
{
    $query = $db->prepare("SELECT 1 FROM family_widgets w
        WHERE w.owner_id=? AND w.kind='fuel-prices' AND w.visibility='private' AND w.deleted_at IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM hidden_family_widgets h WHERE h.widget_id=w.id AND h.user_id=w.owner_id
        ) LIMIT 1");
    $query->execute([$user['id']]);
    if (!$query->fetchColumn()) {
        throw new HttpError(404, 'Install Fuel Prices in your personal space.', 'fuel_not_installed');
    }
}

/** Fuel searches are ephemeral; only an owner-private widget installation is stored. */
function mutateFuelInstallation(PDO $db, array $user, string $operation, array $body): array
{
    if (!in_array($operation, ['add', 'remove'], true)) {
        throw new HttpError(422, 'Fuel Prices has no shared settings.', 'validation_error');
    }
    if ($operation === 'add') {
        if (
            array_diff(array_keys($body), ['kind', 'title', 'visibility', 'requestKey']) ||
            ($body['kind'] ?? null) !== 'fuel-prices' || ($body['visibility'] ?? null) !== 'private' ||
            ($body['title'] ?? null) !== 'Fuel Prices'
        ) {
            throw new HttpError(422, 'Install Fuel Prices in your personal space.', 'validation_error');
        }
        $key = widgetRequestKey($user, $body, 'fuel-add');
    }
    $db->beginTransaction();
    try {
        // Shared with existing installation writers: count, singleton and retries are atomic.
        $db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE')->execute([$user['id']]);
        if ($operation === 'add') {
            $query = $db->prepare('SELECT id FROM family_widgets WHERE owner_id=? AND request_key=?');
            $query->execute([$user['id'], $key]);
            $id = $query->fetchColumn();
            if (!$id) {
                $query = $db->prepare("SELECT id FROM family_widgets
                    WHERE owner_id=? AND kind='fuel-prices' AND deleted_at IS NULL");
                $query->execute([$user['id']]);
                $id = $query->fetchColumn();
            }
            if (!$id) {
                $query = $db->prepare('SELECT COUNT(*) FROM family_widgets WHERE owner_id=? AND deleted_at IS NULL');
                $query->execute([$user['id']]);
                if ((int) $query->fetchColumn() >= 30) {
                    throw new HttpError(422, 'You can keep up to 30 widgets. Remove one before adding another.');
                }
                $db->prepare("INSERT INTO family_widgets
                    (owner_id,kind,title,visibility,request_key,created_at,updated_at)
                    VALUES (?,'fuel-prices','Fuel Prices','private',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
                    ->execute([$user['id'], $key]);
                $id = $db->lastInsertId();
                recordActivity($db, $user, 'widget', (int) $id, 'created', null, [
                    'kind' => 'fuel-prices', 'ownerId' => (int) $user['id'], 'visibility' => 'private', 'version' => 1,
                ]);
            }
        } else {
            $id = widgetIdentifier($body['id'] ?? null);
            $query = $db->prepare("SELECT * FROM family_widgets WHERE id=? AND kind='fuel-prices' FOR UPDATE");
            $query->execute([$id]);
            $widget = $query->fetch();
            if (!$widget || (int) $widget['owner_id'] !== (int) $user['id']) {
                throw new HttpError(404, 'This installation is unavailable.');
            }
            if (!is_int($body['version'] ?? null) || $body['version'] < 1) {
                throw new HttpError(422, 'Refresh this widget before trying again.');
            }
            if ($widget['deleted_at'] !== null) {
                if ((int) $widget['version'] !== $body['version'] + 1) {
                    throw new HttpError(409, 'This installation changed. Refresh your space.', 'widget_conflict');
                }
            } else {
                if ((int) $widget['version'] !== $body['version']) {
                    throw new HttpError(409, 'This installation changed. Refresh your space.', 'widget_conflict');
                }
                $db->prepare('UPDATE family_widgets
                    SET deleted_at=UTC_TIMESTAMP(6),updated_at=UTC_TIMESTAMP(6),version=version+1 WHERE id=?')
                    ->execute([$id]);
                recordActivity($db, $user, 'widget', (int) $id, 'removed', null, [
                    'kind' => 'fuel-prices', 'ownerId' => (int) $user['id'],
                    'visibility' => 'private', 'version' => (int) $widget['version'] + 1,
                ]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    return widgetsSnapshot($db, $user);
}
