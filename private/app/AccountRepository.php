<?php
declare(strict_types=1);
namespace App;
use PDO;

final class AccountRepository
{
    private PDO $db;
    public function __construct(?PDO $db = null) { $this->db = $db ?? Db::conn(); }

    private static function validUsername(string $name): string
    {
        $name = trim($name);
        if (!mb_check_encoding($name,'UTF-8') || !preg_match('/^[A-Za-z0-9_\p{Han}][A-Za-z0-9_.\-\p{Han}]{1,31}$/uD', $name)) {
            throw new ApiException('用户名需为 2–32 位汉字、英文字母、数字、下划线、点或短横线。', 422);
        }
        return $name;
    }

    private static function validPassword(string $password): void
    {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new ApiException('新密码需至少 12 个字符，且 UTF-8 编码不超过 72 字节。', 422);
        }
    }

    public function byId(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
        $s=$this->db->prepare('SELECT id,username,password_hash,auth_version FROM users WHERE id=?');
        $s->execute([$id]); $row=$s->fetch();
        return $row ?: null;
    }

    public function byUsername(string $name): ?array
    {
        $s=$this->db->prepare('SELECT id,username,password_hash,auth_version FROM users WHERE username=? COLLATE NOCASE');
        $s->execute([trim($name)]); $row=$s->fetch();
        return $row ?: null;
    }

    private function defaultEndpoint(): string
    {
        $s=$this->db->query("SELECT s.api_base_url FROM account_settings s JOIN account_meta m ON m.value=s.user_id WHERE m.key='legacy_user_id'");
        $base=$s->fetchColumn();
        return is_string($base) ? $base : '';
    }

    public function register(string $username, string $password): array
    {
        $username=self::validUsername($username); self::validPassword($password);
        $id=bin2hex(random_bytes(16)); $now=time(); $hash=password_hash($password,PASSWORD_DEFAULT);
        if (!is_string($hash)) throw new \RuntimeException('Unable to hash password.');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO users(id,username,password_hash,auth_version,created_at,updated_at) VALUES(?,?,?,?,?,?)')
                ->execute([$id,$username,$hash,1,$now,$now]);
            $this->db->prepare('INSERT INTO account_settings(user_id,api_base_url,api_key_ciphertext,updated_at) VALUES(?,?,?,?)')
                ->execute([$id,$this->defaultEndpoint(),'',$now]);
            $this->db->commit();
        } catch (\PDOException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ((string)$e->getCode()==='23000') throw new ApiException('用户名已被使用。',409);
            throw $e;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return ['id'=>$id,'username'=>$username,'auth_version'=>1];
    }

    public function settings(string $userId): array
    {
        $s=$this->db->prepare('SELECT api_base_url,api_key_ciphertext FROM account_settings WHERE user_id=?'); $s->execute([$userId]); $row=$s->fetch();
        if (!$row) throw new ApiException('账号不存在。',401);
        return ['api_base_url'=>$row['api_base_url'],'has_api_key'=>$row['api_key_ciphertext']!==''];
    }

    public function credentials(string $userId): array
    {
        $s=$this->db->prepare('SELECT api_base_url,api_key_ciphertext FROM account_settings WHERE user_id=?'); $s->execute([$userId]); $row=$s->fetch();
        if (!$row || $row['api_base_url']==='' || $row['api_key_ciphertext']==='') throw new ApiException('请先在账号设置中填写 API 线路和 Key。',422);
        $key=CredentialCipher::decrypt($userId,(string)$row['api_key_ciphertext']);
        if ($key==='' || strlen($key)>4096 || preg_match('/[^\x21-\x7e]/',$key)) throw new ApiException('保存的 API Key 无效，请重新设置。',422);
        return [
            'api_base_url'=>ApiEndpoint::normalize((string)$row['api_base_url']), 'api_key'=>$key,
            'model_catalog_revision'=>hash('sha256', $row['api_base_url']."\0".$row['api_key_ciphertext']),
        ];
    }

    public function saveSettings(string $userId, string $base, string $key, bool $clear): array
    {
        $base=ApiEndpoint::normalize($base);
        if ($clear && $key!=='') throw new ApiException('请填写新 Key，或选择清除原 Key。',422);
        if ($key!=='' && (strlen($key)>4096 || preg_match('/[^\x21-\x7e]/', $key))) throw new ApiException('API Key 包含空格、控制字符或过长。',422);
        $s=$this->db->prepare('SELECT api_key_ciphertext FROM account_settings WHERE user_id=?');$s->execute([$userId]);$old=$s->fetchColumn();
        if (!is_string($old)) throw new ApiException('账号不存在。',401);
        $stored=$clear?'':($key!==''?CredentialCipher::encrypt($userId,$key):$old);
        $this->db->prepare('UPDATE account_settings SET api_base_url=?,api_key_ciphertext=?,updated_at=? WHERE user_id=?')->execute([$base,$stored,time(),$userId]);
        return $this->settings($userId);
    }

    public function changeProfile(string $userId, string $username, string $currentPassword, string $newPassword): array
    {
        $username=self::validUsername($username);
        if ($newPassword!=='') self::validPassword($newPassword);
        $user=$this->byId($userId);
        if (!$user || !password_verify($currentPassword,(string)$user['password_hash'])) throw new ApiException('当前密码不正确。',401);
        $hash=$newPassword!==''?password_hash($newPassword,PASSWORD_DEFAULT):$user['password_hash'];
        if (!is_string($hash)) throw new \RuntimeException('Unable to hash password.');
        $version=(int)$user['auth_version']+($newPassword!==''?1:0);
        try {
            $s=$this->db->prepare('UPDATE users SET username=?,password_hash=?,auth_version=?,updated_at=? WHERE id=? AND password_hash=? AND auth_version=?');
            $s->execute([$username,$hash,$version,time(),$userId,$user['password_hash'],$user['auth_version']]);
        } catch (\PDOException $e) {
            if ((string)$e->getCode()==='23000') throw new ApiException('用户名已被使用。',409);
            throw $e;
        }
        if ($s->rowCount()!==1) throw new ApiException('账号信息已变化，请重新登录后重试。',409);
        return ['id'=>$userId,'username'=>$username,'auth_version'=>$version];
    }
}
