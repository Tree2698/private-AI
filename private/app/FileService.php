<?php
declare(strict_types=1);
namespace App;

final class FileService
{
    private const IMAGES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public static function extensions(): array
    {
        return array_merge(array_keys(self::IMAGES), TextExtractor::extensions());
    }

    public function upload(string $chatId, array $upload): array
    {
        return $this->store($chatId,$upload,false);
    }
    /** Only the internal transfer service supplies a server-validated assembled path. */
    public function uploadAssembled(string $chatId,string $transferId,string $name,int $size): array
    {
        $path=ChunkedUpload::path($chatId,$transferId);
        if(!is_file($path)||filesize($path)!==$size)throw new ApiException('上传文件不完整。',409);
        return $this->store($chatId,['name'=>$name,'size'=>$size,'tmp_name'=>$path,'error'=>UPLOAD_ERR_OK],true);
    }
    private function store(string $chatId,array $upload,bool $assembled): array
    {
        (new ChatRepository())->ensure($chatId);
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ApiException('上传失败，请检查 PHP 上传限制及文件大小。', 413);
        }
        $size = (int) ($upload['size'] ?? 0);
        $max = (int) Config::get('max_file_mb', 48) * 1024 * 1024;
        if ($size <= 0 || $size > $max) throw new ApiException('单文件大小不能超过 ' . Config::get('max_file_mb', 48) . 'MB。', 413);
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if (!$assembled && !is_uploaded_file($tmp)) throw new ApiException('不是有效的上传文件。');
        $name = trim(str_replace(["\0", '\\', '/'], '_', (string) ($upload['name'] ?? '')));
        $name = mb_substr($name, 0, 120);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $image = array_key_exists($ext, self::IMAGES);
        if (!$image && !TextExtractor::supported($ext)) {
            throw new ApiException('不支持 .' . $ext . ' 格式。可上传图片、PDF、DOCX/XLSX/PPTX、OpenDocument、文本、代码和 ZIP/TAR/GZ/TGZ。');
        }
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
        if ($image) {
            $info=@getimagesize($tmp);
            if ($realMime !== self::IMAGES[$ext] || $info === false) {
                throw new ApiException('图片的真实类型与扩展名不一致。');
            }
            if(($info[0]??0)<=0||($info[1]??0)<=0||$info[0]*$info[1]>40000000)throw new ApiException('图片分辨率请控制在 4000 万像素以内。',413);
            $mime = $realMime;
        } else {
            $mime = 'application/octet-stream';
            if ($ext === 'pdf') {
                $handle = fopen($tmp, 'rb');
                $magic = $handle ? fread($handle, 5) : '';
                if ($handle) fclose($handle);
                if ($magic !== '%PDF-') throw new ApiException('不是合法的 PDF 文件。');
                $mime = 'application/pdf';
            } elseif (in_array($ext, ['docx', 'xlsx', 'pptx'], true)) {
                $zip = new \ZipArchive();
                if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) throw new ApiException('Office 文件格式不正确。');
                $required = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'][$ext];
                $good = $zip->locateName($required) !== false;
                $zip->close();
                if (!$good) throw new ApiException('Office 文件内部格式与后缀不一致。');
                $mime = ['docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                         'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                         'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'][$ext];
            }
        }
        $id = bin2hex(random_bytes(16));
        $saved = $id . '.' . $ext;
        // Parse before publishing. A concurrent deletion must not recreate a chat folder.
        $docxVisual = $ext === 'docx' ? DocxImages::read($tmp) : null;
        $allowEmpty = ($ext === 'pdf' && count(Config::get('native_pdf_models', [])) > 0)
            || ($docxVisual !== null && count($docxVisual['images']) > 0);
        if (in_array($ext, ArchiveExtractor::EXTENSIONS, true)) {
            $members = ArchiveExtractor::inspect($tmp, $ext, $name)['members'];
            $extracted = '[压缩包含 '.count($members).' 个成员，发送时自动读取。]';
        } else {
            $extracted = $image ? '' : TextExtractor::extract($tmp, $ext, $name, $allowEmpty);
        }
        $storage=new AccountStorage();$db=Db::conn();$dest=null;$removed=[];$db->exec('BEGIN IMMEDIATE');
        try {
            (new ChatRepository())->ensure($chatId);
            $removed=$storage->makeRoom($size);
            $folder=ConversationWorkspace::folder($chatId,'uploads',true);$dest=$folder.'/'.$saved;
            ConversationWorkspace::beginPublication($chatId,$id,$saved,'uploads');
            if(!($assembled?rename($tmp,$dest):move_uploaded_file($tmp,$dest)))throw new ApiException('文件保存失败，请检查 storage 权限。',500);
            @chmod($dest,0600);
            $db->prepare('INSERT INTO attachments (id,chat_id,message_id,filename,saved_name,mime,size_bytes,extracted_text,created_at) VALUES(?,?,NULL,?,?,?,?,?,?)')
                ->execute([$id, $chatId, $name, $saved, $mime, $size, $extracted, time()]);
            $db->exec('COMMIT');
            ConversationWorkspace::endPublication($id);
            FileRemoval::finishAll($removed);
        } catch (\Throwable $e) {
            try{FileRemoval::restoreAll($removed);}finally{$db->exec('ROLLBACK');}if($dest!==null){@unlink($dest);if(!is_file($dest))ConversationWorkspace::endPublication($id);}
            throw $e;
        }
        return ['id' => $id, 'filename' => $name, 'mime' => $mime, 'size_bytes' => $size, 'is_image' => $image,
            'input_mode' => $image ? 'vision' : ($ext === 'pdf' && count(Config::get('native_pdf_models', [])) > 0 ? 'native_pdf' : ($docxVisual !== null && count($docxVisual['images']) > 0 ? 'docx_vision' : 'extracted_text')),
            'visual_count' => $docxVisual !== null ? count($docxVisual['images']) : 0,'removed_files'=>count($removed),
            'visual_notice' => $docxVisual !== null && $docxVisual['skipped'] > 0 ? 'Word 中有 '.$docxVisual['skipped'].' 张图片因格式或大小限制未能读取。' : ''];
    }
}
