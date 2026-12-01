<?php
declare(strict_types=1);
namespace App;

/** Ordered bounded transfers. All paths are chosen by the server inside the owned chat. */
final class ChunkedUpload
{
    public const CHUNK_BYTES=2097152;
    private \PDO $db;
    public function __construct()
    {
        $this->db=Db::conn();
        $this->db->exec('CREATE TABLE IF NOT EXISTS upload_transfers(
            id TEXT PRIMARY KEY, chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
            filename TEXT NOT NULL,total_bytes INTEGER NOT NULL,received_bytes INTEGER NOT NULL DEFAULT 0,
            finishing INTEGER NOT NULL DEFAULT 0,updated_at INTEGER NOT NULL)');
    }
    public static function path(string $chatId,string $transferId): string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$transferId))throw new ApiException('上传任务 ID 无效。',404);
        $path=ConversationWorkspace::folder($chatId,'uploads').'/.incoming-'.$transferId.'.part';
        if(is_link($path))throw new ApiException('上传暂存文件不可用。',409);
        return $path;
    }
    private function get(string $id): array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new ApiException('上传任务 ID 无效。',404);
        $s=$this->db->prepare('SELECT t.* FROM upload_transfers t JOIN chats c ON c.id=t.chat_id WHERE t.id=? AND c.user_id=?');
        $s->execute([$id,Auth::userId()]);$row=$s->fetch();
        if(!$row)throw new ApiException('上传任务不存在或无权访问。',404);
        return $row;
    }
    private function cleanupExpired(): void
    {
        $s=$this->db->prepare('SELECT id,chat_id FROM upload_transfers WHERE updated_at<? LIMIT 100');$s->execute([time()-3600]);
        foreach($s->fetchAll() as $row){
            $path=self::path($row['chat_id'],$row['id']);
            if(!is_file($path)||@unlink($path))$this->db->prepare('DELETE FROM upload_transfers WHERE id=?')->execute([$row['id']]);
        }
    }
    public function start(string $chatId,string $name,int $size): array
    {
        (new ChatRepository())->ensure($chatId);
        $maximum=(int)Config::get('max_file_mb',48)*1024*1024;
        if($size<1||$size>$maximum)throw new ApiException('单文件大小不能超过 48MB。',413);
        $name=mb_substr(trim(str_replace(["\0",'\\','/'],'_',$name)),0,120);
        if(!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),FileService::extensions(),true))throw new ApiException('不支持这种附件格式。',422);
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            (new ChatRepository())->ensure($chatId);$this->cleanupExpired();
            $s=$this->db->prepare('SELECT COUNT(*) FROM upload_transfers WHERE chat_id=?');$s->execute([$chatId]);
            if((int)$s->fetchColumn()>=2||(int)$this->db->query('SELECT COALESCE(SUM(total_bytes),0) FROM upload_transfers')->fetchColumn()+$size>512*1024*1024)throw new ApiException('未完成的上传过多，请稍后重试。',429);
            $id=bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO upload_transfers(id,chat_id,filename,total_bytes,updated_at) VALUES(?,?,?,?,?)')->execute([$id,$chatId,$name,$size,time()]);
            $this->db->exec('COMMIT');
            return ['ok'=>true,'transfer_id'=>$id,'chunk_size'=>self::CHUNK_BYTES];
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public function chunk(string $id,int $offset,array $upload): array
    {
        if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new ApiException('上传分段无效。',400);
        $size=filesize($upload['tmp_name']);
        if($size===false||$size<1||$size>self::CHUNK_BYTES)throw new ApiException('上传分段超过限制。',413);
        $this->db->exec('BEGIN IMMEDIATE');$handle=null;$oldSize=null;$path=null;
        try{
            $row=$this->get($id);
            if((int)$row['finishing']!==0||$offset!==(int)$row['received_bytes'])throw new ApiException('上传分段顺序无效，请重新上传。',409);
            $expected=min(self::CHUNK_BYTES,(int)$row['total_bytes']-$offset);
            if($size!==$expected)throw new ApiException('上传分段大小与预期不符。',409);
            $path=self::path($row['chat_id'],$id);$oldSize=$offset;
            $handle=@fopen($path,$offset===0?'x+b':'r+b');
            if(!is_resource($handle))throw new ApiException('无法写入上传暂存文件。',409);
            if((int)fstat($handle)['size']!==$offset)throw new ApiException('上传暂存长度不一致，请重新上传。',409);
            fseek($handle,0,SEEK_END);
            $source=fopen($upload['tmp_name'],'rb');
            try{$copied=stream_copy_to_stream($source,$handle,self::CHUNK_BYTES+1);}finally{fclose($source);}
            if($copied!==$size||!fflush($handle))throw new ApiException('上传分段保存失败。',500);
            $next=$offset+$size;
            $this->db->prepare('UPDATE upload_transfers SET received_bytes=?,updated_at=? WHERE id=?')->execute([$next,time(),$id]);
            $this->db->exec('COMMIT');
            return ['ok'=>true,'received_bytes'=>$next];
        }catch(\Throwable $e){
            if(is_resource($handle)&&$oldSize!==null){ftruncate($handle,$oldSize);fflush($handle);}
            $this->db->exec('ROLLBACK');throw $e;
        }finally{if(is_resource($handle))fclose($handle);if($path!==null&&$oldSize===0&&is_file($path)&&filesize($path)===0)@unlink($path);}
    }
    public function finish(string $id): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            $row=$this->get($id);$path=self::path($row['chat_id'],$id);
            if((int)$row['finishing']!==0||(int)$row['received_bytes']!==(int)$row['total_bytes']||!is_file($path)||filesize($path)!==(int)$row['total_bytes'])throw new ApiException('文件尚未完整上传，请重新上传。',409);
            $this->db->prepare('UPDATE upload_transfers SET finishing=1,updated_at=? WHERE id=?')->execute([time(),$id]);
            $this->db->exec('COMMIT');
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
        try{
            return ['ok'=>true,'file'=>(new FileService())->uploadAssembled($row['chat_id'],$id,$row['filename'],(int)$row['total_bytes'])];
        }finally{
            if(is_file($path))@unlink($path);
            $this->db->prepare('DELETE FROM upload_transfers WHERE id=?')->execute([$id]);
        }
    }
    public function abort(string $id): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            $row=$this->get($id);
            if((int)$row['finishing']!==0)throw new ApiException('文件正在处理。',409);
            $path=self::path($row['chat_id'],$id);
            if(is_file($path)&&!@unlink($path))throw new ApiException('无法撤销上传，请稍后重试。',409);
            $this->db->prepare('DELETE FROM upload_transfers WHERE id=?')->execute([$id]);
            $this->db->exec('COMMIT');return ['ok'=>true];
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
}
