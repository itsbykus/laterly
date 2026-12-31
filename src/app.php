<?php
declare(strict_types=1);

/** An error whose message is safe to show to the visitor. */
final class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}

final class App
{
    public function __construct(
        public readonly Config $config,
        public readonly PDO $db,
        public readonly Mailer $mailer,
        private readonly Closure $clock,
    ) {}

    public static function fromEnv(): self
    {
        $config = Config::fromEnv(getenv());
        return new self(
            $config,
            open_db($config->dbPath()),
            make_mailer($config),
            static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
    }

    /** UTC timestamp in a format that sorts as text. */
    public function stamp(string $modify = 'now'): string
    {
        return ($this->clock)()->modify($modify)->format('Y-m-d\TH:i:s\Z');
    }

    public function local(string $modify = 'now'): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(istanbul())->modify($modify);
    }

    public function today(string $modify = 'now'): string
    {
        return $this->local($modify)->format('Y-m-d');
    }
}

function istanbul(): DateTimeZone
{
    return new DateTimeZone('Europe/Istanbul');
}

/** "2032-01-05" or a UTC timestamp => "5 Ocak 2032" */
function turkish_date(string $value): string
{
    $months = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    $date = strlen($value) === 10
        ? new DateTimeImmutable($value)
        : (new DateTimeImmutable($value))->setTimezone(istanbul());
    return $date->format('j ') . $months[(int) $date->format('n') - 1] . $date->format(' Y');
}

function log_error(string $context, Throwable $e): void
{
    error_log(sprintf('%s: %s: %s (%s:%d)', $context, $e::class, $e->getMessage(), basename($e->getFile()), $e->getLine()));
}

/** Runs a bin/ script body and turns any failure into a non-zero exit code. */
function run_cli(callable $work): never
{
    try {
        exit($work());
    } catch (Throwable $e) {
        fwrite(STDERR, $e instanceof ConfigError
            ? $e->getMessage() . "\n"
            : sprintf("HATA: %s (%s:%d)\n", $e->getMessage(), basename($e->getFile()), $e->getLine()));
        exit(1);
    }
}
