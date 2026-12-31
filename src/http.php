<?php
declare(strict_types=1);

const SESSION_COOKIE = 'mektup_session';

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $action,
        public readonly string $body = '',
        public readonly string $origin = '',
        public readonly string $contentType = '',
        public readonly string $ip = '127.0.0.1',
        public readonly string $token = '',
    ) {}
}

final class Response
{
    /** @param ?string $cookie new session token, '' to clear it, null to leave it alone */
    public function __construct(
        public readonly int $status,
        public readonly array|string $body,
        public readonly ?string $cookie = null,
    ) {}
}

function handle(App $app, Request $request): Response
{
    try {
        return match ($request->method) {
            'GET' => handle_get($app, $request),
            'POST' => handle_post($app, $request),
            default => throw new ApiError(405, 'method_not_allowed', 'Bu istek türü desteklenmiyor.'),
        };
    } catch (ApiError $e) {
        return new Response($e->status, ['error' => $e->error, 'message' => $e->getMessage()] + $e->extra, $e->status === 401 ? '' : null);
    }
}

function handle_get(App $app, Request $request): Response
{
    switch ($request->action) {
        case 'health':
            return is_healthy($app->db) ? new Response(200, ['ok' => true]) : new Response(503, ['ok' => false]);
        case 'config':
            return new Response(200, [
                'app_name' => $app->config->appName,
                'source_url' => $app->config->sourceUrl,
                'controller_name' => $app->config->controllerName,
                'controller_email' => $app->config->controllerEmail,
                'backup_keep' => $app->config->backupKeep,
            ]);
        case 'letters':
            $session = require_session($app, $request->token);
            return new Response(200, ['email' => $session['email'], 'letters' => list_letters($app, $session['email'])]);
        case 'block':
            // Changes nothing: mail scanners open every link they see.
            return new Response(200, file_get_contents(__DIR__ . '/../templates/block.html'));
        default:
            throw new ApiError(404, 'not_found', 'Böyle bir işlem yok.');
    }
}

function handle_post(App $app, Request $request): Response
{
    if (!hash_equals($app->config->appUrl, $request->origin)) {
        throw new ApiError(403, 'bad_origin', 'İstek bu siteden gelmedi.');
    }
    if (strtolower(trim(explode(';', $request->contentType)[0])) !== 'application/json') {
        throw new ApiError(415, 'bad_content_type', 'İstek JSON olmalı.');
    }
    $input = json_decode($request->body, true, 4);
    if (!is_array($input)) {
        throw new ApiError(400, 'bad_json', 'İstek okunamadı.');
    }
    $text = static function (string $key) use ($input): string {
        $value = $input[$key] ?? '';
        return is_string($value) ? $value : throw new ApiError(400, 'bad_json', 'İstek okunamadı.');
    };
    $session = static fn (): array => require_session($app, $request->token);

    switch ($request->action) {
        case 'create':
            return new Response(200, ['request_id' => create_letter(
                $app, $request->ip, $text('body'), $text('deliver_on'), $text('sender_email'),
                ($input['to_self'] ?? false) === true ? null : $text('recipient_email'),
            )]);
        case 'seal':
            return new Response(200, seal_letter($app, $text('request_id'), $text('code')));
        case 'resend':
            return new Response(200, ['request_id' => resend_code($app, $request->ip, $text('request_id'), $request->token)]);
        case 'login':
            return new Response(200, ['request_id' => start_login($app, $request->ip, $text('email'))]);
        case 'login_verify':
            $login = finish_login($app, $text('request_id'), $text('code'));
            return new Response(200, ['email' => $login['email']], $login['token']);
        case 'logout':
            run($app->db, 'DELETE FROM sessions WHERE token_hash = ?', [digest($app->config, 'session', $request->token)]);
            return new Response(200, ['ok' => true], '');
        case 'reschedule':
            reschedule_letter($app, $session()['email'], $text('id'), $text('deliver_on'));
            return new Response(200, ['ok' => true]);
        case 'cancel':
            cancel_letter($app, $session()['email'], $text('id'));
            return new Response(200, ['ok' => true]);
        case 'change_start':
            return new Response(200, ['request_id' => start_address_change($app, $request->ip, $session(), $text('new_email'))]);
        case 'change_approve':
            return new Response(200, ['request_id' => approve_address_change($app, $request->ip, $session(), $text('request_id'), $text('code'))]);
        case 'change_verify':
            finish_address_change($app, $session(), $text('request_id'), $text('code'));
            return new Response(200, ['ok' => true], '');
        case 'block':
            block_recipient($app, $text('token'));
            return new Response(200, ['ok' => true]);
        default:
            throw new ApiError(404, 'not_found', 'Böyle bir işlem yok.');
    }
}
