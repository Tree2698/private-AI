<?php
declare(strict_types=1);
header('Content-Type: application/json');
if (parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)!=='/v1/responses') {
    http_response_code(404);echo json_encode(['error'=>['message'=>'Responses endpoint required']]);return;
}
if (($_SERVER['HTTP_AUTHORIZATION']??'')!=='Bearer fixture-key') {
    http_response_code(401);echo json_encode(['error'=>['message'=>'Synthetic authorization mismatch']]);return;
}
$request=json_decode((string)file_get_contents('php://input'),true);
if (!is_array($request)||($request['model']??'')!=='test-model'||($request['stream']??null)!==true
    ||($request['store']??null)!==false||($request['reasoning']['effort']??'')!=='low'
    ||($request['include']??null)!==['reasoning.encrypted_content']
    ||($request['instructions']??'')!=='Fixture system' || !is_array($request['input']??null)) {
    http_response_code(422);echo json_encode(['error'=>['message'=>'Synthetic Responses request shape mismatch']]);return;
}
$user=null;
foreach($request['input'] as $item) if(($item['role']??'')==='user'){$user=$item;break;}
$parts=$user['content']??null;
if(!is_array($parts)||($parts[0]['type']??'')!=='input_text'||($parts[0]['text']??'')!=='Fixture multimodal'
    ||($parts[1]['type']??'')!=='input_image'||($parts[1]['image_url']??'')!=='data:image/png;base64,aW1hZ2U='
    ||($parts[2]['type']??'')!=='input_file'||($parts[2]['filename']??'')!=='fixture.pdf'
    ||($parts[2]['file_data']??'')!=='data:application/pdf;base64,cGRm') {
    http_response_code(422);echo json_encode(['error'=>['message'=>'Synthetic multimodal mapping mismatch']]);return;
}
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void {
    echo 'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";
};
$send('response.created',['response'=>['id'=>'resp_fixture','status'=>'in_progress']]);
$send('response.output_text.delta',['item_id'=>'msg_fixture','output_index'=>0,'content_index'=>0,'delta'=>'你好']);
foreach($request['input'] as $item) {
    if(($item['role']??'')==='user' && ($item['content']??null)==='Fixture cancel') {
        while(ob_get_level()>0) ob_end_flush();
        flush();
        usleep(500000);
        break;
    }
}
$send('response.output_text.delta',['item_id'=>'msg_fixture','output_index'=>0,'content_index'=>0,'delta'=>'，世界']);
$send('response.output_item.done',['output_index'=>0,'item'=>['id'=>'msg_fixture','type'=>'message','status'=>'completed','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'你好，世界','annotations'=>[]]]]]);
$send('response.completed',['response'=>['id'=>'resp_fixture','status'=>'completed','output'=>[['id'=>'msg_fixture','type'=>'message','status'=>'completed','role'=>'assistant','content'=>[['type'=>'output_text','text'=>'你好，世界','annotations'=>[]]]]]]]);
