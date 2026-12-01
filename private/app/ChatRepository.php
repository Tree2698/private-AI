<?php
declare(strict_types=1);
namespace App;
use PDO;

final class ChatRepository
{
    private PDO $db;
    private string $ownerId;
    public function __construct() { $this->db = Db::conn(); $this->ownerId = Auth::userId(); }

    public function list(): array
    {
        $stmt=$this->db->prepare('SELECT id,title,created_at,updated_at FROM chats WHERE user_id=? ORDER BY updated_at DESC LIMIT 200');
        $stmt->execute([$this->ownerId]);
        return $stmt->fetchAll();
    }

    public function create(): array
    {
        $chat = ['id' => bin2hex(random_bytes(16)), 'title' => '新对话', 'created_at' => time(), 'updated_at' => time()];
        $stmt = $this->db->prepare('INSERT INTO chats(id,title,created_at,updated_at,user_id) VALUES(:id,:title,:created_at,:updated_at,:user_id)');
        $this->db->beginTransaction();
        try {
            $stmt->execute($chat+['user_id'=>$this->ownerId]); ConversationWorkspace::initialize($chat); $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); try { ConversationWorkspace::remove($chat['id']); } catch (\Throwable $cleanup) {} throw $e; }
        return $chat;
    }

    public function ensure(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ApiException('对话 ID 格式不正确。');
        $stmt = $this->db->prepare('SELECT 1 FROM chats WHERE id=? AND user_id=?');
        $stmt->execute([$id,$this->ownerId]);
        if (!$stmt->fetchColumn()) throw new ApiException('对话不存在。', 404);
    }

    public function delete(string $chatId): void
    {
        $this->ensure($chatId);
        // Consolidate legacy paths first; the migration retains exact bytes on failure.
        ConversationMigration::migrate($chatId);
        $staged=null;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->ensure($chatId);
            $staged=ConversationWorkspace::stageRemoval($chatId);
            $stmt = $this->db->prepare('DELETE FROM chats WHERE id=? AND user_id=?');
            $stmt->execute([$chatId,$this->ownerId]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            // Restore while still holding the write lock, before another writer can publish.
            try { ConversationWorkspace::restoreRemoval($chatId,$staged); }
            finally { $this->db->exec('ROLLBACK'); }
            throw $e;
        }
        ConversationWorkspace::finishRemoval($chatId,$staged);
    }

    public function addMessage(string $chatId, string $role, string $content): int
    {
        $this->ensure($chatId);
        $stmt = $this->db->prepare('INSERT INTO messages(chat_id,role,content,created_at) VALUES(?,?,?,?)');
        $stmt->execute([$chatId, $role, $content, time()]);
        $this->db->prepare('UPDATE chats SET updated_at=? WHERE id=? AND user_id=?')->execute([time(), $chatId, $this->ownerId]);
        if ($role === 'user') {
            $stmt = $this->db->prepare('SELECT count(*) FROM messages WHERE chat_id=? AND role=\'user\'');
            $stmt->execute([$chatId]);
            if ((int) $stmt->fetchColumn() === 1) {
                $title = trim(mb_substr(preg_replace('/\s+/u', ' ', $content) ?: '', 0, 24));
                $this->db->prepare('UPDATE chats SET title=? WHERE id=? AND user_id=?')->execute([$title !== '' ? $title : '图片 / 文件对话', $chatId, $this->ownerId]);
                ConversationWorkspace::updateTitle($chatId, $title !== '' ? $title : '图片 / 文件对话');
            }
        }
        return (int) $this->db->lastInsertId();
    }

    public function attachmentsFor(string $chatId, array $ids, bool $unboundOnly = false): array
    {
        $this->ensure($chatId);
        if (!$ids) return [];
        if (count($ids) !== count(array_unique($ids))) throw new ApiException('附件不能重复。');
        foreach ($ids as $id) if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ApiException('附件 ID 无效。');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT * FROM attachments WHERE chat_id=? AND id IN (' . $placeholders . ')';
        if ($unboundOnly) $sql .= ' AND message_id IS NULL';
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge([$chatId], $ids));
        $found = $stmt->fetchAll();
        if (count($found) !== count($ids)) throw new ApiException('有附件不存在、已经发送或不属于此对话。');
        return $found;
    }

    public function attachToMessage(int $messageId, array $files): void
    {
        $stmt = $this->db->prepare('UPDATE attachments SET message_id=? WHERE id=? AND message_id IS NULL
            AND chat_id IN (SELECT id FROM chats WHERE user_id=?)
            AND EXISTS (SELECT 1 FROM messages WHERE messages.id=? AND messages.chat_id=attachments.chat_id)');
        foreach ($files as $file) {
            $stmt->execute([$messageId, $file['id'], $this->ownerId, $messageId]);
            if ($stmt->rowCount() !== 1) throw new ApiException('附件已被其他消息使用，请重新上传。', 409);
        }
    }

    public function messageList(string $chatId, ?int $limit = null, int $afterId = 0): array
    {
        $this->ensure($chatId);
        if ($afterId>0) {
            $stmt=$this->db->prepare('SELECT id,role,content,created_at FROM messages WHERE chat_id=? AND id>? ORDER BY id ASC');
            $stmt->execute([$chatId,$afterId]);
            $messages=$stmt->fetchAll();
        } elseif ($limit !== null) {
            $stmt = $this->db->prepare('SELECT id,role,content,created_at FROM messages WHERE chat_id=? ORDER BY id DESC LIMIT ?');
            $stmt->bindValue(1, $chatId);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
            $messages = array_reverse($stmt->fetchAll());
        } else {
            $stmt = $this->db->prepare('SELECT id,role,content,created_at FROM messages WHERE chat_id=? ORDER BY id ASC');
            $stmt->execute([$chatId]);
            $messages = $stmt->fetchAll();
        }
        if (!$messages) return [];
        $ids = array_column($messages, 'id');
        $byMessage=[];$artifacts=[];$notices=[];$artifactRepo=new ArtifactRepository();
        // Long conversations can exceed SQLite's bound-variable limit.
        foreach (array_chunk($ids,500) as $group) {
            $holders=implode(',',array_fill(0,count($group),'?'));
            $stmt=$this->db->prepare('SELECT id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text FROM attachments WHERE message_id IN ('.$holders.') ORDER BY created_at');
            $stmt->execute($group);
            foreach ($stmt->fetchAll() as $file) $byMessage[$file['message_id']][]=$file;
            foreach ($artifactRepo->forMessages($group) as $id=>$files) $artifacts[$id]=$files;
            $noticeQuery=$this->db->prepare('SELECT trigger_message_id FROM context_notices WHERE chat_id=? AND trigger_message_id IN ('.$holders.')');
            $noticeQuery->execute(array_merge([$chatId],$group));
            foreach ($noticeQuery->fetchAll(PDO::FETCH_COLUMN) as $id) $notices[$id]=true;
        }
        foreach ($messages as &$message) {
            $message['attachments'] = $byMessage[$message['id']] ?? [];
            $message['artifacts'] = $artifacts[$message['id']] ?? [];
            if (isset($notices[$message['id']])) $message['context_compressed']=true;
        }
        unset($message);
        return $messages;
    }

    /** Recent uploaded images from previous user turns, including summarized turns. */
    public function recentImages(string $chatId, int $beforeMessageId): array
    {
        $this->ensure($chatId);
        $stmt = $this->db->prepare("SELECT a.id,a.chat_id,a.message_id,a.filename,a.saved_name,a.mime,a.size_bytes
            FROM messages m JOIN attachments a ON a.message_id=m.id AND a.chat_id=m.chat_id
            WHERE m.chat_id=? AND m.id<? AND m.role='user'
              AND a.mime IN ('image/png','image/jpeg','image/webp','image/gif')
            ORDER BY m.id DESC,a.rowid ASC LIMIT 12");
        $stmt->execute([$chatId,$beforeMessageId]);
        return $stmt->fetchAll();
    }

    public function archiveInput(string $chatId, int $messageId): array
    {
        $this->ensure($chatId);
        $stmt = $this->db->prepare("SELECT m.content, a.id, a.chat_id, a.filename, a.saved_name
            FROM messages m JOIN attachments a ON a.message_id=m.id AND a.chat_id=m.chat_id
            WHERE m.id=? AND m.chat_id=? AND m.role='user' ORDER BY a.id");
        $stmt->execute([$messageId, $chatId]);
        return array_values(array_filter($stmt->fetchAll(), static fn($file) =>
            in_array(strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION)), ArchiveExtractor::EXTENSIONS, true)
        ));
    }

    public function getAttachment(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ApiException('附件 ID 无效。');
        $stmt = $this->db->prepare('SELECT a.* FROM attachments a JOIN chats c ON c.id=a.chat_id WHERE a.id=? AND c.user_id=?');
        $stmt->execute([$id,$this->ownerId]);
        $file = $stmt->fetch();
        if (!$file) throw new ApiException('附件不存在。', 404);
        return $file;
    }

    public function discard(string $id): void
    {
        $file = $this->getAttachment($id);
        if ($file['message_id'] !== null) throw new ApiException('已发送的附件不能单独删除，请删除整个对话。');
        (new AccountStorage())->delete('upload',$id);
    }
}
