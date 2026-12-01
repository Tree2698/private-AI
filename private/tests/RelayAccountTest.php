<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
if (!\App\Config::get('test_environment',false)) throw new RuntimeException('This test requires an isolated fixture configuration.');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
\App\Db::installSchema($db);
\App\Auth::start();
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
if (!$socket) throw new RuntimeException('Cannot reserve mock relay socket.');
$address=stream_socket_get_name($socket,false);fclose($socket);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/account-relay.php'],
    [['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
if (!is_resource($process)) throw new RuntimeException('Cannot start local mock relay.');
try {
    $ready=false;
    for($i=0;$i<100;$i++){if($client=@stream_socket_client('tcp://'.$address,$e,$err,.1)){fclose($client);$ready=true;break;}usleep(50000);}
    if(!$ready)throw new RuntimeException('Local mock relay did not start.');
    $route=static function(string $base)use($address):array {
        if(!in_array($base,['https://relay.example.com/v1','https://alice.example.com/v1'],true))throw new RuntimeException('Unexpected account endpoint');
        return ['base'=>'http://'.$address.'/v1','resolve'=>[]];
    };
    \App\Auth::login('Tree','fixture-legacy-password');
    $treeRelay=new \App\RelayClient(null,$route);
    if($treeRelay->complete('test',[['role'=>'user','content'=>'hello']])!=='TREE')throw new RuntimeException('Tree did not use its own credential');
    \App\Auth::register('Alice','fixture-alice-password');
    $account=new \App\AccountRepository();$account->saveSettings(\App\Auth::userId(),'https://alice.example.com/v1','fixture-alice-key',false);
    $aliceRelay=new \App\RelayClient(null,$route);
    if($aliceRelay->complete('test',[['role'=>'user','content'=>'hello']])!=='ALICE')throw new RuntimeException('Alice did not use her own credential');
    if($treeRelay->complete('test',[['role'=>'user','content'=>'hello']])!=='TREE')throw new RuntimeException('An in-flight request changed account credentials');
    $answer='';
    $stopped=$aliceRelay->stream('test',[['role'=>'user','content'=>'hello']],static function($s)use(&$answer){$answer.=$s;},static fn()=>false);
    if($stopped || $answer!=='ALICE')throw new RuntimeException('Streaming did not use the account credential');
} finally {
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
    proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);
}
echo "RelayAccountTest: account-specific routing and credential snapshots OK\n";
