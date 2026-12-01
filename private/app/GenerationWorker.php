<?php
declare(strict_types=1);
namespace App;

final class GenerationWorker
{
    public function __construct(private readonly GenerationJobs $jobs) {}

    public function execute(array $job, ?RelayClient $relay = null): void
    {
        Auth::runAsWorker($job['user_id'], function () use ($job, $relay): void {
            $id = $job['request_id'];
            $chat = $job['chat_id'];
            $message = (int) $job['message_id'];
            $answer = '';
            $pending = [];
            $lastFlush = 0.0;
            $lastCheck = 0.0;
            $stopped = false;
            $flush = function () use ($id, &$pending, &$lastFlush): void {
                if ($pending) {
                    $this->jobs->append($id, $pending);
                    $pending = [];
                    $lastFlush = microtime(true);
                }
            };
            $emit = static function (string $kind, array $data) use (&$pending, &$lastFlush, $flush): void {
                $last = array_key_last($pending);
                if ($kind === 'delta' && $last !== null && $pending[$last][0] === 'delta') {
                    $pending[$last][1]['text'] .= $data['text'];
                } else {
                    $pending[] = [$kind, $data];
                }
                if ($kind !== 'delta' || microtime(true) - $lastFlush >= .25) $flush();
            };
            $shouldStop = function () use ($id, &$lastCheck, &$stopped, &$lastFlush, $flush): bool {
                $now = microtime(true);
                if ($now - $lastFlush >= .25) $flush();
                if (!$stopped && $now - $lastCheck >= .2) {
                    $lastCheck = $now;
                    $stopped = $this->jobs->shouldStop($id);
                }
                return $stopped;
            };
            $status = 'stopped';
            $error = null;
            try {
                if (!$shouldStop()) {
                    $repo = new ChatRepository();
                    $relay ??= new RelayClient();
                    $onContext = static fn(array $event) => $emit('context', $event);
                    $context = (new ContextManager($repo, $relay))->build($chat, $job['model'], $message, $onContext, $shouldStop);
                    if (!$context['stopped']) {
                        $stopped = (new ChatAgent($chat, $id, $relay))->run(
                            $job['model'], $context['messages'],
                            static function (string $delta) use (&$answer, $emit): void {
                                $answer .= $delta;
                                $emit('delta', ['text'=>$delta]);
                            },
                            static fn(array $event) => $emit('tool', $event),
                            $shouldStop, $job['reasoning_effort'], $onContext, $message, static fn(string $phase) => $emit('progress', ['phase'=>$phase])
                        );
                        $status = $stopped ? 'stopped' : 'completed';
                    }
                }
            } catch (\Throwable $e) {
                $status = 'error';
                $error = $e instanceof ApiException ? $e->getMessage() : '后台生成遇到错误，请查看服务器日志。';
                if (!$e instanceof ApiException) error_log('[AI-WEB] generation worker: ' . $e::class);
            }
            $flush();
            $this->jobs->finish($job, $status, $answer, $error);
        });
    }
}
