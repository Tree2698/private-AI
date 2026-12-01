<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\')){$p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p;}});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,require dirname(__DIR__).'/config/tools.php');
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$other=$repo->create()['id'];
$tools=new \App\ToolBroker($chat,str_repeat('e',32),static fn()=>false);$artifacts=new \App\ArtifactRepository();
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$id=bin2hex(random_bytes(16));$saved=$id.'.docx';$path=\App\ConversationWorkspace::folder($chat,'uploads',true).'/'.$saved;
try {
    $python=(string)\App\Config::get('document_python');
    $process=proc_open([$python,'-I','-X','utf8',__DIR__.'/fixtures/docx-edit-fixture.py',$path],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__),null,['bypass_shell'=>true,'create_new_console'=>false]);
    $check(is_resource($process),'Fixture writer starts');fclose($pipes[0]);stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    $check(proc_close($process)===0,'Fixture Word file generated: '.$err);
    $message=$repo->addMessage($chat,'user','Fixture upload');
    $db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$chat,$message,'原始.docx',$saved,'application/vnd.openxmlformats-officedocument.wordprocessingml.document',filesize($path),'唯一锚点',time()]);
    $oldHash=hash_file('sha256',$path);
    $view=$tools->execute('inspect_docx',['file_id'=>$id,'query'=>'唯一锚点']);
    $check(count($view['paragraphs'])===1&&$view['paragraphs'][0]['part']==='word/document.xml','Structure tool exposes exact paragraph locations');
    $result=$tools->execute('edit_docx',['file_id'=>$id,'filename'=>'修改后.docx','operations'=>[['action'=>'replace','find'=>'唯一锚点','text'=>'已完成']]]);
    $file=$result['file'];$check(is_string($file['download_url']??null),'Real download URL returned');
    $meta=$artifacts->get($file['id'],$chat);$edited=\App\ArtifactRepository::path($meta);
    $check(hash_file('sha256',$path)===$oldHash,'Original Word upload is unchanged');
    $before=new ZipArchive();$after=new ZipArchive();$check($before->open($path)===true&&$after->open($edited)===true,'Both documents open');
    $check(hash('sha256',$before->getFromName('word/media/image1.png'))===hash('sha256',$after->getFromName('word/media/image1.png')),'Embedded picture bytes are preserved');
    $check(str_contains($after->getFromName('word/document.xml'),'已完成'),'Requested replacement was applied');$before->close();$after->close();
    $read=$tools->execute('read_file',['file_id'=>$file['id']]);$check(str_contains($read['text'],'已完成'),'Generated copy remains readable for follow-up edits');
    $copyHash=hash_file('sha256',$edited);
    $second=$tools->execute('edit_docx',['file_id'=>$file['id'],'filename'=>'第二版.docx','operations'=>[['action'=>'append','text'=>'新增内容']]]);
    $check(hash_file('sha256',$edited)===$copyHash&&is_string($second['file']['id']??null),'Follow-up edit creates another copy');
    $rejected=false;try{$tools->execute('edit_docx',['file_id'=>$id,'filename'=>'失败.docx','operations'=>[['action'=>'replace','find'=>'重复','text'=>'不应执行']]]);}catch(\App\ApiException $e){$rejected=$e->httpStatus===422;}
    $check($rejected&&count($artifacts->forChat($chat))===2,'Ambiguous edit fails without publishing an artifact');
    $forbidden=false;try{(new \App\ToolBroker($other,str_repeat('f',32),static fn()=>false))->execute('edit_docx',['file_id'=>$id,'filename'=>'越界.docx','operations'=>[['action'=>'append','text'=>'x']]]);}catch(\App\ApiException $e){$forbidden=$e->httpStatus===404;}
    $check($forbidden,'Another conversation cannot edit this file');
    $forbidden=false;try{(new \App\ToolBroker($other,str_repeat('f',32),static fn()=>false))->execute('inspect_docx',['file_id'=>$id]);}catch(\App\ApiException $e){$forbidden=$e->httpStatus===404;}
    $check($forbidden,'Another conversation cannot inspect this file');
    echo "PASS Word editing tool, preserved images, successive copies and conversation isolation\n";
} finally {
    $repo->delete($chat);$repo->delete($other);
}
