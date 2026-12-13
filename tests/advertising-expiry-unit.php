<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/advertising.php';

$checks = 0;
$directories = [];
$now = time();
$expiry = $now + 5;
$usage = ['inputTokens' => 100, 'outputTokens' => 100];

function expiryCheck(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
}

function expiryFixture(int $now, int $expiry, bool $review = false, bool $image = false): array
{
    global $directories;
    $directory = sys_get_temp_dir() . '/allin-expiry-test-' . bin2hex(random_bytes(12));
    $directories[] = $directory;
    $env = ['APP_ENV' => 'test', 'ADVERTISING_DIRECTORY' => $directory,
        'ADVERTISING_SIGNING_SECRET' => str_repeat('e', 64)];
    advertTransaction($env, static function (array &$state) use ($now, $expiry, $review, $image): void {
        $state['config']['enabled'] = true;
        $state['config']['generation']['retries'] = 0;
        $state['config']['features'] = [advertCatalogue()[0]];
        $state['config']['features'][0]['expiresAt'] = gmdate('Y-m-d\TH:i:s\Z', $expiry);
        $state['config']['review']['enabled'] = $review;
        $state['config']['image']['enabled'] = $image;
        $state['config']['prices']['checkedAt'] = gmdate('Y-m-d', $now);
        foreach ($state['config']['budget'] as &$cap) {
            $cap = 10000000;
        }
        unset($cap);
    });
    $job = advertClaimJob($env, true, $now);
    expiryCheck($job !== null, 'Eligible fixture claims a job.');
    return [$env, $job];
}

function expiryState(array $env): array
{
    return advertTransaction($env, static fn(array &$state): array => $state);
}

function expiryMachine(array $env, array $job, string $action, int $now, array $extra = []): array
{
    $body = $extra + ['action' => $action, 'jobId' => $job['jobId'], 'fence' => $job['fence'],
        'grantId' => $job['grantId']];
    $raw = json_encode($body, JSON_THROW_ON_ERROR);
    $timestamp = (string)$now;
    $nonce = bin2hex(random_bytes(16));
    return advertMachineRequest($env, $raw, ['time' => $timestamp, 'nonce' => $nonce,
        'signature' => advertSignature(
            $env['ADVERTISING_SIGNING_SECRET'],
            $timestamp,
            $nonce,
            'POST',
            '/advertising/machine',
            $raw
        )], $now);
}

function expiryAllowed(array $result, string $message): array
{
    expiryCheck(isset($result['ok']), $message);
    return $result['ok'];
}

function expiryDenied(array $result): void
{
    expiryCheck(
        ($result['failure'][0] ?? null) === 409 && ($result['failure'][2] ?? null) === 'advert_feature_ineligible',
        'Expired feature has an explicit 409 refusal.'
    );
}

