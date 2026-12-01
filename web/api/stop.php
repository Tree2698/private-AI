<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Http::requireMethod('POST');
    \App\Auth::requireLogin();
    \App\Auth::requireCsrf();
    $data = \App\Http::payload();
    $chatId = (string) ($data['chat_id'] ?? '');
    $requestId = (string) ($data['request_id'] ?? '');
    (new \App\ChatRepository())->ensure($chatId);
    if (($data['background'] ?? false) === true) (new \App\GenerationJobs())->stop($chatId, $requestId);
    else \App\StreamCancellation::mark($chatId, $requestId);
    \App\Http::json(['ok' => true]);
});
