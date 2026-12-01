<?php
declare(strict_types=1);
spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__) . '/app/' . substr($name, 4) . '.php';
});
$values = new ReflectionProperty(\App\Config::class, 'values');
$values->setValue(null, [
    'reasoning_efforts' => ['low', 'medium', 'high', 'xhigh'],
    'default_reasoning_effort' => 'medium',
]);
$body = new ReflectionMethod(\App\RelayClient::class, 'body');
$client = new \App\RelayClient();
foreach ([false, true] as $stream) {
    foreach (['low', 'medium', 'high', 'xhigh'] as $effort) {
        $payload = json_decode($body->invoke($client, 'test-model', [], $stream, $effort), true);
        assert(($payload['reasoning_effort'] ?? null) === $effort, 'Selected effort must reach the upstream request');
        assert($payload['stream'] === $stream);
    }
    $payload = json_decode($body->invoke($client, 'test-model', [], $stream), true);
    assert($payload['reasoning_effort'] === 'medium', 'Missing effort uses the configured default');
}
foreach (['invalid', ['high'], 1] as $invalid) {
    try {
        \App\ReasoningEffort::resolve($invalid);
        throw new RuntimeException('Invalid reasoning effort must be rejected');
    } catch (\App\ApiException $e) {
        assert($e->httpStatus === 400);
    }
}
$values->setValue(null, []);
$payload = json_decode($body->invoke($client, 'test-model', [], true), true);
assert(!array_key_exists('reasoning_effort', $payload), 'Legacy relays keep their original payload');
echo "ReasoningEffortTest: OK\n";
