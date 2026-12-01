<?php
declare(strict_types=1);
$request=json_decode((string)file_get_contents('php://input'),true);
$input=$request['input']??[];$system=(string)($request['instructions']??'');
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void{echo 'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";};
$text=static function(string $text)use($send):void{
    $send('response.output_text.delta',['item_id'=>'msg_fixture','output_index'=>0,'content_index'=>0,'delta'=>$text]);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[]]]);
};
if(empty($request['tools'])){$text('已读取文件，保留关键结果和文件标识。');return;}
if(str_contains($system,'<compressed_tool_context>')){$text('工具输出已压缩并整理');return;}
$last=end($input);
if(($last['type']??'')==='function_call_output'){$text('WITHOUT_COMPRESSION');return;}
$arguments=json_encode(['file_id'=>str_repeat('b',32),'limit'=>20000],JSON_THROW_ON_ERROR);
$item=['type'=>'function_call','id'=>'fc_read','call_id'=>'call_read','name'=>'read_file','arguments'=>$arguments,'status'=>'completed'];
$send('response.output_item.done',['output_index'=>0,'item'=>$item]);
$send('response.completed',['response'=>['status'=>'completed','output'=>[$item]]]);
