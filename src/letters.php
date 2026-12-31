<?php
declare(strict_types=1);

const LETTER_MAX_LENGTH = 20000;

function clean_letter(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // Control characters other than tab and newline have no place in a letter.
    $text = preg_replace('/[^\P{Cc}\n\t]/u', '', $text) ?? '';
    if (trim($text) === '') {
        throw new ApiError(422, 'empty_letter', 'Mektup boş olamaz.');
    }
    if (mb_strlen($text) > LETTER_MAX_LENGTH) {
        throw new ApiError(422, 'letter_too_long', 'Mektup en fazla 20.000 karakter olabilir.');
    }
    if (($url = find_url($text)) !== null) {
        throw new ApiError(422, 'letter_has_url',
            'Mektupta bağlantı olamaz: "' . mb_strimwidth($url, 0, 60, '…') . '". Bağlantıyı çıkarın. Bağlantı değilse noktadan sonra boşluk bırakın.');
    }
    return $text;
}

function find_url(string $text): ?string
{
    // Addresses such as ali@example.com are allowed: the domain part must not follow "@".
    $host = '(?<![\p{L}\p{N}@._-])(?:[\p{L}\p{N}-]+\.)+';
    // Every alternative is anchored by a lookbehind; without it a long unbroken word costs quadratic time.
    $pattern = '~(?<![a-z0-9+.-])[a-z][a-z0-9+.-]*://\S*'
        . '|(?<![\p{L}\p{N}])www\.\S+'
        . "|{$host}(?:com|net|org|edu|gov|info|biz|io|co|xyz|app|dev|ru|cn|tr|me|ly|gg|shop|online|site|club|link|click|store|blog)(?![\p{L}\p{N}])\S*"
        . "|{$host}[a-z]{2,}/\S+~iu";
    $result = preg_match($pattern, $text, $match);
    if ($result === false) {
        throw new RuntimeException('Bağlantı denetimi çalışmadı: ' . preg_last_error_msg());
    }
    return $result === 1 ? $match[0] : null;
}

function clean_date(App $app, string $date): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($parsed === false || $parsed->format('Y-m-d') !== $date
        || $date < $app->today('+1 day') || $date > $app->today('+10 years')) {
        throw new ApiError(422, 'invalid_date', 'Teslim tarihi en erken yarın, en geç 10 yıl sonra olabilir.');
    }
    return $date;
}

