<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// Letter text must never reach a log through a stack trace.
ini_set('zend.exception_ignore_args', '1');
date_default_timezone_set('UTC');
umask(0077);

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    if ($level === E_DEPRECATED || $level === E_USER_DEPRECATED) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

require __DIR__ . '/config.php';
require __DIR__ . '/db.php';
require __DIR__ . '/crypto.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/app.php';
require __DIR__ . '/security.php';
require __DIR__ . '/codes.php';
require __DIR__ . '/letters.php';
require __DIR__ . '/delivery.php';
require __DIR__ . '/http.php';
