<?php

namespace MsAlfaBank\Tests;

use MsAlfaBank\Signature;
use PHPUnit\Framework\TestCase;

/**
 * Проверка подписи callback-уведомлений без MODX.
 * RSA — пример из инструкции банка «Callback-уведомления», раздел 5.4;
 * HMAC — строка из раздела 4 (пары по алфавиту имён).
 */
class SignatureTest extends TestCase
{
    private const RSA_PUBLIC_KEY = <<<PEM
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAwtuGKbQ4WmfdV1gjWWys
5jyHKTWXnxX3zVa5/Cx5aKwJpOsjrXnHh6l8bOPQ6Sgj3iSeKJ9plZ3i7rPjkfmw
qUOJ1eLU5NvGkVjOgyi11aUKgEKwS5Iq5HZvXmPLzu+U22EUCTQwjBqnE/Wf0hnI
wYABDgc0fJeJJAHYHMBcJXTuxF8DmDf4DpbLrQ2bpGaCPKcX+04POS4zVLVCHF6N
6gYtM7U2QXYcTMTGsAvmIqSj1vddGwvNGeeUVoPbo6enMBbvZgjN5p6j3ItTziMb
Vba3m/u7bU1dOG2/79UpGAGR10qEFHiOqS6WpO7CuIR2tL9EznXRc7D9JZKwGfoY
/QIDAQAB
-----END PUBLIC KEY-----
PEM;

    private const HMAC_KEY = 'yourSecretToken';

    public function testRsaBankExample(): void
    {
        $this->assertTrue($this->rsa()->verify($this->rsaParams()));
    }

    public function testRsaChangedAmount(): void
    {
        $this->assertFalse($this->rsa()->verify(['amount' => '1'] + $this->rsaParams()));
    }

    public function testRsaWithoutChecksum(): void
    {
        $this->assertFalse($this->rsa()->verify(array_diff_key($this->rsaParams(), ['checksum' => 0])));
    }

    public function testRsaChecksumNotHex(): void
    {
        $this->assertFalse($this->rsa()->verify(['checksum' => 'xyz'] + $this->rsaParams()));
    }

    public function testHmacValid(): void
    {
        $this->assertTrue($this->hmac()->verify($this->hmacParams()));
    }

    public function testHmacLowercaseChecksum(): void
    {
        $params = $this->hmacParams();
        $params['checksum'] = strtolower($params['checksum']);

        $this->assertTrue($this->hmac()->verify($params));
    }

    public function testHmacChangedStatus(): void
    {
        $this->assertFalse($this->hmac()->verify(['status' => '0'] + $this->hmacParams()));
    }

    public function testHmacOtherKey(): void
    {
        $this->assertFalse((new Signature('other', ''))->verify($this->hmacParams()));
    }

    public function testArrayParameterRejected(): void
    {
        $this->assertFalse($this->hmac()->verify(['extra' => ['x']] + $this->hmacParams()));
    }

    public function testWithoutKeys(): void
    {
        $signature = new Signature('', '');

        $this->assertFalse($signature->isConfigured());
        $this->assertFalse($signature->verify($this->hmacParams()));
    }

    /** Ключи из настроек часто вставляют с пробелом или переводом строки */
    public function testKeysAreTrimmed(): void
    {
        $this->assertTrue((new Signature(' ' . self::HMAC_KEY . "\n", ''))->verify($this->hmacParams()));
        $this->assertFalse((new Signature(" \n", "  \n"))->isConfigured());
        $this->assertTrue((new Signature('', "\n" . self::RSA_PUBLIC_KEY . "\n"))->verify($this->rsaParams()));
    }

    public function testRsaChecksumOddLength(): void
    {
        $this->assertFalse($this->rsa()->verify(['checksum' => 'abc'] + $this->rsaParams()));
    }

    private function rsa(): Signature
    {
        return new Signature('', self::RSA_PUBLIC_KEY);
    }

    private function hmac(): Signature
    {
        return new Signature(self::HMAC_KEY, '');
    }

    /**
     * @return array<string, string>
     */
    private function rsaParams(): array
    {
        return [
            'amount' => '35000099',
            'mdOrder' => '12b59da8-f68f-7c8d-12b5-9da8000826ea',
            'operation' => 'deposited',
            'status' => '1',
            'sign_alias' => 'SHA-512 with RSA',
            'checksum' => '9524FD765FB1BABFB1F42E4BC6EF5A4B07BAA3F9C809098ACBB462618A9327539F975FEDB4CF6EC1556F'
                . 'F88BA74774342AF4F5B51BA63903BE9647C670EBD962467282955BD1D57B16935C956864526810870CD32'
                . '967845EBABE1C6565C03F94FF66907CEDB54669A1C74AC1AD6E39B67FA7EF6D305A007A474F03B80FD6C9'
                . '65656BEAA74E09BB1189F4B32E622C903DC52843C454B7ACF76D6F76324C27767DE2FF6E7217716C19C53'
                . '0CA7551DB58268CC815638C30F3BCA3270E1FD44F63C14974B108E65C20638ECE2F2D752F32742FFC5077'
                . '415102706FA5235D310D4948A780B08D1B75C8983F22F211DFCBF14435F262ADDA6A97BFEB6D332C3D510'
                . '10B',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function hmacParams(): array
    {
        return [
            'mdOrder' => '3ff6962a-7dcc-4283-ab50-a6d7dd3386fe',
            'orderNumber' => '10747',
            'operation' => 'deposited',
            'status' => '1',
            'amount' => '123456',
            'checksum' => strtoupper(hash_hmac(
                'sha256',
                'amount;123456;mdOrder;3ff6962a-7dcc-4283-ab50-a6d7dd3386fe;operation;deposited;'
                . 'orderNumber;10747;status;1;',
                self::HMAC_KEY
            )),
        ];
    }
}
