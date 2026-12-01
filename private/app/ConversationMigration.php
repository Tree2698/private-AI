<?php
declare(strict_types=1);
namespace App;

/** Idempotent legacy file migration. URLs/IDs/SQLite attachment metadata stay stable. */
final class ConversationMigration
{
    public static function migrate(string $chatId): array
    {
        ConversationWorkspace::validateId($chatId);(new ChatRepository())->ensure($chatId);$artifacts=new ArtifactRepository();$db=Db::conn();$db->exec('BEGIN IMMEDIATE');$moved=0;
        try{
            $s=$db->prepare('SELECT id,title,created_at,updated_at FROM chats WHERE id=?');$s->execute([$chatId]);$chat=$s->fetch();
            if(!$chat)throw new ApiException('对话不存在。',404);ConversationWorkspace::initialize($chat);
            $s=$db->prepare('SELECT * FROM attachments WHERE chat_id=?');$s->execute([$chatId]);
            foreach($s->fetchAll() as $file){$dest=ConversationWorkspace::attachmentPath($file,false);$old=dirname(__DIR__).'/storage/uploads/'.$file['saved_name'];if(self::move($old,$dest))$moved++;}
            foreach($artifacts->forChat($chatId) as $file){$dest=ConversationWorkspace::artifactPath($file,false);$ext=ArtifactRepository::validateFilename($file['filename']);$old=dirname(__DIR__).'/storage/artifacts/'.$chatId.'/'.$file['id'].'.'.$ext;if(self::move($old,$dest))$moved++;}
            $db->exec('COMMIT');@rmdir(dirname(__DIR__).'/storage/artifacts/'.$chatId);return ['moved_files'=>$moved];
        }catch(\Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    private static function move(string $old,string $dest): bool
    {
        if(!is_file($old))return false;
        if(is_link($old)||is_link(dirname($old)))throw new ApiException('旧文件路径包含链接，迁移已停止。',409);
        $hash=self::hash($old);$modified=filemtime($old);
        if(is_file($dest)){
            if(!hash_equals($hash,self::hash($dest)))throw new ApiException('文件迁移冲突，已保留两个原件。',409);
            if(!unlink($old))throw new ApiException('旧文件正被使用，请稍后重试迁移。',409);return true;
        }
        $temp=dirname($dest).'/.'.bin2hex(random_bytes(16)).'.migrate';
        try{
            if(!copy($old,$temp))throw new ApiException('文件正被使用，无法迁移。',409);
            if(!hash_equals($hash,self::hash($temp)))throw new ApiException('迁移副本校验失败，原件已保留。',409);
            if($modified===false||!touch($temp,$modified))throw new ApiException('无法保留文件修改时间，原件已保留。',409);
            if(file_exists($dest)||!rename($temp,$dest))throw new ApiException('文件迁移目标已变化，原件已保留。',409);
            if(!hash_equals($hash,self::hash($dest))){@unlink($dest);throw new ApiException('迁移后的文件校验失败，原件已保留。',409);}
            if(!unlink($old))throw new ApiException('旧文件正被使用，已保留迁移副本并等待重试。',409);
        }finally{if(is_file($temp))@unlink($temp);}
        return true;
    }
    private static function hash(string $path): string
    {
        $hash=@hash_file('sha256',$path);
        if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))throw new ApiException('文件正被使用或无法读取，迁移已停止并保留原件。',409);
        return $hash;
    }
}
