<?php
declare(strict_types=1);
namespace App;

/** Read bounded archive members. Never extract member paths to the filesystem. */
final class ArchiveExtractor
{
    private const MAX_ENTRIES = 512;
    private const MAX_EXPANDED = 64 * 1024 * 1024;
    private const MAX_MEMBER = 12 * 1024 * 1024;
    private const MAX_READ_FILES = 64;
    private const MAX_NESTING = 2;
    public const EXTENSIONS = ['zip', 'tar', 'gz', 'tgz'];
    private array $parts = [];
    private int $chars = 0;
    private int $read = 0;
    private int $skipped = 0;
    private bool $truncated = false;
    private int $expandedBytes = 0;
    private int $entries = 0;
    private array $members = [];
    private ?string $memberText = null;
    private ?\Closure $visitor = null;
    private ?\Closure $shouldStop = null;
    private bool $nativePdf = false;
    private bool $expansionBlocked = false;
    private array $parents = [];

    private function __construct(private bool $inspect = false, private ?int $selected = null) {}

    public static function extract(string $path, string $ext, string $originalName = ''): string
    {
        $reader = new self();
        $reader->scan($path, $ext, $originalName);
        if (!$reader->parts) throw new ApiException('压缩包没有可读取的文档或文本。', 422);
        $text = implode("\n\n", $reader->parts);
        if ($reader->skipped) $text .= "\n[跳过 {$reader->skipped} 个条目：格式不支持、读取失败或超过自动提取范围]";
        if ($reader->truncated) $text .= "\n[压缩包文字达到上限，未提供完整全文]";
        return $text;
    }

    /** Visit validated members without writing their paths to disk. */
    public static function visit(string $path, string $filename, bool $nativePdf, \Closure $visitor, \Closure $shouldStop): void
    {
        $reader = new self();
        $reader->visitor = $visitor;
        $reader->shouldStop = $shouldStop;
        $reader->nativePdf = $nativePdf;
        $reader->scan($path, strtolower(pathinfo($filename, PATHINFO_EXTENSION)), $filename);
    }

    public static function inspect(string $path, string $ext, string $originalName, ?int $member = null, int $offset = 0, int $limit = 8000): array
    {
        if ($offset < 0 || $offset > self::MAX_MEMBER || $limit < 1 || $limit > 8000 || ($member !== null && ($member < 0 || $member >= self::MAX_ENTRIES))) {
            throw new ApiException('压缩包读取范围无效。');
        }
        $reader = new self(true, $member);
        $reader->scan($path, $ext, $originalName);
        if ($member === null) return ['members' => $reader->members];
        if (!isset($reader->members[$member])) throw new ApiException('压缩包成员不存在。', 404);
        if ($reader->memberText === null) throw new ApiException('此成员没有可预览的文本。', 422);
        $total = mb_strlen($reader->memberText);
        $text = mb_substr($reader->memberText, $offset, $limit);
        $next = $offset + mb_strlen($text);
        return ['member' => $reader->members[$member], 'text' => $text, 'total_chars' => $total, 'next_offset' => $next < $total ? $next : null];
    }

    private function scan(string $path, string $ext, string $originalName): void
    {
        if (!in_array($ext, self::EXTENSIONS, true)) throw new ApiException('请使用 ZIP、TAR、GZ 或 TGZ 压缩包。', 422);
        if (!is_file($path) || is_link($path)) throw new ApiException('压缩包内容不存在。', 404);
        if ($ext === 'zip') $this->zip($path);
        else {
            $data = file_get_contents($path, false, null, 0, self::MAX_EXPANDED + 1);
            if (!is_string($data)) throw new ApiException('压缩包读取失败。', 422);
            if (strlen($data) > self::MAX_EXPANDED) throw new ApiException('压缩包超过 64MB 安全限制。', 413);
            if ($ext !== 'tar') {
                $data = self::gunzip($data, self::MAX_EXPANDED - $this->expandedBytes);
            }
            $this->expandedBytes += strlen($data);
            if ($this->expandedBytes > self::MAX_EXPANDED) throw new ApiException('压缩包累计解压后超过 64MB 安全限制。', 413);
            if ($ext === 'tar' || $ext === 'tgz' || str_ends_with(strtolower($originalName), '.tar.gz') || self::isTar($data)) {
                $this->tar($data);
            } else {
                if (++$this->entries > self::MAX_ENTRIES) throw new ApiException('压缩包不能超过 512 个条目。', 413);
                $name = preg_replace('/\.gz$/i', '', basename(str_replace('\\', '/', $originalName))) ?: 'data';
                $this->member($name, strlen($data), static fn() => $data);
            }
        }
    }

