<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Http::requireMethod('POST');
    \App\Auth::requireCsrf();
    $body = \App\Http::payload();
    $action = (string) ($body['action'] ?? '');
    if ($action === 'login' || $action === 'register') {
        if (array_diff(array_keys($body),['action','username','password'])
            || !is_string($body['username']??null) || !is_string($body['password']??null)) {
            throw new \App\ApiException('用户名或密码格式无效。',422);
        }
        if ($action==='login') \App\Auth::login($body['username'],$body['password']);
        else \App\Auth::register($body['username'],$body['password']);
        \App\Http::json(['ok' => true]);
    }
    if ($action === 'logout') {
        \App\Auth::requireLogin();
        \App\Auth::logout();
        \App\Http::json(['ok' => true]);
    }
    throw new \App\ApiException('未知操作。');
});
