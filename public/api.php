<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$secure = true;
try {
    $app = App::fromEnv();
    $secure = str_starts_with($app->config->appUrl, 'https://');
    $response = handle($app, new Request(
        $_SERVER['REQUEST_METHOD'],
        $action,
        (string) file_get_contents('php://input'),
        $_SERVER['HTTP_ORIGIN'] ?? '',
        $_SERVER['CONTENT_TYPE'] ?? '',
        client_ip($app->config, $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
        is_string($_COOKIE[SESSION_COOKIE] ?? null) ? $_COOKIE[SESSION_COOKIE] : '',
    ));
} catch (Throwable $e) {
    log_error('Beklenmeyen hata', $e);
    $response = new Response($action === 'health' ? 503 : 500, [
        'error' => 'server_error',
        'message' => 'Beklenmeyen bir hata oluştu. Biraz sonra yeniden deneyin.',
    ]);
}

http_response_code($response->status);
header('Cache-Control: no-store');
if ($response->cookie !== null) {
    setcookie(SESSION_COOKIE, $response->cookie, [
        'expires' => $response->cookie === '' ? 1 : 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}
if (is_array($response->body)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} else {
    header('Content-Type: text/html; charset=utf-8');
    echo $response->body;
}
