<?php
declare(strict_types=1);
namespace App;

/** Incremental SSE frame parser. TCP/cURL chunks are not SSE event boundaries. */
final class SseParser
{
    private string $buffer = '';
    private array $dataLines = [];
    private string $eventName = 'message';
    private bool $done = false;

    public function __construct(private readonly \Closure $onEvent) {}

    public function push(string $chunk): void
    {
        if ($this->done) return;
        $this->buffer .= $chunk;
        if (strlen($this->buffer) > 1024 * 1024) {
            throw new ApiException('中转站发送的 SSE 数据帧过大。', 502);
        }
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 1);
            $this->handleLine(rtrim($line, "\r"));
            if ($this->done) break;
        }
    }

    public function finish(): void
    {
        if ($this->done) return;
        if ($this->buffer !== '') $this->handleLine(rtrim($this->buffer, "\r"));
        $this->dispatch();
    }

    private function handleLine(string $line): void
    {
        if ($line === '') { $this->dispatch(); return; }
        if ($line[0] === ':') return; // Heartbeat/comment
        [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
        if (str_starts_with($value, ' ')) $value = substr($value, 1);
        if ($field === 'data') $this->dataLines[] = $value;
        elseif ($field === 'event') $this->eventName = $value;
    }

    private function dispatch(): void
    {
        if (!$this->dataLines) { $this->eventName = 'message'; return; }
        $data = implode("\n", $this->dataLines);
        $event = $this->eventName;
        $this->dataLines = [];
        $this->eventName = 'message';
        if ($data === '[DONE]') $this->done = true;
        ($this->onEvent)($event, $data);
    }

    public function receivedDone(): bool { return $this->done; }
}
