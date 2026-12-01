<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__) . '/app/' . substr($name, 4) . '.php';
});
if (!\App\Config::get('test_environment', false)) throw new RuntimeException('This test requires an isolated fixture configuration.');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON; CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT NOT NULL,created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL);
    CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,role TEXT NOT NULL,content TEXT NOT NULL,created_at INTEGER NOT NULL);
    CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER REFERENCES messages(id) ON DELETE CASCADE,filename TEXT NOT NULL,saved_name TEXT NOT NULL,mime TEXT NOT NULL,size_bytes INTEGER NOT NULL,extracted_text TEXT NOT NULL DEFAULT \'\',created_at INTEGER NOT NULL)');
$legacyChat = str_repeat('a', 32);
$db->prepare('INSERT INTO chats VALUES(?,?,?,?)')->execute([$legacyChat,'legacy fixture',time(),time()]);
$db->prepare('INSERT INTO messages(chat_id,role,content,created_at) VALUES(?,?,?,?)')->execute([$legacyChat,'user','Legacy private message',time()]);
(new ReflectionProperty(\App\Db::class, 'connection'))->setValue(null, $db);
\App\Db::installSchema($db);
\App\Auth::start();

$count = 0;
$check = static function(bool $ok, string $message) use (&$count): void { if (!$ok) throw new RuntimeException($message); $count++; };
$reject = static function(callable $operation, array $statuses, string $message) use ($check): void {
    try { $operation(); $check(false, $message); }
    catch (\App\ApiException $e) { $check(in_array($e->httpStatus, $statuses, true), $message); }
};

