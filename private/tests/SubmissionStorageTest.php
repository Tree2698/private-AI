<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['models'=>['fixture-model'],'reasoning_efforts'=>['low'],'default_reasoning_effort'=>'low']);
require __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
$repo=new \App\ChatRepository();$chat=$repo->create()['id'];$request=bin2hex(random_bytes(16));
try{
    $ids=[];
    $insert=$db->prepare('INSERT INTO attachments(id,chat_id,filename,saved_name,mime,size_bytes,created_at) VALUES(?,?,?,?,?,?,?)');
    for($i=0;$i<16;$i++){
        $id=bin2hex(random_bytes(16));$ids[]=$id;$ext=$i%2?'png':'txt';
        $insert->execute([$id,$chat,'fixture.'.$ext,$id.'.'.$ext,$ext==='png'?'image/png':'text/plain',32,time()]);
    }
    $input=['chat_id'=>$chat,'text'=>'fixture','model'=>'fixture-model','reasoning_effort'=>'low'];
    try {
        \App\ChatSubmission::prepareInput($input+['file_ids'=>$ids],$repo,$request);
        throw new RuntimeException('16 attachments should not be accepted');
    } catch(\App\ApiException $e) {
        if($e->httpStatus!==400||$repo->messageList($chat))throw $e;
    }
    \App\ChatSubmission::prepareInput($input+['file_ids'=>array_slice($ids,0,15)],$repo,$request);
    if(count($repo->messageList($chat)[0]['attachments'])!==15)throw new RuntimeException('15 mixed files should be accepted');
    if(!\App\AccountStorage::busy($chat))throw new RuntimeException('Submission commits generation protection together with the user message');
    try{\App\StreamCancellation::begin($chat,$request);throw new RuntimeException('Duplicate request marker overwrote active owner');}catch(\App\ApiException $e){if($e->httpStatus!==409)throw $e;}
    $second = bin2hex(random_bytes(16));
    $another = $repo->create()['id'];
    try {
        try {
            \App\ChatSubmission::prepareInput($input,$repo,$second);
            throw new RuntimeException('A second turn must not start in the same conversation');
        } catch (\App\ApiException $e) {
            if ($e->httpStatus!==409 || count($repo->messageList($chat))!==1) throw $e;
        }
        try {
            $repo->delete($chat);
            throw new RuntimeException('An active conversation must not be removed');
        } catch (\App\ApiException $e) {
            if ($e->httpStatus!==409) throw $e;
        }
        \App\ChatSubmission::prepareInput(array_replace($input,['chat_id'=>$another]),$repo,$second);
        if (!\App\AccountStorage::busy($chat) || !\App\AccountStorage::busy($another)) throw new RuntimeException('Separate conversations must run independently');
    } finally {
        \App\StreamCancellation::clear($chat,$second);
        \App\StreamCancellation::clear($another,$second);
        $repo->delete($another);
    }
    \App\StreamCancellation::clear($chat,$request);
    if(\App\AccountStorage::busy($chat))throw new RuntimeException('Completed generation clears protection');
    echo "SubmissionStorageTest: 15 files accepted, 16 rejected, atomic registration and independent chat locks OK\n";
}finally{\App\StreamCancellation::clear($chat,$request);$repo->delete($chat);if(session_status()===PHP_SESSION_ACTIVE)session_destroy();}
