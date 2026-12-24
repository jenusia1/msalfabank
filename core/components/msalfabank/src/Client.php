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
     * @return array{ok: bool, httpCode: int, body: array, error: string}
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
                . " → HTTP {$httpCode} " . (is_string($raw) ? $raw : $curlError)
            );
        }

        return ['ok' => $error === '', 'httpCode' => $httpCode, 'body' => $body, 'error' => $error];
    }

    /** Параметры запроса для лога: без пароля и контактов покупателя */
    private function maskForLog(array $params): array
    {
        $params['password'] = '***';
        if (isset($params['orderBundle']['customerDetails'])) {
            $params['orderBundle']['customerDetails'] = '***';
        }

        return $params;
    }

    /**
     * @param string|bool $raw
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
            return 'ответ не JSON: ' . mb_substr($raw, 0, 200);
        }
        if (!empty($body['errorCode'])) {
            return $body['errorCode'] . ': ' . ($body['errorMessage'] ?? '');
        }

        return '';
    }
}
