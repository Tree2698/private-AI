<?php
declare(strict_types=1);
namespace App;

final class DocumentGenerator
{
    public static function create(string $format,array $spec,string $path,\Closure $shouldStop): void
    {
        $python=(string)Config::get('document_python','');
        if(!is_file($python))throw new ApiException('文档生成运行环境暂时不可用。',503);
        $process=proc_open([$python,'-I','-X','utf8',dirname(__DIR__).'/workers/document_worker.py'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__),null,['bypass_shell'=>true,'create_new_console'=>false]);
        if(!is_resource($process))throw new ApiException('无法启动文档生成服务。',503);
        $json=json_encode(['format'=>$format,'spec'=>$spec,'output'=>$path],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $started=microtime(true);$status=['running'=>true,'exitcode'=>-1];$output='';$error='';
        try{
            // Input is bounded structured JSON. Paths/arguments are never supplied by the model.
            $sent=0;while($sent<strlen($json)){$n=fwrite($pipes[0],substr($json,$sent));if($n===false||$n===0)throw new ApiException('文档服务输入失败。',500);$sent+=$n;}
            fclose($pipes[0]);unset($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
            do{
                $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);
                if(strlen($output)+strlen($error)>32768)throw new ApiException('文档服务输出异常。',500);
                if($shouldStop())throw new ApiException('生成已停止。',409);
                if(microtime(true)-$started>30)throw new ApiException('文档生成超过 30 秒限制。',504);
                $status=proc_get_status($process);if($status['running'])usleep(50000);
            }while($status['running']);
            $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);
            $result=json_decode($output,true);
            if($status['exitcode']!==0||!is_array($result)||!($result['ok']??false)){
                error_log('[AI-WEB] document worker failed: '.mb_substr($error,0,2000));
                $public=is_array($result)&&isset($result['validation_error'])?(string)$result['validation_error']:'文档生成失败，请调整内容后重试。';
                throw new ApiException(mb_substr($public,0,200),422);
            }
        }finally{
            if($status['running'])proc_terminate($process);
            foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
            proc_close($process);
        }
    }
}
