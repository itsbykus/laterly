<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

run_cli(static function (): int {
    $errors = maintain(App::fromEnv());
    if ($errors === null) {
        echo "Bakım zaten çalışıyor.\n";
        return 0;
    }
    echo $errors === 0 ? "Bakım tamam.\n" : "Bakım bitti; $errors hatırlatma gönderilemedi.\n";
    return $errors === 0 ? 0 : 1;
});
