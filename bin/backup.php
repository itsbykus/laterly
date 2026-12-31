<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

run_cli(static function (): int {
    $config = Config::fromEnv(getenv());
    echo 'Yedek alındı: ' . backup_database($config, open_db($config->dbPath())) . "\n";
    return 0;
});
