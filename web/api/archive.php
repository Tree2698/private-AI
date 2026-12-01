<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function (): void {
    \App\Auth::requireLogin();
    \App\Http::requireMethod('GET');

    $id = $_GET['id'] ?? '';
    $source = $_GET['source'] ?? 'upload';
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !in_array($source, ['upload', 'artifact'], true)) {
        throw new \App\ApiException('压缩包标识无效。', 404);
    }

    if ($source === 'upload') {
        $file = (new \App\ChatRepository())->getAttachment($id);
        $path = \App\ConversationWorkspace::attachmentPath($file);
    } else {
        $file = (new \App\ArtifactRepository())->get($id);
        $path = \App\ArtifactRepository::path($file);
    }

    $member = isset($_GET['member']) ? filter_var($_GET['member'], FILTER_VALIDATE_INT) : null;
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    if ($member === false || $offset === false) throw new \App\ApiException('压缩包读取范围无效。');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $ext = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
    $result = \App\ArchiveExtractor::inspect($path, $ext, $file['filename'], $member, $offset);
    \App\Http::json(['ok' => true, 'filename' => $file['filename']] + $result);
});
