<?php
declare(strict_types=1);
namespace App;

/** Bounded embedded Word images, read directly from the document without extracting paths. */
final class DocxImages
{
    private const MAX_ENTRIES = 2048;
    private const MAX_EXPANDED = 64 * 1024 * 1024;
    private const MAX_XML = 4 * 1024 * 1024;
    private const MAX_IMAGE = 6 * 1024 * 1024;
    private const MAX_PIXELS = 16000000;

    /** @return array{images:array,bytes:int,skipped:int} */
    public static function read(string $path,int $budget=18874368,int $limit=12): array
    {
        $result=['images'=>[],'bytes'=>0,'skipped'=>0];
        $zip=new \ZipArchive();
        if($zip->open($path,\ZipArchive::RDONLY)!==true)throw new ApiException('Word 文件无法读取。',422);
        try {
            if($zip->numFiles>self::MAX_ENTRIES)throw new ApiException('Office 文件内部条目过多。',413);
            $parts=[];$expanded=0;
            for($i=0;$i<$zip->numFiles;$i++) {
                $stat=$zip->statIndex($i);
                if(!is_array($stat)||!isset($stat['size'])||$stat['size']<0)throw new ApiException('Office 文件内部结构无效。',422);
                $expanded+=(int)$stat['size'];
                if($expanded>self::MAX_EXPANDED)throw new ApiException('Office 文件解压后超过 64MB 安全限制。',413);
                $name=(string)($stat['name']??'');
                if(preg_match('~^word/(?:document|header[0-9]+|footer[0-9]+|footnotes|endnotes)\\.xml$~D',$name))$parts[]=$name;
            }
            usort($parts,static function(string $a,string $b):int {
                if($a==='word/document.xml')return -1;
                if($b==='word/document.xml')return 1;
                return strnatcmp($a,$b);
            });
            $seen=[];$budget=max(0,$budget);$limit=max(0,$limit);
            foreach($parts as $part) {
                $relName='word/_rels/'.basename($part).'.rels';
                $raw=self::xmlPart($zip,$part);$relRaw=self::xmlPart($zip,$relName);
                if($raw===null||$relRaw===null)continue;
                $doc=self::parse($raw);$rels=self::parse($relRaw);
                if($doc===null||$rels===null)continue;
                $lookup=[];
                foreach($rels->children('http://schemas.openxmlformats.org/package/2006/relationships') as $rel) {
                    $attrs=$rel->attributes();$id=(string)($attrs['Id']??'');
                    if($id!=='' && preg_match('~/image$~i',(string)($attrs['Type']??''))) {
                        $lookup[$id]=['target'=>(string)($attrs['Target']??''),'external'=>strtolower((string)($attrs['TargetMode']??''))==='external'];
                    }
                }
                $refs=[];
                foreach(['http://schemas.openxmlformats.org/officeDocument/2006/relationships','http://purl.oclc.org/ooxml/officeDocument/relationships'] as $namespace) {
                    $doc->registerXPathNamespace('rel',$namespace);
                    foreach(($doc->xpath('//@rel:embed | //@rel:id | //@rel:link')?:[]) as $attribute)$refs[]=(string)$attribute;
                }
                foreach($refs as $id) {
                    if(!isset($lookup[$id]))continue;
                    $rel=$lookup[$id];$target=rawurldecode($rel['target']);
                    if($rel['external']||!preg_match('~^media/[^/\\\\:\\x00-\\x1f]{1,200}$~uD',$target)){$result['skipped']++;continue;}
                    $name='word/'.$target;
                    if(isset($seen[$name]))continue;
                    $seen[$name]=true;
                    $stat=$zip->statName($name);
                    if(!$stat||($stat['encryption_method']??0)!==0||($stat['size']??0)<=0||$stat['size']>self::MAX_IMAGE
                        ||$stat['size']>$budget-$result['bytes']||count($result['images']) >= $limit) {$result['skipped']++;continue;}
                    $bytes=$zip->getFromName($name,self::MAX_IMAGE+1);
                    if(!is_string($bytes)||strlen($bytes)!==(int)$stat['size']){$result['skipped']++;continue;}
                    $info=@getimagesizefromstring($bytes);$mime=is_array($info)?($info['mime']??''):'';
                    if(!$info||($info[0]??0)<=0||($info[1]??0)<=0||$info[0]*$info[1]>self::MAX_PIXELS){$result['skipped']++;continue;}
                    if(in_array($mime,['image/gif','image/bmp','image/x-ms-bmp'],true)) {
                        if(!function_exists('imagecreatefromstring')||!function_exists('imagepng')){$result['skipped']++;continue;}
                        $image=@imagecreatefromstring($bytes);
                        if($image===false){$result['skipped']++;continue;}
                        ob_start();$ok=imagepng($image);$converted=ob_get_clean();imagedestroy($image);
                        if(!$ok||!is_string($converted)||$converted===''){$result['skipped']++;continue;}
                        $bytes=$converted;$mime='image/png';
                    }
                    $size=strlen($bytes);
                    if(!in_array($mime,['image/png','image/jpeg','image/webp'],true)||$size>self::MAX_IMAGE||$size>$budget-$result['bytes']){$result['skipped']++;continue;}
                    $result['images'][]=['mime'=>$mime,'data'=>$bytes];
                    $result['bytes']+=$size;
                }
            }
            return $result;
        } finally { $zip->close(); }
    }

    private static function xmlPart(\ZipArchive $zip,string $name): ?string
    {
        $stat=$zip->statName($name);
        if(!$stat||($stat['size']??0)>self::MAX_XML||($stat['encryption_method']??0)!==0)return null;
        $data=$zip->getFromName($name,self::MAX_XML+1);
        return is_string($data)&&strlen($data)<=(self::MAX_XML)?$data:null;
    }
    private static function parse(string $raw): ?\SimpleXMLElement
    {
        if($raw==='')return null;
        if(preg_match('/<!\\s*(?:DOCTYPE|ENTITY)\\b/i',str_replace(chr(0),'',$raw)))return null;
        try{$xml=@simplexml_load_string($raw,\SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}
        catch(\Throwable){return null;}
        return $xml===false?null:$xml;
    }
}
