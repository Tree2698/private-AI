<?php
declare(strict_types=1);
namespace App;

/** Account-owned persistent attachments and generated files share one quota. */
final class AccountStorage
{
    private \PDO $db;
    private string $owner;
    public function __construct(){ $this->db=Db::conn();$this->owner=Auth::userId();new ArtifactRepository(); }
    private function rows(): array
    {
        $s=$this->db->prepare("SELECT a.id,a.chat_id,a.message_id,a.filename,a.saved_name,a.mime,a.created_at,'upload' AS source,c.title AS chat_title FROM attachments a JOIN chats c ON c.id=a.chat_id WHERE c.user_id=?");$s->execute([$this->owner]);$files=$s->fetchAll();
        $s=$this->db->prepare("SELECT a.id,a.chat_id,a.message_id,a.filename,a.mime,a.created_at,a.request_id,'artifact' AS source,c.title AS chat_title FROM artifacts a JOIN chats c ON c.id=a.chat_id WHERE c.user_id=?");$s->execute([$this->owner]);
        return array_merge($files,$s->fetchAll());
    }
    public static function limit(): int{return max(1,(int)Config::get('account_storage_bytes',2147483648));}
    public static function busy(string $chatId,?string $exceptRequest=null): bool
    {
        ConversationWorkspace::validateId($chatId);
        foreach(glob(dirname(__DIR__).'/storage/runtime/'.$chatId.'_*.active')?:[] as $path){
            if($exceptRequest!==null&&basename($path)===$chatId.'_'.$exceptRequest.'.active')continue;
            if(!is_link($path)&&is_file($path)&&(int)filemtime($path)>time()-3600)return true;
        }
        return GenerationJobs::busy($chatId,$exceptRequest);
    }
    private function files(): array
    {
        $files=$this->rows();
        foreach($files as &$f){
            $path=$f['source']==='upload'?ConversationWorkspace::attachmentPath($f):ArtifactRepository::path($f);clearstatcache(true,$path);
            $f['available']=is_file($path);$f['size_bytes']=$f['available']?(int)filesize($path):0;
            $f['modified_at']=$f['available']?(int)filemtime($path):(int)$f['created_at'];
        }unset($f);
        return $files;
    }
    public function listing(int $page=1,string $query='',string $source='all',string $chatId=''): array
    {
        if($page<1||$page>100000||mb_strlen($query)>120||!in_array($source,['all','upload','artifact'],true))throw new ApiException('文件列表参数无效。');
        if ($chatId !== '') (new ChatRepository())->ensure($chatId);
        $files=$this->files();$used=array_sum(array_column($files,'size_bytes'));$all=count($files);
        $groups = [];
        foreach ($files as $file) {
            $id = $file['chat_id'];
            $groups[$id] ??= ['chat_id'=>$id, 'title'=>$file['chat_title'], 'total'=>0, 'used_bytes'=>0, 'modified_at'=>0];
            $groups[$id]['total']++;
            $groups[$id]['used_bytes'] += $file['size_bytes'];
            $groups[$id]['modified_at'] = max($groups[$id]['modified_at'], $file['modified_at']);
        }
        uasort($groups, static fn($a, $b) => ($b['modified_at'] <=> $a['modified_at']) ?: strcmp($a['chat_id'], $b['chat_id']));
        $files=array_values(array_filter($files,static fn($f)=>($chatId==''||$f['chat_id']===$chatId)&&($source==='all'||$source===$f['source'])&&($query===''||mb_stripos($f['filename'],$query)!==false||mb_stripos($f['chat_title'],$query)!==false)));
        usort($files,static fn($a,$b)=>($b['modified_at']<=>$a['modified_at'])?:strcmp($a['id'],$b['id']));$total=count($files);
        $public=[];foreach(array_slice($files,($page-1)*30,30) as $f)$public[]=['id'=>$f['id'],'source'=>$f['source'],'filename'=>$f['filename'],'mime'=>$f['mime'],'size_bytes'=>$f['size_bytes'],'modified_at'=>$f['modified_at'],'chat_id'=>$f['chat_id'],'chat_title'=>$f['chat_title'],'available'=>$f['available'],'busy'=>self::busy($f['chat_id'])];
        return ['groups'=>array_values($groups),'files'=>$public,'used_bytes'=>$used,'limit_bytes'=>self::limit(),'total_files'=>$all,'total'=>$total,'page'=>$page,'page_size'=>30];
    }
    private function eraseMetadata(array $file): void
    {
        $table=$file['source']==='upload'?'attachments':'artifacts';
        $s=$this->db->prepare('DELETE FROM '.$table.' WHERE id=? AND chat_id IN (SELECT id FROM chats WHERE user_id=?)');$s->execute([$file['id'],$this->owner]);
        if($s->rowCount()!==1)throw new ApiException('文件已经更新，请重试。',409);
    }
    /** Caller holds a write transaction. Restore returned records BEFORE rolling back. */
    public function makeRoom(int $extra,array $protected=[],?string $publishingChat=null,?string $publishingRequest=null): array
    {
        if($extra<0||$extra>self::limit())throw new ApiException('文件超过账号可用空间。',413);
        $files=$this->files();$need=array_sum(array_column($files,'size_bytes'))+$extra-self::limit();if($need<=0)return [];
        usort($files,static fn($a,$b)=>($a['modified_at']<=>$b['modified_at'])?:strcmp($a['id'],$b['id']));
        $selected=[];$freed=0;
        foreach($files as $f){
            $sameRun=$publishingChat===$f['chat_id']&&$publishingRequest!==null;
            $pending=$f['source']==='upload'&&$f['message_id']===null&&(int)$f['created_at']>time()-3600;
            if($pending||in_array($f['source'].':'.$f['id'],$protected,true)||($sameRun&&($f['request_id']??'')===$publishingRequest)||self::busy($f['chat_id'],$sameRun?$publishingRequest:null))continue;
            $selected[]=$f;$freed+=$f['size_bytes'];if($freed>=$need)break;
        }
        if($freed<$need)throw new ApiException('空间不足，部分文件正在生成任务中使用，请稍后重试。',409);
        $staged=[];
        try{foreach($selected as $f){$record=FileRemoval::stage($f);if($record!==null)$staged[]=$record;$this->eraseMetadata($f);}return $staged;}
        catch(\Throwable $e){FileRemoval::restoreAll($staged);throw $e;}
    }
    public function delete(string $source,string $id): void
    {
        if(!in_array($source,['upload','artifact'],true)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new ApiException('文件标识无效。',404);
        $this->db->exec('BEGIN IMMEDIATE');$staged=[];
        try{
            $f=$source==='upload'?(new ChatRepository())->getAttachment($id):(new ArtifactRepository())->get($id);$f['source']=$source;
            if(self::busy($f['chat_id']))throw new ApiException('会话正在生成，请结束后再删除文件。',409);
            $record=FileRemoval::stage($f);if($record!==null)$staged[]=$record;$this->eraseMetadata($f);$this->db->exec('COMMIT');
        }catch(\Throwable $e){try{FileRemoval::restoreAll($staged);}finally{$this->db->exec('ROLLBACK');}throw $e;}
        FileRemoval::finishAll($staged);
    }
    public function enforce(): int
    {
        $this->db->exec('BEGIN IMMEDIATE');$staged=[];
        try{$staged=$this->makeRoom(0);$this->db->exec('COMMIT');}
        catch(\Throwable $e){try{FileRemoval::restoreAll($staged);}finally{$this->db->exec('ROLLBACK');}throw $e;}
        FileRemoval::finishAll($staged);return count($staged);
    }
}
