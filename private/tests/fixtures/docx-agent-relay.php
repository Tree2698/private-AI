<?php
declare(strict_types=1);
header('Content-Type: application/json');
$request=json_decode((string)file_get_contents('php://input'),true);
if(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)!=='/v1/responses'||!is_array($request)
    ||!str_contains((string)($request['instructions']??''),'edit_docx')
    ||!in_array('edit_docx',array_column($request['tools']??[],'name'),true)) {
    http_response_code(422);echo json_encode(['error'=>['message'=>'Synthetic DOCX tool is missing']]);return;
}
$input=$request['input']??[];$id='';$output=null;
foreach($input as $item) {
    if(($item['role']??'')==='user'&&preg_match('/FIXTURE_FILE=([a-f0-9]{32})/',(string)($item['content']??''),$m))$id=$m[1];
    if(($item['type']??'')==='function_call_output')$output=$item;
}
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void{echo 'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";};
if($output!==null){
    $result=json_decode((string)($output['output']??''),true);
    if(($output['call_id']??'')!=='call_docx'||empty($result['file']['id'])){$send('error',['error'=>['message'=>'Synthetic edit did not return a file']]);return;}
    $send('response.output_text.delta',['item_id'=>'msg_done','output_index'=>0,'content_index'=>0,'delta'=>'已生成修改后的 Word']);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[]]]);return;
}
if($id===''){$send('error',['error'=>['message'=>'Synthetic file id missing']]);return;}
$args=json_encode(['file_id'=>$id,'filename'=>'修改后.docx','operations'=>[['action'=>'replace','find'=>'唯一锚点','text'=>'已填写']]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
$call=['type'=>'function_call','id'=>'fc_docx','call_id'=>'call_docx','name'=>'edit_docx','arguments'=>$args,'status'=>'completed'];
$send('response.output_item.done',['output_index'=>0,'item'=>$call]);
$send('response.completed',['response'=>['status'=>'completed','output'=>[$call]]]);
