<?php
declare(strict_types=1);
namespace App;

final class RelayClient
{
    private array $credentials;
    private ?array $route=null;
    private ?\Closure $routeResolver;

    /** Optional injected routing is for trusted local test code only. */
    public function __construct(?array $credentials=null, ?\Closure $routeResolver=null)
    {
        $this->credentials=$credentials??(new AccountRepository())->credentials(Auth::userId());
        $this->routeResolver=$routeResolver;
    }
    private function initHandle(string $endpoint = 'responses'): mixed
    {
        if($this->route===null) {
            $base=(string)($this->credentials['api_base_url']??'');
            $this->route=$this->routeResolver!==null?($this->routeResolver)($base):ApiEndpoint::resolve($base);
        }
        $base=rtrim((string)$this->route['base'],'/');
        $base=preg_replace('~/(?:chat/completions|responses|models)$~i','',$base);
        if(!is_string($base)||$base==='')throw new ApiException('API 线路格式不正确。',422);
        $curl=curl_init($base.'/'.$endpoint);
        if($curl===false)throw new ApiException('无法初始化 API 请求。',500);
        $routing=[CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
        if($this->routeResolver===null) {
            $routing[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
            if(!empty($this->route['resolve']))$routing[CURLOPT_RESOLVE]=$this->route['resolve'];
        }
        curl_setopt_array($curl,$routing);return $curl;
    }
    public function listModels(): array
    {
        $curl = $this->initHandle('models');
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.(string) $this->credentials['api_key'], 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>8,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($curl);
        }
        $payload = json_decode($body, true);
        if ($ok === false || $status < 200 || $status >= 300 || !is_array($payload['data'] ?? null)) {
            throw new ApiException('暂时无法获取中转站模型列表。', 502);
        }
        $ids = [];
        $key = (string) $this->credentials['api_key'];
        foreach ($payload['data'] as $entry) {
            $id = $entry['id'] ?? null;
            if (is_string($id) && ($key === '' || !str_contains($id, $key)) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./:+@-]{0,199}$~D', $id)) $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING | SORT_FLAG_CASE);
        return array_slice($ids, 0, 1000);
    }

    private function redact(string $message): string
    {
        $key=(string)($this->credentials['api_key']??'');
        return $key!==''?str_replace($key,'[已隐藏]',$message):$message;
    }
    private function upstreamError(int $status,string $response): ApiException
    {
        $json=json_decode($response,true);$issue=is_array($json)?($json['error']??null):null;
        $message=is_array($issue)?($issue['message']??''):(is_string($issue)?$issue:($json['message']??''));
        $message=is_string($message)?mb_substr($this->redact($message),0,240):'';
        return new ApiException('中转站返回 HTTP '.$status.($message!==''?'：'.$message:'。请检查模型、余额和接口地址。'),502);
    }
    public function complete(string $model,array $messages,?string $reasoningEffort=null,?callable $shouldStop=null): string
    {
        $stop=$shouldStop??static fn():bool=>false;
        $turn=$this->streamTurn($model,$messages,static function(string $s):void{},$stop,$reasoningEffort,[],(int)Config::get('api_timeout_seconds',120));
        if($turn['stopped'])throw new ApiException('已停止上下文压缩。',409);
        if($turn['tool_calls'])throw new ApiException('模型请求执行工具，但当前请求未开放工具调用。',502);
        return $turn['content'];
    }
    public function stream(string $model,array $messages,callable $onDelta,callable $shouldStop,?string $reasoningEffort=null,?callable $onProgress=null): bool
    {
        $turn=$this->streamTurn($model,$messages,$onDelta,$shouldStop,$reasoningEffort,onProgress:$onProgress);
        if($turn['tool_calls'])throw new ApiException('模型请求执行工具，但当前请求未开放工具调用。',502);
        return $turn['stopped'];
    }
    public function streamTurn(string $model,array $messages,callable $onDelta,callable $shouldStop,?string $reasoningEffort=null,array $tools=[],?int $timeoutSeconds=null,?callable $onProgress=null): array
    {
        $body=ResponsesRequest::encode($model,$messages,true,$reasoningEffort,$tools);
        $curl=$this->initHandle();
        $handler=new ResponsesStream($onDelta,(string)($this->credentials['api_key']??''));
        $firstWait = max(1, (int) Config::get('api_first_progress_seconds', 180));
        $idleWait = max(1, (int) Config::get('api_idle_timeout_seconds', 120));
        $deadline = hrtime(true) / 1e9 + $firstWait;
        $phase = null;
        if ($onProgress !== null) $onProgress('connecting');
        $parser = new SseParser(static function (string $event, string $data) use ($handler, &$deadline, &$phase, $idleWait, $onProgress): void {
            $activity = $handler->event($event, $data);
            if ($activity === null) return;
            $deadline = hrtime(true) / 1e9 + $idleWait;
            if ($activity !== $phase) {
                $phase = $activity;
                if ($onProgress !== null) $onProgress($phase);
            }
        });
        $idle = false;
        $isIdle = static function () use (&$deadline, &$idle, $handler): bool {
            return $idle = !$handler->completed() && hrtime(true) / 1e9 >= $deadline;
        };
        $errorBody='';$parserError=null;$totalBytes=0;$stopped=false;
        curl_setopt_array($curl,[
            CURLOPT_POST=>true,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.(string)$this->credentials['api_key'],'Content-Type: application/json','Accept: text/event-stream','Cache-Control: no-cache'],
            CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>15,
            CURLOPT_TIMEOUT=>$timeoutSeconds===null?0:max(1,$timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_BUFFERSIZE=>1024,CURLOPT_NOPROGRESS=>false,
            CURLOPT_XFERINFOFUNCTION=>static function()use(&$stopped,$shouldStop,$isIdle):int{
                if($shouldStop()){$stopped=true;return 1;}return $isIdle()?1:0;
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use($parser,&$parserError,&$errorBody,&$totalBytes,&$stopped,$shouldStop,$isIdle,$handler):int{
                if($shouldStop()){$stopped=true;return 0;}
                if($isIdle())return 0;
                $status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);
                if($status<200||$status>=300){if(strlen($errorBody)<32768)$errorBody.=substr($chunk,0,32768-strlen($errorBody));return strlen($chunk);}
                $totalBytes+=strlen($chunk);
                if($totalBytes>16*1024*1024){$parserError=new ApiException('流式回复超过 16MB 安全限制。',502);return 0;}
                try{$parser->push($chunk);}catch(\Throwable $e){$parserError=$e;return 0;}
                return $handler->completed()?0:strlen($chunk);
            },
        ]);
        try{$ok=curl_exec($curl);$error=curl_error($curl);$status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);}
        finally{curl_close($curl);}
        if($stopped||$shouldStop())return ['stopped'=>true,'content'=>$handler->content(),'tool_calls'=>[]];
        if($parserError)throw $parserError;
        if($handler->completed()) return $handler->finish();
        if($idle) {
            $seconds = $phase === null ? $firstWait : $idleWait;
            $message = $phase === null ? '中转站在 '.$seconds.' 秒内没有返回有效模型输出' : '模型连续 '.$seconds.' 秒没有有效进展';
            $saved = $handler->content() !== '' ? '已生成的正文会保留。' : '';
            throw new ApiException($message.'，已停止等待。'.$saved.'可以降低思考强度后重试。',504);
        }
        if($ok===false)throw new ApiException('中转站流式连接中断：'.mb_substr($this->redact($error),0,180),502);
        if($status<200||$status>=300)throw $this->upstreamError($status,$errorBody);
        $parser->finish();
        return $handler->finish();
    }
}