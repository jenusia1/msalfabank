<?php

namespace MsAlfaBank;

use modX;

/**
 * REST-клиент платёжного шлюза Альфа-Банка: POST application/x-www-form-urlencoded,
 * ответ JSON. Вложенные параметры (orderBundle, refundItems, jsonParams) шлюз
 * принимает строкой JSON.
 *
 * Сертификаты шлюзов выпущены УЦ Минцифры: корневой сертификат должен быть в системном
 * хранилище сервера, проверка SSL не отключается.
 */
class Client
{
    private const TIMEOUT = 30;
    private const CONNECT_TIMEOUT = 10;
    /** Поля ответа банка, которые попадают в отладочный журнал */
    private const LOG_FIELDS = [
        'errorCode',
        'errorMessage',
        'orderId',
        'formUrl',
        'orderNumber',
        'orderStatus',
        'actionCode',
        'actionCodeDescription',
        'amount',
        'currency',
        'paymentAmountInfo',
    ];

    /** @var modX */
    private $modx;
    /** @var string */
    private $url;
    /** @var string */
    private $userName;
    /** @var string */
    private $password;
    /** @var bool */
    private $debug;

    /**
     * @param string $url адрес REST шлюза, например https://payment.alfabank.ru/payment/rest/
     */
    public function __construct(modX $modx, string $url, string $userName, string $password, bool $debug = false)
    {
        $this->modx = $modx;
        $this->url = rtrim($url, '/') . '/';
        $this->userName = $userName;
        $this->password = $password;
        $this->debug = $debug;
    }

    /**
     * @param string $method метод шлюза, например register.do
     * @param array<string, mixed> $params
     * @return array{ok: bool, httpCode: int, body: array<string, mixed>, error: string}
     *         ok — запрос обработан шлюзом без ошибки (errorCode 0 или отсутствует)
     */
    public function request(string $method, array $params): array
    {
        if (stripos($this->url, 'https://') !== 0) {
            /* по http логин и пароль ушли бы открытым текстом */
            return ['ok' => false, 'httpCode' => 0, 'body' => [], 'error' => 'адрес шлюза не https'];
        }
        $params = array_merge(['userName' => $this->userName, 'password' => $this->password], $params);
        $fields = [];
        foreach ($params as $key => $value) {
            $fields[$key] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
        }

        $ch = curl_init($this->url . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $body = is_string($raw) ? json_decode($raw, true) : null;
        $body = is_array($body) ? $body : [];
        $error = $this->getError($raw, $httpCode, $curlError, $body);

        if ($this->debug) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                "[msAlfaBank] debug: {$method} " . json_encode($this->maskForLog($params), JSON_UNESCAPED_UNICODE)
                . " → HTTP {$httpCode} "
                . ($body ? json_encode(self::bodyForLog($body), JSON_UNESCAPED_UNICODE) : $error)
            );
        }

        return ['ok' => $error === '', 'httpCode' => $httpCode, 'body' => $body, 'error' => $error];
    }

    /**
     * Ответ банка для лога: только поля состояния. Данные карты, плательщика и его IP банк
     * отдаёт в том же ответе — в журнал они не попадают.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function bodyForLog(array $body): array
    {
        return array_intersect_key($body, array_flip(self::LOG_FIELDS));
    }

    /**
     * Параметры запроса для лога: без логина, пароля и контактов покупателя
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function maskForLog(array $params): array
    {
        $params['userName'] = '***';
        $params['password'] = '***';
        if (isset($params['orderBundle']['customerDetails'])) {
            $params['orderBundle']['customerDetails'] = '***';
        }

        return $params;
    }

    /**
     * @param string|bool $raw
     * @param array<string, mixed> $body
     */
    private function getError($raw, int $httpCode, string $curlError, array $body): string
    {
        if ($raw === false) {
            return 'curl: ' . $curlError;
        }
        if ($httpCode !== 200) {
            return 'HTTP ' . $httpCode;
        }
        if (!$body) {
            return 'ответ не JSON: ' . mb_substr((string)$raw, 0, 200);
        }
        if (!empty($body['errorCode'])) {
            return $body['errorCode'] . ': ' . ($body['errorMessage'] ?? '');
        }

        return '';
    }
}
