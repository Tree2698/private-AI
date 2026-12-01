<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Auth::requireLogin();
    $repo = new \App\ChatRepository();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $id = (string) ($_GET['chat_id'] ?? '');
        $messages = $repo->messageList($id);
        $toolHistory = (new \App\GenerationJobs())->toolHistory($id);
        foreach ($messages as &$msg) {
            if (isset($toolHistory[$msg['id']])) $msg['tool_steps'] = $toolHistory[$msg['id']];
            foreach ($msg['attachments'] as &$file) unset($file['saved_name'], $file['extracted_text']);
            unset($file);
        }
        unset($msg);
        \App\Http::json(['ok' => true, 'messages' => $messages]);
    }
    \App\Http::requireMethod('POST');
    \App\Auth::requireCsrf();
    $relay=new \App\RelayClient();
    $requestId=bin2hex(random_bytes(16));
    $prepared = \App\ChatSubmission::prepareInput(\App\Http::payload(), $repo,$requestId);
    $chatId = $prepared['chat_id'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $answer = '';
    try{
    $context=(new \App\ContextManager($repo,$relay))->build($chatId,$prepared['model'],$prepared['message_id'],null,static fn():bool=>connection_aborted()!==0);
    if ($context['stopped']) {\App\StreamCancellation::clear($chatId,$requestId);\App\Http::json(['ok'=>true,'answer'=>'','status'=>'stopped','context_compressed'=>$context['compressed']]);}
    $compressedDuringTools=false;
    try {
        (new \App\ChatAgent($chatId, $requestId,$relay))->run($prepared['model'], $context['messages'],
            static function(string $s) use (&$answer): void { $answer .= $s; }, static function(array $e): void {},
            static fn(): bool => connection_aborted() !== 0, $prepared['reasoning_effort'],
            static function(array $event)use(&$compressedDuringTools):void{if(($event['status']??'')==='done')$compressedDuringTools=true;},
            $prepared['message_id']);
    } finally { \App\AssistantReply::save($repo, $chatId, $requestId, $answer); }
    }finally{\App\StreamCancellation::clear($chatId,$requestId);}
    \App\Http::json(['ok' => true, 'answer' => $answer, 'context_compressed'=>$context['compressed']||$compressedDuringTools]);
});
