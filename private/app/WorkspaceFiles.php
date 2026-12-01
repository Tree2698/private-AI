<?php
declare(strict_types=1);
namespace App;

/** Bounded editable text drafts, never executable tasks or arbitrary host files. */
final class WorkspaceFiles
{
    public function __construct(private readonly string $chatId) { ConversationWorkspace::validateId($chatId); }
    private function path(string $filename): string
    {
        $ext=ArtifactRepository::validateFilename($filename);
        if(in_array($ext,['docx','xlsx','pptx','pdf','zip'],true))throw new ApiException('工作草稿只支持文本、数据和源代码文件。');
        $path=ConversationWorkspace::folder($this->chatId,'workspace').'/'.$filename;
        if(is_link($path)||is_dir($path))throw new ApiException('工作区文件不可用。',409);
        return $path;
    }
    public function listing(): array
    {
        (new ChatRepository())->ensure($this->chatId);$dir=ConversationWorkspace::folder($this->chatId,'workspace');$files=[];
        if(is_dir($dir))foreach(new \DirectoryIterator($dir) as $entry){
            if($entry->isDot()||$entry->isLink()||!$entry->isFile()||str_starts_with($entry->getFilename(),'.'))continue;
            $files[]=['filename'=>$entry->getFilename(),'size_bytes'=>$entry->getSize()];
            if(count($files)>32)throw new ApiException('工作区最多保留 32 个草稿文件。',413);
        }
        usort($files,static fn($a,$b)=>strcmp($a['filename'],$b['filename']));return ['files'=>$files];
    }
    public function readForPowerShell(string $filename): string
    {
        (new ChatRepository())->ensure($this->chatId);
        return PowerShellWorkspace::readText($this->path($filename));
    }
    public function read(string $filename,int $offset=0,int $limit=20000): array
    {
        (new ChatRepository())->ensure($this->chatId);$path=$this->path($filename);
        if(!is_file($path))throw new ApiException('工作区文件不存在。',404);
        if(filesize($path)>512*1024)throw new ApiException('工作草稿超过 512KB。',413);
        $content=file_get_contents($path);
        if(!is_string($content)||!mb_check_encoding($content,'UTF-8')||str_contains($content,"\0"))throw new ApiException('工作草稿不是 UTF-8 文本。',422);
        $part=mb_substr($content,$offset,$limit);$next=$offset+mb_strlen($part);
        return ['filename'=>$filename,'content'=>$part,'revision'=>hash('sha256',$content),'total_chars'=>mb_strlen($content),'next_offset'=>$next<mb_strlen($content)?$next:null];
    }
    public function write(string $filename,string $content,string $revision): array
    {
        if(strlen($content)>512*1024||!mb_check_encoding($content,'UTF-8')||str_contains($content,"\0"))throw new ApiException('工作草稿需为 512KB 以内的 UTF-8 文本。',413);
        if(!preg_match('/^[a-f0-9]{64}$/D',$revision))throw new ApiException('工作草稿版本无效。');
        $db=Db::conn();$db->exec('BEGIN IMMEDIATE');
        try{
            (new ChatRepository())->ensure($this->chatId);$path=$this->path($filename);
            $current=is_file($path)?$this->read($filename,0,1000000):['revision'=>hash('sha256','')];
            if(!hash_equals($current['revision'],$revision))throw new ApiException('工作草稿已更新，请先读取最新版本。',409);
            $list=$this->listing()['files'];$size=array_sum(array_column($list,'size_bytes'))-(is_file($path)?filesize($path):0)+strlen($content);
            if((!is_file($path)&&count($list)>=32)||$size>4*1024*1024)throw new ApiException('每个工作区最多 32 文件、合计 4MB。',413);
            ConversationWorkspace::folder($this->chatId,'workspace',true);
            ConversationWorkspace::atomicWrite($path,$content);$db->exec('COMMIT');
            return ['filename'=>$filename,'revision'=>hash('sha256',$content),'size_bytes'=>strlen($content),'saved'=>true];
        }catch(\Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
}
