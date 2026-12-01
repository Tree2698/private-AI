<?php
declare(strict_types=1);
namespace App;

final class TextExtractor
{
    private const TEXT_TYPES = [
        'txt', 'md', 'csv', 'json', 'xml', 'html', 'htm', 'css', 'js', 'ts',
        'php', 'py', 'c', 'cpp', 'h', 'hpp', 'java', 'sql', 'log', 'ini', 'yaml', 'yml',
        'text', 'markdown', 'tsv', 'jsonl', 'ndjson', 'ipynb', 'toml', 'conf', 'cfg', 'env',
        'jsx', 'tsx', 'mjs', 'cjs', 'vue', 'svelte', 'scss', 'sass', 'less', 'svg',
        'go', 'rs', 'rb', 'sh', 'bash', 'zsh', 'ps1', 'bat', 'cmd', 'cs', 'swift',
        'kt', 'kts', 'scala', 'r', 'lua', 'pl', 'tex', 'srt', 'vtt', 'properties',
        'cc', 'cxx', 'hh', 'hxx', 's', 'asm', 'inc', 'ld', 'mk', 'mak', 'cmake',
        'ioc', 'uvprojx', 'uvoptx', 'ewp', 'eww', 'icf',
    ];

    public static function supported(string $ext): bool
    {
        return in_array($ext, self::extensions(), true);
    }

    public static function isText(string $ext): bool
    {
        return in_array($ext, self::TEXT_TYPES, true);
    }

