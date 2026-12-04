<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__).'/app/'.substr($name,4).'.php';
});
function check(bool $passed, string $name): void {
    if (!$passed) throw new RuntimeException($name);
    echo "PASS $name\n";
}
ob_start();
require __DIR__.'/fixtures/account-fixture.php';
$path = tempnam(sys_get_temp_dir(), 'private-ai-rag-');
$db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class, 'connection'))->setValue(null, $db);
(new ReflectionProperty(\App\Config::class, 'values'))->setValue(null, ['tools_enabled'=>true,'rag_enabled'=>true,'models'=>['fixture']]);
fixtureAccount($db);
$owner = $_SESSION;
$repo = new \App\ChatRepository();
$chat = $repo->create()['id'];
$other = null;
$process = null;
try {
    $message = $repo->addMessage($chat, 'user', '文件中提到的差旅住宿每天可以报销多少钱？');
    $text = str_repeat("温室栽培记录：应保持苗床湿润，避免积水。生长期定期修剪枯枝。\n", 1100)
        . "\n差旅管理办法第七条。员工到外地出差，酒店费用上限为每晚 560 元。报销时提交发票及住宿凭证。\n";
    $id = bin2hex(random_bytes(16));
    $file = ['id'=>$id,'chat_id'=>$chat,'saved_name'=>$id.'.txt','filename'=>'附件规章.txt'];
    file_put_contents(\App\ConversationWorkspace::attachmentPath($file), $text);
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at)
        VALUES(?,?,?,?,?,?,?,?,?)')->execute([$id,$chat,$message,$file['filename'],$file['saved_name'],'application/octet-stream',strlen($text),mb_substr($text,0,30000),time()]);
    $artifact = (new \App\ArtifactRepository())->create($chat, str_repeat('c',32), '园艺备忘录.txt', 'text/plain',
        static fn($path)=>file_put_contents($path, '育苗箱应该摆在通风的位置，扦插苗在一周后浇水。'));
    $tools = new \App\ToolBroker($chat,str_repeat('c',32),static fn()=>false);
    $imageId = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at)
        VALUES(?,?,?,?,?,?,?,?,?)')->execute([$imageId,$chat,$message,'image.png',$imageId.'.png','image/png',24,'',time()]);
    $query = '商务旅行期间订酒店的费用限额是多少？';
    try {
        $tools->execute('search_files', ['query'=>$query, 'file_id'=>$imageId]);
        throw new RuntimeException('A known image must be directed to the visual tool');
    } catch (\App\ApiException $e) {
        check($e->httpStatus===422 && str_contains($e->getMessage(),'view_images'), 'Own image ID resolves to guidance for the visual tool');
    }
    $args = ['query'=>$query,'top_k'=>4];
    $start = microtime(true);
    $result = $tools->execute('search_files', $args);
    $cold = microtime(true)-$start;
    check($result['newly_indexed'] === 2 && $result['indexed_files'] === 2 && $result['searchable_files']===2, 'File tools create persistent indexes for uploads and artifacts');
    $hit = $result['hits'][0];
    check($hit['file_id'] === $id && $hit['start_char'] > 30000 && str_contains($hit['text'], '560 元'), 'Chinese paraphrase retrieves evidence beyond the old preview limit');
    check(mb_substr($text, $hit['start_char'], $hit['end_char']-$hit['start_char']) === $hit['text'], 'Source characters exactly match the retrieved excerpt');
    $start = microtime(true);
    $again = $tools->execute('search_files', $args);
    $warm = microtime(true)-$start;
    check($again['newly_indexed'] === 0 && $again['hits'][0] === $hit, 'Repeat search reuses stored embeddings');
    check(array_unique(array_column($tools->execute('search_files', ['query'=>$query,'file_id'=>$artifact['id']])['hits'], 'file_id')) === [$artifact['id']], 'Source filter runs before ranking');
    $messages = \App\MessageComposer::build($repo->messageList($chat), 'fixture');
    check(strlen((string)$messages[1]['content'])<2500 && !str_contains($messages[1]['content'], '560 元'), 'Model receives a brief preview and relies on retrieved evidence');

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/rag-relay.php'],
        [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, __DIR__);
    for ($i=0;$i<60;$i++) {
        if ($probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1)) { fclose($probe); break; }
        usleep(50000);
    }
    $relay = new \App\RelayClient(['api_key'=>'fixture-only','api_base_url'=>'http://'.$address], static fn($base)=>['base'=>$base]);
    $answer=''; $events=[];
    (new \App\ChatAgent($chat,str_repeat('d',32),$relay))->run('fixture',$messages,
        static function(string $delta)use(&$answer){$answer.=$delta;},static function(array $event)use(&$events){$events[]=$event;},static fn()=>false,null);
    check(str_contains($answer, '560 元') && str_contains($answer, '附件规章.txt') && count($events)===2 && $events[1]['status']==='done',
        'Responses tool loop sends real retrieved evidence to the final answer');

    $mcp = proc_open([dirname(__DIR__).'/.venv-rag/Scripts/python.exe','-X','utf8',__DIR__.'/rag-mcp-test.py',
        $path,$owner['user_id'],$chat,$id], [0=>['file', 'NUL','r'],1=>STDOUT,2=>STDERR], $mcpPipes, dirname(__DIR__), null, ['bypass_shell'=>true]);
    check(is_resource($mcp) && proc_close($mcp) === 0, 'MCP stdio client discovers and calls scoped retrieval');

    $sibling = $repo->create()['id'];
    try {
        $siblingTools = new \App\ToolBroker($sibling,str_repeat('e',32),static fn()=>false);
        check($siblingTools->execute('search_files', $args)['hits'] === [], 'The same account cannot search across chat workspaces');
    } finally {
        $repo->delete($sibling);
    }

    \App\Auth::register('rag_fixture_other','isolated-fixture-password');
    $otherRepo = new \App\ChatRepository();
    $other = $otherRepo->create()['id'];
    $alien = new \App\ToolBroker($other,str_repeat('e',32),static fn()=>false);
    try { $alien->execute('search_files', $args + ['file_id'=>$id]); throw new RuntimeException('Cross-owner retrieval allowed'); }
    catch (\App\ApiException $e) { check($e->httpStatus===404,'Cross-account file ID is denied'); }
    try {
        $alien->execute('search_files', $args + ['file_id'=>$imageId]);
        throw new RuntimeException('Cross-owner image ID disclosed');
    } catch (\App\ApiException $e) {
        check($e->httpStatus===404,'Cross-account image ID is denied');
    }
    check($alien->execute('search_files', $args)['hits'] === [], 'Search cannot leak another conversation’s index');
    $otherRepo->delete($other); $other = null;
    $_SESSION = $owner;
    (new \App\AccountStorage())->delete('upload', $id);
    $stmt=$db->prepare('SELECT COUNT(*) FROM rag_chunks WHERE file_id=?'); $stmt->execute([$id]);
    check((int)$stmt->fetchColumn()===0, 'File deletion cascades to vectors and text chunks');
    $stmt->closeCursor();
    $repo->delete($chat); $chat = '';
    check((int)$db->query('SELECT COUNT(*) FROM rag_chunks')->fetchColumn()===0, 'Conversation deletion clears remaining vectors');
    printf("Cold %.2fs, warm %.2fs (synthetic local fixture)\n",$cold,$warm);
} finally {
    if ($other !== null) (new \App\ChatRepository())->delete($other);
    $_SESSION = $owner;
    if ($chat !== '') $repo->delete($chat);
    if (is_resource($process)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($process);
    }
    if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
    (new ReflectionProperty(\App\Db::class, 'connection'))->setValue(null, null);
    unset($repo,$otherRepo,$stmt,$db);
    @unlink($path);
}
