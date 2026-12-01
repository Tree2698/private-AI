<?php
declare(strict_types=1);

spl_autoload_register(static function (string $name): void {
    if (str_starts_with($name, 'App\\')) {
        $path = __DIR__ . '/' . substr($name, 4) . '.php';
        if (is_file($path)) require $path;
    }
});

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendor)) require_once $vendor;
