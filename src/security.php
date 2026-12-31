<?php
declare(strict_types=1);

const SESSION_IDLE = '-30 minutes';

function clean_email(string $value): string
{
    $email = strtolower(trim($value));
    if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new ApiError(422, 'invalid_email', 'Geçerli bir e-posta adresi yazın.');
    }
    return $email;
}

function mask_email(string $email): string
{
    [$name, $domain] = explode('@', $email, 2);
    return substr($name, 0, 1) . '***@' . $domain;
}

/** Counts one event; call inside a transaction so that a later failure undoes it. */
function take_rate(App $app, string $action, string $value, int $seconds, int $max, string $message): void
{
    $key = digest($app->config, 'rate:' . $action, $value);
    $count = row($app->db,
        'SELECT COUNT(*) AS n FROM rate_events WHERE key_hash = ? AND action = ? AND created_at > ?',
        [$key, $action, $app->stamp("-$seconds seconds")])['n'];
    if ($count >= $max) {
        throw new ApiError(429, 'rate_limited', $message);
    }
    run($app->db, 'INSERT INTO rate_events (key_hash, action, created_at) VALUES (?, ?, ?)', [$key, $action, $app->stamp()]);
}

function take_code_rates(App $app, string $email, string $ip): void
{
    $limits = $app->config->limits;
    $wait = $limits['code_cooldown_seconds'];
    take_rate($app, 'code_ip', $ip, 3600, $limits['codes_per_ip_hour'],
        'Bu bağlantıdan çok fazla kod istendi. Bir saat sonra yeniden deneyin.');
    take_rate($app, 'code_cooldown', $email, $wait, 1,
        "Bu adrese az önce kod gönderildi. Yeni kod için $wait saniye bekleyin.");
    take_rate($app, 'code_email', $email, 3600, $limits['codes_per_email_hour'],
        'Bu adrese çok fazla kod gönderildi. Bir saat sonra yeniden deneyin.');
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    [$network, $bits] = explode('/', $cidr, 2) + [1 => null];
    $address = inet_pton($ip);
    $network = inet_pton($network);
    if (strlen($address) !== strlen($network)) {
        return false;
    }
    $bits = $bits === null ? strlen($address) * 8 : (int) $bits;
    $mask = str_pad(str_repeat("\xff", intdiv($bits, 8)) . ($bits % 8 ? chr(0xff << (8 - $bits % 8) & 0xff) : ''), strlen($address), "\0");
    return ($address & $mask) === ($network & $mask);
}

/** X-Forwarded-For counts only when the direct peer is a configured proxy. */
function client_ip(Config $config, string $remote, string $forwardedFor): string
{
    $trusted = static function (string $ip) use ($config): bool {
        foreach ($config->trustedProxies as $cidr) {
            if (ip_in_cidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    };
    $ip = $remote;
    foreach (array_reverse(explode(',', $forwardedFor)) as $hop) {
        $hop = trim($hop);
        if (!$trusted($ip) || filter_var($hop, FILTER_VALIDATE_IP) === false) {
            break;
        }
        $ip = $hop;
    }
    // One IPv6 subscriber owns a whole /64.
    $packed = inet_pton($ip);
    return strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) : $ip;
}

function create_session(App $app, string $email): string
{
    $token = bin2hex(random_bytes(32));
    run($app->db, 'INSERT INTO sessions (token_hash, email, last_seen_at, created_at) VALUES (?, ?, ?, ?)',
        [digest($app->config, 'session', $token), $email, $app->stamp(), $app->stamp()]);
    return $token;
}

/** @return array{token_hash:string,email:string} */
function require_session(App $app, string $token): array
{
    return rows($app->db,
        'UPDATE sessions SET last_seen_at = ? WHERE token_hash = ? AND last_seen_at > ? RETURNING token_hash, email',
        [$app->stamp(), digest($app->config, 'session', $token), $app->stamp(SESSION_IDLE)])[0]
        ?? throw new ApiError(401, 'signed_out', 'Oturumunuz kapandı. Yeniden giriş yapın.');
}

function is_blocked(App $app, string $email): bool
{
    return row($app->db, 'SELECT 1 FROM recipient_blocks WHERE email_hash = ?', [digest($app->config, 'recipient', $email)]) !== null;
}
