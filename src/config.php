<?php
declare(strict_types=1);

final class ConfigError extends RuntimeException {}

final class Config
{
    private const LIMITS = [
        'code_cooldown_seconds' => ['RATE_CODE_COOLDOWN_SECONDS', 60],
        'codes_per_email_hour' => ['RATE_CODES_PER_EMAIL_HOUR', 5],
        'codes_per_ip_hour' => ['RATE_CODES_PER_IP_HOUR', 20],
        'seals_per_sender_day' => ['RATE_SEALS_PER_SENDER_DAY', 5],
        'seals_per_recipient_day' => ['RATE_SEALS_PER_RECIPIENT_DAY', 3],
    ];

    private function __construct(
        public readonly string $env,
        public readonly string $appName,
        public readonly string $appUrl,
        public readonly string $sourceUrl,
        public readonly string $controllerName,
        public readonly string $controllerEmail,
        public readonly string $mailDriver,
        public readonly string $mailFrom,
        public readonly string $mailApiKey,
        /** @var array<string,string> key id => raw key */
        public readonly array $encryptionKeys,
        public readonly string $activeKeyId,
        public readonly string $hmacKey,
        /** @var list<string> */
        public readonly array $trustedProxies,
        public readonly string $heartbeatUrl,
        public readonly string $dataDir,
        public readonly int $backupKeep,
        /** @var array<string,int> */
        public readonly array $limits,
    ) {}

    public static function fromEnv(array $env): self
    {
        $get = static fn (string $name, string $default = ''): string => trim((string) ($env[$name] ?? $default));
        $errors = [];

        $appEnv = $get('APP_ENV');
        if (!in_array($appEnv, ['production', 'local'], true)) {
            $errors[] = 'APP_ENV "production" veya "local" olmalı.';
        }

        $required = ['APP_URL', 'MAIL_DRIVER', 'ENCRYPTION_KEYS', 'ACTIVE_KEY_ID', 'HMAC_KEY'];
        if ($appEnv === 'production') {
            array_push($required, 'APP_NAME', 'SOURCE_URL', 'CONTROLLER_NAME', 'CONTROLLER_EMAIL', 'TRUSTED_PROXIES');
        }
        if ($get('MAIL_DRIVER') === 'http') {
            array_push($required, 'MAIL_FROM', 'MAIL_API_KEY');
        }
        foreach ($required as $name) {
            if ($get($name) === '') {
                $errors[] = "$name boş olamaz.";
            }
        }

        $url = rtrim($get('APP_URL'), '/');
        if ($url !== '' && !preg_match('~^https?://[^/?#\s]+$~D', $url)) {
            $errors[] = 'APP_URL yalnızca protokol ve alan adından oluşmalı (ör. https://ornek.com).';
        }

        $driver = $get('MAIL_DRIVER');
        if ($driver !== '' && !in_array($driver, ['log', 'http'], true)) {
            $errors[] = 'MAIL_DRIVER "log" veya "http" olmalı.';
        }
        if ($appEnv === 'production') {
            if ($driver === 'log') {
                $errors[] = 'MAIL_DRIVER üretimde "log" olamaz.';
            }
            if ($url !== '' && !str_starts_with($url, 'https://')) {
                $errors[] = 'APP_URL üretimde https:// ile başlamalı.';
            }
        }
        foreach (['MAIL_FROM', 'CONTROLLER_EMAIL'] as $name) {
            if ($get($name) !== '' && filter_var($get($name), FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = "$name geçerli bir e-posta adresi olmalı.";
            }
        }
        if ($get('SOURCE_URL') !== '' && !preg_match('~^https?://~', $get('SOURCE_URL'))) {
            $errors[] = 'SOURCE_URL http(s) adresi olmalı.';
        }

        $keys = [];
        foreach (self::csv($get('ENCRYPTION_KEYS')) as $entry) {
            [$id, $encoded] = explode(':', $entry, 2) + [1 => ''];
            $raw = base64_decode($encoded, true);
            if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $id) || $raw === false || strlen($raw) !== 32 || isset($keys[$id])) {
                $errors[] = 'ENCRYPTION_KEYS biçimi "kimlik:base64" olmalı; her anahtar 32 bayt ve her kimlik tekil olmalı.';
                break;
            }
            $keys[$id] = $raw;
        }
        if ($keys !== [] && !isset($keys[$get('ACTIVE_KEY_ID')])) {
            $errors[] = 'ACTIVE_KEY_ID, ENCRYPTION_KEYS içinde yok.';
        }
        $hmac = base64_decode($get('HMAC_KEY'), true);
        if ($get('HMAC_KEY') !== '' && ($hmac === false || strlen($hmac) !== 32)) {
            $errors[] = 'HMAC_KEY base64 kodlu 32 bayt olmalı.';
        } elseif (in_array($hmac, $keys, true)) {
            $errors[] = 'HMAC_KEY, şifreleme anahtarından farklı olmalı.';
        }

