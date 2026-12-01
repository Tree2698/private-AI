<?php
declare(strict_types=1);
$request=json_decode((string)file_get_contents('php://input'),true);
$authorization=(string)($_SERVER['HTTP_AUTHORIZATION']??'');
$label=$authorization==='Bearer fixture-tree-only-key'?'TREE':($authorization==='Bearer fixture-alice-key'?'ALICE':'INVALID');
if($label==='INVALID'||parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)!=='/v1/responses'||($request['stream']??null)!==true){
    http_response_code(401);header('Content-Type: application/json');echo '{"error":{"message":"synthetic request rejected"}}';return;
}
header('Content-Type: text/event-stream');
echo 'event: response.output_text.delta'."\n".'data: '.json_encode(['type'=>'response.output_text.delta','item_id'=>'msg_fixture','output_index'=>0,'content_index'=>0,'delta'=>$label])."\n\n";
echo 'event: response.completed'."\n".'data: '.json_encode(['type'=>'response.completed','response'=>['status'=>'completed','output'=>[]]])."\n\n";
