<?php
declare(strict_types=1);
$body=json_decode((string)file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
$last=end($body['input']);
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void {
    echo 'event: '.$type."\ndata: ".json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";
};
if (($last['type']??'')==='function_call_output') {
    $hits=json_decode($last['output'],true)['hits']??[];
    $first=$hits[0]??[];
    $answer=str_contains($first['text']??'', '560 元')
        ? '住宿费用上限为 560 元（'.$first['filename'].'，片段 '.$first['chunk'].'）。' : '证据缺失';
    $send('response.output_text.delta',['item_id'=>'msg_rag','output_index'=>0,'content_index'=>0,'delta'=>$answer]);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[]]]);
    return;
}
if (!in_array('search_files',array_column($body['tools']??[],'name'),true)) {
    http_response_code(400);
    echo 'Missing tool';
    return;
}
$item=['type'=>'function_call','id'=>'fc_rag','call_id'=>'call_rag','name'=>'search_files',
    'arguments'=>json_encode(['query'=>'商务旅行期间订酒店的费用限额是多少？'],JSON_UNESCAPED_UNICODE),'status'=>'completed'];
$send('response.output_item.added',['output_index'=>0,'item'=>array_replace($item,['arguments'=>'','status'=>'in_progress'])]);
$send('response.function_call_arguments.done',['output_index'=>0,'item_id'=>$item['id'],'arguments'=>$item['arguments']]);
$send('response.output_item.done',['output_index'=>0,'item'=>$item]);
$send('response.completed',['response'=>['status'=>'completed','output'=>[$item]]]);
