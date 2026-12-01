<?php
declare(strict_types=1);
namespace App;

/** Chat Completions streams function arguments over arbitrarily split deltas. */
final class ToolCallBuffer
{
    private array $calls = [];
    private int $bytes = 0;

    public function push(array $deltas): void
    {
        foreach ($deltas as $delta) {
            $index = $delta['index'] ?? null;
            if (!is_int($index) || $index < 0 || $index >= 6 || ($delta['type'] ?? 'function') !== 'function') {
                throw new ApiException('中转站返回了无效的工具调用。', 502);
            }
            $this->calls[$index] ??= ['id'=>'', 'type'=>'function', 'function'=>['name'=>'', 'arguments'=>'']];
            foreach (['id', 'name', 'arguments'] as $key) {
                $value = $key === 'id' ? ($delta['id'] ?? '') : ($delta['function'][$key] ?? '');
                if (!is_string($value)) throw new ApiException('工具调用字段类型错误。', 502);
                $this->bytes += strlen($value);
                if ($this->bytes > 262144) throw new ApiException('工具调用参数超过 256KB 限制。', 502);
                if ($key === 'id') $this->calls[$index]['id'] .= $value;
                else $this->calls[$index]['function'][$key] .= $value;
            }
        }
    }

    public function finish(): array
    {
        ksort($this->calls);
        foreach ($this->calls as $call) {
            if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $call['id'])
                || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $call['function']['name'])) {
                throw new ApiException('中转站返回的工具调用不完整。', 502);
            }
        }
        if (count(array_unique(array_column($this->calls, 'id'))) !== count($this->calls)) {
            throw new ApiException('中转站重复了工具调用 ID。', 502);
        }
        return array_values($this->calls);
    }
}
