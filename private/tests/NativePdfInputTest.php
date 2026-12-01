<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void {if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
require dirname(__DIR__).'/vendor/autoload.php';
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['models'=>['test'],'native_pdf_models'=>['test'],'context_image_message_limit'=>2]);
$id=bin2hex(random_bytes(16));$saved=$id.'.pdf';$path=dirname(__DIR__).'/storage/uploads/'.$saved;
$pdf=file_get_contents(__DIR__.'/fixtures/native-scan.pdf');
file_put_contents($path,$pdf);
$file=['id'=>$id,'chat_id'=>str_repeat('c',32),'filename'=>'扫描.pdf','saved_name'=>$saved,'mime'=>'application/pdf','size_bytes'=>strlen($pdf),'extracted_text'=>''];
try{
    $messages=\App\MessageComposer::build([['role'=>'user','content'=>'识别扫描页','attachments'=>[$file]]],'test');
    assert(is_array($messages[1]['content']),'Native PDF must be provided as multimodal content');
    assert($messages[1]['content'][1]['type']==='file','Use Chat Completions native file part');
    assert(base64_decode(explode(',',$messages[1]['content'][1]['file']['file_data'],2)[1])===$pdf,'Send original PDF bytes');
    assert(str_contains($messages[1]['content'][0]['text'],$id),'Tools can resolve the attachment ID');
    $fallback=\App\MessageComposer::build([['role'=>'user','content'=>'识别','attachments'=>[$file]]],'unsupported');
    assert(is_string($fallback[1]['content'])&&str_contains($fallback[1]['content'],'未提供'),'Unsupported native input is explicitly disclosed');
    assert(\App\TextExtractor::extract($path,'pdf','scan.pdf',true)==='','Valid empty/scanned PDF can upload when native input is enabled');
}finally{unlink($path);}
echo "NativePdfInputTest: 6 checks OK\n";