        $proxies = self::csv($get('TRUSTED_PROXIES'));
        foreach ($proxies as $cidr) {
            [$ip, $bits] = explode('/', $cidr, 2) + [1 => '0'];
            $packed = @inet_pton($ip);
            if ($packed === false || !ctype_digit($bits) || (int) $bits > strlen($packed) * 8) {
                $errors[] = 'TRUSTED_PROXIES virgülle ayrılmış IP veya CIDR listesi olmalı.';
                break;
            }
        }

        $limits = [];
        foreach (self::LIMITS as $key => [$name, $default]) {
            $limits[$key] = self::positiveInt($get($name), $default, $name, $errors);
        }
        $backupKeep = self::positiveInt($get('BACKUP_KEEP'), 14, 'BACKUP_KEEP', $errors);

        if ($errors !== []) {
            throw new ConfigError("Yapılandırma hatası:\n- " . implode("\n- ", $errors));
        }

        return new self(
            $appEnv,
            $get('APP_NAME') ?: 'Geleceğe Mektup',
            $url,
            $get('SOURCE_URL'),
            $get('CONTROLLER_NAME') ?: '[DOLDUR: veri sorumlusu]',
            $get('CONTROLLER_EMAIL') ?: '[DOLDUR: iletişim e-postası]',
            $driver,
            $get('MAIL_FROM') ?: 'mektup@example.com',
            $get('MAIL_API_KEY'),
            $keys,
            $get('ACTIVE_KEY_ID'),
            $hmac,
            $proxies,
            $get('HEARTBEAT_URL'),
            rtrim($get('DATA_DIR') ?: '/data', '/'),
            $backupKeep,
            $limits,
        );
    }

    public function isProduction(): bool
    {
        return $this->env === 'production';
    }

    public function dbPath(): string
    {
        return $this->dataDir . '/app.sqlite';
    }

    /** @return list<string> */
    private static function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($v) => $v !== ''));
    }

    private static function positiveInt(string $value, int $default, string $name, array &$errors): int
    {
        if ($value === '') {
            return $default;
        }
        if (!ctype_digit($value) || (int) $value < 1) {
            $errors[] = "$name pozitif tam sayı olmalı.";
            return $default;
        }
        return (int) $value;
    }
}

/** Without a real mount every letter would vanish with the container. */
function assert_persistent_mount(string $dir, string $mountinfo): void
{
    foreach (explode("\n", $mountinfo) as $line) {
        $halves = explode(' - ', $line, 2);
        $mountPoint = explode(' ', $halves[0])[4] ?? '';
        if ($mountPoint !== $dir) {
            continue;
        }
        $fsType = explode(' ', $halves[1] ?? '')[0];
        if (preg_match('/^(tmpfs|ramfs|overlay|nfs\d?|cifs|smb3?)$/', $fsType)) {
            throw new ConfigError("$dir yerel ve kalıcı bir diskte olmalı; bulunan dosya sistemi: $fsType.");
        }
        return;
    }
    throw new ConfigError("$dir bağlı bir kalıcı alan değil. Coolify'da Persistent Storage ekleyin; aksi halde mektuplar silinir.");
}
