<?php
declare(strict_types=1);
namespace App;

/** Run the allowlisted editor with server-selected source and destination paths. */
final class DocxEditor
{
    public static function edit(string $source,array $operations,string $path,\Closure $shouldStop): void
    {
        self::run(['source'=>$source,'output'=>$path,'operations'=>$operations],$shouldStop);
    }
    public static function inspect(string $source,array $options,\Closure $shouldStop): array
    {
        return self::run(['source'=>$source,'mode'=>'inspect']+$options,$shouldStop);
    }
    private static function run(array $request,\Closure $shouldStop): array
    {
        $python=(string)Config::get('document_python','');
        if(!is_file($python))throw new ApiException('文档编辑运行环境暂时不可用。',503);
        $process=proc_open([$python,'-I','-X','utf8',dirname(__DIR__).'/workers/docx_editor.py'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__),null,['bypass_shell'=>true,'create_new_console'=>false]);
        if(!is_resource($process))throw new ApiException('无法启动文档编辑服务。',503);
        $json=json_encode($request,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $started=microtime(true);$status=['running'=>true,'exitcode'=>-1];$output='';$error='';
        try {
            $sent=0;while($sent<strlen($json)){$n=fwrite($pipes[0],substr($json,$sent));if($n===false||$n===0)throw new ApiException('文档服务输入失败。',500);$sent+=$n;}
            fclose($pipes[0]);unset($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
            do {
                $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);
                if(strlen($output)+strlen($error)>262144)throw new ApiException('文档服务输出异常。',500);
                if($shouldStop())throw new ApiException('编辑已停止。',409);
                if(microtime(true)-$started>30)throw new ApiException('文档编辑超过 30 秒限制。',504);
                $status=proc_get_status($process);if($status['running'])usleep(50000);
            } while($status['running']);
            $output.=stream_get_contents($pipes[1]);$error.=stream_get_contents($pipes[2]);
            if(strlen($output)+strlen($error)>262144)throw new ApiException('文档服务输出异常。',500);
            $result=json_decode($output,true);
            if($status['exitcode']!==0||!is_array($result)||!($result['ok']??false)) {
                $public=is_array($result)&&isset($result['validation_error'])?(string)$result['validation_error']:'文档编辑失败，原文件未更改。';
                throw new ApiException(mb_substr($public,0,200),422);
            }
            return $result;
        } finally {
            if($status['running'])proc_terminate($process);
            foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
            proc_close($process);
        }
    }
}
