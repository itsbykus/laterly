<?php
declare(strict_types=1);

/** Keyed digest; $context keeps digests of different kinds from being interchangeable. */
function digest(Config $config, string $context, string $value): string
{
    return hash_hmac('sha256', $context . "\0" . $value, $config->hmacKey);
}

function encrypt_body(Config $config, string $capsuleId, string $text): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
        $text, $capsuleId, $nonce, $config->encryptionKeys[$config->activeKeyId]
    );
}

function decrypt_body(Config $config, array $capsule): string
{
    $key = $config->encryptionKeys[$capsule['key_id']] ?? throw new RuntimeException('Mektubun anahtarı yapılandırmada yok.');
    $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    $data = (string) $capsule['body_encrypted'];
    $text = strlen($data) <= $size ? false : sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
        substr($data, $size), $capsule['id'], substr($data, 0, $size), $key
    );
    if ($text === false) {
        throw new RuntimeException('Mektup çözülemedi.');
    }
    return $text;
}

/** @return array<string,string> meta key => expected value; the keys themselves are never stored */
function key_fingerprints(Config $config): array
{
    $prints = ['key_check:hmac' => hash_hmac('sha256', 'key-check', $config->hmacKey)];
    foreach ($config->encryptionKeys as $id => $key) {
        $prints["key_check:enc:$id"] = hash_hmac('sha256', 'key-check', $key);
    }
    return $prints;
}

function verify_keys(Config $config, PDO $db): void
{
    foreach (key_fingerprints($config) as $name => $expected) {
        $stored = row($db, 'SELECT value FROM meta WHERE key = ?', [$name])['value'] ?? null;
        if ($stored !== null && !hash_equals($stored, $expected)) {
            throw new ConfigError("Anahtar veritabanıyla uyuşmuyor ($name). Doğru anahtarı girin; veritabanı değiştirilmedi.");
        }
    }
    foreach (rows($db, 'SELECT DISTINCT key_id FROM capsules') as ['key_id' => $id]) {
        if (!isset($config->encryptionKeys[$id])) {
            throw new ConfigError("Kayıtlı mektuplar \"$id\" anahtarını kullanıyor, ancak ENCRYPTION_KEYS içinde yok.");
        }
    }
}

function register_keys(Config $config, PDO $db): void
{
    foreach (key_fingerprints($config) as $name => $value) {
        run($db, 'INSERT OR IGNORE INTO meta (key, value) VALUES (?, ?)', [$name, $value]);
    }
}
