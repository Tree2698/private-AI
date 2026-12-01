<?php
declare(strict_types=1);

spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__).'/app/'.substr($name, 4).'.php';
});
require __DIR__.'/fixtures/account-fixture.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(App\Db::class, 'connection'))->setValue(null, $db);
(new ReflectionProperty(App\Config::class, 'values'))->setValue(null, ['tools_enabled'=>true]);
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
    if ($count !== 0) throw new RuntimeException("Text follow-up must not resend stored images, got $count");
    if (str_contains($encoded,'wrong-conversation.png')) throw new RuntimeException('Another chat was referenced');
    $db->prepare('INSERT INTO context_summaries(chat_id,through_message_id,summary,updated_at) VALUES(?,?,?,?)')->execute([$chat,$imageTurn,'较早对话摘要',time()]);
    $broker = new App\ToolBroker($chat,str_repeat('c',32),static fn():bool=>false);
    $list = $broker->execute('view_images',['action'=>'list','query'=>'synthetic','offset'=>0]);
    $ids = array_column($list['images'],'file_id');
    if ($ids !== array_column($files,0)) throw new RuntimeException('Summarized images must remain discoverable in upload order');
    $otherImages = (new App\ToolBroker($other,str_repeat('d',32),static fn():bool=>false))->execute('view_images',['action'=>'list']);
    $forbidden = $broker->execute('view_images',['action'=>'read','file_ids'=>array_column($otherImages['images'],'file_id')]);
    if ($forbidden['images'] || $forbidden['_visual']) throw new RuntimeException('Another conversation image was disclosed');
    $check = $broker->execute('view_images',['action'=>'read','file_ids'=>$ids]);
    if (count($check['images'])!==3) throw new RuntimeException('Original images must open by ID');
    if (count($broker->execute('view_images',['action'=>'read','file_ids'=>$ids])['images'])!==3) throw new RuntimeException('An image can be opened again');

    $trigger = $repo->addMessage($chat,'user','OPEN_IMAGES '.implode(',',$ids));
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if (!$socket) throw new RuntimeException('Could not reserve a mock port');
    $address=stream_socket_get_name($socket,false);fclose($socket);
    $process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/image-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
    try {
        $ready=false;
        for ($i=0;$i<100;$i++) {
            if ($test=@stream_socket_client('tcp://'.$address,$errno,$error,.1)) {fclose($test);$ready=true;break;}
            usleep(30000);
        }
        if (!$ready) throw new RuntimeException('Mock relay did not start');
        $relay = new App\RelayClient(null,static fn(string $base):array=>['base'=>'http://'.$address.'/v1','resolve'=>[]]);
        $messages = (new App\ContextManager($repo,$relay))->build($chat,'fixture',$trigger)['messages'];
        $answer = ''; $events = [];
        (new App\ChatAgent($chat,str_repeat('f',32),$relay))->run('fixture',$messages,
            static function(string $delta) use (&$answer):void {$answer.=$delta;},
            static function(array $event) use (&$events):void {$events[]=$event['status'];},
            static fn():bool=>false,null,null,$trigger);
        if ($answer!=='三张原图已查阅' || $events!==['running','done']) throw new RuntimeException('Model image tool round trip failed');
    } finally {
        if (is_resource($process)) {proc_terminate($process);foreach ($pipes as $pipe) fclose($pipe);proc_close($process);}
    }

    [$removeId,$removePath] = $files[0];
    unlink($removePath);
    $db->prepare('DELETE FROM attachments WHERE id=?')->execute([$removeId]);
    $check = $broker->execute('view_images',['action'=>'read','file_ids'=>$ids]);
    if (count($check['images'])!==2 || count($check['unavailable'])!==1) throw new RuntimeException('Deleted image must be excluded');
    $addImage($chat,$trigger,'new-upload.png');
    if ($payload($trigger)[0] !== 1) throw new RuntimeException('Newly attached image must be provided on the current turn');
    echo "PASS on-demand vision, persisted compression, repeat reads, conversation isolation and deletion\n";
} finally {
    $repo->delete($chat);
    $repo->delete($other);
    session_destroy();
}
