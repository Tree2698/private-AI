<?php
declare(strict_types=1);
namespace App;

/** Handles typed Responses SSE events and only exposes completed tool calls. */
final class ResponsesStream
{
    private string $answer='';
    private bool $completed=false;
    private array $output=[];
    private array $doneItems=[];
    private array $addedCalls=[];
    private array $argumentsDone=[];
    private array $textParts=[];
    private \Closure $onDelta;
    public function __construct(callable $onDelta,private readonly string $secret)
    {
        $this->onDelta=\Closure::fromCallable($onDelta);
    }
    public function content(): string { return $this->answer; }
    public function completed(): bool { return $this->completed; }

    public function event(string $event,string $data): ?string
    {
        if($data==='[DONE]')return null;
        $json=json_decode($data,true);
        if(!is_array($json))throw new ApiException('中转站返回了无效的流式 JSON 数据。',502);
        $type=is_string($json['type']??null)?$json['type']:$event;
        if($type==='error'||$type==='response.failed'||$type==='response.incomplete'||isset($json['error'])) {
            $issue=$json['error']??($json['response']['error']??null);
            $message=is_array($issue)?($issue['message']??''):(is_string($issue)?$issue:($json['message']??''));
            if(!is_string($message)||$message==='')$message='生成未完成。';
            if($this->secret!=='')$message=str_replace($this->secret,'[已隐藏]',$message);
            throw new ApiException('中转站错误：'.mb_substr($message,0,240),502);
        }
        if($this->completed)return null;
        if (in_array($type, ['response.reasoning_summary_text.delta','response.reasoning_text.delta'], true)) {
            return is_string($json['delta'] ?? null) && $json['delta'] !== '' ? 'thinking' : null;
        }
        if ($type === 'response.function_call_arguments.delta') {
            return is_string($json['delta'] ?? null) && $json['delta'] !== '' ? 'preparing_tool' : null;
        }
        if($type==='response.output_text.delta'||$type==='response.refusal.delta') {
            $delta=$json['delta']??null;
            if(!is_string($delta))throw new ApiException('中转站返回的正文格式无效。',502);
            $part=(string)($json['item_id']??($json['output_index']??0)).':'.(string)($json['content_index']??0);
            $this->textParts[$part]=($this->textParts[$part]??'').$delta;
            if($delta!==''){$this->answer.=$delta;($this->onDelta)($delta);return 'replying';}
        } elseif($type==='response.output_text.done'||$type==='response.refusal.done') {
            $text=$type==='response.output_text.done'?($json['text']??null):($json['refusal']??null);
            if(!is_string($text))throw new ApiException('中转站返回的正文格式无效。',502);
            $part=(string)($json['item_id']??($json['output_index']??0)).':'.(string)($json['content_index']??0);
            if(!array_key_exists($part,$this->textParts)) {
                $this->textParts[$part]=$text;
                if($text!==''){$this->answer.=$text;($this->onDelta)($text);return 'replying';}
            } elseif($this->textParts[$part]!==$text)throw new ApiException('中转站返回的流式正文不完整。',502);
        } elseif($type==='response.output_item.added') {
            $index=$json['output_index']??null;$item=$json['item']??null;
            if(is_int($index)&&$index>=0&&$index<64&&is_array($item)&&($item['type']??'')==='function_call')$this->addedCalls[$index]=$item;
        } elseif($type==='response.output_item.done') {
            $index=$json['output_index']??null;$item=$json['item']??null;
            if(!is_int($index)||$index<0||$index>=64||!is_array($item))throw new ApiException('中转站返回的输出项目格式无效。',502);
            $this->doneItems[$index]=$item;
        } elseif($type==='response.function_call_arguments.done') {
            $index=$json['output_index']??null;$arguments=$json['arguments']??null;
            if(!is_int($index)||$index<0||$index>=64||!is_string($arguments))throw new ApiException('工具调用参数格式无效。',502);
            $this->argumentsDone[$index]=$arguments;
        } elseif($type==='response.completed') {
            $response=$json['response']??null;
            if(!is_array($response)||($response['status']??'')!=='completed')throw new ApiException('中转站未完成生成。',502);
            $this->completed=true;$this->output=is_array($response['output']??null)?$response['output']:[];
        }
        return null;
    }
    public function finish(): array
    {
        if(!$this->completed)throw new ApiException('中转站提前结束了 Responses 流式连接。',502);
        $items=$this->doneItems;
        foreach($this->output as $index=>$item)if(is_int($index)&&is_array($item))$items[$index]=$item;
        foreach($this->addedCalls as $index=>$item) {
            if(!isset($items[$index])&&isset($this->argumentsDone[$index])) {
                $item['arguments']=$this->argumentsDone[$index];$item['status']='completed';$items[$index]=$item;
            }
            if(!isset($items[$index])||($items[$index]['type']??'')!=='function_call')throw new ApiException('工具调用参数被截断，未执行任何工具。',502);
            if(isset($this->argumentsDone[$index])&&($items[$index]['arguments']??null)!==$this->argumentsDone[$index])throw new ApiException('工具调用参数不一致，未执行任何工具。',502);
            foreach(['id','call_id','name'] as $field) {
                if(isset($item[$field])&&$item[$field]!==($items[$index][$field]??null))throw new ApiException('工具调用信息不一致，未执行任何工具。',502);
            }
        }
        ksort($items);$items=array_values($items);$calls=[];$bytes=0;
        foreach($items as $item) {
            if(($item['type']??'')!=='function_call')continue;
            $id=$item['call_id']??null;$name=$item['name']??null;$args=$item['arguments']??null;
            if(isset($item['status'])&&$item['status']!=='completed')throw new ApiException('工具调用参数被截断，未执行任何工具。',502);
            if(!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$id)
                ||!is_string($name)||!preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$name)||!is_string($args))throw new ApiException('中转站返回的工具调用不完整。',502);
            $bytes+=strlen($id)+strlen($name)+strlen($args);
            if($bytes>262144||count($calls)>=6)throw new ApiException('工具调用超过安全限制。',502);
            $calls[]=['id'=>$id,'type'=>'function','function'=>['name'=>$name,'arguments'=>$args]];
        }
        if(count(array_unique(array_column($calls,'id')))!==count($calls))throw new ApiException('中转站重复了工具调用 ID。',502);
        if($this->answer==='') {
            foreach($items as $item)if(($item['type']??'')==='message') {
                foreach(($item['content']??[]) as $part) {
                    $text=($part['type']??'')==='output_text'?($part['text']??''):(($part['type']??'')==='refusal'?($part['refusal']??''):'');
                    if(is_string($text)&&$text!==''){$this->answer.=$text;($this->onDelta)($text);return 'replying';}
                }
            }
        }
        if($this->answer===''&&!$calls)throw new ApiException('接口已响应，但没有返回可显示的文字。',502);
        return ['stopped'=>false,'content'=>$this->answer,'tool_calls'=>$calls,'responses_output_items'=>$items];
    }
}