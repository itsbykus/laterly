<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

run_cli(static function (): int {
    $config = Config::fromEnv(getenv());
    if ($config->isProduction()) {
        assert_persistent_mount($config->dataDir, file_get_contents('/proc/self/mountinfo'));
    }
    migrate($config);
    echo "Veritabanı hazır.\n";
    return 0;
});
