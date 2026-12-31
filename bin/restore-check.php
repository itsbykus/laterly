<?php
declare(strict_types=1);

// php bin/restore-check.php [yedek dosyası]  (dosya verilmezse en yeni yedek)

require __DIR__ . '/../src/bootstrap.php';

run_cli(static function () use ($argv): int {
    $config = Config::fromEnv(getenv());
    $backups = glob($config->dataDir . '/backups/app-*.sqlite');
    sort($backups);
    $file = $argv[1] ?? end($backups);
    if ($file === false || !is_file($file)) {
        throw new ConfigError('Yedek dosyası bulunamadı.');
    }
    printf("%s: %d mektup açıldı, yedek sağlam.\n", basename($file), check_backup($config, $file));
    return 0;
});
