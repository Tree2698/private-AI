<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void {if(str_starts_with($n,'App\\')){ $p=dirname(__DIR__).'/app/'.substr($n,4).'.php';if(is_file($p))require $p; }});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON;CREATE TABLE chats(id TEXT PRIMARY KEY,title TEXT,created_at INTEGER,updated_at INTEGER);CREATE TABLE messages(id INTEGER PRIMARY KEY AUTOINCREMENT,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,role TEXT,content TEXT,created_at INTEGER);CREATE TABLE attachments(id TEXT PRIMARY KEY,chat_id TEXT REFERENCES chats(id) ON DELETE CASCADE,message_id INTEGER,filename TEXT,saved_name TEXT,mime TEXT,size_bytes INTEGER,extracted_text TEXT,created_at INTEGER)');
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,require dirname(__DIR__).'/config/tools.php');
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$a=new \App\ArtifactRepository();$tools=new \App\ToolBroker($chat,str_repeat('e',32),static fn()=>false);$count=0;
$check=static function(bool $ok,string $why)use(&$count):void{if(!$ok)throw new RuntimeException($why);$count++;};
try{
    foreach(['docx','pdf','xlsx','pptx'] as $ext){
        $spec=['filename'=>'中文结果.'.$ext,'title'=>'中文测试 <script>'];
        if($ext==='xlsx')$spec['sheets']=[['name'=>'数据','rows'=>[['项目','数值'],['收入',123.45],['=HYPERLINK("file:///C:/secret")','@SUM(A1)']]]];
        elseif($ext==='pptx')$spec['slides']=[['title'=>'测试标题','bullets'=>['第一点','第二点']]];
        else{$spec['sections']=[['heading'=>'概述','text'=>"正常中文内容\n第二段 & <tag>"]];$spec['table']=['headers'=>['列一','列二'],'rows'=>[['文字',20]]];}
        $file=$tools->execute('create_document',$spec)['file'];$meta=$a->get($file['id'],$chat);$path=\App\ArtifactRepository::path($meta);
        if($ext==='pdf')$check(file_get_contents($path,false,null,0,5)==='%PDF-','Generated PDF has a real PDF signature');
        else{$z=new ZipArchive();$check($z->open($path)===true,'Office output reopens as valid ZIP');$entry=['docx'=>'word/document.xml','xlsx'=>'xl/worksheets/sheet1.xml','pptx'=>'ppt/slides/slide1.xml'][$ext];$xml=$z->getFromName($entry);$check(is_string($xml),'Native Office document structure exists');if($ext==='xlsx')$check(!str_contains($xml,'<f>')&&str_contains($xml,'HYPERLINK'),'Untrusted spreadsheet expressions stay literal strings');$z->close();}
    }
    foreach([
        ['filename'=>'bad.xlsx','sheets'=>[['name'=>'Sheet','rows'=>[[['nested'=>'bad']]]]]],
        ['filename'=>'bad.docx','sections'=>[['heading'=>'H','text'=>'x','source_path'=>'C:/secret']]],
        ['filename'=>'bad.pptx','slides'=>[['title'=>'T','bullets'=>[str_repeat('x',221)]]]],
    ] as $spec){try{$tools->execute('create_document',$spec);$check(false,'Malformed generator data rejected');}catch(\App\ApiException $e){$check($e->httpStatus===422,'Generator validates nested data');}}
    $check(count($a->forChat($chat))===4,'Failed worker runs do not register orphan artifacts');
}finally{$repo->delete($chat);}
echo "DocumentGeneratorTest: $count checks OK\n";
