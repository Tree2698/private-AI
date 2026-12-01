<?php
declare(strict_types=1);
spl_autoload_register(static function(string $name): void {
    if (str_starts_with($name, 'App\\')) require dirname(__DIR__) . '/app/' . substr($name, 4) . '.php';
});
(new ReflectionProperty(\App\Config::class, 'values'))->setValue(null, ['max_file_text_chars'=>30000]);
$files = [];
$checks = 0;
function check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException('FAIL '.$name); $checks++; echo 'PASS '.$name."\n"; }
function tmp(string $bytes): string { global $files; $p=tempnam(sys_get_temp_dir(),'chat-archive-');file_put_contents($p,$bytes);$files[]=$p;return $p; }
function zipFile(array $entries, bool $symlink=false, bool $encrypted=false): string {
    $p=tmp('');$z=new ZipArchive();$z->open($p,ZipArchive::OVERWRITE);
    foreach($entries as $name=>$content) $z->addFromString($name,$content);
    if($symlink)$z->setExternalAttributesName(array_key_first($entries),ZipArchive::OPSYS_UNIX,0120777<<16);
    if($encrypted){$z->setPassword('password');$z->setEncryptionName(array_key_first($entries),ZipArchive::EM_AES_256);}
    $z->close();return $p;
}
function rejects(string $path,string $ext,string $name): void {
    try{\App\TextExtractor::extract($path,$ext);check(false,$name);}catch(\App\ApiException $e){check(true,$name);}
}
function tarBytes(array $entries, array $types=[]): string {
    $tar='';foreach($entries as $name=>$data){
        $h=str_pad($name,100,"\0").sprintf('%07o',0644)."\0".str_repeat("0000000\0",2).sprintf('%011o',strlen($data))."\0".sprintf('%011o',0)."\0".str_repeat(' ',8).($types[$name]??'0').str_repeat("\0",100)."ustar\0".'00'.str_repeat("\0",247);
        $sum=array_sum(unpack('C*',$h));$h=substr_replace($h,sprintf('%06o', $sum)."\0 ",148,8);
        $tar.=$h.$data.str_repeat("\0",(512-strlen($data)%512)%512);
    }return $tar.str_repeat("\0",1024);
}
try{
    check(\App\TextExtractor::supported('zip'),'ZIP appears in supported extensions');
    $text=\App\TextExtractor::extract(zipFile(['notes.txt'=>'archive document','data/table.tsv'=>"a\tb\n1\t2",'bin/app.exe'=>"\0binary",'nested.zip'=>'not read']), 'zip');
    check(str_contains($text,'archive document')&&str_contains($text,'data/table.tsv'),'ZIP reads supported documents with names');
    check(str_contains($text,'跳过'),'ZIP reports skipped unsupported and nested files');
    $utf16Zip=zipFile(['src/main.c'=>"\xFF\xFE".mb_convert_encoding("#include <stdio.h>\nint main(){return 0;}\n",'UTF-16LE','UTF-8'),'include/main.h'=>"\xFF\xFE".mb_convert_encoding("#define VALUE 42\n",'UTF-16LE','UTF-8')]);
    $utf16Text=\App\TextExtractor::extract($utf16Zip,'zip','code.zip');
    check(str_contains($utf16Text,'#include <stdio.h>')&&str_contains($utf16Text,'#define VALUE 42'),'ZIP extracts UTF-16 C and H source files');
    $sourceEncodings=zipFile(['win/main.c'=>mb_convert_encoding("// 中文注释\nint main(void) {}",'GB18030','UTF-8'), 'win/main.H'=>mb_convert_encoding("#define HEADER_VALUE 42\n",'UTF-16BE','UTF-8')]);
    $sourceText=\App\TextExtractor::extract($sourceEncodings,'zip','code.zip');
    check(str_contains($sourceText,'中文注释')&&str_contains($sourceText,'HEADER_VALUE 42'),'ZIP extracts GB18030 and UTF-16 without BOM');
    $project=zipFile(['./src/main.c'=>str_repeat("int value;\n",3500).'END_OF_SOURCE', 'src/invalid.c'=>"\0\x01\xff\x00abc", 'include/后置.H'=>'#define LAST_HEADER 71']);
    $members=\App\ArchiveExtractor::inspect($project,'zip','project.zip')['members'];
    check(array_column($members,'name')===['src/main.c','src/invalid.c','include/后置.H'],'ZIP lists code after the automatic text budget and normalizes a leading dot');
    $last=\App\ArchiveExtractor::inspect($project,'zip','project.zip',$members[2]['index']);
    check(str_contains($last['text'],'LAST_HEADER'),'Later header can be read directly');
    $tail=\App\ArchiveExtractor::inspect($project,'zip','project.zip',$members[0]['index'],38500);
    check(str_contains($tail['text'],'END_OF_SOURCE'),'Source can be read beyond the automatic text budget');
    $mixed=\App\TextExtractor::extract(zipFile(['bad.c'=>"\0\x01\xff\x00abc", 'ok.h'=>'#define OK 1']), 'zip');
    check(str_contains($mixed,'#define OK 1')&&str_contains($mixed,'跳过'),'An unreadable member does not discard neighboring source');
    $mixedProject=zipFile(['broken.docx'=>'not a Word document', 'ok.h'=>"\n  #define OK 1\n"]);
    check(str_contains(\App\TextExtractor::extract($mixedProject,'zip'),'#define OK 1'),'An unreadable document does not discard neighboring source');
    check(\App\ArchiveExtractor::inspect($mixedProject,'zip','project.zip',1)['text']==="\n  #define OK 1\n",'Member view preserves whitespace in source');
    foreach(['../escape.txt','/absolute.txt','C:/escape.txt','folder\\..\\escape.txt','a/./b.txt',"evil\nname.txt"] as $name) rejects(zipFile([$name=>'unsafe']),'zip','Reject unsafe ZIP path '.json_encode($name));
    rejects(zipFile(['link.txt'=>'target'],true),'zip','Reject ZIP symlinks');
    rejects(zipFile(['secret.txt'=>'encrypted'],false,true),'zip','Reject encrypted ZIP');
    rejects(zipFile(['huge.txt'=>str_repeat('A',13*1024*1024)]),'zip','Reject oversized archive member');
    $entries=[];for($i=0;$i<513;$i++)$entries['f'.$i.'.txt']='x';rejects(zipFile($entries),'zip','Reject excessive archive member count');
    rejects(zipFile(['empty.exe'=>"\0"]),'zip','Reject archive without readable content');
    $tar=tarBytes(['folder/readme.md'=>'tar document']);
    check(str_contains(\App\TextExtractor::extract(tmp($tar),'tar'),'tar document'),'Read TAR text');
    check(str_contains(\App\TextExtractor::extract(tmp(gzencode($tar)),'tgz'),'tar document'),'Read TGZ text');
    check(str_contains(\App\TextExtractor::extract(tmp(gzencode('gzip document')),'gz','notes.txt.gz'),'gzip document'),'Read single GZIP text using original filename');
    rejects(tmp(gzencode('first').gzencode('second')),'gz','Reject concatenated GZIP instead of silently dropping content');
    rejects(tmp(gzencode('first').'trailing data'),'gz','Reject GZIP trailing data');
    check(str_contains(\App\TextExtractor::extract(tmp(tarBytes(['./notes.txt'=>'relative tar document'])),'tar'),'relative tar document'),'Read standard TAR leading dot slash');
    rejects(tmp(tarBytes(['../escape.txt'=>'unsafe'])),'tar','Reject TAR traversal');
    rejects(tmp(tarBytes(['./../escape.txt'=>'unsafe'])),'tar','Reject TAR traversal after normalized dot prefix');
    rejects(tmp(tarBytes(['link.txt'=>''],['link.txt'=>'2'])),'tar','Reject TAR symbolic links');
    rejects(tmp(tarBytes(['link.txt'=>''],['link.txt'=>'1'])),'tar','Reject TAR hard links');
    $record='path=../escape.txt'."\n";$length=strlen($record)+2;while(strlen((string)$length)+1+strlen($record)!==$length)$length=strlen((string)$length)+1+strlen($record);
    rejects(tmp(tarBytes(['PaxHeader'=>$length.' '.$record,'safe.txt'=>'unsafe'],['PaxHeader'=>'x'])),'tar','Reject traversal in PAX path metadata');
    $longName=str_repeat('folder/',16).'notes.txt';
    check(str_contains(\App\TextExtractor::extract(tmp(tarBytes(['././@LongLink'=>$longName."\0",'short.txt'=>'gnu longname'],['././@LongLink'=>'L'])),'tar'),$longName),'Read bounded GNU long filenames');
    rejects(tmp(substr_replace($tar,'x',0,1)),'tar','Reject invalid TAR checksum');
    rejects(tmp(gzencode(str_repeat('A',65*1024*1024))),'gz','Reject gzip decompression bomb');
    $odt='<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><text:p>ODF document</text:p></office:body></office:document-content>';
    check(str_contains(\App\TextExtractor::extract(zipFile(['content.xml'=>$odt]),'odt'),'ODF document'),'Read OpenDocument text');
    check(\App\TextExtractor::supported('tsx')&&\App\TextExtractor::supported('jsonl'),'Accept additional code and data formats');
    check(str_contains(\App\TextExtractor::extract(zipFile(['large.txt'=>str_repeat('word ',9000)]),'zip'),'未提供完整全文'),'Archive text truncation is explicit');
    $docXml='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>x</w:t></w:r></w:p></w:body></w:document>';
    $doc=file_get_contents(zipFile(['word/document.xml'=>$docXml,'unused.bin'=>str_repeat('A',8*1024*1024)]));
    $docs=[];for($i=0;$i<8;$i++)$docs['doc'.$i.'.docx']=$doc;
    rejects(zipFile($docs),'zip','Office containers share aggregate expanded-byte budget');
    $internals=['word/document.xml'=>$docXml];for($i=0;$i<99;$i++)$internals['empty/'.$i]='';
    $doc=file_get_contents(zipFile($internals));$docs=[];for($i=0;$i<6;$i++)$docs['doc'.$i.'.docx']=$doc;
    rejects(zipFile($docs),'zip','Office containers share aggregate entry-count budget');
    echo "$checks archive checks passed\n";
}finally{foreach($files as $p)@unlink($p);}
