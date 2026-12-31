<?php
declare(strict_types=1);

const DELIVERY_HOUR = 9;
const RETRY_DELAYS = ['+1 hour', '+6 hours', '+24 hours', '+72 hours'];

/**
 * Delivers every due letter. Returns the number of errors, or null when another copy is running.
 * $budget (seconds) ends the run before the scheduler kills it; the rest goes out in the next run.
 */
function deliver_due(App $app, int $budget = 240): ?int
{
    $errors = 0;
    $ran = with_lock($app->config, 'send', false, static function () use ($app, $budget, &$errors): void {
        $deadline = hrtime(true) + $budget * 1_000_000_000;
        recover_interrupted($app);
        if ((int) $app->local()->format('G') >= DELIVERY_HOUR) {
            while (hrtime(true) < $deadline && ($capsule = claim_due($app)) !== null) {
                $errors += deliver($app, $capsule) ? 0 : 1;
            }
        }
        $errors += notify_failures($app);
    });
    return $ran ? $errors : null;
}

function claim_due(App $app): ?array
{
    return rows($app->db,
        "UPDATE capsules SET status = 'sending', sending_since = ?
         WHERE status = 'sealed' AND id = (
           SELECT id FROM capsules
           WHERE status = 'sealed' AND deliver_on <= ? AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
           ORDER BY deliver_on, id LIMIT 1)
         RETURNING *", [$app->stamp(), $app->today(), $app->stamp()])[0] ?? null;
}

/** Returns false on an error worth reporting; a blocked recipient is an expected outcome. */
function deliver(App $app, array $capsule): bool
{
    if (is_blocked($app, $capsule['recipient_email'])) {
        run($app->db, "UPDATE capsules SET status = 'failed', failed_at = ?, sending_since = NULL WHERE id = ?", [$app->stamp(), $capsule['id']]);
        return true;
    }
    try {
        $app->mailer->send(compose($app, 'letter', $capsule['recipient_email'], [
            'sender' => $capsule['sender_email'],
            'written_on' => turkish_date($capsule['created_at']),
            'body' => decrypt_body($app->config, $capsule),
            'block_url' => $app->config->appUrl . '/api.php?action=block&token=' . create_block_token($app, $capsule['recipient_email']),
        ], $capsule['sender_email'], 'letter-' . $capsule['id']));
    } catch (Throwable $e) {
        log_error("Teslim edilemedi {$capsule['id']}", $e);
        record_failure($app, $capsule, RETRY_DELAYS[$capsule['attempts']] ?? null);
        return false;
    }
    run($app->db, "UPDATE capsules SET status = 'sent', sent_at = ?, sending_since = NULL WHERE id = ?", [$app->stamp(), $capsule['id']]);
    return true;
}

function record_failure(App $app, array $capsule, ?string $retryIn): void
{
    $attempts = $capsule['attempts'] + 1;
    $final = $attempts > count(RETRY_DELAYS);
    run($app->db,
        "UPDATE capsules SET status = ?, attempts = ?, next_attempt_at = ?, failed_at = ?, sending_since = NULL
         WHERE id = ? AND status = 'sending'",
        [$final ? 'failed' : 'sealed', $attempts, $final ? null : $app->stamp($retryIn), $final ? $app->stamp() : null, $capsule['id']]);
}

/** A crash counts as an attempt; otherwise a letter that always crashes would be resent forever. */
function recover_interrupted(App $app): void
{
    foreach (rows($app->db, "SELECT * FROM capsules WHERE status = 'sending' AND sending_since <= ?", [$app->stamp('-1 hour')]) as $capsule) {
        record_failure($app, $capsule, 'now');
    }
}

/**
 * Kept separate from delivery so that a mail outage cannot swallow the notice.
 * A failed notice waits a day: Coolify disables a task whose every run fails for 24 hours.
 */
function notify_failures(App $app): int
{
    $errors = 0;
    foreach (rows($app->db, "SELECT * FROM capsules WHERE status = 'failed' AND failure_notified_at IS NULL
         AND (next_attempt_at IS NULL OR next_attempt_at <= ?)", [$app->stamp()]) as $capsule) {
        try {
            $app->mailer->send(compose($app, 'failed', $capsule['sender_email'], [
                'capsule_id' => $capsule['id'],
                'recipient' => $capsule['recipient_email'],
                'deliver_on' => turkish_date($capsule['deliver_on']),
                'letters_url' => $app->config->appUrl . '/#mektuplarim',
            ]));
            run($app->db, 'UPDATE capsules SET failure_notified_at = ? WHERE id = ?', [$app->stamp(), $capsule['id']]);
        } catch (MailError $e) {
            log_error("Başarısızlık bildirimi gönderilemedi {$capsule['id']}", $e);
            run($app->db, 'UPDATE capsules SET next_attempt_at = ? WHERE id = ?', [$app->stamp('+1 day'), $capsule['id']]);
            $errors++;
        }
    }
    return $errors;
}

/** Daily cleanup and yearly address reminder. Same return value as deliver_due(). */
function maintain(App $app): ?int
{
    $errors = 0;
    $ran = with_lock($app->config, 'maintain', false, static function () use ($app, &$errors): void {
        run($app->db, "DELETE FROM capsules WHERE status = 'pending' AND created_at <= ?", [$app->stamp('-48 hours')]);
        run($app->db, "DELETE FROM capsules WHERE status = 'sent' AND sent_at <= ?", [$app->stamp('-30 days')]);
        run($app->db, "DELETE FROM capsules WHERE status = 'failed' AND failed_at <= ?", [$app->stamp('-30 days')]);
        run($app->db, 'DELETE FROM codes WHERE expires_at <= ?', [$app->stamp()]);
        run($app->db, 'DELETE FROM sessions WHERE last_seen_at <= ?', [$app->stamp(SESSION_IDLE)]);
        run($app->db, 'DELETE FROM rate_events WHERE created_at <= ?', [$app->stamp('-48 hours')]);
        $errors = remind_senders($app);
    });
    return $ran ? $errors : null;
}

function remind_senders(App $app): int
{
    $due = [];
    foreach (rows($app->db,
        "SELECT id, sender_email, recipient_email, deliver_on FROM capsules
         WHERE status = 'sealed' AND COALESCE(last_reminded_at, sealed_at) <= ? AND deliver_on > ?
         ORDER BY deliver_on, id", [$app->stamp('-1 year'), $app->today('+30 days')]) as $capsule) {
        $due[$capsule['sender_email']][] = $capsule;
    }
    $errors = 0;
    foreach ($due as $sender => $capsules) {
        $lines = array_map(static fn (array $c): string =>
            "{$c['id']}: " . turkish_date($c['deliver_on']) . " tarihinde {$c['recipient_email']} adresine", $capsules);
        try {
            $app->mailer->send(compose($app, 'reminder', (string) $sender, [
                'letters' => implode("\n", $lines),
                'letters_url' => $app->config->appUrl . '/#mektuplarim',
            ]));
            foreach ($capsules as $capsule) {
                run($app->db, 'UPDATE capsules SET last_reminded_at = ? WHERE id = ?', [$app->stamp(), $capsule['id']]);
            }
        } catch (MailError $e) {
            log_error('Hatırlatma gönderilemedi', $e);
            $errors++;
        }
    }
    return $errors;
}