    private static function safeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || strlen($name) > 1024 || preg_match('/[\x00-\x1f\x7f:]/', $name) || str_starts_with($name, '/')) {
            throw new ApiException('压缩包包含不安全的文件路径。', 422);
        }
        foreach (explode('/', rtrim($name, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') throw new ApiException('压缩包包含不安全的文件路径。', 422);
        }
        return $name;
    }

    private function zip(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) throw new ApiException('不是有效的 ZIP 压缩包。', 422);
        try {
            $this->entries += $zip->numFiles;
            if ($this->entries > self::MAX_ENTRIES) throw new ApiException('压缩包不能超过 512 个条目。', 413);
            $total = $this->expandedBytes;
            // Validate every entry before reading any document, including ignored files.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat || !isset($stat['size']) || $stat['size'] < 0) throw new ApiException('ZIP 结构无效。', 422);
                $name = str_replace('\\', '/', $stat['name']);
                if ($name !== './') self::safeName(preg_replace('~^(?:\./)+~', '', $name));
                $total += $stat['size'];
                if ($total > self::MAX_EXPANDED) throw new ApiException('压缩包解压后超过 64MB 安全限制。', 413);
                if ($stat['size'] > self::MAX_MEMBER) throw new ApiException('压缩包单个条目不能超过 12MB。', 413);
                if (($stat['encryption_method'] ?? 0) !== 0) throw new ApiException('不支持加密压缩包。', 422);
                $opsys = 0; $attrs = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attrs) && $opsys === \ZipArchive::OPSYS_UNIX) {
                    $kind = ($attrs >> 16) & 0170000;
                    if (!in_array($kind, [0, 0100000, 0040000], true)) throw new ApiException('压缩包不能包含符号链接或特殊文件。', 422);
                }
            }
            $this->expandedBytes = $total;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = str_replace('\\', '/', $stat['name']);
                if (str_ends_with($name, '/')) continue;
                $name = preg_replace('~^(?:\./)+~', '', $name);
                $this->member($name, $stat['size'], static fn() => $zip->getFromIndex($i, self::MAX_MEMBER + 1));
            }
        } finally { $zip->close(); }
    }

    private static function octal(string $raw): int
    {
        $raw = trim($raw, " \0");
        if ($raw !== '' && !preg_match('/^[0-7]{1,12}$/D', $raw)) throw new ApiException('TAR 数字字段无效。', 422);
        return $raw === '' ? 0 : (int) octdec($raw);
    }

    private static function gunzip(string $compressed, int $maximum): string
    {
        $context = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) throw new ApiException('GZIP 初始化失败。', 422);
        $output = '';
        $length = strlen($compressed);
        // Small input chunks bound each inflate allocation as well as the total output.
        for ($offset = 0; $offset < $length; $offset += 1024) {
            $chunk = @inflate_add($context, substr($compressed, $offset, 1024), ZLIB_SYNC_FLUSH);
            if (!is_string($chunk)) throw new ApiException('GZIP 数据或校验和无效。', 422);
            if (strlen($output) + strlen($chunk) > $maximum) throw new ApiException('GZIP 解压后超过 64MB 安全限制。', 413);
            $output .= $chunk;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                if (inflate_get_read_len($context) !== $length) throw new ApiException('不支持拼接的 GZIP 成员或尾随数据，请改用 ZIP。', 422);
                return $output;
            }
        }
        throw new ApiException('GZIP 数据不完整。', 422);
    }

    private static function isTar(string $data): bool
    {
        if (strlen($data) < 512) return false;
        $header = substr($data, 0, 512);
        $field = trim(substr($header, 148, 8), " \0");
        if (!preg_match('/^[0-7]{1,7}$/D', $field)) return false;
        $sum = array_sum(unpack('C*', substr_replace($header, str_repeat(' ', 8), 148, 8)));
        return $sum === (int) octdec($field);
    }

    private function tar(string $data): void
    {
        if (strlen($data) > self::MAX_EXPANDED || strlen($data) % 512 !== 0) throw new ApiException('TAR 损坏或超过 64MB 安全限制。', 413);
        $offset = 0; $pending = [];
        while ($offset + 512 <= strlen($data)) {
            $header = substr($data, $offset, 512);
            if ($header === str_repeat("\0", 512)) {
                if ($pending) throw new ApiException('TAR 扩展条目缺少对应文件。', 422);
                if (trim(substr($data, $offset), "\0") !== '') throw new ApiException('TAR 结束标记后存在无效数据。', 422);
                return;
            }
            if (!self::isTar($header)) throw new ApiException('TAR 校验和无效。', 422);
            if (++$this->entries > self::MAX_ENTRIES) throw new ApiException('压缩包不能超过 512 个条目。', 413);
            $name = rtrim(substr($header, 0, 100), "\0");
            if (substr($header, 257, 5) === 'ustar') {
                $prefix = rtrim(substr($header, 345, 155), "\0");
                if ($prefix !== '') $name = $prefix . '/' . $name;
            }
            $size = self::octal(substr($header, 124, 12));
            if ($size > self::MAX_MEMBER) throw new ApiException('压缩包单个条目不能超过 12MB。', 413);
            $type = $header[156];
            $offset += 512;
            if ($offset + $size > strlen($data)) throw new ApiException('TAR 条目内容不完整。', 422);
            if (in_array($type, ['x', 'L'], true)) {
                self::safeName(preg_replace('~^(?:\./)+~', '', $name) ?: $name);
                if ($pending || $size > 32768) throw new ApiException('TAR 扩展条目过大或重复。', 422);
                $metadata = substr($data, $offset, $size);
                if ($type === 'x') $pending = self::pax($metadata);
                else {
                    if (!str_ends_with($metadata, "\0") || strlen($metadata) > 1025) throw new ApiException('TAR 长文件名无效。', 422);
                    $pending = ['path' => substr($metadata, 0, -1)];
                }
                // Mark metadata even if it contains only timestamps.
                $pending['_header'] = true;
                $offset += (int) (ceil($size / 512) * 512);
                continue;
            }
            if (!in_array($type, ["\0", '0', '5'], true)) throw new ApiException('TAR 不支持链接、稀疏文件或全局扩展条目。', 422);
            if (isset($pending['size']) && $pending['size'] !== $size) throw new ApiException('TAR 文件大小与扩展条目不一致。', 422);
            $name = $pending['path'] ?? $name;
            $pending = [];
            $name = str_replace('\\', '/', $name);
            while (str_starts_with($name, './')) $name = substr($name, 2);
            $rootDirectory = $type === '5' && ($name === '' || $name === '.');
            if (!$rootDirectory) $name = self::safeName($name);
            if ($type !== '5') $this->member($name, $size, static fn() => substr($data, $offset, $size));
            elseif ($size !== 0) throw new ApiException('TAR 目录结构无效。', 422);
            $offset += (int) (ceil($size / 512) * 512);
        }
        throw new ApiException('TAR 缺少结束标记。', 422);
    }

    private static function pax(string $data): array
    {
        $result = []; $offset = 0;
        while ($offset < strlen($data)) {
            $space = strpos($data, ' ', $offset);
            $lengthText = $space === false ? '' : substr($data, $offset, $space - $offset);
            if (!preg_match('/^[1-9][0-9]{0,4}$/D', $lengthText)) throw new ApiException('PAX 记录长度无效。', 422);
            $length = (int) $lengthText;
            if ($length <= strlen($lengthText) + 3 || $offset + $length > strlen($data)) throw new ApiException('PAX 记录不完整。', 422);
            $record = substr($data, $space + 1, $length - strlen($lengthText) - 1);
            if (!str_ends_with($record, "\n") || !str_contains($record, '=')) throw new ApiException('PAX 记录无效。', 422);
            [$key, $value] = explode('=', substr($record, 0, -1), 2);
            if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $key) || $key === 'linkpath' || str_starts_with($key, 'GNU.sparse') || in_array($key, ['SCHILY.realsize', 'SCHILY.filetype'], true)) throw new ApiException('不支持 PAX 链接或稀疏文件元数据。', 422);
            if ($key === 'path') {
                if (isset($result[$key])) throw new ApiException('PAX 路径重复。', 422);
                $result[$key] = $value;
            } elseif ($key === 'size') {
                if (isset($result[$key]) || !preg_match('/^[0-9]{1,12}$/D', $value) || (int) $value > self::MAX_MEMBER) throw new ApiException('PAX 文件大小无效。', 422);
                $result[$key] = (int) $value;
            }
            $offset += $length;
        }
        return $result;
    }

    private function member(string $name, int $size, callable $read): void
    {
        $name = self::safeName($name);
        if ($size > self::MAX_MEMBER) throw new ApiException('压缩包单个条目不能超过 12MB。', 413);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array(strtolower(basename($name)), ['makefile', 'gnumakefile', 'cmakelists.txt', 'kconfig', 'readme', 'license', 'dockerfile'], true)) $ext = 'txt';
        if ($this->visitor !== null) {
            $this->visitMember($name, $ext, $size, $read);
            return;
        }
        $readable = $size > 0 && TextExtractor::supported($ext) && !in_array($ext, self::EXTENSIONS, true);
        if ($this->inspect) {
            $index = count($this->members);
            $this->members[] = ['index' => $index, 'name' => $name, 'size_bytes' => $size, 'text_supported' => $readable];
            if (!$readable || $index !== $this->selected) return;
        }
        $maxChars = (int) Config::get('max_file_text_chars', 30000);
        if (!$this->inspect && (!$readable || $this->read >= self::MAX_READ_FILES || $this->chars >= $maxChars)) {
            $this->skipped++; return;
        }
        $this->read++;
        $bytes = $read();
        if (!is_string($bytes) || strlen($bytes) !== $size) throw new ApiException('压缩包条目读取失败。', 422);
        if ($bytes === '') { $this->skipped++; return; }
        $tmp = tempnam(dirname(__DIR__) . '/storage', 'archive-');
        if ($tmp === false) throw new ApiException('无法创建临时文件。', 500);
        try {
            @chmod($tmp, 0600);
            if (file_put_contents($tmp, $bytes) !== $size) throw new ApiException('临时文件写入失败。', 500);
            try {
                if (in_array($ext, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], true)) $this->reserveDocumentBudget($tmp);
                $text = TextExtractor::extract($tmp, $ext, $name, truncate: !$this->inspect);
            } catch (ApiException $e) {
                if ($this->inspect || !in_array($e->httpStatus, [400, 422], true)) throw $e;
                $this->skipped++;
                return;
            }
        } finally { @unlink($tmp); }
        if ($this->inspect) {
            $this->memberText = $text;
            return;
        }
        $part = '[' . $name . "]\n" . $text;
        $remaining = $maxChars - $this->chars;
        if (mb_strlen($part) > $remaining) { $part = mb_substr($part, 0, $remaining); $this->truncated = true; }
        $this->parts[] = $part;
        $this->chars += mb_strlen($part);
    }

    private function visitMember(string $name, string $ext, int $size, callable $read): void
    {
        if (($this->shouldStop)()) throw new ApiException('已停止读取压缩包。', 409);
        $label = implode(' / ', [...$this->parents, $name]);
        if ($size === 0) {
            ($this->visitor)($label, 'empty', '');
            return;
        }
        $image = in_array($ext, ['jpg','jpeg','png','webp'], true);
        $nested = in_array($ext, self::EXTENSIONS, true);
        $office = in_array($ext, ['docx','xlsx','pptx','odt','ods','odp'], true);
        if (($nested || $office) && $this->expansionBlocked) {
            ($this->visitor)($label, 'unreadable', '已达到累计解包限制');
            return;
        }
        if ($nested && count($this->parents) >= self::MAX_NESTING) {
            ($this->visitor)($label, 'unreadable', '超过压缩包嵌套层数限制');
            return;
        }
        $bytes = $read();
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            ($this->visitor)($label, 'unreadable', '压缩包成员数据无法读取');
            return;
        }
        if (!$image && !TextExtractor::supported($ext)) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 8192));
            if (!is_string($mime) || (!str_starts_with($mime, 'text/') && !in_array($mime, ['application/json','application/xml'], true))) {
                ($this->visitor)($label, 'unreadable', '当前无法解析该文件格式');
                return;
            }
            $ext = 'txt';
        }
        if ($image) {
            $info = @getimagesizefromstring($bytes);
            $mime = $info['mime'] ?? '';
            if (in_array($mime, ['image/jpeg','image/png','image/webp'], true) && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= 40000000) {
                ($this->visitor)($label, $mime, $bytes);
            } else {
                ($this->visitor)($label, 'unreadable', '图片损坏或分辨率超限');
            }
            return;
        }
        if ($ext === 'pdf' && $this->nativePdf) {
            if (str_starts_with($bytes, '%PDF-')) ($this->visitor)($label, 'application/pdf', $bytes);
            else ($this->visitor)($label, 'unreadable', 'PDF 格式无效');
            return;
        }
        $temporary = tempnam(dirname(__DIR__).'/storage', 'archive-');
        if ($temporary === false) throw new ApiException('无法创建临时文件。', 500);
        $wordImages = null;
        try {
            @chmod($temporary, 0600);
            if (file_put_contents($temporary, $bytes) !== $size) throw new ApiException('临时文件写入失败。', 500);
            unset($bytes);
            if ($nested) {
                $entriesBefore = $this->entries;
                $bytesBefore = $this->expandedBytes;
                $this->parents[] = $name;
                try {
                    $this->scan($temporary, $ext, $name);
                } catch (ApiException $e) {
                    if ($e->httpStatus !== 413) throw $e;
                    $this->entries = $entriesBefore;
                    $this->expandedBytes = $bytesBefore;
                    $this->expansionBlocked = true;
                    throw $e;
                } finally {
                    array_pop($this->parents);
                }
                return;
            }
            if ($office) $this->reserveDocumentBudget($temporary);
            if ($ext === 'docx') $wordImages = DocxImages::read($temporary);
            $text = TextExtractor::extract($temporary, $ext, $name, allowEmptyVisual: !empty($wordImages['images']), truncate: false);
        } catch (ApiException $e) {
            if (!in_array($e->httpStatus, [400,413,422], true)) throw $e;
            ($this->visitor)($label, 'unreadable', $e->getMessage());
            return;
        } finally {
            @unlink($temporary);
        }
        if ($text !== '') ($this->visitor)($label, 'text', $text);
        foreach (($wordImages['images'] ?? []) as $index=>$image) {
            ($this->visitor)($label.' / 图片 '.($index+1), $image['mime'], $image['data']);
        }
        if (!empty($wordImages['skipped'])) ($this->visitor)($label, 'unreadable', '有 '.$wordImages['skipped'].' 张内嵌图片无法读取');
    }

    /** Office containers share the parent budget; they cannot reset it per member. */
    private function reserveDocumentBudget(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) throw new ApiException('压缩包内的文档格式无效。', 422);
        try {
            $entries = $this->entries + $zip->numFiles;
            if ($entries > self::MAX_ENTRIES) throw new ApiException('压缩包及内部文档合计超过 512 个条目。', 413);
            $expandedBytes = $this->expandedBytes;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!$stat || !isset($stat['size']) || $stat['size'] < 0) throw new ApiException('压缩包内的文档结构无效。', 422);
                $expandedBytes += $stat['size'];
                if ($expandedBytes > self::MAX_EXPANDED) throw new ApiException('压缩包及内部文档合计解压超过 64MB 安全限制。', 413);
            }
            $this->entries = $entries;
            $this->expandedBytes = $expandedBytes;
        } finally { $zip->close(); }
    }
}
