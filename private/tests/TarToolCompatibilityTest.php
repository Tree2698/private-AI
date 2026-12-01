<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if(str_starts_with($name,'App\\'))require dirname(__DIR__).'/app/'.substr($name,4).'.php';
});
(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['max_file_text_chars'=>30000]);
$dir=sys_get_temp_dir().'/private-ai-tar-'.bin2hex(random_bytes(8));mkdir($dir);
$names=['notes.txt','文档.txt',str_repeat('long-name-',13).'.txt'];
$outputs=[];
try{
    foreach($names as $i=>$name)file_put_contents($dir.'/'.$name,'tar fixture '.$i);
    foreach(['tar','tgz'] as $ext){
        $path=$dir.'/../private-ai-'.bin2hex(random_bytes(8)).'.'.$ext;$outputs[]=$path;
        $command='C:\\Windows\\system32\\tar.exe '.($ext==='tgz'?'-czf':'-cf').' '.escapeshellarg($path).' -C '.escapeshellarg($dir).' .';
        exec($command,$lines,$exit);if($exit!==0)throw new RuntimeException('System tar failed');
        $text=\App\TextExtractor::extract($path,$ext);
        foreach($names as $i=>$name){if(!str_contains($text,$name)||!str_contains($text,'tar fixture '.$i))throw new RuntimeException('Missing TAR member '.$name);}
        echo 'PASS real bsdtar '.$ext.' dot paths, Unicode PAX and long names'."\n";
    }
}finally{foreach($names as $name)@unlink($dir.'/'.$name);@rmdir($dir);foreach($outputs as $p)@unlink($p);}