function new_capsule_id(PDO $db): string
{
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    do {
        $part = static function () use ($alphabet): string {
            $out = '';
            for ($i = 0; $i < 4; $i++) {
                $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            return $out;
        };
        $id = 'MK-' . $part() . '-' . $part();
    } while (row($db, 'SELECT 1 FROM capsules WHERE id = ?', [$id]) !== null);
    return $id;
}

/** Stores the letter as "pending" and mails the sealing code. Returns the request id. */
function create_letter(App $app, string $ip, string $body, string $deliverOn, string $sender, ?string $recipient): string
{
    $body = clean_letter($body);
    $deliverOn = clean_date($app, $deliverOn);
    $sender = clean_email($sender);
    $recipient = $recipient === null ? $sender : clean_email($recipient);

    return send_code($app, tx($app->db, static function () use ($app, $ip, $body, $deliverOn, $sender, $recipient): array {
        $id = new_capsule_id($app->db);
        $insert = $app->db->prepare(
            "INSERT INTO capsules (id, sender_email, recipient_email, body_encrypted, key_id, deliver_on, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)");
        foreach ([$id, $sender, $recipient, encrypt_body($app->config, $id, $body), $app->config->activeKeyId, $deliverOn, $app->stamp()] as $i => $value) {
            $insert->bindValue($i + 1, $value, $i === 3 ? PDO::PARAM_LOB : PDO::PARAM_STR);
        }
        $insert->execute();
        return create_code($app, $ip, 'seal', $sender, $id);
    }));
}

/** @return array{id:string,deliver_on:string} */
function seal_letter(App $app, string $requestId, string $code): array
{
    $found = check_code($app, $requestId, 'seal', $code);
    $capsule = tx($app->db, static function () use ($app, $found): ?array {
        consume_code($app, $found['id']);
        $capsule = row($app->db, "SELECT * FROM capsules WHERE id = ? AND status = 'pending'", [$found['capsule_id']])
            ?? throw new ApiError(410, 'request_gone', 'Bu mektup artık mühürlenemiyor. Yeniden gönderin.');
        if (is_blocked($app, $capsule['recipient_email'])) {
            run($app->db, 'DELETE FROM capsules WHERE id = ?', [$capsule['id']]);
            return null;
        }
        if ($capsule['deliver_on'] < $app->today()) {
            throw new ApiError(422, 'invalid_date', 'Seçtiğiniz teslim tarihi geçti. Yeni bir tarih seçin.');
        }
        $limits = $app->config->limits;
        take_rate($app, 'seal_sender', $capsule['sender_email'], 86400, $limits['seals_per_sender_day'],
            "Bir günde en fazla {$limits['seals_per_sender_day']} mektup mühürleyebilirsiniz. Yarın yeniden deneyin.");
        take_rate($app, 'seal_recipient', $capsule['recipient_email'], 86400, $limits['seals_per_recipient_day'],
            "Aynı alıcıya bir günde en fazla {$limits['seals_per_recipient_day']} mektup mühürlenebilir. Yarın yeniden deneyin.");
        run($app->db, "UPDATE capsules SET status = 'sealed', sealed_at = ? WHERE id = ?", [$app->stamp(), $capsule['id']]);
        return $capsule;
    });
    // Outside the transaction: the deletion above has to be kept.
    if ($capsule === null) {
        throw new ApiError(422, 'recipient_unavailable', 'Bu adrese mektup gönderilemiyor.');
    }
    try {
        $app->mailer->send(compose($app, 'sealed', $capsule['sender_email'], [
            'capsule_id' => $capsule['id'],
            'recipient' => $capsule['recipient_email'],
            'deliver_on' => turkish_date($capsule['deliver_on']),
        ]));
    } catch (MailError $e) {
        log_error("Özet gönderilemedi {$capsule['id']}", $e);
    }
    return ['id' => $capsule['id'], 'deliver_on' => $capsule['deliver_on']];
}

/** "pending" rows are left out: anyone could have typed this address there. */
function list_letters(App $app, string $email): array
{
    return rows($app->db,
        "SELECT id, recipient_email AS recipient, deliver_on, status FROM capsules
         WHERE sender_email = ? AND status <> 'pending' ORDER BY deliver_on, id", [$email]);
}

function reschedule_letter(App $app, string $email, string $id, string $deliverOn): void
{
    $changed = run($app->db,
        "UPDATE capsules SET deliver_on = ?, status = 'sealed', attempts = 0, next_attempt_at = NULL, failed_at = NULL, failure_notified_at = NULL
         WHERE id = ? AND sender_email = ? AND status IN ('sealed', 'failed')",
        [clean_date($app, $deliverOn), $id, $email]);
    if ($changed !== 1) {
        throw new ApiError(404, 'not_found', 'Bu mektubun tarihi değiştirilemiyor. Listeyi yenileyin.');
    }
}

function cancel_letter(App $app, string $email, string $id): void
{
    if (run($app->db, "DELETE FROM capsules WHERE id = ? AND sender_email = ? AND status = 'sealed'", [$id, $email]) !== 1) {
        throw new ApiError(404, 'not_found', 'Bu mektup iptal edilemiyor. Listeyi yenileyin.');
    }
}

function start_address_change(App $app, string $ip, array $session, string $newEmail): string
{
    $newEmail = clean_email($newEmail);
    if ($newEmail === $session['email']) {
        throw new ApiError(422, 'same_email', 'Yeni adres şu anki adresinizle aynı.');
    }
    return send_code($app, tx($app->db, static fn () =>
        create_code($app, $ip, 'change_approve', $session['email'], null, $session['token_hash'], $newEmail)));
}

/** Only now, with the current address confirmed, is a code created for the new one. */
function approve_address_change(App $app, string $ip, array $session, string $requestId, string $code): string
{
    $found = check_code($app, $requestId, 'change_approve', $code, $session['token_hash']);
    return send_code($app, tx($app->db, static function () use ($app, $ip, $session, $found): array {
        consume_code($app, $found['id']);
        return create_code($app, $ip, 'change_verify', $session['email'], null, $session['token_hash'], $found['new_email']);
    }));
}

function finish_address_change(App $app, array $session, string $requestId, string $code): void
{
    $found = check_code($app, $requestId, 'change_verify', $code, $session['token_hash']);
    [$old, $new] = [$session['email'], $found['new_email']];
    tx($app->db, static function () use ($app, $found, $old, $new): void {
        consume_code($app, $found['id']);
        if (row($app->db, "SELECT 1 FROM capsules WHERE sender_email = ? AND status = 'sending'", [$old]) !== null) {
            throw new ApiError(409, 'busy', 'Şu anda bir mektubunuz gönderiliyor. Birkaç dakika sonra aynı kodla yeniden deneyin.');
        }
        run($app->db,
            "UPDATE capsules
             SET recipient_email = CASE WHEN recipient_email = sender_email THEN ? ELSE recipient_email END, sender_email = ?
             WHERE sender_email = ? AND status IN ('sealed', 'failed')", [$new, $new, $old]);
        run($app->db, 'DELETE FROM codes WHERE email = ?', [$old]);
        run($app->db, 'DELETE FROM sessions WHERE email = ?', [$old]);
    });
    try {
        $app->mailer->send(compose($app, 'address_changed', $old, ['new_email_masked' => mask_email($new)]));
    } catch (MailError $e) {
        log_error('Adres değişikliği bildirimi gönderilemedi', $e);
    }
}

function create_block_token(App $app, string $recipient): string
{
    $token = bin2hex(random_bytes(32));
    run($app->db, 'INSERT INTO block_tokens (token_hash, email_hash, created_at) VALUES (?, ?, ?)',
        [digest($app->config, 'block', $token), digest($app->config, 'recipient', $recipient), $app->stamp()]);
    return $token;
}

function block_recipient(App $app, string $token): void
{
    $found = row($app->db, 'SELECT email_hash FROM block_tokens WHERE token_hash = ?', [digest($app->config, 'block', $token)])
        ?? throw new ApiError(404, 'not_found', 'Bu bağlantı geçerli değil. E-postadaki bağlantının tamamını açın.');
    run($app->db, 'INSERT OR IGNORE INTO recipient_blocks (email_hash, created_at) VALUES (?, ?)', [$found['email_hash'], $app->stamp()]);
}
