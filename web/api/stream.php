<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

// The async client submits once, then reads progress with short independent requests.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' || ($_GET['background'] ?? '') === '1') {
    \App\Http::run(static function (): void {
        \App\Auth::requireLogin();
        $jobs = new \App\GenerationJobs();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $chat = $_GET['chat_id'] ?? null;
            $id = $_GET['request_id'] ?? null;
            $after = filter_var($_GET['after'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
            if (!is_string($chat) || !is_string($id) || $after === false) throw new \App\ApiException('任务查询参数无效。', 422);
            \App\Http::json(['ok'=>true] + $jobs->read($chat, $id, $after));
        }
        \App\Http::requireMethod('POST');
        \App\Auth::requireCsrf();
        \App\Http::json(['ok'=>true, 'job'=>$jobs->submit(\App\Http::payload())], 202);
    });
}

$started = false;
$answer = '';
$repo = null;
$chatId = '';
$requestId = '';
$saved = false;

try {
    \App\Http::requireMethod('POST');
    \App\Auth::requireLogin();
    \App\Auth::requireCsrf();
    $data = \App\Http::payload();
    $requestId = (string) ($data['request_id'] ?? '');
    \App\StreamCancellation::validateId($requestId);
    $repo = new \App\ChatRepository();
    $relay = new \App\RelayClient();
    $prepared = \App\ChatSubmission::prepareInput($data, $repo,$requestId);
    $chatId = $prepared['chat_id'];

    // PHP sessions are locking by default; release before the long-lived response.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    \App\StreamOutput::start();
    $started = true;
    \App\StreamOutput::send('start', ['request_id' => $requestId]);

    $shouldStop=static fn(): bool => connection_aborted() !== 0 || \App\StreamCancellation::isMarked($chatId, $requestId);
    $context=(new \App\ContextManager($repo,$relay))->build(
        $chatId,$prepared['model'],$prepared['message_id'],
        static function(array $event):void { \App\StreamOutput::send('context',$event); },$shouldStop
    );
    if ($context['stopped']) {
        \App\StreamOutput::send('done',['status'=>'stopped','saved'=>false]);
        return;
    }
    $stopped = (new \App\ChatAgent($chatId, $requestId,$relay))->run(
        $prepared['model'],
        $context['messages'],
        static function (string $delta) use (&$answer): void {
            $answer .= $delta;
            \App\StreamOutput::send('delta', ['text' => $delta]);
        },
        static function (array $event): void { \App\StreamOutput::send('tool', $event); },
        $shouldStop,
        $prepared['reasoning_effort'],
        static function(array $event):void { \App\StreamOutput::send('context',$event); },
        $prepared['message_id']
    );
    $saved = \App\AssistantReply::save($repo, $chatId, $requestId, $answer);
    \App\StreamOutput::send('done', ['status' => $stopped ? 'stopped' : 'completed', 'saved' => $saved]);
} catch (\Throwable $e) {
    if (!$started) {
        if($chatId!==''&&$requestId!=='')\App\StreamCancellation::clear($chatId,$requestId);
        if ($e instanceof \App\ApiException) {
            \App\Http::json(['ok' => false, 'error' => $e->getMessage()], $e->httpStatus);
        }
        error_log('[AI-WEB] stream setup: ' . $e::class . ' ' . $e->getMessage());
        \App\Http::json(['ok' => false, 'error' => '启动流式请求失败，请查看服务器日志。'], 500);
    }
    if ($repo !== null && $chatId !== '' && !$saved) {
        try { $saved = \App\AssistantReply::save($repo, $chatId, $requestId, $answer); }
        catch (\Throwable $dbError) { error_log('[AI-WEB] stream save: ' . $dbError->getMessage()); }
    }
    $publicMessage = $e instanceof \App\ApiException
        ? $e->getMessage()
        : '流式生成异常，请检查服务器日志。';
    if (!($e instanceof \App\ApiException)) error_log('[AI-WEB] stream: ' . $e::class . ' ' . $e->getMessage());
    \App\StreamOutput::send('error', ['message' => $publicMessage]);
    \App\StreamOutput::send('done', ['status' => 'error', 'saved' => $saved]);
} finally {
    if ($chatId !== '' && $requestId !== '') \App\StreamCancellation::clear($chatId, $requestId);
}
