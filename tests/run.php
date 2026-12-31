<?php
declare(strict_types=1);

// Dependency-free tests: php tests/run.php [filter]
// Parts that can run side by side: php tests/run.php --part=1/4
// Temporary database, fake clock and fake mailer. Only example.com addresses and throwaway keys.

require __DIR__ . '/../src/bootstrap.php';

final class FakeMailer implements Mailer
{
    /** @var list<Message> */
    public array $sent = [];
    public bool $down = false;

    public function send(Message $message): void
    {
        if ($this->down) {
            throw new MailError('test: servis kapalı');
        }
        $this->sent[] = $message;
    }

    /** @return list<Message> */
    public function to(string $email): array
    {
        return array_values(array_filter($this->sent, static fn (Message $m) => $m->to === $email));
    }
}

/** One isolated installation with shortcuts for the common flows. */
final class World
{
    public DateTimeImmutable $now;
    public FakeMailer $mail;
    public App $app;
    public string $ip = '192.0.2.1';

    public function __construct(public string $dir, public array $env)
    {
        $this->now = new DateTimeImmutable('2030-03-10 12:00:00', new DateTimeZone('UTC'));
        $this->mail = new FakeMailer();
        $config = Config::fromEnv($env);
        migrate($config);
        $this->app = new App($config, open_db($config->dbPath()), $this->mail, fn () => $this->now);
    }

    public function pass(string $time): void
    {
        $this->now = $this->now->modify($time);
    }

    public function lastCode(string $email): string
    {
        $sent = $this->mail->to($email);
        return preg_match('/^\d{6}$/m', end($sent)->text, $m) ? $m[0] : throw new Exception('Kod e-postası yok');
    }

    public function pending(string $sender, ?string $recipient = null, string $date = '2031-03-10', string $body = 'Merhaba gelecek'): string
    {
        $this->pass('+61 seconds');
        return create_letter($this->app, $this->ip, $body, $date, $sender, $recipient);
    }

    public function sealed(string $sender, ?string $recipient = null, string $date = '2031-03-10', string $body = 'Merhaba gelecek'): string
    {
        $request = $this->pending($sender, $recipient, $date, $body);
        return seal_letter($this->app, $request, $this->lastCode($sender))['id'];
    }

    public function login(string $email): string
    {
        $this->pass('+61 seconds');
        $request = start_login($this->app, $this->ip, $email);
        return finish_login($this->app, $request, $this->lastCode($email))['token'];
    }

    public function post(string $action, array $data = [], string $token = '', array $override = []): Response
    {
        return handle($this->app, new Request(...$override + [
            'method' => 'POST', 'action' => $action, 'body' => json_encode($data),
            'origin' => 'https://mektup.example.com', 'contentType' => 'application/json', 'ip' => $this->ip, 'token' => $token,
        ]));
    }

    public function get(string $action, string $token = ''): Response
    {
        return handle($this->app, new Request('GET', $action, token: $token));
    }

    public function capsule(string $id): ?array
    {
        return row($this->app->db, 'SELECT * FROM capsules WHERE id = ?', [$id]);
    }

    public function count(string $table): int
    {
        return row($this->app->db, "SELECT COUNT(*) AS n FROM $table")['n'];
    }
}

function test_env(string $dir, array $change = []): array
{
    return $change + [
        'APP_ENV' => 'local',
        'APP_NAME' => 'Geleceğe Mektup',
        'APP_URL' => 'https://mektup.example.com',
        'SOURCE_URL' => 'https://example.com/kaynak',
        'CONTROLLER_NAME' => 'Test Sorumlusu',
        'CONTROLLER_EMAIL' => 'kvkk@example.com',
        'MAIL_DRIVER' => 'log',
        'MAIL_FROM' => 'mektup@example.com',
        'MAIL_API_KEY' => 'test',
        'ENCRYPTION_KEYS' => 'k1:' . base64_encode(str_repeat('a', 32)),
        'ACTIVE_KEY_ID' => 'k1',
        'HMAC_KEY' => base64_encode(str_repeat('h', 32)),
        'TRUSTED_PROXIES' => '10.0.0.0/8',
        'DATA_DIR' => $dir,
    ];
}

function make_world(array $change = []): World
{
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/mektup-test-' . bin2hex(random_bytes(6));
    mkdir($dir);
    $GLOBALS['dirs'][] = $dir;
    return new World($dir, test_env($dir, $change));
}

function same(mixed $expected, mixed $actual, string $label = ''): void
{
    if ($expected !== $actual) {
        throw new Exception(($label ? "$label: " : '') . 'beklenen ' . var_export($expected, true) . ', gelen ' . var_export($actual, true));
    }
}

function truthy(bool $condition, string $label): void
{
    if (!$condition) {
        throw new Exception($label);
    }
}

function rejects(string $error, callable $work): ApiError
{
    try {
        $work();
    } catch (ApiError $e) {
        same($error, $e->error);
        return $e;
    }
    throw new Exception("\"$error\" hatası bekleniyordu");
}

function config_error(array $env): string
{
    try {
        Config::fromEnv($env);
    } catch (ConfigError $e) {
        return $e->getMessage();
    }
    return '';
}

function wrong(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

function remove_dir(string $dir): void
{
    foreach (array_diff(scandir($dir), ['.', '..']) as $entry) {
        is_dir("$dir/$entry") ? remove_dir("$dir/$entry") : unlink("$dir/$entry");
    }
    rmdir($dir);
}

/** Starts another PHP process; returns [process, stdout pipe]. */
function start_php(array $arguments, array $env = []): array
{
    $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, null, $env + getenv());
    return [$process, $pipes[1]];
}

