<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';
\App\Http::run(static function():void{
    \App\Auth::requireLogin();$storage=new \App\AccountStorage();
    if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
        $page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
        $query=$_GET['query']??'';$source=$_GET['source']??'all';$chat=$_GET['chat_id']??'';
        if($page===false||!is_string($query)||!is_string($source)||!is_string($chat))throw new \App\ApiException('文件列表参数无效。');
        \App\Http::json(['ok'=>true]+$storage->listing($page,$query,$source,$chat));
    }
    \App\Http::requireMethod('POST');\App\Auth::requireCsrf();$data=\App\Http::payload();
    if(($data['action']??'')==='delete'){
        if(!is_string($data['source']??null)||!is_string($data['id']??null))throw new \App\ApiException('文件标识无效。',404);
        $storage->delete($data['source'],$data['id']);\App\Http::json(['ok'=>true]);
    }
    if(($data['action']??'')==='enforce'){
        $removed=0;$deferred=false;
        try{$removed=$storage->enforce();}catch(\App\ApiException $e){if($e->httpStatus!==409)throw $e;$deferred=true;}
        \App\Http::json(['ok'=>true,'removed_files'=>$removed,'cleanup_deferred'=>$deferred]+$storage->listing());
    }
    throw new \App\ApiException('文件操作无效。');
});
