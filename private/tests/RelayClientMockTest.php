<?php
declare(strict_types=1);
// Runs with PHP -n: exercises the Responses client without cURL or any network.
if (extension_loaded('curl')) { echo "RelayClientMockTest: skipped (cURL present)\n"; exit(0); }
foreach ([
    'CURLOPT_POST','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_RETURNTRANSFER',
    'CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST',
    'CURLOPT_FOLLOWLOCATION','CURLOPT_BUFFERSIZE','CURLOPT_NOPROGRESS','CURLOPT_XFERINFOFUNCTION',
    'CURLOPT_WRITEFUNCTION','CURLOPT_PROXY','CURLINFO_HTTP_CODE',
] as $i=>$name) define($name,$i+1234);
if (!function_exists('mb_substr')) { function mb_substr(string $s,int $start,?int $length=null):string{return substr($s,$start,$length);} }
if (!function_exists('curl_init')) {
    function curl_init(string $url):object { $GLOBALS['mock_url']=$url;return (object)['opt'=>[],'error'=>'']; }
    function curl_setopt_array(object $c,array $options):void { $c->opt=array_replace($c->opt,$options); }
    function curl_getinfo(object $c,int $field):int { return $GLOBALS['mock_http']; }
    function curl_error(object $c):string { return $c->error; }
    function curl_close(object $c):void {}
    function curl_exec(object $c):bool {
        $GLOBALS['mock_request']=json_decode((string)$c->opt[CURLOPT_POSTFIELDS],true);
        foreach(str_split($GLOBALS['mock_body'],3) as $chunk) {
            if(($c->opt[CURLOPT_XFERINFOFUNCTION])()!==0){$c->error='cancelled';return false;}
            if(($c->opt[CURLOPT_WRITEFUNCTION])($c,$chunk)!==strlen($chunk)){$c->error='write cancelled';return false;}
        }
        return true;
    }
}
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['models'=>['dummy'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low']);
$GLOBALS['mock_http']=200;$GLOBALS['mock_body']='';
$client=new \App\RelayClient(['api_base_url'=>'https://fixture.example/v1','api_key'=>'fixture-secret'],static fn(string $base):array=>['base'=>'http://fixture.invalid/v1','resolve'=>[]]);
$event=static fn(string $type,array $data):string=>'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";
$delta=static fn(string $s):string=>$event('response.output_text.delta',['item_id'=>'msg_a','output_index'=>0,'content_index'=>0,'delta'=>$s]);
$completed=static fn(array $output=[]):string=>$event('response.completed',['response'=>['status'=>'completed','output'=>$output]]);
$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$GLOBALS['mock_body']=$delta('你').$delta('好🌍').$completed();
$received='';$stopped=$client->stream('dummy',[],static function($s)use(&$received):void{$received.=$s;},static fn():bool=>false,'low');
$expect(!$stopped&&$received==='你好🌍','Responses text must survive arbitrary chunk boundaries');
$expect($GLOBALS['mock_url']==='http://fixture.invalid/v1/responses','Every request must use Responses');
$expect(($GLOBALS['mock_request']['store']??null)===false&&($GLOBALS['mock_request']['include']??null)===['reasoning.encrypted_content'],'Stateless reasoning must be requested');
$GLOBALS['mock_body']=$delta('仅部分文字');
try{$client->stream('dummy',[],static function($s):void{},static fn():bool=>false,'low');throw new RuntimeException('Expected premature close error');}
catch(\App\ApiException $e){$expect(str_contains($e->getMessage(),'提前结束'),'Missing completion must fail');}
$GLOBALS['mock_http']=429;$GLOBALS['mock_body']='{"error":{"message":"fixture-secret balance insufficient"}}';
try{$client->stream('dummy',[],static function($s):void{},static fn():bool=>false,'low');throw new RuntimeException('Expected status error');}
catch(\App\ApiException $e){$expect(str_contains($e->getMessage(),'429')&&!str_contains($e->getMessage(),'fixture-secret'),'HTTP error must redact the key');}
$GLOBALS['mock_http']=200;$GLOBALS['mock_body']=$delta('first').$delta('second').$completed();
$received='';$cancel=false;
$stopped=$client->stream('dummy',[],static function($s)use(&$received,&$cancel):void{$received.=$s;$cancel=true;},static function()use(&$cancel):bool{return $cancel;},'low');
$expect($stopped&&$received==='first','Cancellation must preserve only the delivered text');
$item=['type'=>'function_call','id'=>'fc_a','call_id'=>'call_a','name'=>'create_file','arguments'=>'{"filename":"x.txt","content":"ok"}','status'=>'completed'];
$GLOBALS['mock_body']=$event('response.output_item.done',['output_index'=>0,'item'=>$item]).$completed([$item]);
$turn=$client->streamTurn('dummy',[],static function($s):void{},static fn():bool=>false,'low');
$expect(!$turn['stopped']&&$turn['tool_calls'][0]['function']['arguments']===$item['arguments'],'Completed function arguments must be delivered intact');
$GLOBALS['mock_body']=$event('response.output_item.added',['output_index'=>0,'item'=>$item]).$event('response.incomplete',['response'=>['status'=>'incomplete']]);
try{$client->streamTurn('dummy',[],static function($s):void{},static fn():bool=>false,'low');throw new RuntimeException('Expected incomplete tool error');}
catch(\App\ApiException $e){$expect(str_contains($e->getMessage(),'未完成'),'Incomplete tool call must fail');}
echo "RelayClientMockTest: OK (Responses streaming, cancellation and tools)\n";