    /** Bounded source prefix for retrieval. Keep full Unicode code units at the read boundary. */
    public static function textPrefix(string $path, int $maxChars): array
    {
        $maxBytes = 4 * $maxChars + 4;
        $raw = file_get_contents($path, false, null, 0, $maxBytes);
        if (!is_string($raw)) throw new ApiException('无法读取文本文件。');
        $partial = filesize($path) > strlen($raw);
        if ($partial && !mb_check_encoding($raw, 'UTF-8')) {
            // Remove an incomplete final UTF-8 code point or a partial Unicode code unit.
            if (str_starts_with($raw, "\xFF\xFE\x00\x00") || str_starts_with($raw, "\x00\x00\xFE\xFF")) {
                $raw = substr($raw, 0, strlen($raw) - strlen($raw) % 4);
            } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
                $raw = substr($raw, 0, strlen($raw) - strlen($raw) % 2);
                $encoding = str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
                if (!mb_check_encoding(substr($raw, 2), $encoding)) $raw = substr($raw, 0, -2);
            } elseif (!str_contains($raw, "\0")) {
                for ($i=1; $i<=3; $i++) {
                    $prefix = substr($raw, 0, -$i);
                    if (mb_check_encoding($prefix, 'UTF-8')) { $raw = $prefix; break; }
                }
            }
        }
        $text = self::decodeText($raw);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'GB18030,GBK,UTF-8,ISO-8859-1');
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        return [mb_substr($text, 0, $maxChars), $partial || mb_strlen($text) > $maxChars];
    }

    public static function extensions(): array
    {
        return array_merge(self::TEXT_TYPES, ['pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], ArchiveExtractor::EXTENSIONS);
    }

    public static function extract(string $path, string $ext, string $originalName = '', bool $allowEmptyVisual = false, bool $truncate = true): string
    {
        if (!self::supported($ext)) throw new ApiException('不支持这种文件格式。', 422);
        if (in_array($ext, self::TEXT_TYPES, true)) {
            $raw = file_get_contents($path);
            if (!is_string($raw)) throw new ApiException('无法读取文本文件。');
            $text = self::decodeText($raw);
        } elseif ($ext === 'pdf') {
            $handle = fopen($path, 'rb');
            $magic = $handle ? fread($handle, 5) : '';
            if ($handle) fclose($handle);
            if ($magic !== '%PDF-') throw new ApiException('不是合法的 PDF 文件。', 422);
            $text = self::pdf($path);
        } elseif (in_array($ext, ArchiveExtractor::EXTENSIONS, true)) {
            $text = ArchiveExtractor::extract($path, $ext, $originalName);
        } else {
            $text = self::office($path, $ext);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'GB18030,GBK,UTF-8,ISO-8859-1');
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $trimmed = trim($text);
        if ($trimmed === '' && !(in_array($ext,['pdf','docx'],true) && $allowEmptyVisual)) throw new ApiException('这个文件未能提取到文字或可识别的图片。', 422);
        if (!$truncate) return $text;
        $text = $trimmed;
        $max = (int) Config::get('max_file_text_chars', 30000);
        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max) . "\n[文件内容较长，只提取了前 {$max} 字，未提供完整全文]";
        }
        return $text;
    }

    /** Decode common source-file encodings without treating UTF-16 NUL bytes as binary. */
    private static function decodeText(string $raw): string
    {
        foreach (["\xFF\xFE\x00\x00" => 'UTF-32LE', "\x00\x00\xFE\xFF" => 'UTF-32BE',
            "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE', "\xEF\xBB\xBF" => 'UTF-8'] as $bom => $encoding) {
            if (str_starts_with($raw, $bom)) return self::convertUnicode(substr($raw, strlen($bom)), $encoding);
        }
        if (!str_contains($raw, "\0")) return $raw;
        $encoding = self::detectUtf16($raw);
        if ($encoding !== null) return self::convertUnicode($raw, $encoding);
        throw new ApiException('无法读取文本文件，或文件包含二进制数据。');
    }

    private static function convertUnicode(string $raw, string $encoding): string
    {
        if (mb_check_encoding($raw, $encoding)) {
            $text = mb_convert_encoding($raw, 'UTF-8', $encoding);
            if (!preg_match('/[\x00-\x08\x0E-\x1F]/', $text)) return $text;
        }
        throw new ApiException('文件包含无效的 Unicode 文本或二进制数据。');
    }

    private static function detectUtf16(string $raw): ?string
    {
        if (strlen($raw) < 4 || strlen($raw) % 2 !== 0) return null;
        $sample = substr($raw, 0, 4096);
        $pairs = intdiv(strlen($sample), 2);
        $even = $odd = 0;
        for ($i = 0; $i < strlen($sample); $i += 2) {
            if ($sample[$i] === "\0") $even++;
            if ($sample[$i + 1] === "\0") $odd++;
        }
        if ($odd >= $pairs * .6 && $even === 0) return 'UTF-16LE';
        if ($even >= $pairs * .6 && $odd === 0) return 'UTF-16BE';
        return null;
    }

    private static function pdf(string $path): string
    {
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new ApiException('PDF 分析组件尚未安装。请在项目根目录执行 composer install。', 503);
        }
        try {
            $config = new \Smalot\PdfParser\Config();
            $config->setDecodeMemoryLimit(32 * 1024 * 1024);
            $parser = new \Smalot\PdfParser\Parser([], $config);
            return $parser->parseFile($path)->getText();
        } catch (\Throwable $e) {
            error_log('[AI-WEB] PDF parsing failed: ' . $e->getMessage());
            throw new ApiException('PDF 解析失败，可能是加密 PDF 或损坏文件。', 422);
        }
    }

    private static function office(string $path, string $ext): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) throw new ApiException('Office 文件不是有效压缩包。', 422);
        try {
            self::validateArchive($zip);
            $required = ['docx'=>'word/document.xml', 'xlsx'=>'xl/workbook.xml', 'pptx'=>'ppt/presentation.xml', 'odt'=>'content.xml', 'ods'=>'content.xml', 'odp'=>'content.xml'][$ext] ?? '';
            if ($required === '' || $zip->locateName($required) === false) throw new ApiException('文档内部格式与后缀不一致。', 422);
            if (in_array($ext, ['odt', 'ods', 'odp'], true)) {
                $xml = self::xml(self::zipRead($zip, 'content.xml'));
                $xml->registerXPathNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
                $lines = [];
                $bytes = 0;
                foreach (($xml->xpath('//text:p | //text:h') ?: []) as $node) {
                    $line = trim(strip_tags($node->asXML() ?: ''));
                    $line = html_entity_decode($line, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    if ($line !== '') { $lines[] = $line; $bytes += strlen($line); }
                    if ($bytes > 150000) {
                        $lines[] = '[文档正文超过提取限制，后续文字未读取]';
                        break;
                    }
                }
                return implode("\n", $lines);
            }
            if ($ext === 'docx') {
                return self::paragraphs(self::zipRead($zip, 'word/document.xml'), 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', 't');
            }
            if ($ext === 'pptx') {
                $names = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (preg_match('~^ppt/slides/slide\d+\.xml$~', $name)) $names[] = $name;
                }
                natsort($names);
                $slides = [];
                foreach ($names as $name) {
                    $slides[] = '[' . basename($name) . "]\n" . self::paragraphs(
                        self::zipRead($zip, $name), 'a',
                        'http://schemas.openxmlformats.org/drawingml/2006/main', 't'
                    );
                    if (strlen(implode('', $slides)) > 160000) {
                        $slides[] = '[演示文稿超过提取限制，后续幻灯片未读取]';
                        break;
                    }
                }
                return implode("\n", $slides);
            }
            if ($ext === 'xlsx') return self::spreadsheet($zip);
            throw new ApiException('不支持这种 Office 格式。');
        } finally {
            $zip->close();
        }
    }

    private static function validateArchive(\ZipArchive $zip): void
    {
        if ($zip->numFiles > 2048) throw new ApiException('Office 文件内部条目过多。', 413);
        $expandedBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || !isset($stat['size']) || $stat['size'] < 0) throw new ApiException('Office 文件内部结构无效。', 422);
            $expandedBytes += $stat['size'];
            if ($expandedBytes > 64 * 1024 * 1024) throw new ApiException('Office 文件解压后超过 64MB 安全限制。', 413);
        }
    }

    private static function zipRead(\ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);
        if (!$stat) throw new ApiException('Office 文件内部结构不完整：' . $name, 422);
        if (($stat['size'] ?? 0) > 4 * 1024 * 1024) throw new ApiException('Office 文件内部 XML 超过 4MB 安全限制。', 413);
        $xml = $zip->getFromName($name);
        if (!is_string($xml)) throw new ApiException('Office 文件内容读取失败。', 422);
        return $xml;
    }

    private static function xml(string $str): \SimpleXMLElement
    {
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', str_replace("\0", '', $str))) {
            throw new ApiException('Office 文档不能包含 DTD 或实体声明。', 422);
        }
        $xml = simplexml_load_string($str, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false) throw new ApiException('Office 文档 XML 解析失败。', 422);
        return $xml;
    }

    private static function paragraphs(string $raw, string $prefix, string $uri, string $textTag): string
    {
        $xml = self::xml($raw);
        $xml->registerXPathNamespace($prefix, $uri);
        $lines = [];
        $totalBytes = 0;
        foreach (($xml->xpath('//' . $prefix . ':p') ?: []) as $p) {
            $p->registerXPathNamespace($prefix, $uri);
            $chunks = [];
            foreach (($p->xpath('.//' . $prefix . ':' . $textTag) ?: []) as $node) $chunks[] = (string) $node;
            $line = trim(implode('', $chunks));
            if ($line !== '') {
                $lines[] = $line;
                $totalBytes += strlen($line) + 1;
            }
            if ($totalBytes > 150000) {
                $lines[] = '[此部分超过文字提取限制，后续文字未读取]';
                break;
            }
        }
        return implode("\n", $lines);
    }

    private static function spreadsheet(\ZipArchive $zip): string
    {
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $sharedStrings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $xml = self::xml(self::zipRead($zip, 'xl/sharedStrings.xml'));
            $xml->registerXPathNamespace('s', $ns);
            foreach (($xml->xpath('//s:si') ?: []) as $item) {
                $item->registerXPathNamespace('s', $ns);
                $sharedStrings[] = implode('', array_map('strval', $item->xpath('.//s:t') ?: []));
                if (count($sharedStrings) > 100000) break;
            }
        }
        $sheetFiles = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('~^xl/worksheets/sheet\d+\.xml$~', $name)) $sheetFiles[] = $name;
        }
        natsort($sheetFiles);
        $output = [];
        $cellCount = 0;
        foreach ($sheetFiles as $name) {
            $xml = self::xml(self::zipRead($zip, $name));
            $xml->registerXPathNamespace('s', $ns);
            $output[] = '[' . basename($name) . ']';
            foreach (($xml->xpath('//s:sheetData/s:row') ?: []) as $row) {
                $row->registerXPathNamespace('s', $ns);
                $cells = [];
                foreach (($row->xpath('./s:c') ?: []) as $cell) {
                    $cell->registerXPathNamespace('s', $ns);
                    $addr = (string) ($cell['r'] ?? '');
                    $type = (string) ($cell['t'] ?? '');
                    $raw = (string) (($cell->xpath('./s:v') ?: [])[0] ?? '');
                    if ($type === 's') $value = $sharedStrings[(int) $raw] ?? '';
                    elseif ($type === 'inlineStr') {
                        $value = implode('', array_map('strval', $cell->xpath('.//s:is/s:t') ?: []));
                    } else {
                        $value = $raw;
                        $formula = (string) (($cell->xpath('./s:f') ?: [])[0] ?? '');
                        if ($formula !== '') $value = '=' . $formula . ($raw !== '' ? ' (值:' . $raw . ')' : '');
                    }
                    if ($value !== '') $cells[] = $addr . ':' . $value;
                    $cellCount++;
                    if ($cellCount >= 4000) break 2;
                }
                if ($cells) $output[] = implode(' | ', $cells);
                if (strlen(implode("\n", $output)) > 160000) {
                    $output[] = '[表格超过文字提取限制，后续单元格未读取]';
                    break 2;
                }
            }
            if ($cellCount >= 4000) {
                $output[] = '[表格过长，仅提取前 4000 个单元格]';
                break;
            }
        }
        return implode("\n", $output);
    }
}
