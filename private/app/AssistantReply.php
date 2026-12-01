<?php
declare(strict_types=1);
namespace App;

final class AssistantReply
{
    /** Persist generated files even if stopped/disconnected before a final text answer. */
    public static function save(ChatRepository $repo,string $chatId,string $requestId,string $answer): bool
    {
        $artifacts=new ArtifactRepository();$files=$artifacts->forRequest($chatId,$requestId);
        if(trim($answer)===''&&!$files)return false;
        $db=Db::conn();$db->beginTransaction();
        try{
            $id=$repo->addMessage($chatId,'assistant',trim($answer)!==''?$answer:'已生成文件。');
            $artifacts->bind($chatId,$requestId,$id);$db->commit();return true;
        }catch(\Throwable $e){$db->rollBack();throw $e;}
    }
}
