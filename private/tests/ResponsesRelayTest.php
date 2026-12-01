<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,[
    'models'=>['test-model'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low','api_timeout_seconds'=>10
]);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
if(!$socket)throw new RuntimeException('Could not reserve fixture port');
$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/responses-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
if(!is_resource($process))throw new RuntimeException('Could not start fixture relay');
try {
    $ready=false;
    for($i=0;$i<100;$i++){if($c=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($c);$ready=true;break;}usleep(50000);}
    if(!$ready)throw new RuntimeException('Fixture relay did not start');
    $route=static function(string $base)use($address):array {
        return ['base'=>'http://'.$address.(string)parse_url($base,PHP_URL_PATH),'resolve'=>[]];
    };
    $messages=[
        ['role'=>'system','content'=>'Fixture system'],
        ['role'=>'user','content'=>[
            ['type'=>'text','text'=>'Fixture multimodal'],
            ['type'=>'image_url','image_url'=>['url'=>'data:image/png;base64,aW1hZ2U=','detail'=>'auto']],
            ['type'=>'file','file'=>['filename'=>'fixture.pdf','file_data'=>'data:application/pdf;base64,cGRm']],
        ]],
    ];
    foreach(['https://fixture.example/v1','https://fixture.example/v1/responses','https://fixture.example/v1/chat/completions'] as $base){
        $client=new \App\RelayClient(['api_base_url'=>$base,'api_key'=>'fixture-key'],$route);
        $answer='';
        try {$stopped=$client->stream('test-model',$messages,static function($delta)use(&$answer):void{$answer.=$delta;},static fn():bool=>false,'low');}
        catch(\Throwable $e){throw new RuntimeException('Every account must use the Responses endpoint and request format',0,$e);}
        if($stopped||$answer!=='你好，世界')throw new RuntimeException('Responses text must stream without requiring a Chat Completions terminator');
    }
    $client=new \App\RelayClient(['api_base_url'=>'https://fixture.example/v1','api_key'=>'fixture-key'],$route);
    $cancelMessages=$messages;$cancelMessages[]=['role'=>'user','content'=>'Fixture cancel'];
    $answer='';$cancel=false;
    $stopped=$client->stream('test-model',$cancelMessages,static function($delta)use(&$answer,&$cancel):void{$answer.=$delta;$cancel=true;},static function()use(&$cancel):bool{return $cancel;},'low');
    if(!$stopped||$answer!=='你好')throw new RuntimeException('Cancelling a Responses stream must stop after the first text delta');
    echo "PASS Responses endpoint, reasoning, multimodal mapping and SSE streaming\n";
} finally {
    if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
}
