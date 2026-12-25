<?php

namespace MsAlfaBank;

/**
 * Проверка контрольной суммы callback-уведомления Альфа-Банка.
 *
 * Строка для подписи — пары «имя;значение;» всех параметров уведомления, кроме checksum
 * и sign_alias, по алфавиту имён. Симметричная подпись — HMAC-SHA256 общим ключом,
 * асимметричная — RSA открытым ключом банка; checksum приходит в hex, регистр не важен.
 * Хэш RSA зависит от ключевой пары банка, а sign_alias в примерах банка ему не соответствует,
 * поэтому проверяются SHA-512 и SHA-256.
 */
class Signature
{
    /** @var string */
    private $secret;
    /** @var string */
    private $publicKey;

    /**
     * @param string $secret ключ HMAC; если задан, используется он
     * @param string $publicKey открытый ключ RSA в PEM
     */
    public function __construct(string $secret, string $publicKey)
    {
        $this->secret = trim($secret);
        $this->publicKey = trim($publicKey);
    }

    public function isConfigured(): bool
    {
        return $this->secret !== '' || $this->publicKey !== '';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function verify(array $params): bool
    {
        if (!$this->isConfigured() || array_filter($params, 'is_array')) {
            return false;
        }
        $checksum = strtolower((string)($params['checksum'] ?? ''));
        if ($checksum === '') {
            return false;
        }
        $data = $this->buildData($params);

        if ($this->secret !== '') {
            return hash_equals(hash_hmac('sha256', $data, $this->secret), $checksum);
        }

        if (!ctype_xdigit($checksum) || strlen($checksum) % 2 !== 0) {
            return false;
        }
        $signature = (string)hex2bin($checksum);
        foreach ([OPENSSL_ALGO_SHA512, OPENSSL_ALGO_SHA256] as $algorithm) {
            if (openssl_verify($data, $signature, $this->publicKey, $algorithm) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildData(array $params): string
    {
        unset($params['checksum'], $params['sign_alias']);
        ksort($params, SORT_STRING);
        $data = '';
        foreach ($params as $name => $value) {
            $data .= $name . ';' . $value . ';';
        }

        return $data;
    }
}