// --- helper process for the concurrency tests -------------------------------
if (($argv[1] ?? '') === '--worker') {
    $config = Config::fromEnv(getenv());
    if ($argv[2] === 'migrate') {
        migrate($config);
        exit(0);
    }
    $slow = new class(new LogMailer($config->dataDir . '/dev-mail')) implements Mailer {
        public function __construct(private Mailer $inner) {}
        public function send(Message $message): void
        {
            usleep(50_000);
            $this->inner->send($message);
        }
    };
    $app = new App($config, open_db($config->dbPath()), $slow, static fn () => new DateTimeImmutable('2035-01-01 12:00:00', new DateTimeZone('UTC')));
    if ($argv[2] === 'claim') {
        // Bypasses the file lock to prove that the claim itself is atomic.
        while (($capsule = claim_due($app)) !== null) {
            deliver($app, $capsule);
        }
        exit(0);
    }
    deliver_due($app);
    exit(0);
}

$tests = [];
$dirs = [];
function test(string $name, callable $body): void
{
    $GLOBALS['tests'][$name] = $body;
}

// --- sealing and codes -------------------------------------------------------

test('Kodsuz mektup pending kalır ve gönderilmez', function () {
    $w = make_world();
    $w->pending('ali@example.com', 'veli@example.com', '2030-03-11');
    $w->pass('+2 days');
    same(0, deliver_due($w->app));
    same('pending', row($w->app->db, 'SELECT status FROM capsules')['status']);
    same([], $w->mail->to('veli@example.com'));
});

test('Doğru kod mektubu mühürler; özet metni içermez', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com', body: 'Gizli cümle burada');
    truthy(preg_match('/^MK-[2-9A-HJKMNP-Z]{4}-[2-9A-HJKMNP-Z]{4}$/D', $id) === 1, "Capsule ID biçimi: $id");
    same('sealed', $w->capsule($id)['status']);
    $summary = $w->mail->to('ali@example.com')[1];
    truthy(str_contains($summary->text, $id) && str_contains($summary->text, '10 Mart 2031'), 'özet eksik');
    truthy(!str_contains($summary->text . $summary->html, 'Gizli'), 'özette mektup metni var');
});

test('Süresi dolmuş, kullanılmış veya başka amaca ait kod reddedilir', function () {
    $w = make_world();
    $request = $w->pending('ali@example.com');
    $code = $w->lastCode('ali@example.com');
    rejects('invalid_code', fn () => finish_login($w->app, $request, $code));
    $w->pass('+11 minutes');
    rejects('invalid_code', fn () => seal_letter($w->app, $request, $code));

    $request = $w->pending('ali@example.com');
    $code = $w->lastCode('ali@example.com');
    seal_letter($w->app, $request, $code);
    rejects('invalid_code', fn () => seal_letter($w->app, $request, $code));

    $w->pass('+61 seconds');
    $login = start_login($w->app, $w->ip, 'ali@example.com');
    rejects('invalid_code', fn () => seal_letter($w->app, $login, $w->lastCode('ali@example.com')));
});

test('Beşinci yanlış denemeden sonra doğru kod da reddedilir', function () {
    $w = make_world();
    $request = $w->pending('ali@example.com');
    $code = $w->lastCode('ali@example.com');
    for ($i = 0; $i < 5; $i++) {
        rejects('invalid_code', fn () => seal_letter($w->app, $request, wrong($code)));
    }
    rejects('invalid_code', fn () => seal_letter($w->app, $request, $code));

    $request = $w->pending('ayse@example.com');
    $code = $w->lastCode('ayse@example.com');
    for ($i = 0; $i < 4; $i++) {
        rejects('invalid_code', fn () => seal_letter($w->app, $request, wrong($code)));
    }
    seal_letter($w->app, $request, $code);
});

test('Yeni kod eskisini geçersiz kılar', function () {
    $w = make_world();
    $request = $w->pending('ali@example.com');
    $old = $w->lastCode('ali@example.com');
    $w->pass('+61 seconds');
    $second = resend_code($w->app, $w->ip, $request, '');
    rejects('invalid_code', fn () => seal_letter($w->app, $request, $old));
    seal_letter($w->app, $second, $w->lastCode('ali@example.com'));
    rejects('request_gone', fn () => resend_code($w->app, $w->ip, $second, ''));
});

test('Kod düz metin saklanmaz, yanıtta dönmez, uyarı e-postadadır', function () {
    $w = make_world();
    $response = $w->post('login', ['email' => 'ali@example.com']);
    $code = $w->lastCode('ali@example.com');
    same(['request_id'], array_keys($response->body));
    truthy(!in_array($code, row($w->app->db, 'SELECT * FROM codes'), true), 'kod veritabanında açık');
    truthy(str_contains($w->mail->sent[0]->text, 'Bu kodu kimseyle paylaşmayın'), 'uyarı yok');
});

test('Kod sınırları: 60 saniye, adres başına 5, IP başına 20', function () {
    $w = make_world();
    start_login($w->app, $w->ip, 'ali@example.com');
    rejects('rate_limited', fn () => start_login($w->app, $w->ip, 'ali@example.com'));
    for ($i = 0; $i < 4; $i++) {
        $w->pass('+61 seconds');
        start_login($w->app, $w->ip, 'ali@example.com');
    }
    $w->pass('+61 seconds');
    rejects('rate_limited', fn () => start_login($w->app, $w->ip, 'ali@example.com'));
    for ($i = 0; $i < 15; $i++) {
        start_login($w->app, $w->ip, "kisi$i@example.com");
    }
    rejects('rate_limited', fn () => start_login($w->app, $w->ip, 'baska@example.com'));
    start_login($w->app, '192.0.2.2', 'baska@example.com');
    $stored = json_encode(rows($w->app->db, 'SELECT * FROM rate_events'));
    truthy(!str_contains($stored, 'example.com') && !str_contains($stored, '192.0.2'), 'sınır tablosunda düz metin');
});

