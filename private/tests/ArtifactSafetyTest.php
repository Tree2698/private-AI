<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void {if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
final class DeleteRacePDO extends PDO
{
    public ?Closure $beforeDelete=null;
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if(str_starts_with($query,'DELETE FROM chats')&&$this->beforeDelete){$callback=$this->beforeDelete;$this->beforeDelete=null;$callback();}
        return parent::prepare($query,$options);
    }
}
$db=new DeleteRacePDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['tools_enabled'=>true]);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$tools=new \App\ToolBroker($chat,str_repeat('9',32),static fn()=>false);$store=new \App\ArtifactRepository();$count=0;$paths=[];
$check=static function(bool $ok,string $name)use(&$count):void{if(!$ok)throw new RuntimeException($name);$count++;};
try{
    $ids=[];foreach([['x.txt','first'],['3_x.txt','second'],['x.txt','third']] as [$name,$text])$ids[]=$tools->execute('create_file',['filename'=>$name,'content'=>$text])['file']['id'];
    $z=$tools->execute('create_zip',['filename'=>'all.zip','file_ids'=>$ids])['file'];$zip=new ZipArchive();$zip->open(\App\ArtifactRepository::path($store->get($z['id'],$chat)));
    $values=[];for($i=0;$i<$zip->numFiles;$i++)$values[]=$zip->getFromIndex($i);$zip->close();sort($values);
    $check($values===['first','second','third'],'ZIP name collisions must not overwrite selected content');
    foreach(['=1+1','+cmd','-1+1','@SUM(A1)'] as $payload){
        $request=bin2hex(random_bytes(16));$t=new \App\ToolBroker($chat,$request,static fn()=>false);
        $f=$t->execute('create_file',['filename'=>'bom.csv','content'=>"\xEF\xBB\xBF".$payload."\n"])['file'];$raw=file_get_contents(\App\ArtifactRepository::path($store->get($f['id'],$chat)));
        $cells=str_getcsv(ltrim($raw,"\xEF\xBB\xBF"),',','"','');$check(str_starts_with($cells[0],"'"),'BOM cannot bypass CSV expression protection');
    }
    $replyRequest=bin2hex(random_bytes(16));$f=(new \App\ToolBroker($chat,$replyRequest,static fn()=>false))->execute('create_file',['filename'=>'partial.md','content'=>'generated before stop'])['file'];
    $check(\App\AssistantReply::save($repo,$chat,$replyRequest,''),'Artifact-only partial runs can save an assistant reply');
    $check(count($repo->messageList($chat)[0]['artifacts'])===1,'Partial-run generated file remains visible after reload');
    $created=null;
    $db->beforeDelete=static function()use(&$created,$chat,$store):void{try{$created=$store->create($chat,str_repeat('8',32),'race.txt','text/plain',static function($p){file_put_contents($p,'racing bytes');});}catch(PDOException $expected){}};
    $repo->delete($chat);
    $orphans=glob(\App\ConversationWorkspace::folder($chat).'/*')?:[];
    $check(!$orphans,'Concurrent artifact creation cannot leave untracked bytes after chat deletion');$chat='';
}finally{
    $db->beforeDelete=null;
    if($chat!==''){$s=$db->prepare('SELECT 1 FROM chats WHERE id=?');$s->execute([$chat]);if($s->fetchColumn())$repo->delete($chat);}
    // Cleanup a reproduced race orphan without relying on database metadata.
    if(isset($orphans))foreach($orphans as $p)if(is_file($p))@unlink($p);
    if(isset($orphans[0]))@rmdir(dirname($orphans[0]));
}
echo "ArtifactSafetyTest: $count checks OK\n";
