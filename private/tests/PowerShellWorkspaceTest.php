<?php
declare(strict_types=1);

use App\{ApiException, ArtifactRepository, Auth, ChatRepository, Config, ConversationWorkspace, Db, ToolBroker, WorkspaceFiles};

require dirname(__DIR__).'/app/Autoload.php';
require __DIR__.'/fixtures/account-fixture.php';
$pwsh = $argv[1] ?? '';
if ($pwsh === '' || !is_file($pwsh)) throw new RuntimeException('Pass the absolute path to PowerShell 7.');
$settings = new ReflectionProperty(Config::class, 'values');
$settings->setValue(null, ['tools_enabled'=>true, 'models'=>['test']]);
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
(new ReflectionProperty(Db::class, 'connection'))->setValue(null, $db);
fixtureAccount($db);
$repo = new ChatRepository();
$chat = $repo->create()['id'];
$other = $repo->create()['id'];
$request = str_repeat('a', 32);
$tools = new ToolBroker($chat, $request, static fn()=>false);
$drafts = new WorkspaceFiles($chat);
$directory = ConversationWorkspace::folder($chat, 'workspace');
$foreignDirectory = ConversationWorkspace::folder($other, 'workspace');
$empty = hash('sha256', '');
$check = static function (bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
};
$reject = static function (callable $call, int $status, string $label) use ($check): void {
    try { $call(); } catch (ApiException $e) {
        $check($e->httpStatus === $status, $label.' returned '.$e->httpStatus.' '.$e->getMessage());
        return;
    }
    throw new RuntimeException($label.' was accepted');
};
$provided = static fn()=>in_array('powershell_workspace', array_column(array_column(ToolBroker::definitions(), 'function'), 'name'), true);
try {
    $args = ['operation'=>'text_stats', 'workspace_filename'=>'source.txt'];
    $check(!$provided(), 'Disabled tool must be hidden');
    $reject(fn()=>$tools->execute('powershell_workspace', $args), 403, 'Disabled tool');
    $settings->setValue(null, $settings->getValue(null)+['workspace_powershell'=>$pwsh]);
    $check($provided(), 'Configured tool must be advertised');
    $drafts->write('source.txt', "中文🙂\r\nline2\n", $empty);
    $stats = $tools->execute('powershell_workspace', $args);
    $check($stats['lines'] === 2 && $stats['bytes'] === 18, 'Unicode text statistics');
    $blank = $drafts->write('empty.txt', '', $empty);
    $check($tools->execute('powershell_workspace', array_replace($args, ['workspace_filename'=>'empty.txt']))['lines'] === 0, 'Empty file statistics');

    $drafts->write('data.json', '{"large":123456789012345678901,"str":"中文","literal":"$HOME"}', $empty);
    $format = ['operation'=>'format_json','workspace_filename'=>'data.json','output_filename'=>'formatted.json'];
    $output = $tools->execute('powershell_workspace', $format)['file'];
    $artifacts = new ArtifactRepository();
    $formatted = file_get_contents(ArtifactRepository::path($artifacts->get($output['id'], $chat)));
    $check(str_contains($formatted, "\n") && str_contains($formatted, '123456789012345678901') && str_contains($formatted, '"$HOME"'), 'Formatting retains numeric precision and literal data');
    $stats = $tools->execute('powershell_workspace', ['operation'=>'text_stats','file_id'=>$output['id']]);
    $check($stats['bytes'] === strlen($formatted), 'Can read this conversation’s generated file');
    $check(count($artifacts->forRequest($chat, $request)) === 1, 'Artifact is bound to the current request');

    $upload = str_repeat('b', 32);
    $mid = $repo->addMessage($chat, 'user', 'CSV fixture');
    $csv = "name,amount\n\"two\nlines\",1\n\"a,b\",2\n";
    $saved = $upload.'.csv';
    file_put_contents(ConversationWorkspace::folder($chat, 'uploads').'/'.$saved, $csv);
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$upload,$chat,$mid,'data.csv',$saved,'text/csv',strlen($csv),'',time()]);
    $stats = $tools->execute('powershell_workspace', ['operation'=>'csv_stats','file_id'=>$upload]);
    $check($stats['data_rows'] === 2 && $stats['header_columns'] === 2 && $stats['different_width_rows'] === 0, 'CSV handles multiline and comma in quoted fields');
    $reject(fn()=>(new ToolBroker($other,$request,static fn()=>false))->execute('powershell_workspace',['operation'=>'csv_stats','file_id'=>$upload]), 404, 'Other conversation file');
    $reject(fn()=>$tools->execute('powershell_workspace', $args+['chat_id'=>$other]), 400, 'Model-supplied conversation ID');
    $reject(fn()=>$tools->execute('powershell_workspace', $args+['script'=>'fixed-fake-test-data']), 400, 'Script argument');
    $reject(fn()=>$tools->execute('powershell_workspace', array_replace($args, ['operation'=>'exec'])), 400, 'Unregistered operation');
    $reject(fn()=>$tools->execute('powershell_workspace', $args+['file_id'=>$upload]), 400, 'Ambiguous input');
    foreach (['../source.txt','..\\source.txt','C:\\source.txt','source.txt:stream','https://example.test/source.txt'] as $name) {
        $reject(fn()=>$tools->execute('powershell_workspace', array_replace($args, ['workspace_filename'=>$name])), 400, 'Reject unsafe names');
    }
    $reject(fn()=>$tools->execute('powershell_workspace', array_replace($format, ['output_filename'=>'../out.json'])), 400, 'Artifact path traversal');

    $drafts->write('bad.json', '{', $empty);
    $reject(fn()=>$tools->execute('powershell_workspace', array_replace($format, ['workspace_filename'=>'bad.json'])), 422, 'Malformed JSON');
    file_put_contents($directory.'/large.txt', str_repeat('x', 512*1024+1));
    $reject(fn()=>$tools->execute('powershell_workspace', array_replace($args, ['workspace_filename'=>'large.txt'])), 413, 'Oversize source');
    $check(count($artifacts->forRequest($chat,$request)) === 1, 'Invalid operation created no artifact');
    $polls = 0;
    $cancelled = new ToolBroker($chat,$request,static function () use (&$polls): bool {return ++$polls>=3;});
    $reject(fn()=>$cancelled->execute('powershell_workspace', $format), 409, 'Cancel after launching worker');
    $check(count($artifacts->forRequest($chat,$request)) === 1, 'Cancelled operation created no artifact');

    file_put_contents($foreignDirectory.'/outside.txt', 'synthetic foreign file');
    $link = $directory.'/link.txt';
    $check(link($foreignDirectory.'/outside.txt', $link), 'Create a synthetic hard link');
    try {
        $reject(fn()=>$tools->execute('powershell_workspace', array_replace($args, ['workspace_filename'=>'link.txt'])), 409, 'Hard link outside the current chat');
    } finally { unlink($link); }

    $owner = Auth::userId();
    Auth::register('fixture-other', 'fixture-other-password');
    $reject(fn()=>new ToolBroker($chat,$request,static fn()=>false), 404, 'Other account selecting the original chat');
    $foreign = (new ChatRepository())->create()['id'];
    try {
        $broker = new ToolBroker($foreign,$request,static fn()=>false);
        $reject(fn()=>$broker->execute('powershell_workspace',['operation'=>'csv_stats','file_id'=>$upload]), 404, 'Other account reading the upload');
    } finally {
        (new ChatRepository())->delete($foreign);
        Auth::login('Tree','fixture-admin-password');
        $check(Auth::userId() === $owner, 'Restore original owner');
    }
} finally {
    $repo->delete($chat);
    $repo->delete($other);
}
echo "PowerShellWorkspaceTest: OK\n";
