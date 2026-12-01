<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function():void{
    \App\Auth::requireLogin();
    if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
        $chatId=$_GET['chat_id']??'';if(!is_string($chatId))throw new \App\ApiException('对话 ID 无效。');
        \App\Http::json(['ok'=>true,'chat_id'=>$chatId]+(new \App\ChatMemory($chatId))->read());
    }
    \App\Http::requireMethod('POST');\App\Auth::requireCsrf();$data=\App\Http::payload();
    if(array_diff(array_keys($data),['chat_id','content','revision']))throw new \App\ApiException('记忆请求包含未允许的字段。');
    foreach(['chat_id','content','revision'] as $key)if(!isset($data[$key])||!is_string($data[$key]))throw new \App\ApiException('记忆参数无效。');
    $result=(new \App\ChatMemory($data['chat_id']))->write($data['content'],$data['revision']);
    \App\Http::json(['ok'=>true,'chat_id'=>$data['chat_id']]+$result);
});
