<?php
declare(strict_types=1);
namespace App;

final class LocalFiles
{
    public function __construct(private readonly string $chatId) { (new ChatRepository())->ensure($chatId); }
    public function list(): array
    {
        $s=Db::conn()->prepare('SELECT id,filename,mime,size_bytes FROM attachments WHERE chat_id=? AND message_id IS NOT NULL ORDER BY created_at DESC LIMIT 60');$s->execute([$this->chatId]);
        $files=[];foreach($s->fetchAll() as $f)$files[]=$f+['source'=>'upload'];
        foreach((new ArtifactRepository())->forChat($this->chatId) as $f)$files[]=ArtifactRepository::publicFile($f)+['source'=>'generated'];
        return $files;
    }
    public function listImages(string $query, int $offset): array
    {
        $statement = Db::conn()->prepare("SELECT id AS file_id,filename,mime,message_id,size_bytes
            FROM attachments WHERE chat_id=? AND message_id IS NOT NULL
            AND mime IN ('image/png','image/jpeg','image/webp','image/gif')
            AND instr(lower(filename),lower(?))>0
            ORDER BY message_id DESC,rowid ASC LIMIT 25 OFFSET ?");
        $statement->bindValue(1,$this->chatId);
        $statement->bindValue(2,$query);
        $statement->bindValue(3,$offset,\PDO::PARAM_INT);
        $statement->execute();
        $images = $statement->fetchAll();
        return ['images'=>array_slice($images,0,24),'next_offset'=>count($images)>24?$offset+24:null];
    }

    public function get(string $id, bool $legacyFallback = true): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new ApiException('文件 ID 无效。',404);
        $s=Db::conn()->prepare('SELECT * FROM attachments WHERE id=? AND chat_id=? AND message_id IS NOT NULL');$s->execute([$id,$this->chatId]);
        if($f=$s->fetch()) {
            if(!preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,12}$/D',$f['saved_name']))throw new ApiException('文件不可用。',404);
            $path=ConversationWorkspace::attachmentPath($f,$legacyFallback);
        } else { $f=(new ArtifactRepository())->get($id,$this->chatId);$path=ConversationWorkspace::artifactPath($f,$legacyFallback); }
        if(!is_file($path)||is_link($path))throw new ApiException('文件内容不存在。',404);
        return $f+['private_path'=>$path];
    }
    public function read(string $id,int $offset,int $limit): array
    {
        $f=$this->get($id);$text=(string)($f['extracted_text']??'');
        $ext=strtolower(pathinfo($f['filename'],PATHINFO_EXTENSION));
        if($ext==='docx'&&!isset($f['saved_name']))$text=TextExtractor::extract($f['private_path'],'docx',$f['filename'],true);
        if (in_array($ext,['txt','md','csv','tsv','json','jsonl','xml','yaml','yml','html','css','js','ts','py','c','cpp','h','java','sql','tex','svg'],true)) {
            $raw=file_get_contents($f['private_path'],false,null,0,2*1024*1024);
            if(is_string($raw)&&!str_contains($raw,"\0"))$text=mb_check_encoding($raw,'UTF-8')?$raw:mb_convert_encoding($raw,'UTF-8','GB18030,GBK,UTF-8,ISO-8859-1');
        }
        $length=mb_strlen($text);$part=mb_substr($text,$offset,$limit);$next=$offset+mb_strlen($part);
        return ['file_id'=>$id,'filename'=>$f['filename'],'text'=>$part,'total_chars'=>$length,'next_offset'=>$next<$length?$next:null,
            'note'=>$f['mime']==='application/pdf'?'PDF 原件会作为原生视觉文件输入；这里仅返回可提取文字。':(str_starts_with($f['mime'],'image/')?'历史图片可用 view_images 查看原图。':'文本按字符分页；二进制文档返回提取文字。')];
    }
}
