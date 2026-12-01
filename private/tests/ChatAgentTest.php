<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void {if(str_starts_with($n,'App\\')){ $p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p; }});
assert(class_exists(\App\ChatAgent::class),'A bounded tool orchestration loop must exist');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/tool-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
for($i=0;$i<60;$i++){if($test=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($test);break;}usleep(50000);}
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['tools_enabled'=>true,'models'=>['test'],'api_base_url'=>'http://'.$address.'/v1','api_key'=>'fixture-only','reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low']);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$route=static fn($base)=>['base'=>'http://'.$address.'/v1','resolve'=>[]];
$relay=new \App\RelayClient(null,$route);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$request=str_repeat('f',32);$events=[];$answer='';
try{
    $agent=new \App\ChatAgent($chat,$request,$relay);$messages=[['role'=>'system','content'=>'test'],['role'=>'user','content'=>'normal']];
    $stopped=$agent->run('test',$messages,static function($s)use(&$answer){$answer.=$s;},static function($e)use(&$events){$events[]=$e;},static fn()=>false,'low');
    assert(!$stopped&&str_contains($answer,'已创建文件：结果.md'),'Tool result is returned to the model for the final answer');
    $files=(new \App\ArtifactRepository())->forRequest($chat,$request);assert(count($files)===1,'Model tool call created a real artifact');
    assert(file_get_contents(\App\ArtifactRepository::path($files[0]))==="# 实际生成\n测试内容");
    assert(count(array_filter($events,static fn($e)=>($e['status']??'')==='done'))===2,'Client receives completed skill/file progress');
    $flag=false;$cancel=new \App\ChatAgent($chat,str_repeat('a',32),$relay);
    $stopped=$cancel->run('test',[['role'=>'system','content'=>'test'],['role'=>'user','content'=>'cancel_create']],static function($s){},static function($e)use(&$flag){if($e['status']==='running')$flag=true;},static function()use(&$flag){return $flag;},'low');
    assert($stopped&&count((new \App\ArtifactRepository())->forChat($chat))===1,'Cancellation before tool execution causes no file side effect');
    try{(new \App\ChatAgent($chat,str_repeat('b',32),$relay))->run('test',[['role'=>'system','content'=>'test'],['role'=>'user','content'=>'loop']],static function($s){},static function($e){},static fn()=>false,'low');assert(false,'Tool loop must be bounded');}
    catch(\App\ApiException $e){assert(str_contains($e->getMessage(),'上限'));}
    echo "ChatAgentTest: 6 checks OK\n";
}finally{$repo->delete($chat);proc_terminate($process);foreach($pipes as $p)if(is_resource($p))fclose($p);proc_close($process);}
