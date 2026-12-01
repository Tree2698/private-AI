<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];new \App\ArtifactRepository();$ids=[];$count=0;
$check=static function(bool $v,string $name)use(&$count):void{if(!$v)throw new RuntimeException($name);$count++;};
try{
    foreach(['uncommitted','committed','active'] as $state){
        $id=bin2hex(random_bytes(16));$ids[]=$id;$saved=$id.'.txt';$path=\App\ConversationWorkspace::folder($chat,'uploads').'/'.$saved;
        \App\ConversationWorkspace::beginPublication($chat,$id,$saved,'uploads');file_put_contents($path,$state);
        $journal=dirname(__DIR__).'/storage/publications/'.$id.'.json';if($state!=='active')touch($journal,time()-7200);clearstatcache();
        if($state==='committed')$db->prepare('INSERT INTO attachments VALUES(?,?,NULL,?,?,?,?,?,?)')->execute([$id,$chat,'file.txt',$saved,'text/plain',9,'',time()]);
        \App\ConversationWorkspace::reconcilePublications();
        $check(is_file($path)===($state!=='uncommitted'),'Only a stale uncommitted published file is removed: '.$state);
        $check(is_file($journal)===($state==='active'),'Committed/stale journal removed, active journal retained: '.$state);
    }
    $pending=\App\ConversationWorkspace::pendingArtifact(bin2hex(random_bytes(16)),'txt');file_put_contents($pending,'abandoned');touch($pending,time()-7200);clearstatcache();\App\ConversationWorkspace::cleanupPendingArtifacts();
    $check(!is_file($pending),'Crashed generation staging bytes expire after the grace period');
    $staged=\App\ConversationWorkspace::stageRemoval($chat);$root=\App\ConversationWorkspace::folder($chat);mkdir($root,0700);
    \App\ConversationWorkspace::recoverRemovals();$released=true;
    try{$db->exec('BEGIN IMMEDIATE');$db->exec('ROLLBACK');}catch(\Throwable $e){$released=false;$db->exec('ROLLBACK');}
    rmdir($root);\App\ConversationWorkspace::restoreRemoval($chat,$staged);
    $check($released,'A failed recovery releases its SQLite write lock');
    echo "PublicationRecoveryTest: $count checks OK\n";
}finally{foreach($ids as $id)\App\ConversationWorkspace::endPublication($id);$repo->delete($chat);}
