<?php
declare(strict_types=1);

final class MailError extends RuntimeException {}

final class Message
{
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html,
        public readonly ?string $replyTo = null,
        public readonly ?string $idempotencyKey = null,
    ) {}
}

interface Mailer
{
    /** Returns once the service has accepted the message; throws MailError otherwise. */
    public function send(Message $message): void;
}

/** Local development only: writes each message to a file. */
final class LogMailer implements Mailer
{
    public function __construct(private readonly string $dir) {}

    public function send(Message $message): void
    {
        ensure_dir($this->dir);
        $name = $this->dir . '/' . (new DateTimeImmutable())->format('Ymd-His-u') . '-' . bin2hex(random_bytes(3));
        file_put_contents("$name.txt", "To: {$message->to}\nReply-To: {$message->replyTo}\nSubject: {$message->subject}\n\n{$message->text}");
        file_put_contents("$name.html", $message->html);
    }
}

/** Resend: https://resend.com/docs/api-reference/emails/send-email */
final class HttpMailer implements Mailer
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $from,
        private readonly string $endpoint = 'https://api.resend.com/emails',
    ) {}

    public function send(Message $message): void
    {
        $payload = [
            'from' => $this->from,
            'to' => [$message->to],
            'subject' => $message->subject,
            'text' => $message->text,
            'html' => $message->html,
        ];
        if ($message->replyTo !== null) {
            $payload['reply_to'] = $message->replyTo;
        }
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            // Resend rejects requests without a User-Agent.
            'User-Agent: gelecege-mektup/1.0',
        ];
        if ($message->idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $message->idempotencyKey;
        }

        $curl = curl_init($this->endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($curl);
        if ($body === false) {
            throw new MailError('E-posta servisine bağlanılamadı (cURL ' . curl_errno($curl) . ').');
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status >= 200 && $status < 300) {
            return;
        }
        $name = json_decode($body, true)['name'] ?? '';
        $name = is_string($name) ? preg_replace('/[^a-z_]/', '', $name) : '';
        // Only successful requests are remembered, so this key was already accepted;
        // the body differs because each attempt carries a fresh block link.
        if ($status === 409 && $name === 'invalid_idempotent_request' && $message->idempotencyKey !== null) {
            return;
        }
        // The service's own message may contain addresses, so only its code is kept.
        throw new MailError("E-posta servisi iletiyi kabul etmedi (HTTP $status $name).");
    }
}

function make_mailer(Config $config): Mailer
{
    if ($config->mailDriver === 'log') {
        return new LogMailer($config->dataDir . '/dev-mail');
    }
    $name = trim(preg_replace('/[<>",;:@\\\\\p{C}]+/u', ' ', $config->appName));
    return new HttpMailer($config->mailApiKey, "$name <{$config->mailFrom}>");
}

/**
 * Builds a message from templates/$template.txt. The first line is the subject.
 * Values are substituted in a single pass, so user text cannot inject placeholders.
 * Values whose name ends in "_url" become links in the HTML version.
 */
function compose(App $app, string $template, string $to, array $values, ?string $replyTo = null, ?string $idempotencyKey = null): Message
{
    $values += ['app_name' => $app->config->appName, 'app_url' => $app->config->appUrl . '/'];
    $source = str_replace("\r\n", "\n", file_get_contents(__DIR__ . "/../templates/$template.txt"));
    [$subject, $body] = explode("\n\n", $source, 2);

    $plain = $html = [];
    foreach ($values as $name => $value) {
        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $plain['{{' . $name . '}}'] = $value;
        $html['{{' . $name . '}}'] = str_ends_with($name, '_url') ? "<a href=\"$escaped\">$escaped</a>" : $escaped;
    }
    $content = nl2br(strtr(htmlspecialchars(trim($body), ENT_QUOTES, 'UTF-8'), $html), false);

    return new Message(
        $to,
        trim(preg_replace('/\p{C}+/u', ' ', strtr($subject, $plain))),
        strtr(trim($body), $plain) . "\n",
        '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"></head><body style="margin:0;padding:24px">'
            . '<div style="max-width:600px;margin:0 auto;font-family:Georgia,serif;font-size:17px;line-height:1.6">'
            . $content . '</div></body></html>',
        $replyTo,
        $idempotencyKey,
    );
}