test('Mühür sınırları: gönderen günde 5, alıcı günde 3; reddedilen mektup kaybolmaz', function () {
    $w = make_world();
    foreach (range(1, 3) as $i) {
        $w->sealed("g$i@example.com", 'veli@example.com');
    }
    $request = $w->pending('g4@example.com', 'veli@example.com');
    $code = $w->lastCode('g4@example.com');
    rejects('rate_limited', fn () => seal_letter($w->app, $request, $code));
    same(1, row($w->app->db, "SELECT COUNT(*) AS n FROM capsules WHERE status = 'pending'")['n']);

    foreach (range(1, 5) as $i) {
        $w->pass('+15 minutes');
        $w->sealed('ali@example.com', "a$i@example.com");
    }
    $w->pass('+15 minutes');
    $request = $w->pending('ali@example.com', 'a6@example.com');
    rejects('rate_limited', fn () => seal_letter($w->app, $request, $w->lastCode('ali@example.com')));
});

test('E-posta servisi kapalıyken mektup durur, yeni kodla mühürlenir', function () {
    $w = make_world();
    $w->mail->down = true;
    $error = rejects('mail_failed', fn () => $w->pending('ali@example.com'));
    same(1, $w->count('capsules'));
    $w->mail->down = false;
    $w->pass('+61 seconds');
    $request = resend_code($w->app, $w->ip, $error->extra['request_id'], '');
    seal_letter($w->app, $request, $w->lastCode('ali@example.com'));
});

test('Tarih sınırları: en erken yarın, en geç 10 yıl; gün İstanbul saatine göredir', function () {
    $w = make_world();
    foreach (['2030-03-10', '2030-03-09', '2040-03-11', '2031-02-30', '', '2031-3-1'] as $date) {
        rejects('invalid_date', fn () => clean_date($w->app, $date));
    }
    same('2030-03-11', clean_date($w->app, '2030-03-11'));
    same('2040-03-10', clean_date($w->app, '2040-03-10'));
    $w->now = new DateTimeImmutable('2030-03-10 21:30:00', new DateTimeZone('UTC'));
    rejects('invalid_date', fn () => clean_date($w->app, '2030-03-11'));
});

test('Mektup metni: boş, uzun ve bağlantılı metin reddedilir', function () {
    foreach (['', " \n\t "] as $text) {
        rejects('empty_letter', fn () => clean_letter($text));
    }
    same(20000, mb_strlen(clean_letter(str_repeat('ş', 20000))));
    rejects('letter_too_long', fn () => clean_letter(str_repeat('ş', 20001)));
    foreach (['bak https://example.com', 'HTTP://EXAMPLE.COM', 'www.example.com', 'example.com', 'site: ornek.com.tr!', 't.me/kanal', '(bit.ly/abc)', 'ftp://x'] as $text) {
        rejects('letter_has_url', fn () => clean_letter($text));
    }
    foreach (['Bugün geldim.Yarın giderim.', 'Saat 12.30, not 4.5/5', 'Bana ali@example.com adresinden yaz.', 've/veya', 'Vb. şeyler...'] as $text) {
        same($text, clean_letter($text));
    }
    $start = hrtime(true);
    clean_letter(str_repeat('a', 20000));
    clean_letter(str_repeat('a.', 10000));
    truthy(hrtime(true) - $start < 1_000_000_000, 'bağlantı denetimi çok yavaş');
});

// --- ownership and sessions --------------------------------------------------

test('Yalnızca Capsule ID bilen kişi mektuba erişemez', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com');
    same(401, $w->get('letters')->status);
    same(401, $w->post('reschedule', ['id' => $id, 'deliver_on' => '2032-01-01'])->status);
    same(401, $w->post('cancel', ['id' => $id])->status);
    same(410, $w->post('resend', ['request_id' => $id])->status);
    same('2031-03-10', $w->capsule($id)['deliver_on']);
});

test('Kullanıcı başkasının mektubunu göremez, değiştiremez, iptal edemez', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com');
    foreach (['veli@example.com', 'kotu@example.com'] as $other) {
        $token = $w->login($other);
        same([], $w->get('letters', $token)->body['letters']);
        same(404, $w->post('reschedule', ['id' => $id, 'deliver_on' => '2032-01-01'], $token)->status);
        same(404, $w->post('cancel', ['id' => $id], $token)->status);
    }
    same('2031-03-10', $w->capsule($id)['deliver_on']);
});

test('Sahibi listeler, tarihi değiştirir, iptal eder; metin yanıtta yoktur', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com', body: 'Gizli cümle');
    $w->pending('ali@example.com', 'x@example.com');
    $token = $w->login('ali@example.com');
    $list = $w->get('letters', $token)->body['letters'];
    same([['id' => $id, 'recipient' => 'veli@example.com', 'deliver_on' => '2031-03-10', 'status' => 'sealed']], $list);
    same(200, $w->post('reschedule', ['id' => $id, 'deliver_on' => '2032-05-01'], $token)->status);
    same('2032-05-01', $w->capsule($id)['deliver_on']);
    same(422, $w->post('reschedule', ['id' => $id, 'deliver_on' => '2030-01-01'], $token)->status);
    same(200, $w->post('cancel', ['id' => $id], $token)->status);
    same(null, $w->capsule($id));
});

