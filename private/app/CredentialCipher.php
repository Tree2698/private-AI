<?php
declare(strict_types=1);
namespace App;

/** Encrypts account keys with an application key stored outside the web root. */
final class CredentialCipher
{
    private static function key(): string
    {
        $path = (string) Config::get('account_key_file', dirname(__DIR__, 2) . '/account-encryption.key');
        if (is_link($path) || is_link(dirname($path)) || !is_dir(dirname($path))) throw new \RuntimeException('Account encryption key directory is unavailable.');
        $handle = fopen($path, 'c+b');
        if (!$handle) throw new \RuntimeException('Unable to open account encryption key.');
        try {
            if (!flock($handle, LOCK_EX)) throw new \RuntimeException('Unable to lock account encryption key.');
            rewind($handle);
            $key = stream_get_contents($handle);
            if ($key === '') {
                $key = random_bytes(32);
                rewind($handle);
                if (fwrite($handle, $key) !== 32 || !fflush($handle)) throw new \RuntimeException('Unable to persist account encryption key.');
                @chmod($path, 0600);
            }
            if (!is_string($key) || strlen($key) !== 32) throw new \RuntimeException('Account encryption key is invalid.');
            flock($handle, LOCK_UN);
            return $key;
        } finally { fclose($handle); }
    }

    public static function encrypt(string $userId, string $plaintext): string
    {
        $nonce = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, 'private-ai-account-v1:' . $userId, 16);
        if (!is_string($cipher) || strlen($tag) !== 16) throw new \RuntimeException('Unable to encrypt account credential.');
        return 'v1:' . base64_encode($nonce . $tag . $cipher);
    }

    public static function decrypt(string $userId, string $stored): string
    {
        if (!str_starts_with($stored, 'v1:')) throw new \RuntimeException('Account credential format is invalid.');
        $bytes = base64_decode(substr($stored, 3), true);
        if (!is_string($bytes) || strlen($bytes) < 29) throw new \RuntimeException('Account credential is invalid.');
        $plain = openssl_decrypt(substr($bytes,28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
            substr($bytes,0,12), substr($bytes,12,16), 'private-ai-account-v1:' . $userId);
        if (!is_string($plain)) throw new \RuntimeException('Account credential cannot be decrypted.');
        return $plain;
    }
}
