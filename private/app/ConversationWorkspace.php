<?php
declare(strict_types=1);
namespace App;

/** The only owner of conversation-specific filesystem paths. */
final class ConversationWorkspace
{
    public static function validateId(string $id): void
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new ApiException('对话 ID 无效。');
    }
    public static function folder(string $id,string $kind='',bool $create=false): string
    {
        self::validateId($id);
        if(!in_array($kind,['','uploads','artifacts','workspace'],true))throw new ApiException('工作区类型无效。');
        $base=self::storageRoot().'/conversations';
        self::assertDirectory($base, $base, $create);
        $parts=[$base,$base.'/'.$id];if($kind!=='')$parts[]=$base.'/'.$id.'/'.$kind;
        foreach($parts as $part){
            self::assertDirectory($part,$part,$create);
        }
        return end($parts);
    }
    public static function initialize(array $chat): void
    {
        $root=self::folder($chat['id'],'',true);
        foreach(['uploads','artifacts','workspace'] as $kind)self::folder($chat['id'],$kind,true);
        foreach(['memory.md','chat.json'] as $name)if(is_link($root.'/'.$name))throw new ApiException('会话工作区文件不可用。',409);
        if(!is_file($root.'/memory.md'))self::atomicWrite($root.'/memory.md','');
        if(!is_file($root.'/chat.json'))self::atomicWrite($root.'/chat.json',json_encode($chat,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    }
    public static function atomicWrite(string $path,string $content): void
    {
        if(is_link($path))throw new ApiException('不能覆盖链接文件。',409);
        $temp=dirname($path).'/.'.bin2hex(random_bytes(16)).'.tmp';
        try{
            $n=file_put_contents($temp,$content,LOCK_EX);
            if($n!==strlen($content))throw new ApiException('工作区文件写入失败。',500);
            @chmod($temp,0600);
            if(!rename($temp,$path))throw new ApiException('工作区文件正被使用，请重试。',409);
        }finally{if(is_file($temp))@unlink($temp);}
    }
    public static function attachmentPath(array $file,bool $legacyFallback=true): string
    {
        $id=(string)($file['chat_id']??'');self::validateId($id);
        $saved=(string)($file['saved_name']??'');
        if(!preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,12}$/D',$saved))throw new ApiException('附件标识无效。',404);
        $path=self::folder($id,'uploads').'/'.$saved;
        $legacy=dirname(__DIR__).'/storage/uploads/'.$saved;
        if($legacyFallback&&!is_file($path)&&is_file($legacy)){self::assertLegacyPath($legacy,'uploads');$path=$legacy;}
        if(is_link($path)||is_link(dirname($path)))throw new ApiException('附件不可用。',404);
        return $path;
    }
    public static function artifactPath(array $file,bool $legacyFallback=true): string
    {
        $chat=(string)($file['chat_id']??'');self::validateId($chat);$id=(string)($file['id']??'');
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new ApiException('文件标识无效。',404);
        $ext=ArtifactRepository::validateFilename((string)$file['filename']);
        $path=self::folder($chat,'artifacts').'/'.$id.'.'.$ext;
        $legacy=dirname(__DIR__).'/storage/artifacts/'.$chat.'/'.$id.'.'.$ext;
        if($legacyFallback&&!is_file($path)&&is_file($legacy)){self::assertLegacyPath($legacy,'artifacts/'.$chat);$path=$legacy;}
        if(is_link($path)||is_link(dirname($path)))throw new ApiException('文件不可用。',404);
        return $path;
    }
    private static function assertLegacyPath(string $path,string $kind): void
    {
        $expectedParent=self::storageRoot().'/'.$kind;$actualParent=realpath(dirname($path));
        if(is_link($path)||$actualParent===false||!self::samePath($actualParent,$expectedParent))
            throw new ApiException('旧文件路径包含链接或已离开私有存储目录。',404);
        $actual=realpath($path);
        if($actual===false||!self::samePath($actual,$expectedParent.'/'.basename($path)))throw new ApiException('旧文件路径校验失败。',404);
    }
    private static function storageRoot(): string
    {
        $project=realpath(dirname(__DIR__));if($project===false)throw new ApiException('私有存储目录不可用。',500);
        $expected=$project.'/storage';$actual=realpath($expected);
        if(is_link($expected)||$actual===false||!is_dir($actual)||!self::samePath($actual,$expected))throw new ApiException('私有存储目录不能是链接。',409);
        return $expected;
    }
    private static function samePath(string $a,string $b): bool
    {
        return strtolower(str_replace('\\','/',rtrim($a,'\\/')))==strtolower(str_replace('\\','/',rtrim($b,'\\/')));
    }
    private static function assertDirectory(string $path,string $expected,bool $create): void
    {
        if(is_link($path)||(file_exists($path)&&!is_dir($path)))throw new ApiException('会话工作区不可用。',409);
        if($create&&!is_dir($path)&&!mkdir($path,0700,true)&&!is_dir($path))throw new ApiException('无法创建会话工作区。',500);
        if(is_dir($path)){$resolved=realpath($path);if($resolved===false||!self::samePath($resolved,$expected))throw new ApiException('会话工作区不能包含目录链接。',409);}
    }
    public static function updateTitle(string $chatId,string $title): void
    {
        $path=self::folder($chatId).'/chat.json';
        if(!is_file($path)||is_link($path))return;
        try{
            $meta=json_decode((string)file_get_contents($path),true);
            if(!is_array($meta))return;$meta['title']=$title;$meta['updated_at']=time();
            self::atomicWrite($path,json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        }catch(\Throwable $e){error_log('[AI-WEB] workspace title update failed');}
    }
    /** Caller holds the database write transaction. Never follows links. */
    public static function remove(string $chatId): void
    {
        $root=self::folder($chatId);
        if(!is_dir($root))return;
        self::removeDirectory($root,$root);
    }
    private static function removeDirectory(string $path,string $root): void
    {
        foreach(new \DirectoryIterator($path) as $item){
            if($item->isDot())continue;$child=$item->getPathname();
            if($item->isLink())throw new ApiException('工作区包含链接，请先在服务器处理后重试。',409);
            $resolved=realpath($child);$prefix=rtrim(str_replace('\\','/',realpath($root)?:$root),'/').'/';
            if($resolved===false||!str_starts_with(str_replace('\\','/',$resolved),$prefix))throw new ApiException('工作区路径检查失败。',409);
            if($item->isDir())self::removeDirectory($child,$root);
            elseif(!@unlink($child))throw new ApiException('工作区文件正被使用，请稍后重试删除。',409);
        }
        if(!@rmdir($path)&&is_dir($path))throw new ApiException('工作区正被使用，请稍后重试删除。',409);
    }
    public static function pruneEmpty(string $chatId,string $kind): void
    {
        @rmdir(self::folder($chatId,$kind));@rmdir(self::folder($chatId));
    }
    /** Stage the whole tree atomically; a Windows sharing lock changes nothing. */
    public static function stageRemoval(string $chatId): ?string
    {
        $root=self::folder($chatId);if(!is_dir($root))return null;
        $staged=dirname($root).'/.deleted-'.$chatId.'-'.bin2hex(random_bytes(8));
        if(!@rename($root,$staged))throw new ApiException('会话文件正被使用，请稍后重试删除。',409);
        return $staged;
    }
    public static function restoreRemoval(string $chatId,?string $staged): void
    {
        if($staged===null)return;self::validateStaged($chatId,$staged);
        if(!@rename($staged,self::folder($chatId)))throw new ApiException('删除未完成，工作区已保留在私有暂存目录，请联系管理员恢复。',500);
    }
    public static function finishRemoval(string $chatId,?string $staged): void
    {
        if($staged===null)return;self::validateStaged($chatId,$staged);
        try{self::removeDirectory($staged,$staged);}catch(\Throwable $e){error_log('[AI-WEB] deleted conversation cleanup pending: '.basename($staged));}
    }
    private static function validateStaged(string $chatId,string $staged): void
    {
        $root=self::folder($chatId);
        if(dirname($staged)!==dirname($root)||!preg_match('/^\.deleted-'.preg_quote($chatId,'/').'-[a-f0-9]{16}$/D',basename($staged))||is_link($staged))throw new ApiException('删除暂存目录无效。',409);
    }
    /** Recover an interrupted deletion on the next request, serialized with live writers. */
    public static function recoverRemovals(): void
    {
        $base=dirname(__DIR__).'/storage/conversations';
        if(!is_dir($base)||is_link($base))return;
        $pending=glob($base.'/.deleted-*')?:[];if(!$pending)return;
        $db=Db::conn();
        foreach(array_slice($pending,0,20) as $path){
            if(!is_dir($path)||!preg_match('/^\.deleted-([a-f0-9]{32})-[a-f0-9]{16}$/D',basename($path),$match))continue;
            $locked=false;try{
                $db->exec('BEGIN IMMEDIATE');$locked=true;$id=$match[1];$s=$db->prepare('SELECT 1 FROM chats WHERE id=?');$s->execute([$id]);
                if($s->fetchColumn()){
                    if(file_exists(self::folder($id)))throw new ApiException('会话恢复目录冲突，已保留原件。',409);
                    self::restoreRemoval($id,$path);
                }else self::finishRemoval($id,$path);
                $db->exec('COMMIT');$locked=false;
            }catch(\Throwable $e){if($locked)$db->exec('ROLLBACK');error_log('[AI-WEB] conversation cleanup pending: '.basename($path));}
        }
    }
    /** Writers produce bytes here before taking the DB lock to publish. */
    public static function pendingArtifact(string $id,string $ext): string
    {
        self::validateId($id);
        if(!preg_match('/^[a-z0-9]{1,12}$/D',$ext))throw new ApiException('文件类型无效。');
        $dir=self::storageRoot().'/pending-artifacts';self::assertDirectory($dir,$dir,true);self::cleanupPendingArtifacts();
        if(count(glob($dir.'/*')?:[])>=128)throw new ApiException('文件暂存空间繁忙，请稍后重试。',429);
        $total=0;foreach(new \DirectoryIterator($dir) as $entry)if($entry->isFile()&&!$entry->isLink()&&preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,12}$/D',$entry->getFilename()))$total+=$entry->getSize();
        if($total>=512*1024*1024)throw new ApiException('文件暂存空间繁忙，请稍后重试。',429);
        return $dir.'/'.$id.'.'.$ext;
    }
    public static function cleanupPendingArtifacts(): void
    {
        $dir=self::storageRoot().'/pending-artifacts';if(!file_exists($dir))return;self::assertDirectory($dir,$dir,false);
        $now=time();foreach(new \DirectoryIterator($dir) as $entry){
            if($entry->isDot()||$entry->isLink()||!$entry->isFile()||!preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,12}$/D',$entry->getFilename()))continue;
            if($entry->getMTime()<$now-3600)@unlink($entry->getPathname());
        }
    }
    public static function beginPublication(string $chatId,string $id,string $saved,string $kind): void
    {
        self::validateId($chatId);self::validateId($id);
        if(!in_array($kind,['uploads','artifacts'],true)||!preg_match('/^'.preg_quote($id,'/').'\.[a-z0-9]{1,12}$/D',$saved))throw new ApiException('文件发布标识无效。');
        $dir=self::storageRoot().'/publications';self::assertDirectory($dir,$dir,true);
        self::atomicWrite($dir.'/'.$id.'.json',json_encode(['chat_id'=>$chatId,'id'=>$id,'saved_name'=>$saved,'kind'=>$kind],JSON_THROW_ON_ERROR));
    }
    public static function endPublication(string $id): void
    {
        self::validateId($id);
        try{$dir=self::storageRoot().'/publications';self::assertDirectory($dir,$dir,false);if(is_file($dir.'/'.$id.'.json')&&!@unlink($dir.'/'.$id.'.json'))error_log('[AI-WEB] publication record cleanup pending');}
        catch(\Throwable $e){error_log('[AI-WEB] publication record cleanup pending');}
    }
    /** Recover exact publish-before-COMMIT windows; never scan unrelated chat files. */
    public static function reconcilePublications(): void
    {
        $dir=self::storageRoot().'/publications';if(!is_dir($dir))return;self::assertDirectory($dir,$dir,false);
        $db=Db::conn();$cutoff=time()-3600;$processed=0;
        foreach(new \DirectoryIterator($dir) as $entry){
            if($entry->isDot()||$entry->isLink()||!$entry->isFile()||!preg_match('/^[a-f0-9]{32}\.json$/D',$entry->getFilename())||$entry->getMTime()>=$cutoff||$entry->getSize()>1024)continue;
            if(++$processed>64)break;
            $m=json_decode((string)file_get_contents($entry->getPathname()),true);if(!is_array($m))continue;
            $id=substr($entry->getFilename(),0,32);
            if(($m['id']??'')!==$id||!is_string($m['chat_id']??null)||!in_array($m['kind']??null,['uploads','artifacts'],true)||!is_string($m['saved_name']??null)||!preg_match('/^'.$id.'\.[a-z0-9]{1,12}$/D',$m['saved_name']))continue;
            try{
                $db->exec('BEGIN IMMEDIATE');
                $s=$db->prepare($m['kind']==='uploads'?'SELECT 1 FROM attachments WHERE id=? AND chat_id=? AND saved_name=?':'SELECT 1 FROM artifacts WHERE id=? AND chat_id=?');
                $s->execute($m['kind']==='uploads'?[$id,$m['chat_id'],$m['saved_name']]:[$id,$m['chat_id']]);$registered=(bool)$s->fetchColumn();$s->closeCursor();
                $path=self::folder($m['chat_id'],$m['kind']).'/'.$m['saved_name'];
                if(is_link($path))throw new ApiException('发布文件不能是链接。',409);
                if(!$registered&&is_file($path)&&!@unlink($path))throw new ApiException('发布文件仍被占用。',409);
                $db->exec('COMMIT');self::endPublication($id);
            }catch(\Throwable $e){try{$db->exec('ROLLBACK');}catch(\Throwable $ignored){}error_log('[AI-WEB] file publication recovery deferred');}
        }
    }
}