$treeChat = null;
$aliceChat = null;
try {
    \App\Auth::login('Tree','fixture-legacy-password');
    $treeId = \App\Auth::userId();
    $check((new \App\ChatRepository())->messageList($legacyChat)[0]['content'] === 'Legacy private message','Legacy chat belongs to Tree');
    $treeSettings = (new \App\AccountRepository())->settings($treeId);
    $check($treeSettings['api_base_url'] === 'https://relay.example.com/v1' && $treeSettings['has_api_key'] === true,'Tree keeps the old relay and key');
    $check(!str_contains(json_encode($treeSettings, JSON_THROW_ON_ERROR), 'fixture-tree-only-key'),'Settings never return the plaintext key');
    $reject(static fn()=>\App\Auth::register('tReE','fixture-new-password'),[409],'Registration cannot claim Tree case-insensitively');
    $treeChat = (new \App\ChatRepository())->create()['id'];
    $treeRepo = new \App\ChatRepository();
    $message = $treeRepo->addMessage($treeChat, 'user', 'Only Tree can read this');
    $fileId = str_repeat('b',32);
    $filePath = \App\ConversationWorkspace::folder($treeChat,'uploads').'/'.$fileId.'.txt';
    file_put_contents($filePath,'Tree attachment');
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$fileId,$treeChat,$message,'fixture.txt',$fileId.'.txt','text/plain',15,'Tree attachment',time()]);
    $artifact = (new \App\ArtifactRepository())->create($treeChat,str_repeat('c',32),'fixture.md','text/markdown',static fn($path)=>file_put_contents($path,'Tree generated'));
    $memory = (new \App\ChatMemory($treeChat))->read();
    (new \App\ChatMemory($treeChat))->write('Tree private memory',$memory['revision']);
    (new \App\WorkspaceFiles($treeChat))->write('notes.md','Tree draft',hash('sha256',''));
    (new \App\AccountRepository())->saveSettings($treeId,'https://current-tree.example.com/v1','',false);
    \App\Auth::changeProfile('Tree_Owner','fixture-legacy-password','');

    \App\Auth::register('Alice','fixture-alice-password');
    $aliceId = \App\Auth::userId();
    $check($aliceId !== $treeId,'Registered user has a distinct identity');
    $newSettings=(new \App\AccountRepository())->settings($aliceId);
    $check($newSettings['api_base_url'] === 'https://current-tree.example.com/v1' && !$newSettings['has_api_key'],'New users inherit only the current admin endpoint, even after its username changes');
    $account = new \App\AccountRepository();
    $account->saveSettings($aliceId,'https://alice.example.com/v1','fixture-alice-key',false);
    $stored=$db->query("SELECT api_key_ciphertext FROM account_settings WHERE user_id='".$aliceId."'")->fetchColumn();
    $check(is_string($stored) && !str_contains($stored,'fixture-alice-key'),'API keys are encrypted at rest');
    $account->saveSettings($aliceId,'https://alice.example.com/v1','',false);
    $check($account->credentials($aliceId)['api_key']==='fixture-alice-key','Blank key preserves the existing key');
    $aliceChat = (new \App\ChatRepository())->create()['id'];
    (new \App\ChatRepository())->addMessage($aliceChat,'user','Only Alice can read this');
    $ids = array_column((new \App\ChatRepository())->list(),'id');
    $check(in_array($aliceChat,$ids,true) && !in_array($legacyChat,$ids,true) && !in_array($treeChat,$ids,true),'Conversation listing is account-scoped');
    foreach ([
        static fn()=>(new \App\ChatRepository())->messageList($treeChat),
        static fn()=>(new \App\ChatRepository())->delete($treeChat),
        static fn()=>(new \App\ChatRepository())->getAttachment($fileId),
        static fn()=>(new \App\ArtifactRepository())->get($artifact['id']),
        static fn()=>(new \App\ChatMemory($treeChat))->read(),
        static fn()=>(new \App\WorkspaceFiles($treeChat))->read('notes.md',0,200),
        static fn()=>new \App\ToolBroker($treeChat,str_repeat('e',32),static fn()=>false),
    ] as $operation) $reject($operation,[404], 'Another account cannot access Tree data');
    $reject(static fn()=>$account->changeProfile($aliceId,'Tree_Owner','fixture-alice-password',''),[409],'Username collision rejected');
    $reject(static fn()=>$account->changeProfile($aliceId,'Alicia','wrong-password',''),[401],'Current password required for profile changes');
    $oldSession=$_SESSION;
    \App\Auth::changeProfile('Alicia','fixture-alice-password','fixture-replacement-password');
    $check(\App\Auth::userId()===$aliceId && (new \App\ChatRepository())->messageList($aliceChat)[0]['content']==='Only Alice can read this','Profile changes preserve account data');
    $newSession=$_SESSION; $_SESSION=$oldSession;
    $check(!\App\Auth::signedIn(),'Password change invalidates prior sessions');
    $_SESSION=$newSession;
    $reject(static fn()=>\App\Auth::login('Alicia','fixture-alice-password'),[401],'Previous password stops working');
    \App\Auth::login('Alicia','fixture-replacement-password');
    $check(\App\Auth::userId()===$aliceId,'New username and password work');
    $account->saveSettings($aliceId,'https://alice.example.com/v1','',true);
    $check(!$account->settings($aliceId)['has_api_key'],'User can clear their own saved key');
    $reject(static fn()=>$account->credentials($aliceId),[422],'Missing key requires account configuration');
    \App\Auth::login('Tree_Owner','fixture-legacy-password');
    $check($account->credentials($treeId)['api_key']==='fixture-tree-only-key','Another account cannot change Tree credentials');
    $check((new \App\ChatRepository())->messageList($treeChat)[0]['content']==='Only Tree can read this','Cross-account deletion did not affect Tree data');
    \App\Auth::changeProfile('Tree','fixture-legacy-password','');
    \App\Auth::register('测试用户','fixture-chinese-password');
    \App\Auth::changeProfile('新用户名','fixture-chinese-password','');
    \App\Auth::login('新用户名','fixture-chinese-password');
    $check(\App\Auth::user()['username']==='新用户名','Chinese usernames can register and change successfully');
    \App\Auth::login('Tree','fixture-legacy-password');
    \App\Db::installSchema($db);
    $check((int)$db->query('SELECT COUNT(*) FROM users WHERE username=\'Tree\' COLLATE NOCASE')->fetchColumn()===1,'Legacy migration is idempotent');
} finally {
    if ($treeChat !== null) { try { \App\Auth::login('Tree','fixture-legacy-password'); (new \App\ChatRepository())->delete($treeChat); } catch (\Throwable $e) {
        try { \App\Auth::login('Tree_Owner','fixture-legacy-password'); (new \App\ChatRepository())->delete($treeChat); } catch (\Throwable $ignored) {}
    } }
    if ($aliceChat !== null) { try { \App\Auth::login('Alicia','fixture-replacement-password'); (new \App\ChatRepository())->delete($aliceChat); } catch (\Throwable $e) {} }
    if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
}
echo "AccountModeTest: $count checks OK\n";
