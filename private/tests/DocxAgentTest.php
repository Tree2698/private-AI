<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\')){$p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p;}});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
$config=require dirname(__DIR__).'/config/tools.php';
$config=array_replace($config,['tools_enabled'=>true,'models'=>['test-model'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low','api_timeout_seconds'=>10]);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,$config);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$id=bin2hex(random_bytes(16));$saved=$id.'.docx';
$path=\App\ConversationWorkspace::folder($chat,'uploads',true).'/'.$saved;$process=null;
try {
    $python=(string)\App\Config::get('document_python');
    $gen=proc_open([$python,'-I','-X','utf8',__DIR__.'/fixtures/docx-edit-fixture.py',$path],[['pipe','r'],['pipe','w'],['pipe','w']],$gp,dirname(__DIR__),null,['bypass_shell'=>true,'create_new_console'=>false]);
    if(!is_resource($gen))throw new RuntimeException('Fixture writer failed');
    fclose($gp[0]);stream_get_contents($gp[1]);$err=stream_get_contents($gp[2]);fclose($gp[1]);fclose($gp[2]);
    if(proc_close($gen)!==0)throw new RuntimeException('Fixture Word failed: '.$err);
    $message=$repo->addMessage($chat,'user','Fixture upload');
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$chat,$message,'原始.docx',$saved,'application/vnd.openxmlformats-officedocument.wordprocessingml.document',filesize($path),'唯一锚点',time()]);
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
    $process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/docx-agent-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
    if(!is_resource($process))throw new RuntimeException('Synthetic relay failed');
    $ready=false;for($i=0;$i<100;$i++){if($c=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($c);$ready=true;break;}usleep(50000);}
    if(!$ready)throw new RuntimeException('Synthetic relay did not start');
    $route=static fn(string $base):array=>['base'=>'http://'.$address.'/v1','resolve'=>[]];
    $relay=new \App\RelayClient(null,$route);$answer='';$events=[];
    $stopped=(new \App\ChatAgent($chat,str_repeat('f',32),$relay))->run('test-model',
        [['role'=>'system','content'=>'Fixture system'],['role'=>'user','content'=>'FIXTURE_FILE='.$id]],
        static function($delta)use(&$answer):void{$answer.=$delta;},static function($event)use(&$events):void{$events[]=$event;},static fn():bool=>false,'low');
    if($stopped||$answer!=='已生成修改后的 Word'||array_column($events,'status')!==['running','done']||empty($events[1]['file']['id']))throw new RuntimeException('Word editing must complete through the model tool loop');
    $edited=\App\ArtifactRepository::path((new \App\ArtifactRepository())->get($events[1]['file']['id']));
    $before=new ZipArchive();$after=new ZipArchive();$before->open($path);$after->open($edited);
    if(hash('sha256',$before->getFromName('word/media/image1.png'))!==hash('sha256',$after->getFromName('word/media/image1.png'))
        ||!str_contains($after->getFromName('word/document.xml'),'已填写'))throw new RuntimeException('Edited Word must preserve the picture and include new text');
    $before->close();$after->close();
    echo "PASS Responses model tool loop returns a Word copy with its original image\n";
} finally {
    try{$repo->delete($chat);}catch(\Throwable $ignored){}
    if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
}
