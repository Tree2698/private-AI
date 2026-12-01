<?php
declare(strict_types=1);
require __DIR__.'/../app/Autoload.php';

$stream = new App\ResponsesStream(static function(string $text):void {}, '');
$event = static function(string $type, array $data = []) use ($stream): ?string {
    return $stream->event($type, json_encode($data, JSON_THROW_ON_ERROR));
};
$cases = [
    ['response.in_progress', [], null],
    ['response.reasoning_summary_text.delta', ['delta'=>'private content'], 'thinking'],
    ['response.reasoning_text.delta', ['delta'=>''], null],
    ['response.function_call_arguments.delta', ['delta'=>'{'], 'preparing_tool'],
    ['response.output_text.delta', ['delta'=>'answer'], 'replying'],
    ['response.output_text.done', ['text'=>'answer'], null],
];
foreach ($cases as [$type, $data, $expected]) {
    if ($event($type, $data) !== $expected) throw new RuntimeException('Incorrect progress for '.$type);
}
if ($stream->content() !== 'answer') throw new RuntimeException('Thinking and arguments must stay out of the visible answer');
$event('response.completed', ['response'=>['status'=>'completed','output'=>[]]]);
if (!$stream->completed() || $stream->finish()['content'] !== 'answer') throw new RuntimeException('Terminal event should finalize a turn');
echo "PASS typed progress, private payloads and completion\n";
