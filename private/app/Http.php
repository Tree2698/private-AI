<?php
declare(strict_types=1);
namespace App;

final class Http
{
    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function payload(): array
    {
        $limit = 256 * 1024;
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) throw new ApiException('JSON 请求数据过大。', 413);
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
        if ($raw === false || strlen($raw) > $limit) throw new ApiException('JSON 请求数据过大。', 413);
        $raw = $raw === '' ? '{}' : $raw;
        try { $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new ApiException('请求数据不是有效 JSON。'); }
        if (!is_array($data) || !str_starts_with(ltrim($raw), '{')) throw new ApiException('请求数据必须是 JSON 对象。');
        return $data;
    }

    public static function requireMethod(string $method): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) throw new ApiException('请求方法不支持。', 405);
    }

    public static function run(callable $callback): void
    {
        try {
            $callback();
        } catch (ApiException $e) {
            self::json(['ok' => false, 'error' => $e->getMessage()], $e->httpStatus);
        } catch (\Throwable $e) {
            error_log('[AI-WEB] ' . $e::class . ': ' . $e->getMessage());
            self::json(['ok' => false, 'error' => '服务器处理失败，请查看服务器错误日志。'], 500);
        }
    }
}
