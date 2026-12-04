<?php
declare(strict_types=1);
require __DIR__.'/../app/Autoload.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(App\Config::class,'values'))->setValue(null,[
    'models'=>['test-model'],'api_timeout_seconds'=>1,'api_first_progress_seconds'=>1,'api_idle_timeout_seconds'=>1,
]);
require __DIR__.'/fixtures/account-fixture.php';
fixtureAccount($db);
$server = stream_socket_server('tcp://127.0.0.1:0');
$address=stream_socket_get_name($server,false);fclose($server);
$process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/progress-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
try {
    $ready = false;
    for ($i=0;$i<100;$i++) {
        if ($socket=@stream_socket_client('tcp://'.$address,$errno,$error,.1)) {fclose($socket);$ready=true;break;}
        usleep(50000);
    }
    if (!$ready) throw new RuntimeException('Fixture relay failed to start');
    $route=static fn(string $base):array=>['base'=>'http://'.$address.'/v1','resolve'=>[]];
    $accounts=new App\AccountRepository();
    $owner=App\Auth::userId();
    $catalog=App\ModelCatalog::discover($owner,$route);
    if ($catalog !== ['models'=>['provider/new-model','test-model'],'source'=>'relay']) throw new RuntimeException('Account catalog discovery failed');
    $revision=$accounts->credentials($owner)['model_catalog_revision'];
    if (!App\ModelCatalog::allows($owner,$revision,'provider/new-model')) throw new RuntimeException('Discovered model must be usable');
    $other=$accounts->register('fixture_other','other-fixture-password')['id'];
    if (App\ModelCatalog::allows($other,$revision,'provider/new-model')) throw new RuntimeException('Catalog must be account scoped');
    $accounts->saveSettings($owner,'https://fixture.example.com/v1','fixture-changed-key',false);
    $newRevision=$accounts->credentials($owner)['model_catalog_revision'];
    if (App\ModelCatalog::allows($owner,$newRevision,'provider/new-model')) throw new RuntimeException('Changed credentials must invalidate earlier catalog');
    if (App\ModelCatalog::discover($owner,$route) !== ['models'=>['test-model'],'source'=>'configured']) throw new RuntimeException('A failed model lookup must fall back safely');
    $relay=new App\RelayClient(['api_base_url'=>'https://fixture.example.com/v1','api_key'=>'fixture-only-key'],$route);
    foreach (['partial','heartbeat','active'] as $mode) {
        $text='';$phases=[];$started=hrtime(true);
        try {
            $result=$relay->streamTurn('test-model',[['role'=>'user','content'=>$mode]],static function($delta)use(&$text){$text.=$delta;},static fn()=>false,
                onProgress:static function($phase)use(&$phases){$phases[]=$phase;});
            if ($mode !== 'active') throw new RuntimeException('Heartbeats should not keep a stalled stream alive');
            if ($text !== 'answer' || $result['stopped'] || $phases !== ['connecting','thinking','replying']) throw new RuntimeException('Active stream did not finish cleanly');
            if ((hrtime(true)-$started)/1e9 > 3.5) throw new RuntimeException('Terminal event should finish the turn before transport closes');
        } catch (App\ApiException $e) {
            $expected = $mode === 'heartbeat' ? '没有返回有效模型输出' : '没有有效进展';
            if ($mode === 'active' || $e->httpStatus !== 504 || !str_contains($e->getMessage(),$expected)) throw $e;
            if ($mode === 'partial' && $text !== 'partial answer') throw new RuntimeException('Partial answer should be available for persistence');
        }
        // The fixture is a single-process server. Wait for the previous handler to release it.
        if ($mode !== 'active') usleep(1700000);
    }
    echo "PASS real cURL progress renewal, stalled streams, terminal event, model list and account isolation\n";
} finally {
    if (is_resource($process)) {proc_terminate($process);foreach($pipes as $pipe) fclose($pipe);proc_close($process);}
}