test('Kayıtlı ve kayıtsız adres aynı yanıtı alır', function () {
    $w = make_world();
    $w->sealed('ali@example.com');
    $w->pass('+61 seconds');
    $known = $w->post('login', ['email' => 'ALI@example.com ']);
    $unknown = $w->post('login', ['email' => 'yok@example.com']);
    same([$known->status, array_keys($known->body)], [$unknown->status, array_keys($unknown->body)]);
    same(1, count($w->mail->to('yok@example.com')));
    $token = finish_login($w->app, $unknown->body['request_id'], $w->lastCode('yok@example.com'))['token'];
    same([], $w->get('letters', $token)->body['letters']);
});

test('Oturum 30 dakika işlem yapılmazsa kapanır; çıkış oturumu siler', function () {
    $w = make_world();
    $token = $w->login('ali@example.com');
    $w->pass('+29 minutes');
    same(200, $w->get('letters', $token)->status);
    $w->pass('+29 minutes');
    same(200, $w->get('letters', $token)->status);
    $w->pass('+31 minutes');
    same(401, $w->get('letters', $token)->status);
    $token = $w->login('ali@example.com');
    truthy(!str_contains(json_encode(rows($w->app->db, 'SELECT * FROM sessions')), $token), 'jeton açık saklanmış');
    same('', $w->post('logout', [], $token)->cookie);
    same(401, $w->get('letters', $token)->status);
});

test('POST yalnızca doğru Origin ve JSON ile çalışır', function () {
    $w = make_world();
    foreach (['', 'null', 'https://kotu.example.com', 'https://mektup.example.com.kotu.example.com'] as $origin) {
        same(403, $w->post('login', ['email' => 'ali@example.com'], '', ['origin' => $origin])->status);
    }
    same(415, $w->post('login', [], '', ['contentType' => 'text/plain'])->status);
    same(400, $w->post('login', [], '', ['body' => '{bozuk'])->status);
    same(400, $w->post('login', ['email' => ['dizi']])->status);
    same(404, $w->get('cancel')->status);
    same(405, $w->post('login', [], '', ['method' => 'DELETE'])->status);
    same([], $w->mail->sent);
});

test('X-Forwarded-For yalnızca güvenilen vekilden gelirse sayılır', function () {
    $config = make_world()->app->config;
    same('198.51.100.7', client_ip($config, '198.51.100.7', '1.2.3.4'));
    same('203.0.113.9', client_ip($config, '10.0.1.5', '1.2.3.4, 203.0.113.9'));
    same('203.0.113.9', client_ip($config, '10.0.1.5', '203.0.113.9, 10.0.0.2'));
    same('10.0.1.5', client_ip($config, '10.0.1.5', ''));
    same(client_ip($config, '2001:db8::1', ''), client_ip($config, '2001:db8::ffff', ''));
    truthy(ip_in_cidr('172.16.5.1', '172.16.0.0/12') && !ip_in_cidr('172.32.0.1', '172.16.0.0/12'), 'CIDR hesabı');
});

// --- address change ----------------------------------------------------------

test('Mevcut adres onaylamadan yeni adrese kod gitmez, kayıt değişmez', function () {
    $w = make_world();
    $id = $w->sealed('eski@example.com');
    $token = $w->login('eski@example.com');
    $w->pass('+61 seconds');
    $request = $w->post('change_start', ['new_email' => 'yeni@example.com'], $token)->body['request_id'];
    same([], $w->mail->to('yeni@example.com'));
    $approval = $w->mail->to('eski@example.com');
    truthy(str_contains(end($approval)->text, 'y***@example.com'), 'maskelenmiş yeni adres yok');
    $code = $w->lastCode('eski@example.com');
    same(400, $w->post('change_approve', ['request_id' => $request, 'code' => wrong($code)], $token)->status);
    same(400, $w->post('change_verify', ['request_id' => $request, 'code' => $code], $token)->status);
    same([], $w->mail->to('yeni@example.com'));
    // The same code is useless in another session of the same person.
    $other = $w->login('eski@example.com');
    same(400, $w->post('change_approve', ['request_id' => $request, 'code' => $code], $other)->status);
    same('eski@example.com', $w->capsule($id)['sender_email']);
});

test('Adres değişince Kendime alıcısı değişir, başkasının değişmez; oturumlar kapanır, bildirim gider', function () {
    $w = make_world();
    $self = $w->sealed('eski@example.com');
    $other = $w->sealed('eski@example.com', 'veli@example.com');
    $foreign = $w->sealed('ayse@example.com', 'eski@example.com');
    $second = $w->login('eski@example.com');
    $token = $w->login('eski@example.com');
    $w->pass('+61 seconds');
    $request = $w->post('change_start', ['new_email' => 'yeni@example.com'], $token)->body['request_id'];
    $request = $w->post('change_approve', ['request_id' => $request, 'code' => $w->lastCode('eski@example.com')], $token)->body['request_id'];
    same('eski@example.com', $w->capsule($self)['sender_email']);
    $code = $w->lastCode('yeni@example.com');

    // A letter in flight blocks the change without spending the code.
    run($w->app->db, "UPDATE capsules SET status = 'sending' WHERE id = ?", [$other]);
    same(409, $w->post('change_verify', ['request_id' => $request, 'code' => $code], $token)->status);
    same('eski@example.com', $w->capsule($self)['sender_email']);
    run($w->app->db, "UPDATE capsules SET status = 'failed' WHERE id = ?", [$other]);

    same(200, $w->post('change_verify', ['request_id' => $request, 'code' => $code], $token)->status);
    same(['yeni@example.com', 'yeni@example.com'], [$w->capsule($self)['sender_email'], $w->capsule($self)['recipient_email']]);
    same(['yeni@example.com', 'veli@example.com'], [$w->capsule($other)['sender_email'], $w->capsule($other)['recipient_email']]);
    same('eski@example.com', $w->capsule($foreign)['recipient_email']);
    same(401, $w->get('letters', $token)->status);
    same(401, $w->get('letters', $second)->status);
    $notice = $w->mail->to('eski@example.com');
    truthy(str_contains(end($notice)->subject, 'adresiniz değiştirildi'), 'bildirim yok');
});

