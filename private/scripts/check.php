<?php
declare(strict_types=1);
// 仅供命令行运行：php scripts/check.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require dirname(__DIR__) . '/app/Config.php';
$required = ['curl','pdo_sqlite','fileinfo','zip','simplexml','mbstring','iconv','zlib','openssl'];
echo "Private AI 环境检查\nPHP: " . PHP_VERSION . "\n";
$ok = version_compare(PHP_VERSION, '8.1.0', '>=');
foreach ($required as $name) {
    $present = extension_loaded($name);
    echo ($present ? '[OK] ' : '[缺少] ') . "PHP 扩展 {$name}\n";
    $ok = $ok && $present;
}
$vendor = is_file(dirname(__DIR__) . '/vendor/autoload.php');
echo ($vendor ? '[OK] ' : '[缺少] ') . "Composer vendor/autoload.php\n";
$ok = $ok && $vendor;
$storage = dirname(__DIR__) . '/storage';
$writable = is_dir($storage) && is_writable($storage);
echo ($writable ? '[OK] ' : '[不可写] ') . "storage 目录\n";
$ok = $ok && $writable;
$ready = \App\Config::ready();
echo ($ready ? '[OK] ' : '[待修改] ') . "config/app.php 模型配置\n";
$ok = $ok && $ready;
echo $ok ? "环境基础检查通过（未验证实际 API 调用）。\n" : "请修复上面的项目后重新运行。\n";
exit($ok ? 0 : 1);
