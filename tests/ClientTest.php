<?php

namespace MsAlfaBank\Tests;

use modX;
use MsAlfaBank\Client;
use PHPUnit\Framework\TestCase;

/**
 * Клиент без сети: что попадает в отладочный журнал и защита от http.
 * Сам запрос (curl) проверяется на стенде.
 */
class ClientTest extends TestCase
{
    public function testBodyForLogKeepsOnlyStateFields(): void
    {
        $body = [
            'errorCode' => '0',
            'orderStatus' => 2,
            'amount' => 630000,
            'currency' => '643',
            'paymentAmountInfo' => ['depositedAmount' => 630000],
            'cardAuthInfo' => ['pan' => '411111**1111', 'cardholderName' => 'IVAN IVANOV'],
            'payerData' => ['email' => 'buyer@example.test'],
            'ip' => '10.0.0.1',
            'bindingInfo' => ['bindingId' => 'b-1'],
        ];

        $this->assertSame([
            'errorCode' => '0',
            'orderStatus' => 2,
            'amount' => 630000,
            'currency' => '643',
            'paymentAmountInfo' => ['depositedAmount' => 630000],
        ], Client::bodyForLog($body));
    }

    /**
     * Настоящий curl на закрытый порт: ошибка соединения, а в отладочном журнале — метод
     * и параметры без логина и пароля, вместо ответа — текст ошибки.
     */
    public function testUnreachableGatewayAndDebugLogWithoutCredentials(): void
    {
        $modx = new modX();
        $client = new Client($modx, 'https://127.0.0.1:1/payment/rest/', 'login-api', 'secret-pass', true);

        $result = $client->request('getOrderStatusExtended.do', ['orderId' => 'md-1']);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['httpCode']);
        $this->assertSame([], $result['body']);
        $this->assertStringStartsWith('curl: ', $result['error']);
        $this->assertCount(1, $modx->logs);
        $this->assertStringContainsString('debug: getOrderStatusExtended.do', $modx->logs[0]);
        $this->assertStringContainsString('"orderId":"md-1"', $modx->logs[0]);
        $this->assertStringContainsString('curl: ', $modx->logs[0]);
        $this->assertStringNotContainsString('login-api', $modx->logs[0]);
        $this->assertStringNotContainsString('secret-pass', $modx->logs[0]);
    }

    public function testDebugIsOffByDefault(): void
    {
        $modx = new modX();
        $client = new Client($modx, 'https://127.0.0.1:1/payment/rest', 'login-api', 'secret-pass');

        $this->assertFalse($client->request('register.do', [])['ok']);
        $this->assertSame([], $modx->logs);
    }

    public function testHttpUrlIsRefusedWithoutRequest(): void
    {
        $modx = new modX();
        $client = new Client($modx, 'http://alfa.test/rest', 'login-api', 'secret', true);

        $result = $client->request('register.do', ['amount' => 1]);

        $this->assertSame(['ok' => false, 'httpCode' => 0, 'body' => [], 'error' => 'адрес шлюза не https'], $result);
        $this->assertSame([], $modx->logs);
    }
}