// --- delivery ----------------------------------------------------------------

test('Atlanan cron sonrasında tarihi geçmiş mektup gider; 09:00 öncesi gitmez', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-12', "Merhaba <b>Veli</b> & \"dost\"\n{{sender}}");
    $w->now = new DateTimeImmutable('2030-03-20 05:59:00', new DateTimeZone('UTC'));
    same(0, deliver_due($w->app));
    same('sealed', $w->capsule($id)['status']);
    $w->pass('+1 minute');
    same(0, deliver_due($w->app));
    same('sent', $w->capsule($id)['status']);
    [$letter] = $w->mail->to('veli@example.com');
    same('ali@example.com', $letter->replyTo);
    same("letter-$id", $letter->idempotencyKey);
    truthy(str_contains($letter->text, "Merhaba <b>Veli</b> & \"dost\"\n{{sender}}"), 'düz metin bozulmuş');
    truthy(str_contains($letter->html, '&lt;b&gt;Veli&lt;/b&gt; &amp; &quot;dost&quot;') && !str_contains($letter->html, '<b>'), 'HTML kaçışlanmamış');
    truthy(str_contains($letter->text, '10 Mart 2030') && str_contains($letter->text, 'ali@example.com'), 'yazan veya tarih yok');
    same(0, deliver_due($w->app));
    same(1, count($w->mail->to('veli@example.com')));
});

test('Aynı anda çalışan iki send.php mektubu iki kez göndermez', function () {
    foreach (['send', 'claim'] as $mode) {
        $w = make_world();
        foreach (range(1, 6) as $i) {
            $w->sealed("g$i@example.com", "a$i@example.com", '2030-04-01');
        }
        $workers = array_map(fn () => start_php([__FILE__, '--worker', $mode], $w->env), range(1, 3));
        foreach ($workers as [$process, $pipe]) {
            stream_get_contents($pipe);
            same(0, proc_close($process), 'işçi çıkış kodu');
        }
        same(6, count(glob($w->dir . '/dev-mail/*.txt')), $mode);
        same(6, row($w->app->db, "SELECT COUNT(*) AS n FROM capsules WHERE status = 'sent'")['n'], $mode);
    }
});

test('Aynı anda başlayan migration tek kez çalışır', function () {
    $w = make_world();
    $dir = $w->dir . '/yeni';
    mkdir($dir);
    $workers = array_map(fn () => start_php([__FILE__, '--worker', 'migrate'], test_env($dir)), range(1, 3));
    foreach ($workers as [$process, $pipe]) {
        stream_get_contents($pipe);
        same(0, proc_close($process), 'migration çıkış kodu');
    }
    same(count(MIGRATIONS), schema_version(open_db("$dir/app.sqlite")));
});

test('Geçici hata 1, 6, 24, 72 saat sonra yinelenir; beşincide yazana bildirilir', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-11');
    $w->now = new DateTimeImmutable('2030-03-11 07:00:00', new DateTimeZone('UTC'));
    $w->mail->down = true;
    foreach ([1 => '+1 hour', 2 => '+6 hours', 3 => '+24 hours', 4 => '+72 hours'] as $attempt => $delay) {
        same(1, deliver_due($w->app), "deneme $attempt");
        same(['sealed', $attempt, $w->app->stamp($delay)], [$w->capsule($id)['status'], $w->capsule($id)['attempts'], $w->capsule($id)['next_attempt_at']]);
        $w->pass($delay);
        $w->pass('-1 second');
        same(0, deliver_due($w->app), 'erken deneme');
        $w->pass('+1 second');
    }
    // Delivery and the notice both fail: the notice is kept and retried a day later.
    same(2, deliver_due($w->app));
    same('failed', $w->capsule($id)['status']);
    $w->mail->down = false;
    $w->pass('+1 hour');
    $before = count($w->mail->sent);
    same(0, deliver_due($w->app));
    same($before, count($w->mail->sent));
    $w->pass('+1 day');
    same(0, deliver_due($w->app));
    $notices = $w->mail->to('ali@example.com');
    truthy(str_contains(end($notices)->subject, 'teslim edilemedi'), 'bildirim yok');
    same(0, deliver_due($w->app));
    same($before + 1, count($w->mail->sent));

    $token = $w->login('ali@example.com');
    same(200, $w->post('reschedule', ['id' => $id, 'deliver_on' => '2030-05-01'], $token)->status);
    same(['sealed', 0, null], [$w->capsule($id)['status'], $w->capsule($id)['attempts'], $w->capsule($id)['next_attempt_at']]);
    $w->now = new DateTimeImmutable('2030-05-01 07:00:00', new DateTimeZone('UTC'));
    same(0, deliver_due($w->app));
    same('sent', $w->capsule($id)['status']);
});

test('Yarım kalan sending kaydı bir saat sonra kurtarılır, sonsuza dek yinelenmez', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-11');
    $w->now = new DateTimeImmutable('2030-03-11 07:00:00', new DateTimeZone('UTC'));
    same($id, claim_due($w->app)['id']);
    same(null, claim_due($w->app));
    $w->pass('+59 minutes');
    deliver_due($w->app);
    same('sending', $w->capsule($id)['status']);
    $w->pass('+1 minute');
    deliver_due($w->app);
    same('sent', $w->capsule($id)['status']);

    $crash = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-12');
    $w->now = new DateTimeImmutable('2030-03-12 07:00:00', new DateTimeZone('UTC'));
    for ($i = 0; $i < 5; $i++) {
        same($crash, claim_due($w->app)['id'], "çökme $i");
        $w->pass('+1 hour');
        recover_interrupted($w->app);
    }
    same('failed', $w->capsule($crash)['status']);
});

