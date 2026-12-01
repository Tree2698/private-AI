<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name,'App\\')) require dirname(__DIR__).'/app/'.substr($name,4).'.php';
});
$checks=0;
$check=static function(bool $ok,string $name)use(&$checks):void{if(!$ok)throw new RuntimeException($name);$checks++;};
$reject=static function(callable $test,string $name)use($check):void{try{$test();$check(false,$name);}catch(\App\ApiException $e){$check(in_array($e->httpStatus,[422,502],true),$name);}};
$check(\App\ApiEndpoint::normalize('https://api.example.com')==='https://api.example.com/v1','Root endpoint gets an OpenAI-compatible path');
$check(\App\ApiEndpoint::normalize('https://api.example.com:8443/v1/')==='https://api.example.com:8443/v1','HTTPS path and port are retained');
$check(\App\ApiEndpoint::normalize('https://api.example.com/v1/chat/completions')==='https://api.example.com/v1/chat/completions','Full completion endpoint remains valid');
foreach ([
    'http://api.example.com/v1','https://localhost/v1','https://127.0.0.1/v1',
    'https://10.1.2.3/v1','https://169.254.169.254/v1','https://[::1]/v1',
    'https://[fc00::1]/v1','https://2130706433/v1','https://0177.0.0.1/v1',
    'https://user:password@api.example.com/v1','https://api.example.com/v1?key=secret',
    'https://api.example.com/v1#fragment',"https://api.example.com/\r\nHeader:bad",
] as $bad) $reject(static fn()=>\App\ApiEndpoint::normalize($bad),'Reject private, malformed or credential-bearing endpoint');
$route=\App\ApiEndpoint::resolve('https://api.example.com/v1',static fn($host)=>['8.8.8.8','2606:4700:4700::1111']);
$check($route['base']==='https://api.example.com/v1' && $route['resolve']===['api.example.com:443:8.8.8.8'],'Validated public IP is pinned to the hostname and port');
$reject(static fn()=>\App\ApiEndpoint::resolve('https://api.example.com/v1',static fn($host)=>['8.8.8.8','127.0.0.1']),'Reject mixed public and private DNS answers');
$reject(static fn()=>\App\ApiEndpoint::resolve('https://api.example.com/v1',static fn($host)=>['169.254.169.254']),'Reject metadata service DNS answer');
$reject(static fn()=>\App\ApiEndpoint::resolve('https://api.example.com/v1',static fn($host)=>[]),'Reject unresolved destinations');
echo "ApiEndpointTest: $checks checks OK\n";
