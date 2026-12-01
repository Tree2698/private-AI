<?php
declare(strict_types=1);
namespace App;

/** Best-effort cooperative cancellation: the streaming request checks a marker. */
final class StreamCancellation
{
    public static function validateId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ApiException('无效的生成任务 ID。');
    }

    private static function filename(string $chatId, string $requestId): string
    {
        self::validateId($requestId);
        if (!preg_match('/^[a-f0-9]{32}$/D', $chatId)) throw new ApiException('对话 ID 无效。');
        $dir = dirname(__DIR__) . '/storage/runtime';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建运行目录。');
        }
        return $dir . '/' . $chatId . '_' . $requestId;
    }

    public static function begin(string $chatId, string $requestId): void
    {
        $prefix = self::filename($chatId, $requestId);
        $handle=@fopen($prefix.'.active','x+b');
        if(!is_resource($handle))throw new ApiException('生成任务已在运行，请勿重复提交。',409);
        try{if(fwrite($handle,'1')!==1||!fflush($handle))throw new \RuntimeException('无法注册生成任务。');}
        catch(\Throwable $e){fclose($handle);@unlink($prefix.'.active');throw $e;}
        fclose($handle);
    }

    public static function mark(string $chatId, string $requestId): void
    {
        $prefix = self::filename($chatId, $requestId);
        if (!is_file($prefix . '.active')) throw new ApiException('生成任务已完成或尚未开始。', 409);
        if (file_put_contents($prefix . '.stop', '1', LOCK_EX) === false) {
            throw new \RuntimeException('无法写入停止信号。');
        }
    }

    public static function isMarked(string $chatId, string $requestId): bool
    {
        return is_file(self::filename($chatId, $requestId) . '.stop');
    }

    public static function clear(string $chatId, string $requestId): void
    {
        @unlink(self::filename($chatId, $requestId) . '.active');
        @unlink(self::filename($chatId, $requestId) . '.stop');
    }
}
