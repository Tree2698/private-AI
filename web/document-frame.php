<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/deploy/bootstrap.php';
\App\Http::run(static function(): void {
    \App\Http::requireMethod('GET');
    \App\Auth::requireLogin();
});
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
$nonce=base64_encode(random_bytes(24));
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'nonce-".$nonce."'; style-src 'unsafe-inline'; img-src blob: data:; font-src blob: data:; connect-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Word 预览</title><link rel="icon" href="data:,">
<style nonce="<?= $nonce ?>">*{box-sizing:border-box}html,body{margin:0;background:#e8e8e8;color:#171717;font-family:"Microsoft YaHei",sans-serif}#document{transform-origin:top left}.docx-wrapper{padding:16px!important}.docx-wrapper>section.docx{margin-bottom:16px!important}a{pointer-events:none}</style>
<script nonce="<?= $nonce ?>" src="assets/vendor/docx/jszip.min.js" defer></script>
<script nonce="<?= $nonce ?>" src="assets/vendor/docx/docx-preview.min.js" defer></script>
<script nonce="<?= $nonce ?>" src="assets/document-frame.js?v=<?= filemtime(__DIR__.'/assets/document-frame.js') ?>" defer></script>
</head><body><div id="styles"></div><main id="document" aria-label="Word 内容"></main></body></html>
