<?php
declare(strict_types=1);
require __DIR__.'/../app/Autoload.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class, 'connection'))->setValue(null, $db);
(new ReflectionProperty(\App\Config::class, 'values'))->setValue(null, ['models'=>['test-model']]);
require __DIR__.'/fixtures/account-fixture.php';
fixtureAccount($db);

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function denied(callable $operation, int $status): void {
    try { $operation(); } catch (\App\ApiException $e) { check($e->httpStatus === $status, 'Incorrect rejection'); return; }
    throw new RuntimeException('Expected operation to be rejected');
}
if (!is_dir(__DIR__.'/../storage')) mkdir(__DIR__.'/../storage', 0700);
$repo = new \App\ChatRepository();
$jobs = new \App\GenerationJobs();
$chat = $repo->create()['id'];
$other = $repo->create()['id'];
$owner = \App\Auth::userId();
$data = ['chat_id'=>$chat, 'request_id'=>str_repeat('a',32), 'text'=>'fixture question', 'model'=>'test-model'];
try {
    $job = $jobs->submit($data);
    check($job['status'] === 'queued', 'Submission is durable before execution');
    $id = $job['request_id'];
    check($jobs->submit($data)['request_id'] === $id && count($repo->messageList($chat)) === 1, 'Retry is idempotent');
    denied(fn()=>$jobs->submit(array_replace($data, ['request_id'=>str_repeat('b',32)])), 409);
    $second = $jobs->submit(array_replace($data, ['chat_id'=>$other,'request_id'=>str_repeat('c',32)]));
    check($jobs->claim(1)['request_id'] === $id, 'First worker has first job');
    check($jobs->claim(2)['request_id'] === $second['request_id'], 'Second worker has independent job');
    $jobs->stop($other, $second['request_id']);
    check($jobs->shouldStop($second['request_id']) && !$jobs->shouldStop($id), 'Stopping one chat leaves another running');
    $jobs->append($id, [['delta',['text'=>'partial']]]);
    check($jobs->read($chat, $id, 0)['events'][0]['data']['text'] === 'partial', 'A new client can read existing output');
    $jobs->finish($job, 'completed', 'fixture reply');
    check($jobs->read($chat, $id, 0)['job']['status'] === 'completed' && count($repo->messageList($chat)) === 2, 'Reply and completion persist');
    $jobs->recover(2);
    check($jobs->latest()[$other]['status'] === 'interrupted' && $jobs->claim(2) === null, 'A dead worker is recovered without replay');
    $old = $_SESSION;
    \App\Auth::register('other_job_fixture','other-fixture-password');
    check($jobs->latest() === [], 'Other accounts see no jobs');
    denied(fn()=>$jobs->read($chat, $id, 0), 404);
    denied(fn()=>$jobs->stop($chat, $id), 404);
    $_SESSION = $old;
    session_write_close();
    $_SESSION = [];
    \App\Auth::runAsWorker($owner, static function () use ($chat): void {
        check(count((new \App\ChatRepository())->messageList($chat)) === 2, 'Worker can run with no browser session');
    });
} finally {
    if (isset($old)) $_SESSION = $old;
    foreach ([$chat, $other] as $chatId) $repo->delete($chatId);
}
echo "Generation jobs: OK\n";
