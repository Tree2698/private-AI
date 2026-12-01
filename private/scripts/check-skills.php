<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/Bootstrap.php';
$skills=\App\SkillCatalog::list();$resources=0;$host=0;
foreach($skills as $skill){
    \App\SkillCatalog::read($skill['name'],null,0,1);
    if($skill['source']!=='codex')continue;$host++;
    $offset=0;do{$page=\App\SkillCatalog::resources($skill['name'],$offset,100);foreach($page['resources'] as $resource){\App\SkillCatalog::read($skill['name'],$resource['path'],0,1);$resources++;}$offset=$page['next_offset'];}while($offset!==null);
}
echo json_encode(['skills'=>count($skills),'codex_skills'=>$host,'resource_reads'=>$resources,'verified'=>'SHA-256 and private path containment'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
