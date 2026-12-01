<?php
declare(strict_types=1);
namespace App;

final class SkillCatalog
{
    private const ITEMS = [
        'documents'=>'创建 DOCX 文档，或在原 Word 副本上编辑文字并保留图片和排版。',
        'spreadsheets'=>'生成 XLSX 表格或 CSV；保持数字类型，默认不执行公式。',
        'presentations'=>'生成 PPTX 演示文稿，标题及要点。',
        'pdf'=>'生成中文 PDF 文档，或理解原生上传的 PDF。',
        'files'=>'读取当前对话文件、生成文本/代码并打包 ZIP。',
    ];
    public static function list(): array
    {
        $items=[];foreach(self::ITEMS as $name=>$description)$items[]=['name'=>$name,'description'=>$description,'source'=>'application'];
        foreach(self::library()['skills']??[] as $skill){
            if(!is_array($skill)||!is_string($skill['name']??null)||!preg_match('/^codex:[A-Za-z0-9][A-Za-z0-9:-]{0,119}$/D',$skill['name'])||!is_string($skill['description']??null))continue;
            $items[]=['name'=>$skill['name'],'description'=>mb_substr($skill['description'],0,1200),'source'=>'codex','mode'=>'reference'];
        }
        return $items;
    }
    public static function read(string $name,?string $resource=null,int $offset=0,int $limit=16000): array
    {
        self::range($offset,$limit,20000);
        if(isset(self::ITEMS[$name])){
            if($resource!==null&&$resource!=='SKILL.md')throw new ApiException('这个技能资源不存在。',404);
            $text=file_get_contents(dirname(__DIR__).'/skills/'.$name.'/SKILL.md');
            if($text===false)throw new ApiException('技能暂时不可用。',503);
            return self::page($name,$text,'SKILL.md',$offset,$limit)+['source'=>'application','resource_base'=>''];
        }
        [$index,$skill,$package]=self::find($name);
        $entry=(string)$skill['entry'];$base=dirname($entry);$base=$base==='.'?'':$base;
        if($resource===null)$path=$entry;
        else{
            $direct=null;try{$direct=self::normalize($resource);}catch(ApiException $e){}
            $path=$direct!==null&&isset($package['resources'][$direct])?$direct:self::normalize(($base!==''?$base.'/':'').$resource);
            if(!isset($package['resources'][$path]))throw new ApiException('这个技能资源不存在，请先列出资源。',404);
        }
        $meta=$package['resources'][$path]??null;
        if(!is_array($meta)||!is_string($meta['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$meta['sha256']))throw new ApiException('技能资源索引无效。',503);
        $file=self::checkedFile($index,$skill,$path);$size=filesize($file);
        if($size===false||$size>2*1024*1024)throw new ApiException('技能资源超过读取大小限制。',413);
        $text=file_get_contents($file);
        if(!is_string($text)||!hash_equals($meta['sha256'],hash('sha256',$text)))throw new ApiException('技能资源校验失败，请重新同步技能库。',409);
        if(!mb_check_encoding($text,'UTF-8')||str_contains($text,"\0"))throw new ApiException('这个资源不能作为 UTF-8 文本读取。',422);
        return self::page($name,$text,$path,$offset,$limit)+['source'=>'codex','mode'=>'reference','resource_base'=>$base,'resource_count'=>count($package['resources']),
            'note'=>'这是技能说明或脚本源码。可执行能力以本应用实际提供的工具为准；不会自动执行脚本或获得 Codex 专属工具。'];
    }
    public static function resources(string $name,int $offset=0,int $limit=60): array
    {
        self::range($offset,$limit,100);
        if(isset(self::ITEMS[$name]))$files=[['path'=>'SKILL.md','size_bytes'=>filesize(dirname(__DIR__).'/skills/'.$name.'/SKILL.md')]];
        else{
            [,,$package]=self::find($name);$files=[];
            foreach($package['resources'] as $path=>$meta)$files[]=['path'=>$path,'size_bytes'=>(int)($meta['size_bytes']??0)];
            usort($files,static fn($a,$b)=>strcmp($a['path'],$b['path']));
        }
        $next=$offset+$limit;
        return ['name'=>$name,'resources'=>array_slice($files,$offset,$limit),'total'=>count($files),'next_offset'=>$next<count($files)?$next:null];
    }
    private static function page(string $name,string $text,string $resource,int $offset,int $limit): array
    {
        $part=mb_substr($text,$offset,$limit);$next=$offset+mb_strlen($part);$length=mb_strlen($text);
        return ['name'=>$name,'instructions'=>$part,'resource'=>$resource,'total_chars'=>$length,'next_offset'=>$next<$length?$next:null];
    }
    private static function range(int $offset,int $limit,int $max): void
    {
        if($offset<0||$offset>2097152||$limit<1||$limit>$max)throw new ApiException('技能读取范围无效。');
    }
    private static function libraryRoot(): string
    {
        return rtrim((string)Config::get('skill_library_root',dirname(__DIR__).'/skills/codex-library'),'/\\');
    }
    private static function library(): array
    {
        $root=self::libraryRoot();if(!is_file($root.'/index.json'))return [];
        self::safePath($root,'index.json');
        if(filesize($root.'/index.json')>4*1024*1024)throw new ApiException('技能索引过大。',503);
        $index=json_decode((string)file_get_contents($root.'/index.json'),true);
        if(!is_array($index)||($index['format']??0)!==1||!preg_match('/^[a-f0-9]{32}$/D',(string)($index['version']??''))||!is_array($index['skills']??null)||!is_array($index['packages']??null))throw new ApiException('技能索引无效。',503);
        return $index;
    }
    private static function find(string $name): array
    {
        $index=self::library();
        foreach($index['skills']??[] as $skill)if(($skill['name']??null)===$name){
            $id=$skill['package']??'';
            if(!is_string($id)||!preg_match('/^[a-f0-9]{16}$/D',$id)||!is_array($index['packages'][$id]['resources']??null)||!is_string($skill['entry']??null))throw new ApiException('技能索引无效。',503);
            return [$index,$skill,$index['packages'][$id]];
        }
        throw new ApiException('这个技能不存在，请先列出技能。',404);
    }
    private static function normalize(string $path): string
    {
        if($path===''||strlen($path)>500||preg_match('/[\x00-\x1f\x7f:\\\\]/',$path)||str_starts_with($path,'/'))throw new ApiException('技能资源路径无效。');
        $parts=[];foreach(explode('/',$path) as $part){if($part===''||$part==='.')continue;if($part==='..'){if(!$parts)throw new ApiException('技能资源不能离开技能包。');array_pop($parts);}else $parts[]=$part;}
        return implode('/',$parts);
    }
    private static function checkedFile(array $index,array $skill,string $path): string
    {
        return self::safePath(self::libraryRoot(),'versions/'.$index['version'].'/packages/'.$skill['package'].'/'.self::normalize($path));
    }
    private static function safePath(string $root,string $relative): string
    {
        $same=static fn(string $a,string $b):bool=>strtolower(str_replace('\\','/',rtrim($a,'/\\')))===strtolower(str_replace('\\','/',rtrim($b,'/\\')));
        $resolved=realpath($root);
        if($resolved===false||is_link($root)||!$same($resolved,$root))throw new ApiException('技能库不能是目录链接。',404);
        $path=$root;
        foreach(explode('/',self::normalize($relative)) as $part){$path.='/'.$part;$resolved=realpath($path);if($resolved===false||is_link($path)||!$same($resolved,$path))throw new ApiException('技能资源不存在或包含链接。',404);}
        if(!is_file($path))throw new ApiException('技能资源不存在。',404);
        return $path;
    }
}
