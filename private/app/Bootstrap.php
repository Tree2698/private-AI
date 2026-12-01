<?php
declare(strict_types=1);

spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'App\\')) {
        $path = __DIR__ . '/' . substr($name, 4) . '.php';
        if (is_file($path)) require $path;
    }
});

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendor)) require_once $vendor;

\App\Auth::start();
\App\ConversationWorkspace::recoverRemovals();
try{\App\FileRemoval::recover();}catch(\Throwable $e){error_log('[AI-WEB] file removal recovery deferred');}
try{\App\ConversationWorkspace::cleanupPendingArtifacts();}catch(\Throwable $e){error_log('[AI-WEB] pending artifact cleanup deferred');}
if(extension_loaded('pdo_sqlite'))try{\App\ConversationWorkspace::reconcilePublications();}catch(\Throwable $e){error_log('[AI-WEB] file publication recovery deferred');}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cache-Control: private, no-store, max-age=0');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' blob: data:; font-src 'self' blob:; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
