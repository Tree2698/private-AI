<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Auth::requireLogin();
    \App\Http::requireMethod('GET');
    $file = (new \App\ChatRepository())->getAttachment((string) ($_GET['id'] ?? ''));
    if (!in_array($file['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
        throw new \App\ApiException('仅支持预览图片附件。', 403);
    }
    $path = \App\ConversationWorkspace::attachmentPath($file);
    if (!is_file($path)) throw new \App\ApiException('附件文件不存在。', 404);
    header('Content-Type: ' . $file['mime']);
    header('Content-Disposition: inline; filename="preview"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
});
