<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Auth::requireLogin();
    $repo = new \App\ChatRepository();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        \App\Http::json(['ok' => true, 'chats' => $repo->list()]);
    }
    \App\Http::requireMethod('POST');
    \App\Auth::requireCsrf();
    $body = \App\Http::payload();
    if (($body['action'] ?? '') === 'create') {
        \App\Http::json(['ok' => true, 'chat' => $repo->create()]);
    }
    if (($body['action'] ?? '') === 'delete') {
        $repo->delete((string) ($body['chat_id'] ?? ''));
        \App\Http::json(['ok' => true]);
    }
    throw new \App\ApiException('未知操作。');
});
