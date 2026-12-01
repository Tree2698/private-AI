<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\')){$p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p;}});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['max_file_mb'=>48,'account_storage_bytes'=>100]);
require __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$count=0;$check=static function(bool $ok,string $name)use(&$count):void{if(!$ok)throw new RuntimeException($name);$count++;};
$check(class_exists(\App\AccountStorage::class),'Account storage service exists');
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$message=$repo->addMessage($chat,'user','Keep this text');$otherChat=null;
$file=static function(string $name,int $size,int $mtime)use($chat,$message,$db):array{
    $f=['id'=>bin2hex(random_bytes(16)),'chat_id'=>$chat,'filename'=>$name];$f['saved_name']=$f['id'].'.txt';
    $path=\App\ConversationWorkspace::attachmentPath($f);file_put_contents($path,str_repeat('a',$size));touch($path,$mtime);
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$f['id'],$chat,$message,$name,$f['saved_name'],'text/plain',$size,time()]);return $f;
};
try{
    $a=$file('new-upload-old-modified.txt',40,1000);$b=$file('old-upload-new-modified.txt',40,2000);
    $storage=new \App\AccountStorage();$summary=$storage->listing();
    $check($summary['used_bytes']===80&&$summary['limit_bytes']===100,'Combined file usage and configured quota');
    $check($summary['files'][0]['id']===$b['id']&&$summary['files'][1]['modified_at']===1000,'List uses real modification time, not upload date');
    $db->exec('BEGIN IMMEDIATE');$staged=$storage->makeRoom(20);$db->exec('COMMIT');\App\FileRemoval::finishAll($staged);
    $check(count($staged)===0&&is_file(\App\ConversationWorkspace::attachmentPath($a)),'Exact quota does not remove files');
    $db->exec('BEGIN IMMEDIATE');$staged=$storage->makeRoom(21);
    $check(count($staged)===1&&!is_file(\App\ConversationWorkspace::attachmentPath($a)),'Oldest modified file stages first');
    \App\FileRemoval::restoreAll($staged);$db->exec('ROLLBACK');
    $check(is_file(\App\ConversationWorkspace::attachmentPath($a))&&(new \App\ChatRepository())->getAttachment($a['id'])['id']===$a['id'],'Failed publish restores bytes and metadata');
    $db->exec('BEGIN IMMEDIATE');$staged=$storage->makeRoom(21);$db->exec('COMMIT');\App\FileRemoval::recover();
    $check(!is_file(\App\ConversationWorkspace::attachmentPath($a))&&is_file(\App\ConversationWorkspace::attachmentPath($b)),'Committed deletion recovers and newer file remains');
    $check($repo->messageList($chat)[0]['content']==='Keep this text','Eviction preserves chat text');
    $before=$storage->listing()['used_bytes'];
    try{$db->exec('BEGIN IMMEDIATE');$storage->makeRoom(101);throw new RuntimeException('Oversized reservation accepted');}catch(\App\ApiException $e){$db->exec('ROLLBACK');$check($e->httpStatus===413&&$storage->listing()['used_bytes']===$before,'Impossible reservation deletes nothing');}
    $old=$_SESSION;\App\Auth::register('storage_fixture_other','storage-fixture-password');$otherChat=(new \App\ChatRepository())->create()['id'];
    $check((new \App\AccountStorage())->listing()['used_bytes']===0,'Another account has independent usage');
    try{(new \App\AccountStorage())->delete('upload',$b['id']);throw new RuntimeException('Cross-account deletion accepted');}catch(\App\ApiException $e){$check($e->httpStatus===404,'Cross-account deletion rejected');}
    $_SESSION=$old;
    $db->exec('BEGIN IMMEDIATE');$staged=$storage->makeRoom(70);$db->exec('ROLLBACK');\App\FileRemoval::recover();
    $check(is_file(\App\ConversationWorkspace::attachmentPath($b)),'Process interruption before commit restores staged original');
    \App\StreamCancellation::begin($chat,str_repeat('f',32));
    try{$storage->delete('upload',$b['id']);throw new RuntimeException('Busy file deleted');}catch(\App\ApiException $e){$check($e->httpStatus===409,'Files used by an active generation are protected');}
    finally{\App\StreamCancellation::clear($chat,str_repeat('f',32));}
    $oldest=$file('old-used-chat.txt',40,500);
    \App\StreamCancellation::begin($chat,str_repeat('e',32));
    try{
        $fresh=(new \App\ArtifactRepository())->create($chat,str_repeat('e',32),'fresh.txt','text/plain',static fn($p)=>file_put_contents($p,str_repeat('x',30)));
        $check(!is_file(\App\ConversationWorkspace::attachmentPath($oldest))&&is_file(\App\ConversationWorkspace::attachmentPath($b)),'Current generation evicts older same-chat files without deleting protected recent input');
        $check($storage->listing()['used_bytes']===70,'Current generation stays within account quota');
    }finally{\App\StreamCancellation::clear($chat,str_repeat('e',32));}
    $storage->delete('artifact',$fresh['id']);
    $storage->delete('upload',$b['id']);$check($storage->listing()['used_bytes']===0,'Sent upload can be individually deleted');
    $g=(new \App\ArtifactRepository())->create($chat,str_repeat('e',32),'output.txt','text/plain',static fn($p)=>file_put_contents($p,str_repeat('b',60)));
    $check($storage->listing()['used_bytes']===60&&$storage->listing()['files'][0]['source']==='artifact','Generated files count in the same account quota');
    $storage->delete('artifact',$g['id']);$check($storage->listing()['used_bytes']===0,'Generated file deletion frees quota');
    (new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['account_storage_bytes'=>2147483648]);
    $check((new \App\AccountStorage())->listing()['limit_bytes']===2147483648,'Production account limit is 2 GiB');
    $boundary=$file('boundary.txt',2,900);
    $db->exec('BEGIN IMMEDIATE');$atLimit=$storage->makeRoom(2147483646);$db->exec('COMMIT');\App\FileRemoval::finishAll($atLimit);
    $check(is_file(\App\ConversationWorkspace::attachmentPath($boundary)),'Exactly 2 GiB remains within quota without allocating gigabytes');
    $db->exec('BEGIN IMMEDIATE');$overLimit=$storage->makeRoom(2147483647);$db->exec('COMMIT');\App\FileRemoval::finishAll($overLimit);
    $check(!is_file(\App\ConversationWorkspace::attachmentPath($boundary)),'One byte beyond 2 GiB evicts the oldest file');
}finally{\App\FileRemoval::recover();$repo->delete($chat);if($otherChat){$old=$_SESSION;\App\Auth::login('storage_fixture_other','storage-fixture-password');(new \App\ChatRepository())->delete($otherChat);$_SESSION=$old;}if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
echo "AccountStorageTest: $count checks OK\n";
