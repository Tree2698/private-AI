<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
if(PHP_OS_FAMILY!=='Windows'){echo "ConversationFailureSafetyTest: Windows-specific locks skipped\n";exit;}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$root=\App\ConversationWorkspace::folder($chat);$legacy=null;$process=null;$pipes=[];
function lockFile(string $path,?string $other=null,string $share='None'):array{
    $pwsh=getenv('LOCALAPPDATA').'/Programs/CodexTools/PowerShell/7.6.5/pwsh.exe';
    $args=[$pwsh,'-NoLogo','-NoProfile','-File',__DIR__.'/fixtures/hold-storage-file.ps1','-Path',$path,'-Share',$share];if($other!==null){$args[]='-Other';$args[]=$other;}
    $p=proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$io);if(!is_resource($p)||trim((string)fgets($io[1]))!=='READY')throw new RuntimeException('Lock fixture failed');return [$p,$io];
}
try{
    if(($argv[1]??'delete')==='delete'){
        file_put_contents($root.'/memory.md','MEMORY_MUST_SURVIVE');file_put_contents($root.'/workspace/notes.md','LOCKED_DRAFT');
        [$process,$pipes]=lockFile($root.'/workspace/notes.md');$error=null;try{$repo->delete($chat);}catch(\App\ApiException $e){$error=$e;}
        $exists=(bool)$db->query("SELECT 1 FROM chats WHERE id='$chat'")->fetchColumn();
        if($exists&&(!is_file($root.'/memory.md')||file_get_contents($root.'/memory.md')!=='MEMORY_MUST_SURVIVE'||!is_file($root.'/chat.json')))throw new RuntimeException('Failed deletion must preserve all memory and metadata bytes');
        if($exists&&(!$error||$error->httpStatus!==409))throw new RuntimeException('Locked deletion must report a retryable error');
        echo "PASS locked deletion never leaves a surviving chat with lost memory\n";
    }else{
        $id=bin2hex(random_bytes(16));$name=$id.'.txt';$legacy=dirname(__DIR__).'/storage/uploads/'.$name;$dest=$root.'/uploads/'.$name;
        file_put_contents($legacy,'ORIGINAL_TO_PRESERVE');file_put_contents($dest,'CONFLICTING_DESTINATION');
        $db->prepare('INSERT INTO attachments VALUES(?,?,NULL,?,?,?,?,?,?)')->execute([$id,$chat,'test.txt',$name,'text/plain',20,'',time()]);
        [$process,$pipes]=lockFile($legacy,$dest,'Delete');$error=null;try{\App\ConversationMigration::migrate($chat);}catch(\App\ApiException $e){$error=$e;}
        if(!$error||$error->httpStatus!==409||!is_file($legacy)||!is_file($dest))throw new RuntimeException('Unreadable source/destination hashes must stop migration and preserve both originals');
        echo "PASS unreadable hashes never equate two conflicting migration files\n";
    }
}finally{
    if(is_resource($process)){fwrite($pipes[0],"\n");foreach($pipes as $pipe)fclose($pipe);proc_close($process);}
    if($legacy&&is_file($legacy))unlink($legacy);
    if($db->query("SELECT 1 FROM chats WHERE id='$chat'")->fetchColumn())$repo->delete($chat);
}
