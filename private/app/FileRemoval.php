<?php
declare(strict_types=1);
namespace App;

/** Rename first, commit metadata second; recover either side of a process interruption. */
final class FileRemoval
{
    private static ?\WeakMap $journals=null;
    private static function journal(): string
    {
        $root=dirname(__DIR__).'/storage';$base=$root.'/file-removals';
        $db=Db::conn();self::$journals??=new \WeakMap();
        if(!isset(self::$journals[$db])){
            $database=(string)($db->query('PRAGMA database_list')->fetch()['file']??'');
            self::$journals[$db]=$database===''?bin2hex(random_bytes(16)):substr(hash('sha256',strtolower(str_replace('\\','/',$database))),0,32);
        }
        $dir=$base.'/'.self::$journals[$db];
        if(is_link($root)||is_link($base)||is_link($dir))throw new ApiException('文件清理目录不可用。',409);
        if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new ApiException('无法创建文件清理目录。',500);
        if(strtolower(str_replace('\\','/',(string)realpath($dir)))!==strtolower(str_replace('\\','/',$dir)))throw new ApiException('文件清理目录不可用。',409);
        return $dir;
    }
    private static function paths(array $record): array
    {
        foreach(['id','chat_id','token'] as $key)if(!is_string($record[$key]??null)||!preg_match('/^[a-f0-9]{32}$/D',$record[$key]))throw new ApiException('文件清理标识无效。',409);
        if(!in_array($record['source']??'', ['upload','artifact'],true)||!is_string($record['saved_name']??null)||!preg_match('/^'.preg_quote($record['id'],'/').'\.[a-z0-9]{1,12}$/D',$record['saved_name']))throw new ApiException('文件清理记录无效。',409);
        $kind=$record['source']==='upload'?'uploads':'artifacts';
        $dir=($record['legacy']??false)===true?dirname(__DIR__).'/storage/'.$kind.($kind==='artifacts'?'/'.$record['chat_id']:''):ConversationWorkspace::folder($record['chat_id'],$kind);
        if(is_link($dir)||(is_dir($dir)&&strtolower(str_replace('\\','/',(string)realpath($dir)))!==strtolower(str_replace('\\','/',$dir))))throw new ApiException('文件目录包含链接。',409);
        $original=$dir.'/'.$record['saved_name'];$staged=$dir.'/.removed-'.$record['token'].'-'.$record['saved_name'];
        if(is_link($original)||is_link($staged))throw new ApiException('不能清理链接文件。',409);
        return [$original,$staged];
    }
    /** Caller holds the DB write lock; the record must have been owner-checked. */
    public static function stage(array $file): ?array
    {
        $path=$file['source']==='upload'?ConversationWorkspace::attachmentPath($file):ArtifactRepository::path($file);
        if(!is_file($path))return null;
        $record=['id'=>$file['id'],'chat_id'=>$file['chat_id'],'source'=>$file['source'],'saved_name'=>basename($path),'token'=>bin2hex(random_bytes(16)),
            'legacy'=>strtolower(str_replace('\\','/',dirname($path)))!==strtolower(str_replace('\\','/',ConversationWorkspace::folder($file['chat_id'],$file['source']==='upload'?'uploads':'artifacts')))];
        [$original,$staged]=self::paths($record);
        $journal=self::journal().'/'.$record['token'].'.json';
        ConversationWorkspace::atomicWrite($journal,json_encode($record,JSON_THROW_ON_ERROR));
        if(!@rename($original,$staged)){@unlink($journal);throw new ApiException('文件正在使用，请稍后再删除。',409);}
        return $record;
    }
    public static function restoreAll(array $records): void
    {
        foreach(array_reverse($records) as $r){
            [$original,$staged]=self::paths($r);
            if(is_file($staged)&&(file_exists($original)||!@rename($staged,$original)))throw new ApiException('文件已保留在私有暂存区，等待自动恢复。',500);
            @unlink(self::journal().'/'.$r['token'].'.json');
        }
    }
    public static function finishAll(array $records,bool $locked=false): void
    {
        if(!$records)return;
        $db=Db::conn();
        if(!$locked){
            try{$db->exec('BEGIN IMMEDIATE');try{self::finishAll($records,true);$db->exec('COMMIT');}catch(\Throwable $e){$db->exec('ROLLBACK');throw $e;}}
            catch(\Throwable $e){error_log('[AI-WEB] file cleanup deferred');}
            return;
        }
        foreach($records as $r){
            try{[, $staged]=self::paths($r);if(is_file($staged)&&!@unlink($staged))continue;@unlink(self::journal().'/'.$r['token'].'.json');}
            catch(\Throwable $e){error_log('[AI-WEB] file cleanup deferred');}
        }
    }
    public static function recover(): void
    {
        $base=dirname(__DIR__).'/storage/file-removals';if(!is_dir($base))return;$dir=self::journal();$db=Db::conn();$n=0;
        foreach(new \DirectoryIterator($dir) as $entry){
            if($entry->isDot()||$entry->isLink()||!$entry->isFile()||!preg_match('/^[a-f0-9]{32}\.json$/D',$entry->getFilename())||$entry->getSize()>2048)continue;
            if(++$n>100)break;$locked=false;
            try{
                $db->exec('BEGIN IMMEDIATE');$locked=true;
                // Re-read after acquiring the same lock used by live file writers.
                if(!is_file($entry->getPathname())){$db->exec('COMMIT');$locked=false;continue;}
                $r=json_decode((string)file_get_contents($entry->getPathname()),true,8,JSON_THROW_ON_ERROR);
                if(!is_array($r)||($r['token']??'')!==substr($entry->getFilename(),0,32))throw new ApiException('文件清理记录无效。',409);
                self::paths($r);$table=$r['source']==='upload'?'attachments':'artifacts';
                $s=$db->prepare('SELECT 1 FROM '.$table.' WHERE id=? AND chat_id=?');$s->execute([$r['id'],$r['chat_id']]);$exists=(bool)$s->fetchColumn();$s->closeCursor();
                if($exists)self::restoreAll([$r]);else self::finishAll([$r],true);
                $db->exec('COMMIT');$locked=false;
            }catch(\Throwable $e){if($locked)$db->exec('ROLLBACK');error_log('[AI-WEB] file removal recovery deferred');}
        }
    }
}
