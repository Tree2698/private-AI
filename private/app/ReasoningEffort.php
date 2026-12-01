<?php
declare(strict_types=1);
namespace App;

final class ReasoningEffort
{
    public static function resolve(mixed $effort = null): ?string
    {
        $effort ??= Config::get('default_reasoning_effort');
        if ($effort === null) return null;
        $allowed = Config::get('reasoning_efforts', []);
        if (!is_string($effort) || !is_array($allowed) || !in_array($effort, $allowed, true)
            || !in_array($effort, ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'], true)) {
            throw new ApiException('选中的思考强度不在服务器允许列表中。');
        }
        return $effort;
    }
}
