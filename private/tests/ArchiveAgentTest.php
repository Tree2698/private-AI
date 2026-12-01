<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__).'/app/'.substr($name,4).'.php';
});
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['tools_enabled'=>true,'models'=>['test']]);
require __DIR__.'/fixtures/account-fixture.php';
fixtureAccount($db);
$repo = new \App\ChatRepository();
$chat = $repo->create()['id'];
$question = 'Read the complete archive.';
$message = $repo->addMessage($chat,'user',$question);
$path = \App\ConversationWorkspace::folder($chat,'uploads').'/'.str_repeat('b',32).'.zip';
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1kAAAAASUVORK5CYII=');
$zip = new ZipArchive();
if ($zip->open($path,ZipArchive::CREATE)!==true) throw new RuntimeException('Cannot create fixture archive');
$zip->addFromString('src/main.c', str_repeat("int counter;\n",7000)."int late_source_marker;\n");
for ($i=1;$i<=70;$i++) $zip->addFromString("include/header$i.h", "#define HEADER_$i $i\n");
$zip->addFromString('images/one.png',$png);
$zip->addFromString('unsupported.bin',"\0\1");
$zip->addFromString('.gitignore',"build/\nunknown_extension_text_marker\n");
$zip->addFromString('deps/library.tgz',gzencode((static function():string {
    $body="int nested_header_marker;\n";
    $header=str_pad('nested.h',100,"\0").sprintf('%07o',0644)."\0".str_repeat("0000000\0",2)
        .sprintf('%011o',strlen($body))."\0".sprintf('%011o',0)."\0".str_repeat(' ',8).'0'.str_repeat("\0",100)."ustar\0".'00'.str_repeat("\0",247);
    $header=substr_replace($header,sprintf('%06o',array_sum(unpack('C*',$header)))."\0 ",148,8);
    return $header.str_pad($body,512,"\0").str_repeat("\0",1024);
})()));
$zipData = static function(array $entries): string {
    $temporary = tempnam(sys_get_temp_dir(),'archive-agent-');
    try {
        $container = new ZipArchive();
        if ($container->open($temporary, ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot create fixture member');
        foreach ($entries as $name=>$data) $container->addFromString($name,$data);
        $container->close();
        return file_get_contents($temporary);
    } finally {
        @unlink($temporary);
    }
};
$zip->addFromString('docs/embedded.docx',$zipData([
    'word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body><w:p><w:r><w:t>embedded_word_text_marker</w:t><w:drawing><a:blip r:embed="rIdImage"/></w:drawing></w:r></w:p></w:body></w:document>',
    'word/_rels/document.xml.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/></Relationships>',
    'word/media/image1.png'=>$png,
]));
$zip->addFromString('deps/too-many.zip',$zipData(array_fill_keys(array_map(static fn($i)=>"empty$i.txt",range(1,513)),'')));
$zip->addFromString('src/last.c',"int after_limited_archive_marker;\n");
$zip->close();
$db->prepare('INSERT INTO attachments(id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
    ->execute([str_repeat('b',32),$chat,$message,'project.zip',basename($path),'application/octet-stream',filesize($path),'old truncated excerpt',time()]);
$socket = stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
$address = stream_socket_get_name($socket,false);
fclose($socket);
$process = proc_open([PHP_BINARY,'-c',php_ini_loaded_file() ?: 'php.ini','-S',$address,__DIR__.'/fixtures/archive-agent-relay.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,__DIR__);
try {
    $ready=false;
    for ($i=0;$i<80;$i++) {
        if ($test=@stream_socket_client('tcp://'.$address,$e,$err,.1)) { fclose($test); $ready=true; break; }
        usleep(50000);
    }
    if (!$ready) throw new RuntimeException('Mock relay did not start');
    $relay = new \App\RelayClient(null, static fn($base)=>['base'=>'http://'.$address.'/v1','resolve'=>[]]);
    $context = (new \App\ContextManager($repo,$relay))->build($chat,'test',$message);
    $answer='';
    (new \App\ChatAgent($chat,str_repeat('f',32),$relay))->run(
        'test',$context['messages'],
        static function($text)use(&$answer):void{$answer.=$text;}, static function($event):void{},
        static fn():bool=>false,null,null,$message
    );
    if (!str_starts_with($answer,'Complete archive evidence received.') || !str_contains($answer,'unsupported.bin') || !str_contains($answer,'too-many.zip')) {
        throw new RuntimeException('The model did not receive the full archive evidence before answering: '.$answer);
    }
} finally {
    $repo->delete($chat);
    if(is_resource($process)){proc_terminate($process);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
}
echo "PASS automatic archive reading before the reply, including late source, 70 headers, an image and a nested TGZ\n";
