<?php
declare(strict_types=1);
spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__) . '/app/' . substr($name, 4) . '.php';
});
$results = [];
$check = static function (bool $ok, string $name) use (&$results): void { $results[] = [$ok, $name]; };
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE chats (id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);
CREATE TABLE messages (id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT,role TEXT,content TEXT,created_at INTEGER);
CREATE TABLE attachments (id TEXT PRIMARY KEY,chat_id TEXT,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class, 'connection'))->setValue(null, $db);
$config = ['api_base_url'=>'https://relay.example/v1','api_key'=>'test-only','models'=>['test'], 'admin_password_hash'=>password_hash('test-security-password', PASSWORD_DEFAULT)];
(new ReflectionProperty(\App\Config::class, 'values'))->setValue(null, $config);
$_SERVER['HTTP_HOST'] = 'public.example';
$_SERVER['REMOTE_ADDR'] = '192.0.2.123';
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db,'test-security-password');
$fixtureUser=\App\Auth::userId();

// Actual repository operations must treat SQL and HTML as data, never instructions.
$repo = new \App\ChatRepository();
$chat = $repo->create();
$attack = "'; DROP TABLE messages; -- <img src=x onerror=alert(1)>";
$repo->addMessage($chat['id'], 'user', $attack);
$rows = $repo->messageList($chat['id']);
$check(count($rows) === 1 && $rows[0]['content'] === $attack, 'SQL metacharacters remain literal message data');
foreach (["' OR 1=1--", '../config/app.php', str_repeat('a', 32) . "\n"] as $id) {
    try { $repo->ensure($id); $check(false, 'Reject invalid conversation ID'); }
    catch (\App\ApiException $e) { $check(in_array($e->httpStatus, [400,404], true), 'Reject SQL/path payload in conversation ID'); }
}

\App\Auth::start();
$check(ini_get('session.use_strict_mode') === '1', 'Reject uninitialized attacker-selected session IDs');
$check(session_get_cookie_params()['secure'] === true, 'Public session cookies require HTTPS');
for ($i = 0; $i < 5; $i++) {
    $_SESSION = []; // rotating cookies must not reset the server-side failure counter
    try { \App\Auth::login('Tree','wrong-password'); } catch (\App\ApiException $e) {}
}
$_SESSION = [];
try { \App\Auth::login('Tree','test-security-password'); $check(false, 'Login lockout survives rotating cookies'); }
catch (\App\ApiException $e) { $check($e->httpStatus === 429, 'Login lockout survives rotating cookies'); }
$_SESSION = ['user_id'=>$fixtureUser,'auth_version'=>1,'authenticated_at'=>time()-7200,'last_activity'=>time()-7200];
$check(!\App\Auth::signedIn(), 'Expired authenticated sessions require a fresh login');

$normal = '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>document text</w:t></w:r></w:p></w:body></w:document>';
$tempFiles = [];
$makeZip = static function (string $xml, int $entries = 0, bool $oversized = false) use (&$tempFiles): string {
    $path = tempnam(sys_get_temp_dir(), 'chat-security-');
    $tempFiles[] = $path;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create test ZIP');
    $zip->addFromString('word/document.xml', $xml);
    for ($i=0; $i<$entries; $i++) $zip->addFromString('empty/'.$i, '');
    if ($oversized) {
        $data = str_repeat('A', 8*1024*1024);
        for ($i=0; $i<9; $i++) $zip->addFromString('large/'.$i, $data);
    }
    $zip->close();
    return $path;
};
try {
    $check(\App\TextExtractor::extract($makeZip($normal), 'docx') === 'document text', 'Ordinary DOCX text extraction still works');
    foreach ([[$makeZip($normal, 2050),413,'Reject excessive ZIP entry counts'], [$makeZip($normal,0,true),413,'Reject excessive ZIP expanded size'], [$makeZip(str_replace('<w:document', '<!DOCTYPE document [<!ENTITY xxe SYSTEM "file:///not-readable">]><w:document', $normal)),422,'Reject XML DTD/entity declarations']] as [$path,$status,$name]) {
        try { \App\TextExtractor::extract($path, 'docx'); $check(false, $name); }
        catch (\App\ApiException $e) { $check($e->httpStatus === $status, $name); }
    }
} finally { foreach ($tempFiles as $file) @unlink($file); }
$failed = 0;
\App\LoginThrottle::clear();
\App\Auth::login('Tree','test-security-password');
$repo->delete($chat['id']);
session_destroy();
foreach ($results as [$ok,$name]) { echo ($ok?'PASS ':'FAIL ').$name."\n"; if (!$ok) $failed++; }
exit($failed ? 1 : 0);
