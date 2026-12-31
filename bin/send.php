<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

run_cli(static function (): int {
    $app = App::fromEnv();
    $errors = deliver_due($app);
    if ($errors === null) {
        echo "Teslimat zaten çalışıyor.\n";
        return 0;
    }
    if ($errors > 0) {
        fwrite(STDERR, "$errors gönderim hatası oluştu; ayrıntılar logda.\n");
        return 1;
    }
    if ($app->config->heartbeatUrl !== '') {
        $curl = curl_init($app->config->heartbeatUrl);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) >= 400) {
            fwrite(STDERR, "Heartbeat adresine ulaşılamadı.\n");
        }
    }
    echo "Teslimat tamam.\n";
    return 0;
});