// --- blocking ----------------------------------------------------------------

test('Engelleme: GET değiştirmez, POST engeller, engelli alıcıya mektup gitmez', function () {
    $w = make_world();
    $w->sealed('ali@example.com', 'veli@example.com', '2030-03-11');
    $later = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-13');
    $w->now = new DateTimeImmutable('2030-03-11 07:00:00', new DateTimeZone('UTC'));
    deliver_due($w->app);
    [$letter] = $w->mail->to('veli@example.com');
    truthy(preg_match('~https://mektup\.example\.com/api\.php\?action=block&token=([0-9a-f]{64})\b~', $letter->text, $m) === 1, 'bağlantı yok');
    truthy(!str_contains($m[0], 'veli'), 'URL içinde adres var');

    $page = handle($w->app, new Request('GET', 'block'));
    same(200, $page->status);
    truthy(str_contains($page->body, 'block-form'), 'onay sayfası yok');
    same(0, $w->count('recipient_blocks'));
    same(404, $w->post('block', ['token' => str_repeat('0', 64)])->status);
    same(200, $w->post('block', ['token' => $m[1]])->status);
    same(200, $w->post('block', ['token' => $m[1]])->status);

    $w->now = new DateTimeImmutable('2030-03-13 07:00:00', new DateTimeZone('UTC'));
    same(0, deliver_due($w->app));
    same(['failed', 0], [$w->capsule($later)['status'], $w->capsule($later)['attempts']]);
    same(1, count($w->mail->to('veli@example.com')));

    $request = $w->pending('ayse@example.com', 'veli@example.com');
    $before = $w->count('capsules');
    $error = rejects('recipient_unavailable', fn () => seal_letter($w->app, $request, $w->lastCode('ayse@example.com')));
    same('Bu adrese mektup gönderilemiyor.', $error->getMessage());
    same($before - 1, $w->count('capsules'));
    $w->login('veli@example.com');
});

// --- encryption --------------------------------------------------------------

test('Mektubun düz metni veritabanında ve loglarda bulunmaz', function () {
    $w = make_world();
    $log = $w->dir . '/php.log';
    $previous = ini_set('error_log', $log);
    $id = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-11', 'benzersizgizlimetin');
    $w->now = new DateTimeImmutable('2030-03-11 07:00:00', new DateTimeZone('UTC'));
    $w->mail->down = true;
    deliver_due($w->app);
    ini_set('error_log', (string) $previous);
    truthy(str_contains(file_get_contents($log), $id), 'hata loglanmamış');
    foreach (glob($w->dir . '/*') as $file) {
        if (is_file($file) && !str_ends_with($file, '.lock')) {
            truthy(!str_contains(file_get_contents($file), 'benzersizgizlimetin'), "düz metin bulundu: $file");
        }
    }
});

test('Değiştirilmiş veya başka mektuba taşınmış şifreli metin çözülmez', function () {
    $w = make_world();
    $capsule = $w->capsule($w->sealed('ali@example.com'));
    same('Merhaba gelecek', decrypt_body($w->app->config, $capsule));
    $flipped = $capsule;
    $flipped['body_encrypted'][30] = chr(ord($flipped['body_encrypted'][30]) ^ 1);
    foreach ([$flipped, ['id' => 'MK-2222-2222'] + $capsule, ['body_encrypted' => 'kısa'] + $capsule] as $bad) {
        try {
            decrypt_body($w->app->config, $bad);
        } catch (RuntimeException) {
            continue;
        }
        throw new Exception('bozuk metin çözüldü');
    }
});

test('Anahtar değişimi: eski mektup okunur; yanlış veya eksik anahtar başlatmaz', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com');
    $k1 = $w->env['ENCRYPTION_KEYS'];
    $k2 = 'k2:' . base64_encode(str_repeat('b', 32));
    $both = Config::fromEnv(['ENCRYPTION_KEYS' => "$k1,$k2", 'ACTIVE_KEY_ID' => 'k2'] + $w->env);
    migrate($both);
    same('Merhaba gelecek', decrypt_body($both, $w->capsule($id)));

    $bad = [
        ['HMAC_KEY' => base64_encode(str_repeat('x', 32))],
        ['ENCRYPTION_KEYS' => 'k1:' . base64_encode(str_repeat('x', 32))],
        ['ENCRYPTION_KEYS' => $k2, 'ACTIVE_KEY_ID' => 'k2'],
    ];
    foreach ($bad as $change) {
        try {
            migrate(Config::fromEnv($change + $w->env));
        } catch (ConfigError) {
            continue;
        }
        throw new Exception('yanlış anahtar kabul edildi: ' . implode(',', array_keys($change)));
    }
});

// --- maintenance and backup --------------------------------------------------

test('48 saat ve 30 gün silme kuralları', function () {
    $w = make_world();
    $w->pending('p@example.com');
    $sent = $w->sealed('ali@example.com', 'veli@example.com', '2030-03-11');
    $failed = $w->sealed('ali@example.com', 'ayse@example.com', '2031-01-01');
    $kept = $w->sealed('ali@example.com', 'can@example.com');
    run($w->app->db, "UPDATE capsules SET status = 'sent', sent_at = ? WHERE id = ?", [$w->app->stamp('+1 day'), $sent]);
    run($w->app->db, "UPDATE capsules SET status = 'failed', failed_at = ? WHERE id = ?", [$w->app->stamp('+1 day'), $failed]);
    $w->login('ali@example.com');
    $w->pass('+47 hours');
    same(0, maintain($w->app));
    same(4, $w->count('capsules'));
    same([0, 0], [$w->count('codes'), $w->count('sessions')]);
    $w->pass('+1 hour');
    maintain($w->app);
    same(3, $w->count('capsules'));
    same(0, $w->count('rate_events'));
    $w->pass('+28 days');
    maintain($w->app);
    same(3, $w->count('capsules'));
    $w->pass('+1 day');
    maintain($w->app);
    same([$kept], array_column(rows($w->app->db, 'SELECT id FROM capsules'), 'id'));
});

