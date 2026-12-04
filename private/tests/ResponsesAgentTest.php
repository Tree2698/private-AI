<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,[
    'tools_enabled'=>true,'models'=>['test-model'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low','api_timeout_seconds'=>10
]);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/responses-agent-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
try {
    $ready=false;for($i=0;$i<100;$i++){if($c=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($c);$ready=true;break;}usleep(50000);}
    if(!$ready)throw new RuntimeException('Synthetic relay did not start');
    $route=static fn(string $base):array=>['base'=>'http://'.$address.'/v1','resolve'=>[]];
    $relay=new \App\RelayClient(null,$route);$answer='';$events=[];$phases=[];
    $stopped=(new \App\ChatAgent($chat,str_repeat('f',32),$relay))->run('test-model',
        [['role'=>'system','content'=>'Fixture system'],['role'=>'user','content'=>'TEST_TOOL']],
        static function($delta)use(&$answer):void{$answer.=$delta;},
        static function($event)use(&$events):void{$events[]=$event;},
        static fn():bool=>false,'low',
        onProgress:static function(string $phase)use(&$phases):void{$phases[]=$phase;}
    );
    if(!in_array('continuing',$phases,true)||($phases[0]??null)!=='connecting')throw new RuntimeException('Progress must distinguish the first turn from continuation after tools');
    if($stopped||$answer!=='文件已生成')throw new RuntimeException('Responses tool loop must finish with streamed text');
    if(array_column($events,'status')!==['running','done']||empty($events[1]['file']['id']))throw new RuntimeException('Local tool must execute exactly once and produce a file');
    $id=$events[1]['file']['id'];$artifact=(new \App\ArtifactRepository())->get($id);
    if(file_get_contents(\App\ArtifactRepository::path($artifact))!=='safe fixture content')throw new RuntimeException('Generated file contents differ');
    $unsafeEvents=[];
    try {
        (new \App\ChatAgent($chat,str_repeat('e',32),$relay))->run('test-model',
            [['role'=>'system','content'=>'Fixture system'],['role'=>'user','content'=>'TEST_INCOMPLETE']],
            static function($delta):void{},static function($event)use(&$unsafeEvents):void{$unsafeEvents[]=$event;},
            static fn():bool=>false,'low');
        throw new RuntimeException('Incomplete response must fail before any tool executes');
    } catch(\App\ApiException $e) {}
    if($unsafeEvents)throw new RuntimeException('An incomplete tool call must never execute');
    echo "PASS Responses local tool execution, reasoning continuity and incomplete-call safety\n";
} finally {
    try{$repo->delete($chat);}catch(\Throwable $ignored){}
    if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
}