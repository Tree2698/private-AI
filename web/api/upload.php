<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Auth::requireLogin();
    \App\Http::requireMethod('POST');
    \App\Auth::requireCsrf();
    if(($_POST['action']??'')==='upload_chunk'){
        $offset=filter_var($_POST['offset']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>48*1024*1024]]);
        if($offset===false)throw new \App\ApiException('上传偏移无效。');
        \App\Http::json((new \App\ChunkedUpload())->chunk((string)($_POST['transfer_id']??''),$offset,$_FILES['file']??[]));
    }
    if (isset($_FILES['file'])) {
        $chatId = (string) ($_POST['chat_id'] ?? '');
        \App\Http::json(['ok' => true, 'file' => (new \App\FileService())->upload($chatId, $_FILES['file'])]);
    }
    $data = \App\Http::payload();
    $action=$data['action']??'';
    if($action==='upload_start'){
        if(!is_string($data['chat_id']??null)||!is_string($data['filename']??null)||!is_int($data['size_bytes']??null))throw new \App\ApiException('上传参数无效。');
        \App\Http::json((new \App\ChunkedUpload())->start($data['chat_id'],$data['filename'],$data['size_bytes']));
    }
    if(in_array($action,['upload_finish','upload_abort'],true)){
        if(!is_string($data['transfer_id']??null))throw new \App\ApiException('上传任务 ID 无效。');
        $transfer=new \App\ChunkedUpload();
        \App\Http::json($action==='upload_finish'?$transfer->finish($data['transfer_id']):$transfer->abort($data['transfer_id']));
    }
    if (($data['action'] ?? '') === 'discard') {
        (new \App\ChatRepository())->discard((string) ($data['file_id'] ?? ''));
        \App\Http::json(['ok' => true]);
    }
    throw new \App\ApiException('请选择要上传的文件。');
});
