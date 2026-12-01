<?php
declare(strict_types=1);
namespace App;

final class ModelCatalog
{
    private static function cached(string $owner, string $revision): ?array
    {
        $query = Db::conn()->prepare('SELECT models_json,checked_at FROM account_model_catalog WHERE user_id=? AND revision=?');
        $query->execute([$owner, $revision]);
        $row = $query->fetch();
        if (!$row) return null;
        $models = json_decode($row['models_json'], true);
        return is_array($models) ? ['models'=>$models,'checked_at'=>(int)$row['checked_at']] : null;
    }

    public static function allows(string $owner, string $revision, string $model): bool
    {
        if (in_array($model, Config::get('models', []), true)) return true;
        return in_array($model, self::cached($owner, $revision)['models'] ?? [], true);
    }

    public static function discover(string $owner, ?\Closure $routeResolver = null): array
    {
        $fallback = Config::get('models', []);
        $credentials = (new AccountRepository())->credentials($owner);
        $revision = $credentials['model_catalog_revision'];
        $cached = self::cached($owner, $revision);
        if ($cached && time() - $cached['checked_at'] < 300) {
            $models = $cached['models'];
            return ['models'=>$models ?: $fallback, 'source'=>$models ? 'relay' : 'configured'];
        }
        try {
            $models = (new RelayClient($credentials, $routeResolver))->listModels();
        } catch (ApiException $e) {
            $models = $cached['models'] ?? [];
            return ['models'=>$models ?: $fallback, 'source'=>$models ? 'cache' : 'configured'];
        }
        $update = Db::conn()->prepare('INSERT INTO account_model_catalog(user_id,revision,models_json,checked_at) VALUES (?,?,?,?)
            ON CONFLICT(user_id,revision) DO UPDATE SET models_json=excluded.models_json,checked_at=excluded.checked_at');
        $update->execute([$owner, $revision, json_encode($models, JSON_THROW_ON_ERROR), time()]);
        return ['models'=>$models ?: $fallback, 'source'=>$models ? 'relay' : 'configured'];
    }
}
