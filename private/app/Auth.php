<?php
declare(strict_types=1);
namespace App;

final class Auth
{
    private static ?string $workerOwner = null;

    public static function runAsWorker(string $owner, callable $work): mixed
    {
        if (PHP_SAPI !== 'cli' || self::$workerOwner !== null) {
            throw new \LogicException('Job identity can only be set by a CLI worker.');
        }
        if (!(new AccountRepository())->byId($owner)) throw new ApiException('任务账号已不存在。', 404);
        self::$workerOwner = $owner;
        try { return $work(); }
        finally { self::$workerOwner = null; }
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        ini_set('session.use_strict_mode','1');
        ini_set('session.use_only_cookies','1');
        ini_set('session.use_trans_sid','0');
        $isHttps=!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off';
        $host=strtolower((string)parse_url('http://'.($_SERVER['HTTP_HOST']??''),PHP_URL_HOST));
        if (!in_array($host,['','localhost','127.0.0.1','[::1]','::1'],true)) $isHttps=true;
        session_name('private_ai_session');
        session_set_cookie_params([
            'lifetime'=>0,'path'=>(string)Config::get('session_cookie_path','/'),'httponly'=>true,
            'secure'=>$isHttps,'samesite'=>'Lax',
        ]);
        session_start();
        if (!isset($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(24));
    }

    public static function csrf(): string { return (string)($_SESSION['csrf']??''); }

    public static function signedIn(): bool
    {
        $id=$_SESSION['user_id']??null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) return false;
        $now=time();
        $user=(new AccountRepository())->byId($id);
        if (!$user || (int)($_SESSION['auth_version']??0)!==(int)$user['auth_version']
            || $now-(int)($_SESSION['last_activity']??0)>(int)Config::get('session_idle_seconds',3600)
            || $now-(int)($_SESSION['authenticated_at']??0)>(int)Config::get('session_max_seconds',86400)) {
            unset($_SESSION['user_id'],$_SESSION['auth_version'],$_SESSION['authenticated_at'],$_SESSION['last_activity'],$_SESSION['signed_in']);
            $_SESSION['csrf']=bin2hex(random_bytes(24));
            return false;
        }
        $_SESSION['last_activity']=$now;
        return true;
    }

    public static function requireLogin(): void
    {
        if (!self::signedIn()) throw new ApiException('请先登录。',401);
        $expected=$_SERVER['HTTP_X_ACCOUNT_ID']??'';
        if (is_string($expected) && $expected!=='' && !hash_equals((string)$_SESSION['user_id'],$expected)) {
            throw new ApiException('账号已切换，请刷新页面。',419);
        }
    }

    public static function userId(): string
    {
        if (self::$workerOwner !== null) return self::$workerOwner;
        self::requireLogin();
        return (string) $_SESSION['user_id'];
    }
    public static function user(): array
    {
        $id=self::userId(); $user=(new AccountRepository())->byId($id);
        if (!$user) throw new ApiException('请先登录。',401);
        return ['id'=>$id,'username'=>$user['username']];
    }
    public static function requireCsrf(): void
    {
        $token=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??$_POST['csrf']??'');
        if ($token==='' || !hash_equals(self::csrf(),$token)) throw new ApiException('安全校验失败，请刷新页面后再试。',419);
    }

    private static function establish(array $user): void
    {
        if (session_status()!==PHP_SESSION_ACTIVE) self::start();
        session_regenerate_id(true);
        $_SESSION=[
            'user_id'=>$user['id'],'auth_version'=>(int)$user['auth_version'],
            'authenticated_at'=>time(),'last_activity'=>time(),'csrf'=>bin2hex(random_bytes(24)),
        ];
    }

    public static function login(string $username,string $password): void
    {
        LoginThrottle::check();
        $user=strlen($username)<=128 ? (new AccountRepository())->byUsername($username) : null;
        // Always verify a bcrypt hash so missing users take a similar path.
        $dummy='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid=strlen($password)<=72 && password_verify($password,(string)($user['password_hash']??$dummy));
        if (!$user || !$valid) {
            LoginThrottle::fail();
            throw new ApiException('用户名或密码错误。',401);
        }
        LoginThrottle::clear();
        self::establish($user);
    }

    public static function register(string $username,string $password): void
    {
        LoginThrottle::check('register');
        try { $user=(new AccountRepository())->register($username,$password); }
        finally { LoginThrottle::fail('register'); }
        self::establish($user);
    }

    public static function changeProfile(string $username,string $currentPassword,string $newPassword): void
    {
        LoginThrottle::check('profile');
        try { $user=(new AccountRepository())->changeProfile(self::userId(),$username,$currentPassword,$newPassword); }
        catch (ApiException $e) { if ($e->httpStatus===401) LoginThrottle::fail('profile'); throw $e; }
        LoginThrottle::clear('profile');
        self::establish($user);
    }

    public static function logout(): void
    {
        $_SESSION=[];
        if (ini_get('session.use_cookies')) {
            $p=session_get_cookie_params();
            setcookie(session_name(),'',time()-3600,$p['path'],$p['domain'],$p['secure'],$p['httponly']);
        }
        session_destroy();
    }
}
