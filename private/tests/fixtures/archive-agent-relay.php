<?php
declare(strict_types=1);
$request=json_decode((string)file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
$text='';
$visual=false;
foreach($request['input'] as $message){
    if(is_string($message['content']??null)) $text.=$message['content'];
    elseif(is_array($message['content']??null)) foreach($message['content'] as $part){
        $text.=$part['text']??'';
        if(($part['type']??'')==='input_image' && str_starts_with($part['image_url'],'data:image/png;base64,')) $visual=true;
    }
}
if (empty($request['tools'])) {
    $proof=[];
    if (str_contains($text,'late_source_marker')) $proof[]='late_source_marker';
    for($i=1;$i<=70;$i++) if(str_contains($text,"#define HEADER_$i $i\\n")) $proof[]="proof-header-$i;";
    if ($visual) $proof[]='image-proof';
    if ($visual && str_contains($text,'docs/embedded.docx / 图片 1')) $proof[]='embedded-image-proof';
    if (str_contains($text,'embedded_word_text_marker')) $proof[]='embedded-word-text-proof';
    if (str_contains($text,'after_limited_archive_marker')) $proof[]='after-limit-proof';
    if (str_contains($text,'nested_header_marker') && str_contains($text,'deps/library.tgz / nested.h')) $proof[]='nested-proof';
    if (str_contains($text,'unknown_extension_text_marker')) $proof[]='unknown-text-proof';
    if (str_contains($text,'unsupported.bin')) $proof[]='unsupported.bin';
    $answer=$proof ? implode(' ',$proof) : 'Batch read.';
} else {
    $markers=['late_source_marker','image-proof','nested-proof','unknown-text-proof','unsupported.bin',
        'Read the complete archive.','embedded-image-proof','embedded-word-text-proof','after-limit-proof'];
    $complete=true;
    foreach($markers as $marker) $complete=$complete&&str_contains($text,$marker);
    for($i=1;$i<=70;$i++) $complete=$complete&&str_contains($text,"proof-header-$i;");
    $answer=$complete?'Complete archive evidence received.':'Incomplete evidence.';
}
header('Content-Type: text/event-stream');
echo 'event: response.output_text.delta'."\n".'data: '.json_encode(['type'=>'response.output_text.delta','item_id'=>'msg_archive','output_index'=>0,'content_index'=>0,'delta'=>$answer])."\n\n";
echo 'event: response.completed'."\n".'data: {"type":"response.completed","response":{"status":"completed","output":[]}}'."\n\n";
