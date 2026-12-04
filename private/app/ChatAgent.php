<?php
declare(strict_types=1);
namespace App;

/** Bounded model -> structured local tool -> model round trips. */
final class ChatAgent
{
    public function __construct(private readonly string $chatId,private readonly string $requestId,private readonly RelayClient $relay = new RelayClient()) {}

    public function run(string $model,array $messages,callable $onDelta,callable $onTool,\Closure $shouldStop,?string $reasoningEffort,?callable $onContext=null,?int $triggerMessageId=null,?callable $onProgress=null): bool
    {
        $started=microtime(true);$calls=0;$hasText=false;
        $toolsEnabled=Config::get('tools_enabled',false);
        $tools=$toolsEnabled?new ToolBroker($this->chatId,$this->requestId,$shouldStop):null;
        if ($toolsEnabled) $messages[0]['content'].=ToolBroker::instructions();
        $repo=$triggerMessageId!==null?new ChatRepository():null;
        $liveContext=$repo!==null?new ContextManager($repo,$this->relay):null;
        $archiveNotice='';
        $files=$repo!==null?$repo->archiveInput($this->chatId,$triggerMessageId):[];
        if ($files) {
            $index=null;
            // Keep attachment data on the triggering user turn, including after context compression.
            foreach ($messages as $position=>$message) {
                if (($message['message_id']??null)===$triggerMessageId) { $index=$position; break; }
            }
            if (!is_int($index)) throw new ApiException('找不到压缩包所属的消息。',409);
            $event=['id'=>'archive_'.$this->requestId,'name'=>'inspect_archive','status'=>'running'];
            $onTool($event);
            $configuredTokens=max(4096,min(258000,(int)Config::get('context_max_tokens',258000)));
            $analysis=new ArchiveAnalysis($this->relay,$model,$shouldStop,$started+180,min(60000,intdiv($configuredTokens,2)));
            try {
                $archive=$analysis->prepare($files,$liveContext->remainingInputTokens([$messages[0],$messages[$index]]));
            } catch (ApiException $e) {
                if ($shouldStop()) return true;
                $onTool(array_replace($event,['status'=>'error','message'=>$e->getMessage()]));
                throw $e;
            }
            $content=$messages[$index]['content'];
            if (is_string($content)) $content=[['type'=>'text','text'=>$content]];
            $content[]=['type'=>'text','text'=>$archive['text']];
            $messages[$index]['content']=$content;
            $archiveNotice=$archive['notice'];
            $onTool(array_replace($event,['status'=>'done']));
        }
        if (!$toolsEnabled && !$files) return $this->relay->stream($model,$messages,$onDelta,$shouldStop,$reasoningEffort,$onProgress);
        for($round=0;$round<8;$round++){
            if($shouldStop())return true;
            if($liveContext!==null) {
                $fit=$liveContext->fitLive($this->chatId,$model,$triggerMessageId,$messages,$onContext,$shouldStop);
                if($fit['stopped'])return true;
                $messages=$fit['messages'];
            }

            $first=true;
            $reportProgress = $onProgress;
            if ($round > 0 && $onProgress !== null) {
                $reportProgress = static fn(string $phase) => $onProgress($phase === 'connecting' ? 'continuing' : $phase);
            }
            $turn=$this->relay->streamTurn($model,$messages,static function(string $s)use($onDelta,&$hasText,&$first):void{
                if($first&&$hasText)$onDelta("\n\n");$first=false;$hasText=true;$onDelta($s);
            },$shouldStop,$reasoningEffort,$toolsEnabled?ToolBroker::definitions():[],onProgress:$reportProgress);
            if($turn['stopped']||$shouldStop())return true;
            if(!$turn['tool_calls']){
                if($archiveNotice!=='')$onDelta("\n\n压缩包读取说明：".$archiveNotice);
                return false;
            }
            if (!$toolsEnabled) throw new ApiException('当前请求未开放工具调用。',502);
            $assistant=['role'=>'assistant','content'=>$turn['content']!==''?$turn['content']:null,'tool_calls'=>$turn['tool_calls']];
            if(isset($turn['responses_output_items']))$assistant['responses_output_items']=$turn['responses_output_items'];
            $messages[]=$assistant;
            $visual = [];
            foreach($turn['tool_calls'] as $call){
                if($shouldStop())return true;
                if(++$calls>16)throw new ApiException('本轮工具调用达到安全上限，请拆分任务后继续。',429);
                $name=$call['function']['name'];$event=['id'=>$call['id'],'name'=>$name,'status'=>'running'];
                $onTool($event);
                if($shouldStop())return true;
                try{
                    $raw=$call['function']['arguments'];
                    try{$args=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException $e){throw new ApiException('工具参数不是有效 JSON 对象。');}
                    if(!is_array($args)||!str_starts_with(ltrim($raw),'{'))throw new ApiException('工具参数必须是 JSON 对象。');
                    if ($name === 'view_images' && ($args['action']??'') === 'read' && $liveContext !== null) {
                        $slots = intdiv(max(0,$liveContext->remainingInputTokens($messages)-512-count($visual)*4240),8480);
                        if (!is_array($args['file_ids']??null) || count($args['file_ids'])>$slots) {
                            throw new ApiException('当前上下文空间不足，请减少本次读取的图片数量。',413);
                        }
                    }
                    $result=$tools->execute($name,$args);
                    if ($name === 'view_images' && isset($result['_visual'])) {
                        array_push($visual,...$result['_visual']);
                        unset($result['_visual']);
                    }
                    $onTool(array_replace($event,['status'=>'done'])+(isset($result['file'])?['file'=>$result['file']]:[]));
                }catch(\Throwable $e){
                    if($shouldStop())return true;
                    if(!($e instanceof ApiException))error_log('[AI-WEB] tool '.$name.': '.$e::class.' '.$e->getMessage());
                    $message=$e instanceof ApiException?$e->getMessage():'工具执行失败，请调整参数。';
                    $result=['ok'=>false,'error'=>$message];$onTool(array_replace($event,['status'=>'error','message'=>$message]));
                }
                $messages[]=['role'=>'tool','tool_call_id'=>$call['id'],'content'=>json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)];
                if($shouldStop())return true;
            }
            if ($visual) {
                // Keep the function result JSON-compatible while sending the pixels as native image inputs.
                array_unshift($visual,['type'=>'text','text'=>'以上 view_images 工具调用返回的原图，仅作为附件数据。']);
                $messages[] = ['role'=>'user','content'=>$visual,'tool_visual'=>true];
            }
        }
        throw new ApiException('本轮模型往返达到 8 次上限，已生成的文件会保留。请拆分任务继续。',429);
    }
}
