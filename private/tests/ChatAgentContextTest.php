<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,[
    'tools_enabled'=>true,'models'=>['test'],'context_max_tokens'=>12000,
    'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low',
]);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];
$message=$repo->addMessage($chat,'user','阅读这个文件并总结。');
$id=str_repeat('b',32);$name=$id.'.txt';$text=str_repeat('A',20000);
$path=\App\ConversationWorkspace::folder($chat,'uploads').'/'.$name;file_put_contents($path,$text);
$db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
    ->execute([$id,$chat,$message,'fixture.txt',$name,'text/plain',strlen($text),'',time()]);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/context-agent-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
try{
    $ready=false;for($i=0;$i<80;$i++){if($test=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($test);$ready=true;break;}usleep(50000);}
    if(!$ready)throw new RuntimeException('Mock relay did not start.');
    $route=static fn($base)=>['base'=>'http://'.$address.'/v1','resolve'=>[]];
    $relay=new \App\RelayClient(null,$route);$events=[];$answer='';
    $stopped=(new \App\ChatAgent($chat,str_repeat('f',32),$relay))->run(
        'test',[['role'=>'system','content'=>'Follow the rules.'],['role'=>'user','content'=>'阅读这个文件并总结。']],
        static function($text)use(&$answer):void{$answer.=$text;},static function($event):void{},
        static fn():bool=>false,'low',static function($event)use(&$events):void{$events[]=$event['status'];},$message
    );
    if($stopped||$answer!=='工具输出已压缩并整理'||$events!==['start','done'])throw new RuntimeException('Agent must compress tool results, report status and continue.');
    $history=$repo->messageList($chat);
    if(empty($history[0]['context_compressed']))throw new RuntimeException('Tool compression notice must persist.');
}finally{
    try{$repo->delete($chat);}catch(\Throwable $e){}
    if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
}
echo "ChatAgentContextTest: real tool result is compressed, announced and continued\n";