test('Yıllık hatırlatma kişi başına tek e-postadır ve yinelenmez', function () {
    $w = make_world();
    $a = $w->sealed('ali@example.com', null, '2035-01-01');
    $b = $w->sealed('ali@example.com', 'veli@example.com', '2036-01-01');
    $soon = $w->sealed('ali@example.com', 'ayse@example.com', '2031-03-20');
    $w->pass('+364 days');
    maintain($w->app);
    $count = fn () => count(array_filter($w->mail->to('ali@example.com'), fn ($m) => str_contains($m->subject, 'hâlâ kullanıyor')));
    same(0, $count());
    $w->pass('+2 days');
    $w->mail->down = true;
    same(1, maintain($w->app));
    $w->mail->down = false;
    same(0, maintain($w->app));
    maintain($w->app);
    same(1, $count());
    $mails = $w->mail->to('ali@example.com');
    $text = end($mails)->text;
    truthy(str_contains($text, $a) && str_contains($text, $b) && !str_contains($text, $soon), 'hatırlatma içeriği');
    $w->pass('+366 days');
    maintain($w->app);
    same(2, $count());
});

test('Yedek tutarlıdır, anahtarla açılır; 14 yedek tutulur; yanlış anahtar reddedilir', function () {
    $w = make_world();
    $id = $w->sealed('ali@example.com');
    mkdir($w->dir . '/backups');
    foreach (range(10, 29) as $day) {
        touch($w->dir . "/backups/app-202001$day-000000.sqlite");
    }
    $file = backup_database($w->app->config, $w->app->db);
    same(14, count(glob($w->dir . '/backups/*')));
    truthy(is_file($file), 'yeni yedek silinmiş');
    same(1, check_backup($w->app->config, $file));

    // Restore: the copy becomes the live database of a new installation.
    $restored = $w->dir . '/geri';
    mkdir($restored);
    copy($file, "$restored/app.sqlite");
    $config = Config::fromEnv(test_env($restored));
    migrate($config);
    same('Merhaba gelecek', decrypt_body($config, row(open_db($config->dbPath()), 'SELECT * FROM capsules WHERE id = ?', [$id])));

    try {
        check_backup(Config::fromEnv(['ENCRYPTION_KEYS' => 'k1:' . base64_encode(str_repeat('x', 32))] + $w->env), $file);
    } catch (ConfigError) {
        return;
    }
    throw new Exception('yanlış anahtar kabul edildi');
});

test('Yeni migration öncesinde yedek alınır; eski sürüm yeni şemada sağlıklı kalır', function () {
    $w = make_world();
    same(200, $w->get('health')->status);
    migrate($w->app->config, MIGRATIONS + [2 => 'ALTER TABLE capsules ADD COLUMN extra TEXT']);
    same(2, schema_version($w->app->db));
    same(1, count(glob($w->dir . '/backups/app-*.sqlite')));
    same(200, $w->get('health')->status);
    set_meta($w->app->db, 'schema_version', '0');
    same(503, $w->get('health')->status);
});

// --- configuration -----------------------------------------------------------

test('Üretim yapılandırması eksik veya güvensizse reddedilir', function () {
    $good = test_env('/data', ['APP_ENV' => 'production', 'MAIL_DRIVER' => 'http']);
    same('', config_error($good));
    foreach (['APP_NAME', 'APP_URL', 'SOURCE_URL', 'CONTROLLER_NAME', 'CONTROLLER_EMAIL', 'MAIL_DRIVER', 'MAIL_FROM', 'MAIL_API_KEY', 'ENCRYPTION_KEYS', 'ACTIVE_KEY_ID', 'HMAC_KEY', 'TRUSTED_PROXIES'] as $name) {
        truthy(str_contains(config_error([$name => ''] + $good), $name), "$name eksikken kabul edildi");
    }
    foreach ([['MAIL_DRIVER' => 'log'], ['APP_URL' => 'http://example.com'], ['APP_ENV' => ''], ['HMAC_KEY' => 'kisa'],
        ['ENCRYPTION_KEYS' => 'k1:kisa'], ['ACTIVE_KEY_ID' => 'yok'], ['TRUSTED_PROXIES' => '10.0.0.0/99'],
        ['HMAC_KEY' => base64_encode(str_repeat('a', 32))]] as $change) {
        truthy(config_error($change + $good) !== '', 'kabul edildi: ' . json_encode($change));
    }
    truthy(!str_contains(config_error(['ENCRYPTION_KEYS' => 'k1:gizlideger'] + $good), 'gizlideger'), 'hata iletisi anahtarı gösteriyor');
});

test('/data bağlı değilse veya geçici diskteyse reddedilir', function () {
    $volume = '512 500 8:1 /var/lib/docker/volumes/x/_data /data rw,relatime master:1 - ext4 /dev/sda1 rw';
    assert_persistent_mount('/data', "1 0 0:1 / / rw - overlay overlay rw\n$volume\n");
    foreach (["1 0 0:1 / / rw - overlay overlay rw\n", '5 1 0:9 / /data rw - tmpfs tmpfs rw', '5 1 0:9 / /data rw - nfs4 x:/y rw', '5 1 8:1 / /data/backups rw - ext4 /dev/sda1 rw'] as $info) {
        try {
            assert_persistent_mount('/data', $info);
        } catch (ConfigError) {
            continue;
        }
        throw new Exception("kabul edildi: $info");
    }
});

