<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void {if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,[
    'models'=>['test'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low',
    'context_image_message_limit'=>2,'max_file_text_chars'=>30000
]);
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$project=dirname(__DIR__);$id=bin2hex(random_bytes(16));$saved=$id.'.docx';$path=$project.'/storage/uploads/'.$saved;
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/cZkAAAAASUVORK5CYII=',true);
$document=static fn(string $text):string=>'<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r><w:r><w:drawing><a:blip r:embed="rIdImage"/></w:drawing></w:r></w:p></w:body></w:document>';
$rels='<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdImage" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/><Relationship Id="rIdRemote" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="https://invalid.example/image.png" TargetMode="External"/></Relationships>';
$write=static function(string $text)use($path,$document,$rels,$png):void{
    $z=new ZipArchive();check($z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Fixture DOCX created');
    $z->addFromString('word/document.xml',$document($text));
    $z->addFromString('word/_rels/document.xml.rels',$rels);
    $z->addFromString('word/media/image1.png',$png);
    $z->addFromString('word/media/unused.png',$png);
    $z->close();
};
try {
    $write('测试正文');
    $text=\App\TextExtractor::extract($path,'docx','fixture.docx');
    $file=['id'=>$id,'chat_id'=>str_repeat('c',32),'filename'=>'fixture.docx','saved_name'=>$saved,'mime'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','size_bytes'=>filesize($path),'extracted_text'=>$text];
    $history=[['role'=>'user','content'=>'识别文档里的图','attachments'=>[$file]]];
    $messages=\App\MessageComposer::build($history,'test');
    check(is_array($messages[1]['content']),'DOCX pictures must be sent to the model with the extracted text');
    $parts=$messages[1]['content'];$pictures=array_values(array_filter($parts,static fn($part)=>($part['type']??'')==='image_url'));
    check(count($pictures)===1,'Only referenced embedded images should be sent');
    check(str_starts_with($pictures[0]['image_url']['url'],'data:image/png;base64,'),'Picture is a native vision input');
    check(base64_decode(explode(',',$pictures[0]['image_url']['url'],2)[1],true)===$png,'Original embedded image bytes are preserved');
    check(str_contains($parts[0]['text'],'测试正文'),'DOCX text is retained');
    $limited=\App\DocxImages::read($path,0,12);
    check(count($limited['images'])===0&&$limited['skipped']===1,'Image byte budget is enforced before reading');
    $request=json_decode(\App\ResponsesRequest::encode('test',$messages,true,'low'),true,512,JSON_THROW_ON_ERROR);
    $native=array_values(array_filter($request['input'][0]['content'],static fn($p)=>($p['type']??'')==='input_image'));
    check(count($native)===1,'Responses request carries the image to the vision model');
    $write('');
    check(\App\TextExtractor::extract($path,'docx','image-only.docx',true)==='','An image-only Word document must be accepted when it contains a supported image');
    $older=$history;
    $older[]=['role'=>'assistant','content'=>'older response'];
    $older[]=['role'=>'user','content'=>'newest','attachments'=>[]];
    $oldMessages=\App\MessageComposer::build($older,'test');
    check(is_string($oldMessages[1]['content'])&&str_contains($oldMessages[1]['content'],'未提供'),'Older Word images have an explicit context-limit notice');
    echo "PASS DOCX embedded images, image-only upload, Responses mapping and recency notice\n";
} finally {if(is_file($path))unlink($path);}
