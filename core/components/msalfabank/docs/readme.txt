msAlfaBank — интернет-эквайринг Альфа-Банка для miniShop2

Покупатель после оформления заказа уходит на платёжную страницу банка. Набор способов оплаты
на ней (карта, СБП, «Подели», Alfa Pay) задаётся в личном кабинете банка: «Конструктор
платёжной страницы» → «Платёжные методы». Статус заказа меняет callback-уведомление банка.

Требования
- MODX 2.8, PHP 7.4+, miniShop2 2.9 (установить до msAlfaBank).
- Корневой сертификат УЦ Минцифры в системном хранилище сервера: им подписаны шлюзы банка.
- HTTPS сайта с сертификатом доверенного УЦ: банк не шлёт уведомления на самоподписанный.

Подключение
1. Установить пакет. Он создаёт настройки msalfabank_*, таблицу msalfabank_payments
   и регистрирует обработчик оплаты в miniShop2.
2. Настройки (пространство имён msalfabank): логин -api, пароль, адрес шлюза
   (тест — https://alfa.rbsuat.com/payment/rest/; прод r-логина — https://payment.alfabank.ru/payment/rest/,
   логина без префикса — https://pay.alfabank.ru/payment/rest/), страницы успешной и неуспешной оплаты.
3. Способ оплаты miniShop2: класс-обработчик msAlfaBankPaymentHandler, привязка к доставкам.
4. Письмо в acquiring@alfabank.ru: включить callback-уведомления с контрольной суммой
   (операции deposited, approved, reversed, refunded, declinedByTimeout), адрес
   https://<сайт>/assets/components/msalfabank/notification.php, выдать ключ подписи.
   Ключ — в msalfabank_callback_secret (HMAC) или msalfabank_callback_public_key (RSA).
   Без ключа уведомления статус заказа не меняют.

Чек
По умолчанию корзина в банк не передаётся: чек отправляет сайт. Если чек пробивает касса,
подключённая в личном кабинете банка, — включить msalfabank_send_cart и заполнить настройки чека.

Возврат, отмена, списание холда
Методы сервиса для кода сайта:
  require_once MODX_CORE_PATH . 'components/msalfabank/vendor/autoload.php';
  $msAlfaBank = MsAlfaBank\Service::getInstance($modx);
  $msAlfaBank->refund($order, $amountKopecks, $refundItems);
  $msAlfaBank->reverse($order);
  $msAlfaBank->deposit($order, $amountKopecks);
Каждый возвращает ['ok' => bool, 'error' => string]. getInstance() учитывает свой класс сайта.
Операции одного заказа выполняются по очереди; заказ занят — msalfabank_err_busy, повторить позже.
Возвращать можно частями; сумма возврата хранится в msalfabank_payments.refunded_amount.
Перед возвратом пакет сверяет с банком сумму прошлых возвратов. Если банк уже вернул больше,
чем знал сайт (например, прошлый запрос оборвался), сумма учитывается, а новый возврат
не делается — msalfabank_err_refund_synced: проверить и при необходимости повторить.
Банк не ответил, прошёл ли возврат, — msalfabank_err_refund_unknown: сверить с кабинетом банка.
Двухстадийная оплата (msalfabank_two_stage): после оплаты сумма только заблокирована (статус
попытки held), заказ не меняется. deposit() списывает её целиком или частью (amount в копейках,
0 — всё), после этого заказ становится «оплачен». reverse() снимает блокировку.

Как учитывается оплата
Уведомление об оплате пакет проверяет встречным запросом в банк (getOrderStatusExtended.do):
деньги списаны, сумма и валюта сходятся. Уведомления, выдача ссылки и операции менеджера
по одному заказу выполняются по очереди (блокировка заказа в MySQL, GET_LOCK).
Заказ становится оплаченным, только если он ждёт оплаты (msalfabank_payable_statuses),
оплачено не меньше суммы заказа и заказ не провела другая оплата Альфы (провела первая пришедшая).
Всё остальное — ошибка в журнале MODX с префиксом [msAlfaBank]; заказ не меняется.
Если статус заказа не сменился или банк ещё не подтвердил списание, банк получает FAIL
и повторяет уведомление.
Статусы попытки в msalfabank_payments: registered, held (двухстадийная: сумма заблокирована,
ждёт списания), paid, declined, reversed, refunded, partially_refunded, attention (банк
подтвердил другую сумму или валюту — сверить с кабинетом).
Поле settled — что оплата сделала с заказом: set_paid (провела), duplicate, already_paid,
underpaid, wrong_status, legacy (проведена до 1.0.0-beta4); пусто — ещё не решено.
Пока по заказу есть оплата attention или оплата меньше суммы заказа, новая ссылка
на оплату не выдаётся: покупатель видит просьбу дождаться менеджера. При холде (held)
и если прежняя форма уже оплачена — сообщение, что заказ уже оплачен; оплату прежней формы
пакет при этом зачисляет сразу, не дожидаясь уведомления.

Расширение
1. Свой класс сервиса: наследник MsAlfaBank\Service. Настройки: msalfabank_service_class —
   полное имя класса, msalfabank_service_file — путь к его файлу (пусто, если класс
   загружает автозагрузчик сайта). Методы protected: makeOrderNumber, getRegisterParams,
   getReturnUrl, getOrderBundle, makeCartItem, getCustomerDetails, acceptPayment, settleOrder,
   markReversed, changeStatus и др. Доступ к БД — в protected-методах раздела «Хранение»
   (attempts, savePayment, setStatus, markSettled, storeRefund, lockOrder…): их можно заменить,
   не трогая логику. Пример — файл {core_path}components/mysite/alfabank.php:
     class MySiteAlfaBank extends \MsAlfaBank\Service
     {
         protected function getReturnUrl(msOrder $order, string $pageSetting): string { ... }
     }
   Автозагрузчик msAlfaBank к этому моменту уже подключён: файл наследника загружает
   MsAlfaBank\Service::getInstance().
2. Свой обработчик оплаты: наследник msAlfaBankPaymentHandler, зарегистрировать
   $miniShop2->addService('payment', 'MyHandler', '<путь к файлу>') и указать у способа оплаты.
3. События (плагины):
   - msAlfaBankOnBeforeRegister — перед регистрацией заказа в банке. Параметры: order (msOrder),
     params (запрос register.do). Изменить запрос: $modx->event->returnedValues['params'] = $params;
     запретить оплату: $modx->event->output('Текст для покупателя');
   - msAlfaBankOnPaymentStatus — после смены статуса оплаты и статуса заказа. Параметры:
     payment (msAlfaBankPayment), order (msOrder), status — статус попытки (held, paid,
     declined, reversed, refunded, partially_refunded, attention) или решение по заказу после оплаты:
     duplicate (заказ уже провела другая оплата Альфы), already_paid (заказ уже «оплачен»
     другим способом), underpaid (оплачено меньше суммы заказа), wrong_status (заказ не ждёт
     оплаты). Для них статус заказа не меняется, деньги нужно вернуть или сверить — событие
     удобно для задачи менеджеру. Каждое решение приходит один раз.

«Подели»
Кнопка «Подели» появляется на платёжной странице банка, если сервис подключён к мерчанту.
По требованию банка сначала подключается обычный эквайринг и проводится одна реальная оплата,
после этого в «Конструкторе платёжной страницы» можно оставить только «Подели».
Тестовой среды для «Подели» у банка нет.
