<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/Bootstrap.php';

$events = [];
$parser = new \App\SseParser(static function (string $name, string $data) use (&$events): void {
    $events[] = [$name, $data];
});
$stream = ": ping\r\nevent: message\r\ndata: {\"choices\":[{\"delta\":{\"content\":\"你好，世界🌍\"}}]}\r\n\r\n"
    . "data: {\"choices\":[{\"delta\":{\"content\":\"测试\"}}]}\n\n"
    . "data: [DONE]\n\n";
for ($i = 0; $i < strlen($stream); $i++) { $parser->push($stream[$i]); }
$parser->finish();
assert($parser->receivedDone());
assert(count($events) === 3, 'expected three SSE events');
assert(json_decode($events[0][1], true)['choices'][0]['delta']['content'] === '你好，世界🌍');
assert(json_decode($events[1][1], true)['choices'][0]['delta']['content'] === '测试');
assert($events[2][1] === '[DONE]');

$events = [];
$parser2 = new \App\SseParser(static function (string $name, string $data) use (&$events): void { $events[] = [$name, $data]; });
$parser2->push("event: error\ndata: {\"error\":\"x\"}\n\n");
$parser2->finish();
assert($events[0][0] === 'error');
assert(!$parser2->receivedDone());
echo "SseParserTest: OK\n";
