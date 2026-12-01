<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/deploy/bootstrap.php';

$ready = \App\Config::ready();
$logged = \App\Auth::signedIn();
$user = $logged ? \App\Auth::user() : null;
$accountSettings = $logged ? (new \App\AccountRepository())->settings($user['id']) : null;
$models = \App\Config::get('models', []);
$initial = [
    'csrf' => \App\Auth::csrf(),
    'logged' => $logged,
    'user' => $user,
    'api_configured' => $accountSettings !== null && $accountSettings['has_api_key'] && $accountSettings['api_base_url'] !== '',
    'models' => $models,
    'default_model' => \App\Config::get('default_model', $models[0] ?? ''),
    'reasoning_efforts' => \App\Config::get('reasoning_efforts', []),
    'default_reasoning_effort' => \App\Config::get('default_reasoning_effort'),
    'max_attachments' => \App\Config::get('max_attachments_per_message', 15),
    'max_file_mb' => \App\Config::get('max_file_mb', 48),
];
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#ffffff">
  <meta name="color-scheme" content="light dark">
  <title>Private AI</title>
  <link rel="icon" type="image/svg+xml" href="assets/icon.svg">
  <script src="assets/theme.js?v=<?= filemtime(__DIR__ . '/assets/theme.js') ?>"></script>
  <link rel="stylesheet" href="assets/app.css?v=<?= filemtime(__DIR__ . '/assets/app.css') ?>">
  <script id="app-config" type="application/json"><?= json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php if ($ready && $logged): ?>
  <script src="assets/sse-client.js" defer></script>
  <script src="assets/markdown-it.min.js?v=15.0.3" defer></script>
  <script src="assets/purify.min.js?v=3.4.17" defer></script>
  <script src="assets/texmath.js?v=<?= filemtime(__DIR__ . '/assets/texmath.js') ?>" defer></script>
  <script src="assets/katex.min.js?v=0.19.1" defer></script>
  <script src="assets/message-view.js?v=<?= filemtime(__DIR__ . '/assets/message-view.js') ?>" defer></script>
  <script src="assets/document-view.js?v=<?= filemtime(__DIR__ . '/assets/document-view.js') ?>" defer></script>
  <script src="assets/tool-view.js?v=<?= filemtime(__DIR__ . '/assets/tool-view.js') ?>" defer></script>
  <script src="assets/conversation-memory.js?v=<?= filemtime(__DIR__ . '/assets/conversation-memory.js') ?>" defer></script>
  <script src="assets/account-view.js?v=<?= filemtime(__DIR__ . '/assets/account-view.js') ?>" defer></script>
  <script src="assets/storage-view.js?v=<?= filemtime(__DIR__ . '/assets/storage-view.js') ?>" defer></script>
<?php endif; ?>
  <script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>" defer></script>
</head>
<body data-page="<?= !$ready ? 'setup' : ($logged ? 'chat' : 'login') ?>">
  <button type="button" class="theme-toggle" id="theme-toggle" aria-label="切换深色模式" title="切换深色模式"><span class="theme-toggle-icon" aria-hidden="true">◐</span></button>
<?php if (!$ready): ?>
  <main class="gate-layout">
    <section class="gate-card">
      <div class="logo-symbol">✦</div>
      <h1>Private AI</h1>
      <p>服务暂不可用。</p>
    </section>
  </main>
<?php elseif (!$logged): ?>
  <main class="gate-layout">
    <section class="gate-card">
      <div class="logo-symbol">✦</div>
      <h1>Private AI</h1>
      <div class="auth-tabs" role="tablist" aria-label="登录或注册">
        <button type="button" id="login-tab" role="tab" aria-selected="true">登录</button>
        <button type="button" id="register-tab" role="tab" aria-selected="false">注册</button>
      </div>
      <form id="login-form" class="login-form">
        <label for="username">用户名</label>
        <input id="username" type="text" autocomplete="username" required minlength="2" maxlength="32" placeholder="输入用户名">
        <label for="password">密码</label>
        <input id="password" type="password" autocomplete="current-password" required maxlength="72" placeholder="输入密码">
        <div id="register-confirm-wrap" class="form-group" hidden>
          <label for="confirm-password">确认密码</label>
          <input id="confirm-password" type="password" autocomplete="new-password" maxlength="72" placeholder="再次输入密码">
        </div>
        <button type="submit" class="primary-button" id="login-button">登录</button>
        <p class="error-text" id="login-error" aria-live="polite"></p>
      </form>
    </section>
  </main>
