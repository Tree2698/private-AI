<?php
declare(strict_types=1);
spl_autoload_register(static function(string $n):void{if(str_starts_with($n,'App\\'))require dirname(__DIR__).'/app/'.substr($n,4).'.php';});
$root=sys_get_temp_dir().'/private-ai-skill-library-'.bin2hex(random_bytes(8));$version=str_repeat('a',32);$package=str_repeat('b',16);$base=$root.'/versions/'.$version.'/packages/'.$package;mkdir($base.'/skills/demo',0700,true);mkdir($base.'/docs',0700,true);
$files=['skills/demo/SKILL.md'=>"---\nname: Demo\ndescription: Example\n---\n# Demo\nRead ../../docs/reference.md and scripts. ".str_repeat('说明',9000),'docs/reference.md'=>'# Shared reference'."\n".'REFERENCE_CONTENT_5831','docs/helper.py'=>'print("SOURCE_ONLY_NEVER_EXECUTE")'];$resources=[];
foreach($files as $path=>$content){file_put_contents($base.'/'.$path,$content);$resources[$path]=['sha256'=>hash('sha256',$content),'size_bytes'=>strlen($content)];}
$index=['format'=>1,'version'=>$version,'packages'=>[$package=>['resources'=>$resources]],'skills'=>[['name'=>'codex:demo','description'=>'Example skill','package'=>$package,'entry'=>'skills/demo/SKILL.md']]];
file_put_contents($root.'/index.json',json_encode($index));(new ReflectionProperty(\App\Config::class,'values'))->setValue(null,['skill_library_root'=>$root]);$n=0;
$check=static function(bool $ok,string $message)use(&$n):void{if(!$ok)throw new RuntimeException($message);$n++;};
try{
    $list=\App\SkillCatalog::list();$check(in_array('codex:demo',array_column($list,'name'),true),'Imported host skills must be discoverable beside builtins');
    $documents=array_values(array_filter($list,static fn($item)=>($item['name']??'')==='documents'));
    $check(count($documents)===1&&str_contains($documents[0]['description'],'编辑'),'The built-in Word skill advertises editing to the model');
    $first=\App\SkillCatalog::read('codex:demo');$check(str_contains($first['instructions'],'# Demo')&&is_int($first['next_offset']),'Long skill instructions support bounded pagination');
    $next=\App\SkillCatalog::read('codex:demo',null,$first['next_offset'],1000);$check($next['instructions']===mb_substr($files['skills/demo/SKILL.md'],$first['next_offset'],1000),'Continuation reads exact UTF-8 characters');
    $reference=\App\SkillCatalog::read('codex:demo','../../docs/reference.md');$check(str_contains($reference['instructions'],'REFERENCE_CONTENT_5831'),'Package-scoped relative reference resolves outside the skill subfolder');
    $check(str_contains(\App\SkillCatalog::read('codex:demo','docs/helper.py')['instructions'],'SOURCE_ONLY_NEVER_EXECUTE'),'Helper scripts can be read as source');
    $resources=\App\SkillCatalog::resources('codex:demo',0,2);$check(count($resources['resources'])===2&&$resources['next_offset']===2,'Skill resource catalog is paginated');
    foreach(['../../../../config/app.php','C:/Windows/win.ini','file:///etc/passwd','docs/../secret.md',"docs/reference.md\0",'docs\\reference.md'] as $path){try{\App\SkillCatalog::read('codex:demo',$path);$check(false,'Unsafe/unregistered resource must fail');}catch(\App\ApiException $e){$check(in_array($e->httpStatus,[400,404],true),'Resource lookup rejects unregistered or external paths');}}
    $builtin=\App\SkillCatalog::read('documents');$check(str_contains($builtin['instructions'],'create_document'),'Existing application skill names stay compatible');
    file_put_contents($base.'/docs/reference.md','changed');try{\App\SkillCatalog::read('codex:demo','docs/reference.md');$check(false,'Corrupt snapshot rejected');}catch(\App\ApiException $e){$check($e->httpStatus===409,'Snapshot hash mismatches are rejected');}
    echo "SkillLibraryTest: $n checks OK\n";
}finally{
    foreach(array_keys($files) as $path)if(is_file($base.'/'.$path))unlink($base.'/'.$path);
    rmdir($base.'/skills/demo');rmdir($base.'/skills');rmdir($base.'/docs');rmdir($base);rmdir(dirname($base));rmdir(dirname(dirname($base)));rmdir($root.'/versions');unlink($root.'/index.json');rmdir($root);
}
