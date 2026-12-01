<?php
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/v1/models') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-only-key') {http_response_code(401); return;}
    header('Content-Type: application/json');
    echo json_encode(['data'=>[['id'=>'provider/new-model'],['id'=>'test-model'],['id'=>'provider/new-model'],['id'=>'<invalid>']]]);
    return;
}
header('Content-Type: text/event-stream');
ini_set('output_buffering', '0');
while (ob_get_level()) ob_end_flush();
$send = static function(string $type,array $data): void {
    echo "event: $type\ndata: ", json_encode($data), "\n\n";
    flush();
};
$body = json_decode((string)file_get_contents('php://input'),true);
$mode = $body['input'][0]['content'] ?? '';
if ($mode === 'heartbeat' || $mode === 'partial') {
    if ($mode === 'partial') $send('response.output_text.delta',['delta'=>'partial answer']);
    for ($i=0;$i<13;$i++) {echo ": heartbeat\n\n";flush();usleep(200000);}
    return;
}
for ($i=0;$i<5;$i++) {
    $send('response.reasoning_summary_text.delta',['delta'=>'unpublished thinking']);
    usleep(350000);
}
$send('response.output_text.delta',['delta'=>'answer']);
$send('response.completed',['response'=>['status'=>'completed','output'=>[]]]);
// A pooled relay may keep the HTTP connection waiting even after a terminal event.
usleep(2000000);
