<?php
declare(strict_types=1);

/** Authenticate an isolated in-memory database without reading production secrets. */
function fixtureAccount(PDO $db,string $password='fixture-admin-password'): void
{
    $property=new ReflectionProperty(\App\Config::class,'values');
    $values=$property->getValue(null);
    if (!is_array($values)) { \App\Config::get('models'); $values=$property->getValue(null)??[]; }
    $keyFile=tempnam(sys_get_temp_dir(),'private-ai-test-key-');
    if (!is_string($keyFile)) throw new RuntimeException('Unable to create fixture key file.');
    register_shutdown_function(static function()use($keyFile):void{if(is_file($keyFile)&&!is_link($keyFile))@unlink($keyFile);});
    $values=array_replace($values,[
        'admin_password_hash'=>password_hash($password,PASSWORD_DEFAULT),
        'api_base_url'=>'https://fixture.example.com/v1','api_key'=>'fixture-only-key','account_key_file'=>$keyFile,
    ]);
    $property->setValue(null,$values);
    \App\Db::installSchema($db);
    \App\Auth::start();
    \App\Auth::login('Tree',$password);
}
