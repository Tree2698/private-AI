<?php
declare(strict_types=1);
namespace App;
use PDO;

/** Private artifact bytes and database metadata. All external references are IDs. */
final class ArtifactRepository
{
    private PDO $db;
    public function __construct()
    {
        $this->db = Db::conn();
        $this->db->exec('CREATE TABLE IF NOT EXISTS artifacts (
            id TEXT PRIMARY KEY, chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
            message_id INTEGER REFERENCES messages(id) ON DELETE CASCADE, request_id TEXT NOT NULL,
            filename TEXT NOT NULL, mime TEXT NOT NULL, size_bytes INTEGER NOT NULL,
            extracted_text TEXT NOT NULL DEFAULT \'\', created_at INTEGER NOT NULL
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_artifacts_chat_request ON artifacts(chat_id,request_id)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_artifacts_message ON artifacts(message_id)');
    }

    public static function validateFilename(string $name): string
    {
        if ($name === '' || mb_strlen($name) > 120 || $name !== trim($name)
            || preg_match('/[\x00-\x1f\x7f<>:"\/\\\\|?*]/u', $name)
            || str_starts_with($name, '.') || str_ends_with($name, '.')
            || preg_match('/^(?:con|prn|aux|nul|com[1-9\x{00B9}\x{00B2}\x{00B3}]|lpt[1-9\x{00B9}\x{00B2}\x{00B3}])(?:\.|$)/iu', $name)) {
            throw new ApiException('文件名不能含路径、控制字符或系统保留名称。');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $allowed = ['txt','md','csv','tsv','json','jsonl','xml','yaml','yml','html','css','js','ts','py','c','cpp','h','java','sql','tex','svg','docx','xlsx','pptx','pdf','zip'];
        if (!in_array($ext, $allowed, true)) throw new ApiException('不支持生成这种文件类型。');
        return $ext;
    }

    public static function path(array $file): string
    {
        return ConversationWorkspace::artifactPath($file);
    }

    public static function publicFile(array $file): array
    {
        return ['id'=>$file['id'],'filename'=>$file['filename'],'mime'=>$file['mime'],'size_bytes'=>(int)$file['size_bytes'],
            'is_generated'=>true,'download_url'=>'/chat/api/download.php?id='.$file['id']];
    }

    /** Writer is trusted application code; it only receives a server-chosen output path. */
    public function create(string $chatId, string $requestId, string $name, string $mime, callable $writer, string $text = '',array $protected=[]): array
    {
        (new ChatRepository())->ensure($chatId); StreamCancellation::validateId($requestId);
        $ext=self::validateFilename($name);
        $this->quota($chatId, $requestId);
        $file = ['id'=>bin2hex(random_bytes(16)), 'chat_id'=>$chatId, 'filename'=>$name];
        $storage=new AccountStorage();$pending=ConversationWorkspace::pendingArtifact($file['id'],$ext);$path=null;$removed=[];
        try {
            $writer($pending);
            clearstatcache(true, $pending);
            $size = is_file($pending) && !is_link($pending) ? filesize($pending) : false;
            $maxMb=max(1,min(48,(int)Config::get('max_generated_file_mb',48)));
            if ($size === false || $size <= 0 || $size > $maxMb * 1024 * 1024) throw new ApiException('生成文件失败，或文件超过 '.$maxMb.'MB。', 413);
            @chmod($pending, 0600);
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                (new ChatRepository())->ensure($chatId);
                $this->quota($chatId, $requestId, (int)$size);
                $removed=$storage->makeRoom((int)$size,$protected,$chatId,$requestId);
                ConversationWorkspace::folder($chatId,'artifacts',true);$path=ConversationWorkspace::artifactPath($file,false);
                ConversationWorkspace::beginPublication($chatId,$file['id'],basename($path),'artifacts');
                if(!rename($pending,$path))throw new ApiException('无法保存生成文件。',500);
                $this->db->prepare('INSERT INTO artifacts(id,chat_id,request_id,filename,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?)')
                    ->execute([$file['id'],$chatId,$requestId,$name,$mime,$size,mb_substr($text,0,100000),time()]);
                $this->db->exec('COMMIT');
                ConversationWorkspace::endPublication($file['id']);
                FileRemoval::finishAll($removed);
            } catch (\Throwable $e) { try{FileRemoval::restoreAll($removed);}finally{$this->db->exec('ROLLBACK');} throw $e; }
            return self::publicFile($file + ['mime'=>$mime,'size_bytes'=>$size]);
        } catch (\Throwable $e) { @unlink($pending); if($path!==null){@unlink($path);if(!is_file($path))ConversationWorkspace::endPublication($file['id']);} throw $e; }
    }

    private function quota(string $chatId, string $requestId, int $extra = 0): void
    {
        $s=$this->db->prepare('SELECT COUNT(*) AS n,COALESCE(SUM(size_bytes),0) AS bytes,SUM(CASE WHEN request_id=? THEN 1 ELSE 0 END) AS run_n FROM artifacts WHERE chat_id=?');
        $s->execute([$requestId,$chatId]);$v=$s->fetch();
        if ((int)$v['run_n']>=6) throw new ApiException('本轮最多生成 6 个文件。',429);
    }

    public function get(string $id, ?string $chatId = null): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new ApiException('文件 ID 无效。',404);
        $s=$this->db->prepare('SELECT a.* FROM artifacts a JOIN chats c ON c.id=a.chat_id WHERE a.id=? AND c.user_id=?'.($chatId!==null?' AND a.chat_id=?':''));
        $owner=Auth::userId();
        $s->execute($chatId===null?[$id,$owner]:[$id,$owner,$chatId]);$f=$s->fetch();
        if (!$f) throw new ApiException('文件不存在或不属于当前对话。',404);
        return $f;
    }

