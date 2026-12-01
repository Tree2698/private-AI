<?php
declare(strict_types=1);
namespace App;

/** Maps the application's conversation representation to Responses API input items. */
final class ResponsesRequest
{
    public static function encode(string $model,array $messages,bool $stream,?string $reasoningEffort=null,array $tools=[]): string
    {
        $input=[];$instructions=[];
        foreach($messages as $message) {
            $role=$message['role']??'';
            $content=$message['content']??'';
            if($role==='system'||$role==='developer') {
                if(!is_string($content))throw new ApiException('系统指令格式无效。',422);
                $instructions[]=$content;continue;
            }
            if($role==='user') {
                if(is_array($content)) {
                    $parts=[];
                    foreach($content as $part) {
                        if(!is_array($part))throw new ApiException('消息附件格式无效。',422);
                        $type=$part['type']??'';
                        if($type==='text') $parts[]=['type'=>'input_text','text'=>(string)($part['text']??'')];
                        elseif($type==='image_url') {
                            $image=$part['image_url']??[];
                            if(!is_array($image)||!is_string($image['url']??null))throw new ApiException('图片输入格式无效。',422);
                            $parts[]=['type'=>'input_image','image_url'=>$image['url'],'detail'=>(string)($image['detail']??'auto')];
                        } elseif($type==='file') {
                            $file=$part['file']??[];
                            if(!is_array($file)||!is_string($file['filename']??null)||!is_string($file['file_data']??null))throw new ApiException('文件输入格式无效。',422);
                            $parts[]=['type'=>'input_file','filename'=>$file['filename'],'file_data'=>$file['file_data']];
                        } else throw new ApiException('不支持的消息附件类型。',422);
                    }
                    $content=$parts;
                } elseif(!is_string($content)) throw new ApiException('用户消息格式无效。',422);
                $input[]=['role'=>'user','content'=>$content];continue;
            }
            if($role==='assistant') {
                if(isset($message['responses_output_items'])) {
                    if(!is_array($message['responses_output_items']))throw new ApiException('模型上下文格式无效。',422);
                    foreach($message['responses_output_items'] as $item) {
                        if(!is_array($item)||!in_array($item['type']??'',['message','reasoning','function_call'],true))throw new ApiException('模型上下文类型无效。',422);
                        $input[]=$item;
                    }
                } else {
                    if(is_string($content)&&$content!=='')$input[]=['role'=>'assistant','content'=>$content];
                    foreach(($message['tool_calls']??[]) as $call) {
                        if(!is_array($call)||!is_string($call['id']??null)||!is_string($call['function']['name']??null)||!is_string($call['function']['arguments']??null))throw new ApiException('工具调用上下文格式无效。',422);
                        $input[]=['type'=>'function_call','call_id'=>$call['id'],'name'=>$call['function']['name'],'arguments'=>$call['function']['arguments']];
                    }
                }
                continue;
            }
            if($role==='tool') {
                if(!is_string($message['tool_call_id']??null)||!is_string($content))throw new ApiException('工具结果格式无效。',422);
                $input[]=['type'=>'function_call_output','call_id'=>$message['tool_call_id'],'output'=>$content];continue;
            }
            throw new ApiException('对话上下文格式无效。',422);
        }
        $payload=['model'=>$model,'input'=>$input,'stream'=>$stream,'store'=>false,'include'=>['reasoning.encrypted_content']];
        if($instructions)$payload['instructions']=implode("\n",$instructions);
        $effort=ReasoningEffort::resolve($reasoningEffort);
        if($effort!==null)$payload['reasoning']=['effort'=>$effort];
        if($tools) {
            $mapped=[];
            foreach($tools as $tool) {
                $fn=$tool['function']??null;
                if(($tool['type']??'')!=='function'||!is_array($fn)||!is_string($fn['name']??null)||!isset($fn['parameters']))throw new ApiException('工具定义格式无效。',422);
                $mapped[]=['type'=>'function','name'=>$fn['name'],'description'=>(string)($fn['description']??''),'parameters'=>$fn['parameters'],'strict'=>false];
            }
            $payload['tools']=$mapped;$payload['tool_choice']='auto';
        }
        return json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }
}
