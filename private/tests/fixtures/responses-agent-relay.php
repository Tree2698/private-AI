<?php
declare(strict_types=1);
header('Content-Type: application/json');
$fail=static function(string $message):void{http_response_code(422);echo json_encode(['error'=>['message'=>$message]]);};
if(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)!=='/v1/responses'){$fail('Incorrect synthetic endpoint');return;}
if(($_SERVER['HTTP_AUTHORIZATION']??'')!=='Bearer fixture-only-key'){$fail('Incorrect synthetic credential');return;}
$request=json_decode((string)file_get_contents('php://input'),true);
if(!is_array($request)||($request['stream']??null)!==true||($request['store']??null)!==false
    ||($request['reasoning']['effort']??'')!=='low'||!str_contains((string)($request['instructions']??''),'Fixture system')
    ||!is_array($request['tools']??null)||($request['tools'][0]['type']??'')!=='function'
    ||!isset($request['tools'][0]['name'])||isset($request['tools'][0]['function'])){$fail('Incorrect synthetic tool request');return;}
$input=$request['input']??[];$prompt='';$toolResult=null;$functionCall=null;$reasoning=null;
foreach($input as $item){
    if(($item['role']??'')==='user'&&is_string($item['content']??null))$prompt=$item['content'];
    if(($item['type']??'')==='function_call_output')$toolResult=$item;
    if(($item['type']??'')==='function_call')$functionCall=$item;
    if(($item['type']??'')==='reasoning')$reasoning=$item;
}
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void{
    echo 'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";
};
if($toolResult!==null){
    $result=json_decode((string)($toolResult['output']??''),true);
    if(($toolResult['call_id']??'')!=='call_fixture'||($functionCall['call_id']??'')!=='call_fixture'
        ||($reasoning['encrypted_content']??'')!=='fixture-encrypted-reasoning'||!isset($result['file']['id'])) {
        $send('error',['error'=>['message'=>'Synthetic tool continuation lost items']]);return;
    }
    $send('response.output_text.delta',['item_id'=>'msg_done','output_index'=>0,'content_index'=>0,'delta'=>'文件已生成']);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[['id'=>'msg_done','type'=>'message','status'=>'completed','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'文件已生成','annotations'=>[]]]]]]]);
    return;
}
$args=json_encode(['filename'=>'fixture.txt','content'=>'safe fixture content'],JSON_THROW_ON_ERROR);
$reason=['type'=>'reasoning','id'=>'rs_fixture','summary'=>[],'encrypted_content'=>'fixture-encrypted-reasoning'];
$call=['type'=>'function_call','id'=>'fc_fixture','call_id'=>'call_fixture','name'=>'create_file','arguments'=>$args,'status'=>'completed'];
$send('response.output_item.added',['output_index'=>0,'item'=>$reason]);
$send('response.output_item.done',['output_index'=>0,'item'=>$reason]);
$send('response.output_item.added',['output_index'=>1,'item'=>['type'=>'function_call','id'=>'fc_fixture','call_id'=>'call_fixture','name'=>'create_file','arguments'=>'','status'=>'in_progress']]);
$send('response.function_call_arguments.delta',['item_id'=>'fc_fixture','output_index'=>1,'delta'=>substr($args,0,10)]);
if($prompt==='TEST_INCOMPLETE') {
    $send('response.incomplete',['response'=>['status'=>'incomplete','incomplete_details'=>['reason'=>'max_output_tokens']]]);
    return;
}
$send('response.function_call_arguments.delta',['item_id'=>'fc_fixture','output_index'=>1,'delta'=>substr($args,10)]);
$send('response.function_call_arguments.done',['item_id'=>'fc_fixture','output_index'=>1,'arguments'=>$args]);
$send('response.output_item.done',['output_index'=>1,'item'=>$call]);
$send('response.completed',['response'=>['status'=>'completed','output'=>[$reason,$call]]]);
