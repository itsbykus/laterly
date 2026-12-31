<?php
declare(strict_types=1);

const CODE_LIFETIME = '+10 minutes';
const CODE_MAX_ATTEMPTS = 5;

/**
 * Stores a new code and cancels the previous one for the same operation.
 * Call inside a transaction, then pass the result to send_code() after commit.
 */
function create_code(App $app, string $ip, string $purpose, string $email, ?string $capsuleId = null, ?string $sessionHash = null, ?string $newEmail = null): array
{
    $to = $purpose === 'change_verify' ? $newEmail : $email;
    take_code_rates($app, $to, $ip);

    if ($sessionHash !== null) {
        run($app->db, 'DELETE FROM codes WHERE session_hash = ?', [$sessionHash]);
    } else {
        run($app->db, 'DELETE FROM codes WHERE purpose = ? AND email = ? AND capsule_id IS ?', [$purpose, $email, $capsuleId]);
    }

    $id = bin2hex(random_bytes(16));
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    run($app->db,
        'INSERT INTO codes (id, email, code_hash, purpose, capsule_id, session_hash, new_email, expires_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $email, code_hash($app, $id, $purpose, $code), $purpose, $capsuleId, $sessionHash, $newEmail,
            $app->stamp(CODE_LIFETIME), $app->stamp()]);

    return ['id' => $id, 'code' => $code, 'purpose' => $purpose, 'to' => $to, 'new_email' => $newEmail];
}

/** Returns the request id. On failure the id still travels with the error so the visitor can ask for a new code. */
function send_code(App $app, array $created): string
{
    try {
        $app->mailer->send(compose($app, 'code_' . $created['purpose'], $created['to'], [
            'code' => $created['code'],
            'new_email_masked' => $created['new_email'] === null ? '' : mask_email($created['new_email']),
        ]));
    } catch (MailError $e) {
        log_error('Kod gönderilemedi', $e);
        throw new ApiError(502, 'mail_failed', 'Kod e-postası gönderilemedi. Bir dakika sonra yeni kod isteyin.', ['request_id' => $created['id']]);
    }
    return $created['id'];
}

function resend_code(App $app, string $ip, string $requestId, string $token): string
{
    return send_code($app, tx($app->db, static function () use ($app, $ip, $requestId, $token): array {
        $old = row($app->db, 'SELECT * FROM codes WHERE id = ? AND used_at IS NULL', [$requestId])
            ?? throw new ApiError(410, 'request_gone', 'Bu işlem artık geçerli değil. Baştan başlayın.');
        if ($old['session_hash'] !== null && require_session($app, $token)['token_hash'] !== $old['session_hash']) {
            throw new ApiError(410, 'request_gone', 'Bu işlem artık geçerli değil. Baştan başlayın.');
        }
        return create_code($app, $ip, $old['purpose'], $old['email'], $old['capsule_id'], $old['session_hash'], $old['new_email']);
    }));
}

function code_hash(App $app, string $id, string $purpose, string $code): string
{
    return digest($app->config, 'code', "$id|$purpose|$code");
}

/** The attempt is counted before comparing, in one statement, so parallel guesses cannot exceed the limit. */
function check_code(App $app, string $requestId, string $purpose, string $code, ?string $sessionHash = null): array
{
    $code = preg_replace('/\s+/', '', $code);
    $found = preg_match('/^\d{6}$/D', $code) !== 1 ? null : rows($app->db,
        'UPDATE codes SET attempts = attempts + 1
         WHERE id = ? AND purpose = ? AND session_hash IS ? AND used_at IS NULL AND expires_at > ? AND attempts < ' . CODE_MAX_ATTEMPTS . '
         RETURNING *', [$requestId, $purpose, $sessionHash, $app->stamp()])[0] ?? null;
    if ($found === null || !hash_equals($found['code_hash'], code_hash($app, $requestId, $purpose, $code))) {
        throw new ApiError(400, 'invalid_code', 'Kod yanlış, kullanılmış veya süresi dolmuş. Kodu kontrol edin ya da yeni kod isteyin.');
    }
    return $found;
}

/** Call inside the transaction that performs the operation the code allows. */
function consume_code(App $app, string $requestId): void
{
    if (run($app->db, 'UPDATE codes SET used_at = ? WHERE id = ? AND used_at IS NULL', [$app->stamp(), $requestId]) !== 1) {
        throw new ApiError(400, 'invalid_code', 'Bu kod daha önce kullanıldı.');
    }
}

function start_login(App $app, string $ip, string $email): string
{
    $email = clean_email($email);
    return send_code($app, tx($app->db, static fn () => create_code($app, $ip, 'login', $email)));
}

/** @return array{token:string,email:string} */
function finish_login(App $app, string $requestId, string $code): array
{
    $found = check_code($app, $requestId, 'login', $code);
    return tx($app->db, static function () use ($app, $found): array {
        consume_code($app, $found['id']);
        return ['token' => create_session($app, $found['email']), 'email' => $found['email']];
    });
}
