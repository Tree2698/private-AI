<?php
declare(strict_types=1);
namespace App;

final class Config
{
    private static ?array $values = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$values === null) {
            $path = dirname(__DIR__) . '/config/app.php';
            self::$values = is_file($path) ? (require $path) : [];
            $tools = dirname(__DIR__) . '/config/tools.php';
            if (is_file($tools)) self::$values = array_replace(self::$values, require $tools);
        }
        return self::$values[$key] ?? $default;
    }

    public static function ready(): bool
    {
        $models = self::get('models', []);
        return extension_loaded('pdo_sqlite') && extension_loaded('openssl') && extension_loaded('curl')
            && is_array($models) && count($models)>0;
    }
}
