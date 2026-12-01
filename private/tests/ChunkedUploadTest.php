<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['max_file_mb'=>48]);
require __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$service=new \App\ChunkedUpload();$count=0;
$check=static function(bool $ok,string $name)use(&$count):void{if(!$ok)throw new RuntimeException($name);$count++;};
$reject=static function(callable $fn,int $status,string $name)use($check):void{try{$fn();throw new RuntimeException($name);}catch(\App\ApiException $e){$check($e->httpStatus===$status,$name);}};
try{
    $reject(static fn()=>$service->start($chat,'x.txt',48*1024*1024+1),413,'File limit checked before reserving space');
    $reject(static fn()=>$service->start($chat,'x.exe',1),422,'Disallowed extension rejected');
    $first=$service->start($chat,'report.docx',48*1024*1024);
    $check($first['chunk_size']===2097152,'Fixed bounded chunk size');
    $reject(static fn()=>$service->finish($first['transfer_id']),409,'Incomplete transfer cannot be published');
    $reject(static fn()=>$service->abort('../config/app.php'),404,'Transfer IDs cannot contain paths');
    $second=$service->start($chat,'notes.txt',10);
    $reject(static fn()=>$service->start($chat,'third.txt',1),429,'At most two partial uploads per conversation');
    $old=$_SESSION;
    \App\Auth::register('chunk_fixture_user','chunk-fixture-password');
    $reject(static fn()=>$service->finish($first['transfer_id']),404,'Another account cannot finalize a transfer');
    $reject(static fn()=>$service->abort($first['transfer_id']),404,'Another account cannot cancel a transfer');
    $reject(static fn()=>$service->start($chat,'stolen.txt',1),404,'Another account cannot reserve space in this chat');
    $_SESSION=$old;
    $path=\App\ChunkedUpload::path($chat,$first['transfer_id']);file_put_contents($path,'partial');
    $db->prepare('UPDATE upload_transfers SET updated_at=? WHERE id=?')->execute([time()-3700,$first['transfer_id']]);
    $third=$service->start($chat,'third.txt',1);
    $check(!is_file($path),'Expired partial data removed within the checked chat path');
    $service->abort($second['transfer_id']);$service->abort($third['transfer_id']);
    $check((int)$db->query('SELECT COUNT(*) FROM upload_transfers')->fetchColumn()===0,'Abort removes pending transfer metadata');
    echo "ChunkedUploadTest: $count checks OK\n";
}finally{$repo->delete($chat);if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
