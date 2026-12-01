<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
$make=static function(array $events):array{
    $text='';$stream=new \App\ResponsesStream(static function($delta)use(&$text):void{$text.=$delta;},'fixture-secret');
    foreach($events as [$type,$data])$stream->event($type,json_encode(['type'=>$type]+$data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    return [$stream,&$text];
};
[$stream,$text]=$make([
    ['response.output_text.done',['item_id'=>'msg_a','output_index'=>0,'content_index'=>0,'text'=>'完整正文']],
    ['response.completed',['response'=>['status'=>'completed','output'=>[]]]],
]);
$result=$stream->finish();
if($result['content']!=='完整正文')throw new RuntimeException('A completed text event must provide text when no deltas arrive');
[$stream,$text]=$make([
    ['response.output_text.delta',['item_id'=>'msg_b','output_index'=>0,'content_index'=>0,'delta'=>'完整']],
    ['response.output_text.delta',['item_id'=>'msg_b','output_index'=>0,'content_index'=>0,'delta'=>'正文']],
    ['response.output_text.done',['item_id'=>'msg_b','output_index'=>0,'content_index'=>0,'text'=>'完整正文']],
    ['response.completed',['response'=>['status'=>'completed','output'=>[]]]],
]);
if($stream->finish()['content']!=='完整正文')throw new RuntimeException('Done events must not duplicate streamed text');
[$stream,$text]=$make([
    ['response.output_item.added',['output_index'=>0,'item'=>['type'=>'function_call','id'=>'fc_a','call_id'=>'call_a','name'=>'create_file','arguments'=>'','status'=>'in_progress']]],
    ['response.function_call_arguments.delta',['output_index'=>0,'item_id'=>'fc_a','delta'=>'{"filename":']],
    ['response.function_call_arguments.done',['output_index'=>0,'item_id'=>'fc_a','arguments'=>'{"filename":"a.txt","content":"safe"}']],
    ['response.completed',['response'=>['status'=>'completed','output'=>[]]]],
]);
$call=$stream->finish()['tool_calls'][0]??null;
if(($call['id']??'')!=='call_a'||($call['function']['arguments']??'')!=='{"filename":"a.txt","content":"safe"}')throw new RuntimeException('Finished argument event must be linked to the tool call');
$reject=static function(array $events,string $message)use($make):void{
    try{[$stream]=$make($events);$stream->finish();throw new RuntimeException($message);}
    catch(\App\ApiException $e){}
};
$reject([
    ['response.output_item.added',['output_index'=>0,'item'=>['type'=>'function_call','id'=>'fc_a','call_id'=>'call_a','name'=>'create_file','arguments'=>'','status'=>'in_progress']]],
    ['response.function_call_arguments.delta',['output_index'=>0,'item_id'=>'fc_a','delta'=>'{']],
    ['response.completed',['response'=>['status'=>'completed','output'=>[]]]],
],'Unfinished tool arguments must fail');
$reject([['response.output_text.delta',['delta'=>'partial']]],'Missing completed event must fail');
$bad=['type'=>'function_call','id'=>'fc_bad','call_id'=>'call_bad','name'=>'create_file','arguments'=>'{}','status'=>'incomplete'];
$reject([['response.completed',['response'=>['status'=>'completed','output'=>[$bad]]]]],'Incomplete tool call must fail');
$bad['status']='completed';
$reject([['response.completed',['response'=>['status'=>'completed','output'=>[$bad,$bad]]]]],'Duplicate tool call IDs must fail');
try{$make([['error',['error'=>['message'=>'invalid fixture-secret']]]]);throw new RuntimeException('Error event must fail');}
catch(\App\ApiException $e){if(str_contains($e->getMessage(),'fixture-secret'))throw new RuntimeException('Error must redact the key');}
[$stream]=$make([
    ['response.output_text.delta',['item_id'=>'msg_z','output_index'=>0,'content_index'=>0,'delta'=>'finished']],
    ['response.completed',['response'=>['status'=>'completed','output'=>[]]]],
    ['response.output_item.done',['output_index'=>1,'item'=>['type'=>'function_call','id'=>'fc_late','call_id'=>'call_late','name'=>'create_file','arguments'=>'{}','status'=>'completed']]],
]);
if($stream->finish()['tool_calls'])throw new RuntimeException('Events after completion must not introduce a tool call');
$changed=['type'=>'function_call','id'=>'fc_change','call_id'=>'call_change','name'=>'create_file','arguments'=>'{"filename":"two.txt"}','status'=>'completed'];
$reject([
    ['response.output_item.added',['output_index'=>0,'item'=>array_replace($changed,['arguments'=>'','status'=>'in_progress'])]],
    ['response.function_call_arguments.done',['output_index'=>0,'item_id'=>'fc_change','arguments'=>'{"filename":"one.txt"}']],
    ['response.output_item.done',['output_index'=>0,'item'=>$changed]],
    ['response.completed',['response'=>['status'=>'completed','output'=>[$changed]]]],
],'Contradictory finished arguments must not execute');
echo "PASS Responses stream completion, fallback, validated tools, truncation and key redaction\n";