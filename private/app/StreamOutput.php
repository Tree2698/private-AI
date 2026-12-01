<?php
declare(strict_types=1);
namespace App;

/** The browser consumes application-level SSE events: start/delta/error/done. */
final class StreamOutput
{
    public static function start(): void
    {
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('X-Content-Type-Options: nosniff');
        header('Connection: keep-alive');
        ignore_user_abort(true); // persist a partial answer after the client disconnects
        // Harmless SSE comment helps flush through buffering intermediary layers.
        echo ':' . str_repeat(' ', 2048) . "\n\n";
        flush();
    }

    public static function send(string $event, array $data): void
    {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n\n";
        flush();
    }
}