// --- real HTTP ---------------------------------------------------------------

test('Resend sürücüsü: istek biçimi, hata ve idempotency davranışı', function () {
    $w = make_world();
    file_put_contents($w->dir . '/stub.php', <<<'PHP'
        <?php
        $body = file_get_contents('php://input');
        file_put_contents(__DIR__ . '/request.json', json_encode(['headers' => array_change_key_case(getallheaders()), 'body' => json_decode($body, true)]));
        [$status, $name] = match ($_SERVER['REQUEST_URI']) {
            '/ok' => [200, null], '/dup' => [409, 'invalid_idempotent_request'], '/busy' => [409, 'concurrent_idempotent_requests'], default => [429, 'rate_limit_exceeded'],
        };
        http_response_code($status);
        echo json_encode($name === null ? ['id' => 'x'] : ['name' => $name, 'message' => 'veli@example.com']);
        PHP);
    $port = random_int(20000, 40000);
    [$server] = start_php(['-S', "127.0.0.1:$port", $w->dir . '/stub.php']);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $code, $text, 0.1); $i++) {
            usleep(50_000);
        }
        $send = fn (string $path, ?string $key = 'letter-1') => (new HttpMailer('gizli', 'Mektup <m@example.com>', "http://127.0.0.1:$port$path"))
            ->send(new Message('veli@example.com', 'Konu', 'metin', '<p>metin</p>', 'ali@example.com', $key));
        $send('/ok');
        $request = json_decode(file_get_contents($w->dir . '/request.json'), true);
        same(['from' => 'Mektup <m@example.com>', 'to' => ['veli@example.com'], 'subject' => 'Konu', 'text' => 'metin', 'html' => '<p>metin</p>', 'reply_to' => 'ali@example.com'], $request['body']);
        same(['Bearer gizli', 'letter-1'], [$request['headers']['authorization'], $request['headers']['idempotency-key']]);
        truthy(($request['headers']['user-agent'] ?? '') !== '', 'User-Agent yok');
        $send('/dup');
        foreach (['/busy' => 'x', '/limit' => 'x', '/dup' => null] as $path => $key) {
            try {
                $send($path, $key);
            } catch (MailError $e) {
                truthy(!str_contains($e->getMessage(), 'example.com'), 'hata iletisinde adres var');
                continue;
            }
            throw new Exception("$path hata vermedi");
        }
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
    try {
        $send('/ok');
    } catch (MailError) {
        return;
    }
    throw new Exception('kapalı servis hata vermedi');
});

test('api.php: çerez özellikleri ve genel hata yanıtı', function () {
    $w = make_world();
    $port = random_int(20000, 40000);
    [$server] = start_php(['-S', "127.0.0.1:$port", '-t', __DIR__ . '/../public'], $w->env);
    $call = function (string $method, string $query, array $data = []) use ($port): array {
        $curl = curl_init("http://127.0.0.1:$port/api.php?$query");
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Origin: https://mektup.example.com', 'Content-Type: application/json']]
            + ($method === 'POST' ? [CURLOPT_POSTFIELDS => json_encode($data)] : []));
        $raw = (string) curl_exec($curl);
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $raw, json_decode(explode("\r\n\r\n", $raw, 2)[1] ?? '', true)];
    };
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $code, $text, 0.1); $i++) {
            usleep(50_000);
        }
        same(200, $call('GET', 'action=health')[0]);
        [$status, , $json] = $call('POST', 'action=login', ['email' => 'ali@example.com']);
        same(200, $status);
        preg_match('/^\d{6}$/m', file_get_contents(glob($w->dir . '/dev-mail/*.txt')[0]), $m);
        [$status, $raw] = $call('POST', 'action=login_verify', ['request_id' => $json['request_id'], 'code' => $m[0]]);
        same(200, $status);
        truthy(preg_match('/^Set-Cookie: mektup_session=[0-9a-f]{64}; path=\/; secure; HttpOnly; SameSite=Strict\r?$/mi', $raw) === 1, 'çerez: ' . $raw);
        truthy(str_contains($raw, 'Cache-Control: no-store'), 'önbellek başlığı yok');
        run($w->app->db, 'DROP TABLE codes');
        [$status, $raw] = $call('POST', 'action=login', ['email' => 'ayse@example.com']);
        same(500, $status);
        truthy(!str_contains($raw, 'SQL') && !str_contains($raw, 'codes'), 'iç ayrıntı sızdı');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
});

// --- runner ------------------------------------------------------------------

$failed = $ran = 0;
if (preg_match('~^--part=(\d+)/(\d+)$~D', $argv[1] ?? '', $part)) {
    $index = 0;
    $tests = array_filter($tests, static function () use (&$index, $part) {
        return $index++ % (int) $part[2] === (int) $part[1] - 1;
    });
    unset($argv[1]);
}
ini_set('error_log', sys_get_temp_dir() . '/mektup-test.log');
foreach ($tests as $name => $body) {
    if (isset($argv[1]) && !str_contains($name, $argv[1])) {
        continue;
    }
    $ran++;
    try {
        $body();
        echo "  geçti  $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  KALDI  $name\n         {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
        foreach ($e->getTrace() as $frame) {
            if (($frame['file'] ?? '') === __FILE__) {
                echo "         satır {$frame['line']}\n";
            }
        }
    }
    gc_collect_cycles();
    foreach ($dirs as $dir) {
        try {
            remove_dir($dir);
        } catch (Throwable) {
            // Windows can hold a file briefly after a child process exits.
        }
    }
    $dirs = [];
}
echo "\n$ran test, $failed başarısız (PHP " . PHP_VERSION . ")\n";
exit($failed === 0 && $ran > 0 ? 0 : 1);
