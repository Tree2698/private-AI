<?php
declare(strict_types=1);

$request = json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
$input = $request['input'];
$toolOutput = null;
$images = [];
$imageIds = [];
foreach ($input as $item) {
    if (($item['type']??'')==='function_call_output') $toolOutput = $item;
    if (($item['role']??'')!=='user') continue;
    if (is_string($item['content'])) {
        if (preg_match_all('/file_id=([a-f0-9]{32})/', $item['content'], $matches)) array_push($imageIds,...$matches[1]);
        if (preg_match('/OPEN_IMAGES ([a-f0-9,]+)/', $item['content'], $matches)) $imageIds = explode(',', $matches[1]);
    } else {
        foreach ($item['content'] as $part) if ($part['type']==='input_image') $images[]=$part['image_url'];
    }
}
if (!$toolOutput) {
    if ($images || count($imageIds)!==3 || !in_array('view_images',array_column($request['tools'],'name'),true)) {
        http_response_code(422);echo '{"error":{"message":"Expected three image IDs and no automatic image input"}}';return;
    }
    $output = [['type'=>'function_call','id'=>'fc_fixture_images','call_id'=>'call_fixture_images','name'=>'view_images',
        'arguments'=>json_encode(['action'=>'read','file_ids'=>$imageIds],JSON_THROW_ON_ERROR),'status'=>'completed']];
} else {
    $result = json_decode($toolOutput['output'],true,32,JSON_THROW_ON_ERROR);
    if ($toolOutput['call_id']!=='call_fixture_images' || count($images)!==3 || count($result['images']??[])!==3
        || isset($result['_visual']) || !str_starts_with($images[0],'data:image/png;base64,')) {
        http_response_code(422);echo '{"error":{"message":"Expected three originals from the requested tool call"}}';return;
    }
    $output = [['type'=>'message','id'=>'msg_fixture_images','status'=>'completed','role'=>'assistant',
        'content'=>[['type'=>'output_text','text'=>'三张原图已查阅','annotations'=>[]]]]];
}
header('Content-Type: text/event-stream');
echo "event: response.completed\n".'data: '.json_encode([
    'type'=>'response.completed','response'=>['status'=>'completed','output'=>$output]
],JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";
