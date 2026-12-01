<?php
declare(strict_types=1);
namespace App;
use PDO;

final class Db
{
    private static ?PDO $connection = null;

    public static function conn(): PDO
    {
        if (self::$connection) return self::$connection;
        $dir = dirname(__DIR__) . '/storage';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('storage directory is not writable');
        $path = $dir . '/chat.sqlite';
        $new = !file_exists($path);
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA foreign_keys=ON');
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA secure_delete=ON');
        self::installSchema($db);
        if ($new) @chmod($path, 0600);
        return self::$connection = $db;
    }

    /** Schema upgrades and legacy ownership migrate together under a write lock. */
    public static function installSchema(PDO $db): void
    {
        $db->exec('PRAGMA foreign_keys=ON');
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS chats (
                id TEXT PRIMARY KEY, title TEXT NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
                role TEXT NOT NULL CHECK(role IN ('user','assistant')), content TEXT NOT NULL, created_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS attachments (
                id TEXT PRIMARY KEY, chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
                message_id INTEGER REFERENCES messages(id) ON DELETE CASCADE, filename TEXT NOT NULL,
                saved_name TEXT NOT NULL, mime TEXT NOT NULL, size_bytes INTEGER NOT NULL,
                extracted_text TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS users (
                id TEXT PRIMARY KEY, username TEXT NOT NULL COLLATE NOCASE UNIQUE, password_hash TEXT NOT NULL,
                auth_version INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS account_settings (
                user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                api_base_url TEXT NOT NULL DEFAULT '', api_key_ciphertext TEXT NOT NULL DEFAULT '', updated_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS account_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)");
            $columns = array_column($db->query('PRAGMA table_info(chats)')->fetchAll(), 'name');
            if (!in_array('user_id', $columns, true)) $db->exec('ALTER TABLE chats ADD COLUMN user_id TEXT REFERENCES users(id)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_chats_owner_updated ON chats(user_id,updated_at)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_messages_chat ON messages(chat_id,id)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_attachments_message ON attachments(message_id)');
            $db->exec("CREATE TABLE IF NOT EXISTS context_summaries (
                chat_id TEXT PRIMARY KEY REFERENCES chats(id) ON DELETE CASCADE,
                through_message_id INTEGER NOT NULL, summary TEXT NOT NULL, updated_at INTEGER NOT NULL
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS context_notices (
                id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
                trigger_message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                through_message_id INTEGER NOT NULL, created_at INTEGER NOT NULL,
                UNIQUE(chat_id,trigger_message_id)
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS account_model_catalog (
                user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                revision TEXT NOT NULL, models_json TEXT NOT NULL, checked_at INTEGER NOT NULL,
                PRIMARY KEY(user_id,revision)
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS generation_jobs (
                request_id TEXT PRIMARY KEY,
                chat_id TEXT NOT NULL REFERENCES chats(id) ON DELETE CASCADE,
                message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                model TEXT NOT NULL, reasoning_effort TEXT,
                status TEXT NOT NULL, slot INTEGER, stop_requested INTEGER NOT NULL DEFAULT 0,
                error TEXT, saved INTEGER NOT NULL DEFAULT 0
            )");
            $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS generation_active_chat ON generation_jobs(chat_id) WHERE status IN ('queued','running')");
            $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS generation_active_slot ON generation_jobs(slot) WHERE status='running'");
            $db->exec('CREATE INDEX IF NOT EXISTS generation_chat_message ON generation_jobs(chat_id,message_id DESC)');
            $db->exec("CREATE TABLE IF NOT EXISTS generation_events (
                seq INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id TEXT NOT NULL REFERENCES generation_jobs(request_id) ON DELETE CASCADE,
                kind TEXT NOT NULL, payload TEXT NOT NULL
            )");
            $db->exec('CREATE INDEX IF NOT EXISTS generation_event_job ON generation_events(request_id,seq)');
            self::migrateLegacyAccount($db);
            $db->exec("CREATE TRIGGER IF NOT EXISTS chats_owner_required_insert
                BEFORE INSERT ON chats WHEN NEW.user_id IS NULL
                BEGIN SELECT RAISE(ABORT, 'chat owner required'); END");
            $db->exec("CREATE TRIGGER IF NOT EXISTS chats_owner_immutable
                BEFORE UPDATE OF user_id ON chats WHEN NEW.user_id IS NULL OR NEW.user_id <> OLD.user_id
                BEGIN SELECT RAISE(ABORT, 'chat owner cannot change'); END");
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    private static function migrateLegacyAccount(PDO $db): void
    {
        $done = $db->prepare("SELECT value FROM account_meta WHERE key='accounts_initialized'");
        $done->execute();
        if ($done->fetchColumn() !== false) return;
        $hash = (string) Config::get('admin_password_hash', '');
        if ((password_get_info($hash)['algoName'] ?? 'unknown') === 'unknown') {
            $oldPassword = (string) Config::get('admin_password', '');
            $hash = $oldPassword !== '' && !str_starts_with($oldPassword, 'REPLACE_')
                ? password_hash($oldPassword, PASSWORD_DEFAULT) : '';
        }
        $legacyChats = (int) $db->query('SELECT COUNT(*) FROM chats WHERE user_id IS NULL')->fetchColumn();
        if ($hash === '' && $legacyChats > 0) throw new \RuntimeException('Legacy chats require the original administrator password configuration.');
        if ($hash !== '') {
            $id = bin2hex(random_bytes(16));
            $now = time();
            $db->prepare('INSERT INTO users(id,username,password_hash,auth_version,created_at,updated_at) VALUES(?,?,?,?,?,?)')
                ->execute([$id, 'Tree', $hash, 1, $now, $now]);
            $base = (string) Config::get('api_base_url', '');
            $key = (string) Config::get('api_key', '');
            if (str_starts_with($key, 'REPLACE_')) $key = '';
            $encrypted = $key !== '' ? CredentialCipher::encrypt($id, $key) : '';
            $db->prepare('INSERT INTO account_settings(user_id,api_base_url,api_key_ciphertext,updated_at) VALUES(?,?,?,?)')
                ->execute([$id, $base, $encrypted, $now]);
            $db->prepare('UPDATE chats SET user_id=? WHERE user_id IS NULL')->execute([$id]);
            $db->prepare("INSERT INTO account_meta(key,value) VALUES('legacy_user_id',?)")->execute([$id]);
        }
        $db->exec("INSERT INTO account_meta(key,value) VALUES('accounts_initialized','1')");
    }
}
