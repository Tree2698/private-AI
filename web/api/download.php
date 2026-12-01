<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function(): void {
    \App\Http::requireMethod('GET');
    \App\Auth::requireLogin();
    $id=$_GET['id']??'';
    if(!is_string($id))throw new \App\ApiException('文件 ID 无效。',404);
    $source=$_GET['source']??'artifact';
    if(!is_string($source)||!in_array($source,['artifact','upload'],true))throw new \App\ApiException('文件来源无效。',404);
    if($source==='upload'){
        $file=(new \App\ChatRepository())->getAttachment($id);
        $path=\App\ConversationWorkspace::attachmentPath($file);
    }else{
        $file=(new \App\ArtifactRepository())->get($id);
        $path=\App\ArtifactRepository::path($file);
    }
    if(!is_file($path)||is_link($path))throw new \App\ApiException('文件内容不存在。',404);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $ext=strtolower(pathinfo($file['filename'],PATHINFO_EXTENSION));
    if(!preg_match('/^[a-z0-9]{1,12}$/D',$ext))$ext='bin';
    header('Content-Type: '.$file['mime']);
    header('Content-Disposition: attachment; filename="file.'.$ext.'"; filename*=UTF-8\'\''.rawurlencode($file['filename']));
    header('Content-Security-Policy: sandbox; default-src \'none\'');
    header('X-Download-Options: noopen');
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
});
