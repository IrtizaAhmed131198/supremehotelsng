<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class OfflineUserCipher
{
    private function privateKey(): string
    {
        $path = config('offline.user_key_path', storage_path('app/offline-users.pem'));
        $lock = fopen($path.'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new \RuntimeException('Unable to prepare offline user encryption.');
        try {
            if (!is_file($path)) {
                $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => config_path('offline-openssl.cnf')];
                $key = openssl_pkey_new($options);
                if (!$key || !openssl_pkey_export($key, $pem, null, $options) || file_put_contents($path, $pem, LOCK_EX) === false) {
                    throw new \RuntimeException('Unable to create offline user encryption key.');
                }
                chmod($path, 0600);
            }
            return file_get_contents($path);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    public function publicKey(): string
    {
        return openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey()))['key'];
    }

    public function decrypt(array $envelope): array
    {
        $decode = fn ($key) => base64_decode($envelope[$key] ?? '', true);
        $wrapped = $decode('key'); $iv = $decode('iv'); $body = $decode('body');
        if (!$wrapped || !$iv || strlen($iv) !== 12 || !$body || strlen($body) < 17 || strlen($body) > 131072 ||
            !openssl_private_decrypt($wrapped, $key, $this->privateKey(), OPENSSL_PKCS1_OAEP_PADDING)) {
            throw ValidationException::withMessages(['form' => 'Unable to decrypt this offline form. Keep the server encryption key and retry.']);
        }
        $plain = openssl_decrypt(substr($body, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, substr($body, -16));
        $data = $plain === false ? null : json_decode($plain, true);
        if (!is_array($data)) throw ValidationException::withMessages(['form' => 'The encrypted offline form is invalid.']);
        return $data;
    }
}
