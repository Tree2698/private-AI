<?php
declare(strict_types=1);
$body=json_decode((string)file_get_contents('php://input'),true);$input=$body['input']??[];$last=end($input);$first='';
foreach($input as $item)if(($item['role']??'')==='user'){$first=$item['content']??'';break;}
header('Content-Type: text/event-stream');
$send=static function(string $type,array $payload):void{echo 'event: '.$type."\n".'data: '.json_encode(['type'=>$type]+$payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n\n";};
$tool=static function(string $name,array $args)use($send):void{
    $arguments=json_encode($args,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$id='call_'.bin2hex(random_bytes(6));
    $item=['type'=>'function_call','id'=>'fc_'.$id,'call_id'=>$id,'name'=>$name,'arguments'=>$arguments,'status'=>'completed'];
    $send('response.output_item.added',['output_index'=>0,'item'=>array_replace($item,['arguments'=>'','status'=>'in_progress'])]);
    $send('response.function_call_arguments.delta',['output_index'=>0,'item_id'=>$item['id'],'delta'=>substr($arguments,0,intdiv(strlen($arguments),2))]);
    $send('response.function_call_arguments.done',['output_index'=>0,'item_id'=>$item['id'],'arguments'=>$arguments]);
    $send('response.output_item.done',['output_index'=>0,'item'=>$item]);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[$item]]]);
};
if($first==='loop'){$tool('list_files',[]);return;}
if(($last['role']??'')==='user'){$first==='cancel_create'?$tool('create_file',['filename'=>'cancel.txt','content'=>'should not exist']):$tool('read_skill',['name'=>'files']);return;}
if(($last['type']??'')==='function_call_output'){
    $result=json_decode((string)($last['output']??''),true);
    if(isset($result['instructions'])){$tool('create_file',['filename'=>'结果.md','content'=>"# 实际生成\n测试内容"]);return;}
    $answer=isset($result['file'])?'已创建文件：'.$result['file']['filename']:'工具已返回';
    $send('response.output_text.delta',['item_id'=>'msg_done','output_index'=>0,'content_index'=>0,'delta'=>$answer]);
    $send('response.completed',['response'=>['status'=>'completed','output'=>[]]]);
}
