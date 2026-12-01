<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/deploy/bootstrap.php';

\App\Http::run(static function():void {
    \App\Auth::requireLogin();
    $user=\App\Auth::user();
    $repo=new \App\AccountRepository();
    if (($_SERVER['REQUEST_METHOD']??'')==='GET') {
        if (($_GET['models'] ?? '') === '1') {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            \App\Http::json(['ok'=>true] + \App\ModelCatalog::discover($user['id']));
        }
        \App\Http::json(['ok'=>true,'user'=>$user,'settings'=>$repo->settings($user['id'])]);
    }
    \App\Http::requireMethod('POST');
    \App\Auth::requireCsrf();
    $data=\App\Http::payload();
    $action=$data['action']??'';
    if ($action==='api') {
        if (array_diff(array_keys($data),['action','api_base_url','api_key','clear_api_key'])
            || !is_string($data['api_base_url']??null) || !is_string($data['api_key']??null)
            || !is_bool($data['clear_api_key']??null)) throw new \App\ApiException('API 设置格式无效。',422);
        $settings=$repo->saveSettings($user['id'],$data['api_base_url'],$data['api_key'],$data['clear_api_key']);
        \App\Http::json(['ok'=>true,'settings'=>$settings]);
    }
    if ($action==='profile') {
        if (array_diff(array_keys($data),['action','username','current_password','new_password'])
            || !is_string($data['username']??null) || !is_string($data['current_password']??null)
            || !is_string($data['new_password']??null)) throw new \App\ApiException('账号信息格式无效。',422);
        \App\Auth::changeProfile($data['username'],$data['current_password'],$data['new_password']);
        \App\Http::json(['ok'=>true,'user'=>\App\Auth::user()]);
    }
    throw new \App\ApiException('未知操作。');
});
