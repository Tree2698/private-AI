<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\')){$p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p;}});
assert(class_exists(\App\ConversationWorkspace::class),'Conversation filesystem isolation must exist');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['tools_enabled'=>true,'models'=>['test'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low','context_message_limit'=>2]);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$a=$repo->create()['id'];$b=$repo->create()['id'];$count=0;$legacy=null;
$check=static function(bool $ok,string $message)use(&$count):void{if(!$ok)throw new RuntimeException($message);$count++;};
try{
    $rootA=\App\ConversationWorkspace::folder($a);$rootB=\App\ConversationWorkspace::folder($b);
    $check($rootA!==$rootB&&is_dir($rootA.'/uploads')&&is_dir($rootA.'/artifacts')&&is_dir($rootA.'/workspace'),'Each new conversation has an independent complete folder');
    $ma=(new \App\ChatMemory($a))->read();$mb=(new \App\ChatMemory($b))->read();
    $check($ma['content']===''&&$mb['content']===''&&is_file($rootA.'/memory.md'),'New memory starts empty per conversation');
    $saved=(new \App\ChatMemory($a))->write('项目暗号：ALPHA_5729；回答用中文。',$ma['revision']);
    $check((new \App\ChatMemory($b))->read()['content']==='','Writing A memory cannot affect B');
    $check(file_get_contents($rootA.'/memory.md')==='项目暗号：ALPHA_5729；回答用中文。','Durable memory lives inside its own folder');
    try{(new \App\ChatMemory($a))->write('stale',$ma['revision']);$check(false,'Stale memory write rejected');}catch(\App\ApiException $e){$check($e->httpStatus===409,'Stale memory update cannot erase newer content');}
    $ta=new \App\ToolBroker($a,str_repeat('4',32),static fn()=>false);$tb=new \App\ToolBroker($b,str_repeat('5',32),static fn()=>false);
    $wa=$ta->execute('workspace',['action'=>'write','filename'=>'notes.md','content'=>'A draft','revision'=>hash('sha256','')]);
    $tb->execute('workspace',['action'=>'write','filename'=>'notes.md','content'=>'B draft','revision'=>hash('sha256','')]);
    $check(file_get_contents($rootA.'/workspace/notes.md')==='A draft'&&file_get_contents($rootB.'/workspace/notes.md')==='B draft','Identical draft names are physically isolated');
    $check($ta->execute('workspace',['action'=>'read','filename'=>'notes.md'])['content']==='A draft','Model reads only its current workspace');
    try{$ta->execute('workspace',['action'=>'write','filename'=>'notes.md','content'=>'stale','revision'=>hash('sha256','')]);$check(false,'Stale draft rejected');}catch(\App\ApiException $e){$check($e->httpStatus===409&&file_get_contents($rootA.'/workspace/notes.md')==='A draft','Stale workspace edits preserve the latest bytes');}
    foreach([['action'=>'read','filename'=>'../memory.md'],['action'=>'read','filename'=>'notes.md','chat_id'=>$b]] as $args){try{$ta->execute('workspace',$args);$check(false,'Unsafe workspace access rejected');}catch(\App\ApiException $e){$check($e->httpStatus===400,'Model cannot select another path/chat');}}
    $ta->execute('update_memory',['content'=>'项目暗号：ALPHA_5729','revision'=>$saved['revision']]);
    $check($ta->execute('read_memory',[])['content']==='项目暗号：ALPHA_5729','Model memory tool persists scoped content');
    $staged=\App\ConversationWorkspace::stageRemoval($a);\App\ConversationWorkspace::recoverRemovals();
    $check(is_file($rootA.'/memory.md')&&!is_dir($staged)&&(new \App\ChatMemory($a))->read()['content']==='项目暗号：ALPHA_5729','Interrupted uncommitted deletion restores the complete conversation');
    foreach(range(1,6) as $n)$repo->addMessage($a,$n%2?'user':'assistant','recent '.$n);
    $pa=\App\ChatSubmission::prepare(['chat_id'=>$a,'model'=>'test','reasoning_effort'=>'low','text'=>'继续'], $repo);
    $pb=\App\ChatSubmission::prepare(['chat_id'=>$b,'model'=>'test','reasoning_effort'=>'low','text'=>'继续'], $repo);
    $check(str_contains($pa['messages'][0]['content'],'ALPHA_5729')&&!str_contains(json_encode($pb['messages']),'ALPHA_5729'),'Model context contains only the selected conversation memory');
    $id=bin2hex(random_bytes(16));$legacy=dirname(__DIR__).'/storage/uploads/'.$id.'.txt';file_put_contents($legacy,'legacy bytes');
    $mid=$repo->addMessage($a,'user','legacy file');
    $db->prepare('INSERT INTO attachments VALUES(?,?,?,?,?,?,?,?,?)')->execute([$id,$a,$mid,'old.txt',$id.'.txt','text/plain',12,'legacy bytes',time()]);
    touch($legacy,1234567890);$hash=hash_file('sha256',$legacy);\App\ConversationMigration::migrate($a);
    $f=$repo->getAttachment($id);$new=\App\ConversationWorkspace::attachmentPath($f);
    $check(str_starts_with($new,$rootA.'/uploads/')&&hash_file('sha256',$new)===$hash&&!is_file($legacy),'Legacy upload migration preserves its identity and exact bytes');
    $check(filemtime($new)===1234567890,'Legacy migration preserves modification time for oldest-file quota ordering');
    $artifact=$ta->execute('create_file',['filename'=>'result.md','content'=>'A result'])['file'];
    $meta=(new \App\ArtifactRepository())->get($artifact['id'],$a);$artifactPath=\App\ArtifactRepository::path($meta);
    $check(str_starts_with($artifactPath,$rootA.'/artifacts/'),'Generated artifacts use the same conversation root');
    $oldDir=dirname(__DIR__).'/storage/artifacts/'.$a;if(!is_dir($oldDir))mkdir($oldDir,0700,true);$oldArtifact=$oldDir.'/'.$artifact['id'].'.md';rename($artifactPath,$oldArtifact);
    $check(\App\ArtifactRepository::path($meta)===$oldArtifact,'Legacy generated files remain readable before migration');
    \App\ConversationMigration::migrate($a);$check(file_get_contents($artifactPath)==='A result'&&!is_file($oldArtifact),'Legacy artifact migration preserves content');
    $check(\App\ConversationMigration::migrate($a)['moved_files']===0,'Repeated migration is idempotent');
    file_put_contents($legacy,'conflicting old bytes');try{\App\ConversationMigration::migrate($a);$check(false,'Migration conflict rejected');}catch(\App\ApiException $e){$check($e->httpStatus===409&&file_get_contents($legacy)==='conflicting old bytes'&&hash_file('sha256',$new)===$hash,'Migration conflicts preserve both source files');}unlink($legacy);
    $deleted=$a;$repo->delete($a);$a='';$check(!is_dir($rootA)&&file_get_contents($rootB.'/workspace/notes.md')==='B draft','Deleting A removes only A memory/files/workspace');
    foreach([static fn()=>(new \App\ChatMemory($deleted))->write('resurrection',hash('sha256','')),static fn()=>(new \App\WorkspaceFiles($deleted))->write('notes.md','resurrection',hash('sha256',''))] as $operation){try{$operation();$check(false,'Deleted chat cannot be recreated');}catch(\App\ApiException $e){$check($e->httpStatus===404&&!is_dir($rootA),'Late writers cannot recreate a deleted conversation');}}
    $trash=dirname($rootA).'/.deleted-'.$deleted.'-'.bin2hex(random_bytes(8));mkdir($trash,0700);file_put_contents($trash.'/leftover.txt','deleted');\App\ConversationWorkspace::recoverRemovals();
    $check(!is_dir($trash),'Interrupted committed deletion cleans up private staged leftovers');
    echo "ConversationWorkspaceTest: $count checks OK\n";
}finally{if($a!=='')$repo->delete($a);$repo->delete($b);if($legacy&&is_file($legacy))unlink($legacy);}
