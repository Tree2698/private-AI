<?php
declare(strict_types=1);

spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__).'/app/'.substr($name, 4).'.php';
});
require __DIR__.'/fixtures/account-fixture.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(App\Db::class, 'connection'))->setValue(null, $db);
(new ReflectionProperty(App\Config::class, 'values'))->setValue(null, []);
fixtureAccount($db);
$repo = new App\ChatRepository();
$chat = $repo->create()['id'];
$other = $repo->create()['id'];
$addImage = static function(string $chatId, int $messageId, string $filename) use ($db): array {
    $id = bin2hex(random_bytes(16));
    $file = ['id'=>$id,'chat_id'=>$chatId,'saved_name'=>$id.'.png','filename'=>$filename];
    $path = App\ConversationWorkspace::attachmentPath($file);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==', true);
    file_put_contents($path, $png);
    $db->prepare("INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,'image/png',?,'',?)")
        ->execute([$id,$chatId,$messageId,$filename,$file['saved_name'],strlen($png),time()]);
    return [$id,$path];
};
$payload = static function(int $trigger) use ($chat,$repo): array {
    $messages = (new App\ContextManager($repo, new App\RelayClient()))->build($chat,'fixture',$trigger)['messages'];
    $encoded = App\ResponsesRequest::encode('fixture',$messages,true);
    return [substr_count($encoded,'"type":"input_image"'), $encoded];
};
try {
    $imageTurn = $repo->addMessage($chat,'user','三张图');
    $files = [];
    for ($i=1;$i<=3;$i++) $files[] = $addImage($chat,$imageTurn,"synthetic-$i.png");
    $addImage($other,$repo->addMessage($other,'user','别的会话'),'wrong-conversation.png');
    for ($i=0;$i<8;$i++) $repo->addMessage($chat,$i%2===0?'assistant':'user','中间的文字');
    $trigger = $repo->addMessage($chat,'user','请比较先前的三张图');
    [$count,$encoded] = $payload($trigger);
    if ($count !== 3) throw new RuntimeException("Expected three earlier images in Responses, got $count");
    if (str_contains($encoded,'wrong-conversation.png')) throw new RuntimeException('Another chat was referenced');
    $db->prepare('INSERT INTO context_summaries(chat_id,through_message_id,summary,updated_at) VALUES(?,?,?,?)')->execute([$chat,$imageTurn,'较早对话摘要',time()]);
    [$count,$encoded] = $payload($trigger);
    if ($count !== 3 || !str_contains($encoded,'synthetic-3.png')) throw new RuntimeException('Earlier images must survive persisted context compression');
    [$removeId,$removePath] = $files[0];
    unlink($removePath);
    $db->prepare('DELETE FROM attachments WHERE id=?')->execute([$removeId]);
    if ($payload($trigger)[0] !== 2) throw new RuntimeException('Deleted image must be excluded');
    $addImage($chat,$trigger,'new-upload.png');
    if ($payload($trigger)[0] !== 3) throw new RuntimeException('Do not duplicate the current image');
    echo "PASS image follow-up, persisted compression, conversation isolation and deletion\n";
} finally {
    $repo->delete($chat);
    $repo->delete($other);
    session_destroy();
}
