<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name):void{if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';});
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
(new ReflectionProperty(\App\Db::class,'connection'))->setValue(null,$db);
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['models'=>['test-model']]);
require_once __DIR__.'/fixtures/account-fixture.php';fixtureAccount($db);
try {
    assert(\App\Config::ready(),'Server readiness does not depend on one shared API key');
    assert(\App\Auth::signedIn(),'Fixture account authenticates');
    $_SESSION=[];
    try { \App\Auth::login('Tree','incorrect');throw new RuntimeException('Wrong password must be rejected'); }
    catch (\App\ApiException $e) { assert($e->httpStatus===401);assert(!\App\Auth::signedIn()); }
    \App\Auth::login('Tree','fixture-admin-password');
    assert(\App\Auth::user()['username']==='Tree','Login requires the expected username');
} finally { if(session_status()===PHP_SESSION_ACTIVE)session_destroy(); }
echo "ConfigAuthTest: account authentication OK\n";