    public function forChat(string $chatId): array
    {
        (new ChatRepository())->ensure($chatId);
        $s=$this->db->prepare('SELECT * FROM artifacts WHERE chat_id=? ORDER BY created_at,id');$s->execute([$chatId]);return $s->fetchAll();
    }
    public function forMessages(array $ids): array
    {
        if (!$ids) return [];
        $s=$this->db->prepare('SELECT a.* FROM artifacts a JOIN chats c ON c.id=a.chat_id WHERE c.user_id=? AND a.message_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY a.created_at,a.id');
        $s->execute(array_merge([Auth::userId()],$ids));
        $result=[];foreach($s->fetchAll() as $f)$result[$f['message_id']][]=self::publicFile($f);return $result;
    }
    public function forRequest(string $chatId,string $requestId): array
    {
        (new ChatRepository())->ensure($chatId);
        $s=$this->db->prepare('SELECT * FROM artifacts WHERE chat_id=? AND request_id=? AND message_id IS NULL');$s->execute([$chatId,$requestId]);return $s->fetchAll();
    }
    public function bind(string $chatId,string $requestId,int $messageId): void
    {
        (new ChatRepository())->ensure($chatId);
        $s=$this->db->prepare('SELECT 1 FROM messages WHERE id=? AND chat_id=? AND role=\'assistant\'');$s->execute([$messageId,$chatId]);
        if (!$s->fetchColumn()) throw new ApiException('文件回复归属无效。',409);
        $this->db->prepare('UPDATE artifacts SET message_id=? WHERE chat_id=? AND request_id=? AND message_id IS NULL')->execute([$messageId,$chatId,$requestId]);
    }
    public function deleteForChat(string $chatId): void
    {
        (new ChatRepository())->ensure($chatId);
        foreach($this->forChat($chatId) as $f) {
            $path=self::path($f);
            if(is_file($path)&&!@unlink($path))throw new ApiException('有生成文件正被使用，请稍后重试删除。',409);
        }
        @rmdir(dirname(__DIR__).'/storage/artifacts/'.$chatId);
        @rmdir(ConversationWorkspace::folder($chatId,'artifacts'));
    }
}