try {
    // Claim before expiry, then delay the signed begin across the exact boundary.
    foreach ([-1, 0, 1] as $offset) {
        [$env, $job] = expiryFixture($now, $expiry);
        $result = expiryMachine($env, $job, 'begin', $expiry + $offset);
        if ($offset < 0) {
            expiryAllowed($result, 'Generation begins just before expiry.');
            expiryAllowed(
                expiryMachine($env, $job, 'settle', $expiry + 1, ['usage' => $usage]),
                'Begun generation settles after expiry.'
            );
            $settled = expiryState($env)['usage'];
            expiryAllowed(
                expiryMachine($env, $job, 'settle', $expiry + 2, ['usage' => $usage]),
                'Settlement repeat succeeds.'
            );
            expiryCheck(expiryState($env)['usage'] === $settled, 'Settlement charges once.');
        } else {
            expiryDenied($result);
            $state = expiryState($env);
            expiryCheck(!$state['lease']['grants'][$job['grantId']]['begun'], 'Refused generation never starts.');
            foreach ($state['usage'] as $counter) {
                expiryCheck(array_sum($counter) === 0, 'Never-begun generation releases its entire reservation.');
            }
            expiryDenied(expiryMachine($env, $job, 'begin', $expiry + 2));
            expiryDenied(expiryMachine($env, $job, 'begin', $now));
            expiryCheck(expiryState($env)['usage'] === $state['usage'], 'Repeated refusal cannot refund twice.');
            advertFinishJob($env, $job, $offset === 0 ? null : ['status' => 'unknown'], $expiry + 3);
            $state = expiryState($env);
            expiryCheck(
                $state['lastOutcome'] === 'feature_ineligible'
                    && !$state['config']['paused'] && $state['lease'] === null,
                'Old Node unknown result preserves the known cancellation.'
            );
            advertFinishJob($env, $job, null, $expiry + 4);
            advertTransaction($env, static function (array &$state) use ($expiry): void {
                advertHousekeeping($state, $expiry + 1000);
            });
            expiryCheck(
                expiryState($env)['usage'] === $state['usage'],
                'Repeated finish and housekeeping never refund again.'
            );
            expiryCheck(advertClaimJob($env, true, $expiry + 1000) === null, 'Expired feature cannot be reclaimed.');
            advertTransaction($env, static function (array &$state): void {
                $state['config']['features'][] = advertCatalogue()[1];
            });
            $next = advertClaimJob($env, true, $expiry + 1001);
            expiryCheck(
                $next !== null && $next['feature']['id'] === advertCatalogue()[1]['id'],
                'Known refusal leaves capacity for the next eligible feature.'
            );
        }
    }

    foreach (['review', 'image'] as $kind) {
        foreach (['grant', 'begin'] as $decision) {
            foreach ([-1, 0, 1] as $offset) {
                [$env, $job] = expiryFixture($now, $expiry, $kind === 'review', $kind === 'image');
                expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Generation starts.');
                expiryAllowed(expiryMachine($env, $job, 'settle', $now, ['usage' => $usage]), 'Generation settles.');
                $paidUsage = expiryState($env)['usage'];
                $grantAt = $decision === 'grant' ? $expiry + $offset : $now;
                $grantResult = expiryMachine($env, $job, $kind . '-grant', $grantAt);
                if ($decision === 'grant' && $offset >= 0) {
                    expiryDenied($grantResult);
                } else {
                    $grant = expiryAllowed($grantResult, 'Eligible later phase receives a grant.');
                    $phase = array_replace($job, ['grantId' => $grant['grantId']]);
                    $begin = expiryMachine($env, $phase, 'begin', $expiry + $offset);
                    if ($offset >= 0) {
                        expiryDenied($begin);
                        expiryDenied(expiryMachine($env, $phase, 'begin', $expiry + 2));
                    } else {
                        expiryAllowed($begin, 'Later phase begins just before expiry.');
                        $phaseUsage = $kind === 'image'
                            ? ['textInputTokens' => 10, 'imageInputTokens' => 0, 'imageOutputTokens' => 10,
                            'textOutputTokens' => 0] : $usage;
                        expiryAllowed(
                            expiryMachine($env, $phase, 'settle', $expiry + 1, ['usage' => $phaseUsage]),
                            'Later phase settles after expiry.'
                        );
                        $settled = expiryState($env)['usage'];
                        expiryAllowed(
                            expiryMachine($env, $phase, 'settle', $expiry + 2, ['usage' => $phaseUsage]),
                            'Later phase settlement repeats safely.'
                        );
                        expiryCheck(expiryState($env)['usage'] === $settled, 'Later phase settlement charges once.');
                        continue;
                    }
                }
                expiryCheck(
                    expiryState($env)['usage'] === $paidUsage,
                    'Refusal releases only unused phase reservation and preserves actual generation usage.'
                );
                advertFinishJob($env, $job, null, $expiry + 3);
                $state = expiryState($env);
                expiryCheck(
                    $state['attempts'] === 0,
                    'Known cancellation releases its retry attempt, retaining paid usage.'
                );
                expiryCheck(
                    $state['lastOutcome'] === 'feature_ineligible' && !$state['config']['paused'],
                    'Known later-phase refusal does not pause as provider uncertainty.'
                );
            }
        }
    }

    // A settled but unknown provider call must keep its full reservation and pause.
    [$env, $job] = expiryFixture($now, $expiry, true);
    expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Unknown-outcome example begins.');
    $reserved = expiryState($env)['usage'];
    expiryAllowed(expiryMachine($env, $job, 'settle', $now, ['usage' => null]), 'Unknown usage is recorded.');
    expiryDenied(expiryMachine($env, $job, 'review-grant', $expiry));
    advertFinishJob($env, $job, ['status' => 'unknown'], $expiry + 1);
    $state = expiryState($env);
    expiryCheck(
        $state['config']['paused'] && $state['lastOutcome'] === 'unknown_outcome_paused'
            && $state['usage'] === $reserved,
        'Known refusal never erases a prior unknown provider outcome.'
    );

    // A durable denial survives a PHP restart before the outer finish callback.
    foreach ([false, true] as $unknownUsage) {
        [$env, $job] = expiryFixture($now, $expiry, $unknownUsage);
        if ($unknownUsage) {
            expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Recovery example starts accepted work.');
            expiryAllowed(
                expiryMachine($env, $job, 'settle', $now, ['usage' => null]),
                'Recovery records unknown usage.'
            );
            expiryDenied(expiryMachine($env, $job, 'review-grant', $expiry));
        } else {
            expiryDenied(expiryMachine($env, $job, 'begin', $expiry));
        }
        $before = expiryState($env);
        $afterDeadline = $before['lease']['expiresAt'] + 1;
        advertTransaction($env, static function (array &$state) use ($afterDeadline): void {
            advertHousekeeping($state, $afterDeadline);
        });
        $state = expiryState($env);
        expiryCheck(
            $state['lease'] === null && $state['usage'] === $before['usage'],
            'Recovery clears lease without refunding twice.'
        );
        expiryCheck(
            $state['config']['paused'] === $unknownUsage,
            'Recovery distinguishes known refusal from unknown provider usage.'
        );
        expiryCheck($state['attempts'] === (int)$unknownUsage, 'Only a known cancellation restores its retry attempt.');
        advertTransaction($env, static function (array &$state): void {
            $state['config']['features'][] = advertCatalogue()[1];
        });
        $next = advertClaimJob($env, true, $afterDeadline + $state['config']['generation']['backoffSeconds'] + 1);
        expiryCheck(
            $unknownUsage ? $next === null : $next !== null,
            'Recovery permits next eligible work only after a known refusal.'
        );
    }

    // A concurrent duplicate begin after expiry can be refused while accepted work drains.
    [$env, $job] = expiryFixture($now, $expiry);
    expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Accepted work begins before expiry.');
    $reserved = expiryState($env)['usage'];
    $replay = expiryMachine($env, $job, 'begin', $expiry);
    expiryCheck(
        ($replay['failure'][2] ?? null) === 'advert_replay',
        'Already-begun grant keeps replay semantics after expiry.'
    );
    expiryCheck(!(expiryState($env)['lease']['featureIneligible'] ?? false), 'Replay cannot cancel accepted work.');
    expiryCheck(expiryState($env)['usage'] === $reserved, 'Begun unsettled work is never refunded.');
    expiryAllowed(
        expiryMachine($env, $job, 'settle', $expiry + 1, ['usage' => $usage]),
        'Previously accepted work drains after denial.'
    );
    advertFinishJob($env, $job, ['status' => 'rejected'], $expiry + 2);
    expiryCheck(!expiryState($env)['config']['paused'], 'Honest settlement resolves accepted work after cancellation.');

    [$env, $job] = expiryFixture($now, $expiry);
    expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Unsettled example begins.');
    $reserved = expiryState($env)['usage'];
    $replay = expiryMachine($env, $job, 'begin', $expiry);
    expiryCheck(($replay['failure'][2] ?? null) === 'advert_replay', 'Unsettled grant keeps replay semantics.');
    advertFinishJob($env, $job, null, $expiry + 1);
    $state = expiryState($env);
    expiryCheck(
        $state['config']['paused'] && $state['usage'] === $reserved && $state['blockedUntil'] > $expiry,
        'Unsettled accepted work retains reservation and fence.'
    );

    // Existing fence checks precede eligibility and cannot cancel another lease.
    [$env, $job] = expiryFixture($now, $expiry);
    $before = expiryState($env);
    $wrong = array_replace($job, ['fence' => $job['fence'] + 1]);
    $result = expiryMachine($env, $wrong, 'begin', $expiry);
    expiryCheck(
        ($result['failure'][2] ?? null) === 'advert_fenced',
        'Wrong fence is refused before expiry cancellation.'
    );
    $after = expiryState($env);
    expiryCheck(
        $after['lease'] === $before['lease'] && $after['usage'] === $before['usage'],
        'Wrong fence cannot refund or cancel current work.'
    );

    // Unchanged valid job can still complete and prepare a candidate.
    [$env, $job] = expiryFixture($now, $expiry);
    expiryAllowed(expiryMachine($env, $job, 'begin', $now), 'Ordinary eligible job begins.');
    expiryAllowed(expiryMachine($env, $job, 'settle', $now, ['usage' => $usage]), 'Ordinary eligible job settles.');
    $feature = $job['feature'];
    $payload = ['featureId' => $feature['id'], 'ctaId' => $feature['ctaId'], 'format' => 'headline',
        'headline' => 'Keep everyday life together', 'message' => $feature['facts'][0]['text'],
        'scenario' => '', 'items' => [], 'factIds' => [$feature['facts'][0]['id']]];
    advertFinishJob($env, $job, ['status' => 'ready', 'payload' => $payload], $now);
    expiryCheck(expiryState($env)['candidate']['payload'] === $payload, 'Ordinary candidate remains unchanged.');

    echo json_encode(['passed' => $checks, 'providerCalls' => 0], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    foreach ($directories as $directory) {
        foreach (['state.json', 'state.lock'] as $name) {
            if (is_file($directory . '/' . $name)) {
                unlink($directory . '/' . $name);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