<?php else: ?>
  <div class="app-layout" id="app">
    <div class="mobile-shade" id="mobile-shade"></div>
    <aside class="sidebar" id="sidebar">
      <div class="sidebar-top">
        <div class="brand"><span class="brand-icon">✦</span><span>Private AI</span></div>
        <button type="button" id="sidebar-collapse" class="icon-button sidebar-collapse" aria-label="收起侧栏" title="收起侧栏"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="4.5" width="17" height="15" rx="2"></rect><path d="M9 5v14"></path></svg></button>
      </div>
      <button id="new-chat" class="new-chat-button" type="button"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg><span>新建对话</span></button>
      <label class="sidebar-search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6"></circle><path d="m15 15 4 4"></path></svg><input id="chat-search" type="search" placeholder="搜索对话" aria-label="搜索对话标题" autocomplete="off"></label>
      <button type="button" id="storage-button" class="storage-button">▤ <span>文件</span><small>2GB</small></button>
      <div class="sidebar-label">你的对话</div>
      <nav id="chat-list" class="chat-list" aria-label="历史对话"></nav>
      <div class="sidebar-footer">
        <button type="button" id="account-button" class="quiet-button account-button"><span class="account-avatar">✦</span><span class="account-name"><?= htmlspecialchars($user['username'],ENT_QUOTES,'UTF-8') ?></span><span class="account-settings-label">设置</span></button>
        <button type="button" id="logout" class="quiet-button">退出登录</button>
      </div>
    </aside>

    <main class="workspace">
      <header class="toolbar">
        <div class="toolbar-left">
          <button type="button" id="menu-button" class="icon-button sidebar-menu" aria-label="切换侧栏" aria-controls="sidebar" aria-expanded="true" title="切换侧栏"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="4.5" width="17" height="15" rx="2"></rect><path d="M9 5v14"></path></svg></button>
          <span class="toolbar-title" id="current-title">新对话</span>
        </div>
        <div class="toolbar-right">
          <label class="model-label" for="model-select">模型</label>
          <select id="model-select" aria-label="选择模型"></select>
<?php if (\App\Config::get('reasoning_efforts', [])): ?>
          <select id="reasoning-select" aria-label="选择思考强度" title="思考强度越高，响应可能越慢、消耗越多"></select>
<?php endif; ?>
        </div>
      </header>

      <section class="conversation" id="conversation" aria-label="聊天记录">
        <div class="conversation-inner" id="conversation-inner"></div>
      </section>

      <div class="composer-outer">
        <div class="composer" id="drop-zone">
          <div class="pending-files" id="pending-files"></div>
          <textarea id="prompt" rows="2" placeholder="发送消息" aria-label="输入消息"></textarea>
          <div class="composer-actions">
            <div class="composer-actions-left">
              <button type="button" class="attach-button" id="attach" title="选择上传文件" aria-label="添加文件"><span class="attach-plus" aria-hidden="true">＋</span><span class="attach-label">添加文件</span></button>
              <button type="button" class="attach-button" id="memory-button" title="查看和编辑当前会话记忆">记忆</button>
              <span id="upload-hint">单文件 ≤ <?= (int)\App\Config::get('max_file_mb', 48) ?> MB · Enter 发送 · Shift + Enter 换行</span>
              <input type="file" id="file-input" multiple hidden accept="<?= htmlspecialchars(implode(',', array_map(static fn($ext) => '.' . $ext, \App\FileService::extensions())), ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <button id="send" class="send-button" type="button" title="发送消息" aria-label="发送消息">↑</button>
          </div>
        </div>
        <div class="composer-caption" id="status-note" role="status" aria-live="polite"></div>
      </div>
    </main>
  </div>
  <dialog id="account-dialog" class="account-dialog" aria-labelledby="account-title">
    <div class="account-dialog-inner">
      <header class="account-dialog-header"><h2 id="account-title">账号设置</h2><button type="button" id="account-close" class="icon-button" aria-label="关闭账号设置">×</button></header>
      <form id="api-settings-form" class="settings-form">
        <h3>API 设置</h3>
        <label for="api-base-url">API 线路</label>
        <input id="api-base-url" type="url" required placeholder="https://api.example.com/v1">
        <label for="api-key">API Key</label>
        <input id="api-key" type="password" autocomplete="off" maxlength="4096" placeholder="输入自己的 API Key">
        <label class="checkbox-line"><input id="clear-api-key" type="checkbox"> 清除已保存的 API Key</label>
        <button type="submit" class="primary-button" id="api-save">保存 API 设置</button>
        <p id="api-settings-status" class="settings-status" role="status" aria-live="polite"></p>
      </form>
      <form id="profile-form" class="settings-form profile-form">
        <h3>账号信息</h3>
        <label for="profile-username">用户名</label>
        <input id="profile-username" required minlength="2" maxlength="32" autocomplete="username">
        <label for="current-password">当前密码</label>
        <input id="current-password" type="password" required maxlength="72" autocomplete="current-password">
        <label for="new-password">新密码（可选）</label>
        <input id="new-password" type="password" minlength="12" maxlength="72" autocomplete="new-password">
        <label for="confirm-new-password">确认新密码</label>
        <input id="confirm-new-password" type="password" maxlength="72" autocomplete="new-password">
        <button type="submit" class="primary-button" id="profile-save">保存账号信息</button>
        <p id="profile-status" class="settings-status" role="status" aria-live="polite"></p>
      </form>
    </div>
  </dialog>
  <div class="toast" id="toast" role="status" aria-live="polite"></div>
<?php endif; ?>
</body>
</html>
