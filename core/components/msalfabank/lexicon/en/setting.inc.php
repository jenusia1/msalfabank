<?php

$_lang['area_msalfabank_connection'] = 'Connection';
$_lang['area_msalfabank_payment'] = 'Payment';
$_lang['area_msalfabank_notification'] = 'Notifications';
$_lang['area_msalfabank_receipt'] = 'Receipt via bank cash register';
$_lang['area_msalfabank_debug'] = 'Debug';
$_lang['area_msalfabank_extension'] = 'Extension';

$_lang['setting_msalfabank_service_class'] = 'Service class';
$_lang['setting_msalfabank_service_class_desc'] = 'MsAlfaBank\Service or its subclass with site logic '
    . '(fully qualified class name).';
$_lang['setting_msalfabank_service_file'] = 'Service class file';
$_lang['setting_msalfabank_service_file_desc'] = 'Path to the subclass file; {core_path}, {base_path}, '
    . '{assets_path} are allowed. Empty — the class is loaded by an autoloader.';

$_lang['setting_msalfabank_login'] = 'API login';
$_lang['setting_msalfabank_login_desc'] = 'Merchant login ending with -api. '
    . 'Use the test login for the test environment.';
$_lang['setting_msalfabank_password'] = 'API password';
$_lang['setting_msalfabank_password_desc'] = 'Password of the -api login.';
$_lang['setting_msalfabank_gateway_url'] = 'Gateway URL';
$_lang['setting_msalfabank_gateway_url_desc'] = 'REST gateway. '
    . 'Production: r-login — https://payment.alfabank.ru/payment/rest/, '
    . 'login without prefix — https://pay.alfabank.ru/payment/rest/. '
    . 'Test — https://alfa.rbsuat.com/payment/rest/.';

$_lang['setting_msalfabank_two_stage'] = 'Two-stage payment';
$_lang['setting_msalfabank_two_stage_desc'] = 'Hold the amount and capture it later (registerPreAuth.do). '
    . 'Must be enabled by the bank for the merchant.';
$_lang['setting_msalfabank_session_timeout'] = 'Payment time, seconds';
$_lang['setting_msalfabank_session_timeout_desc'] = 'Lifetime of the bank payment page link.';
$_lang['setting_msalfabank_reuse_payment_url'] = 'Reopen the previous link';
$_lang['setting_msalfabank_reuse_payment_url_desc'] = 'Off — every payment attempt registers the order '
    . 'in the bank anew. On — the previous attempt link is opened if it is alive, the amount is the same '
    . 'and the bank confirms the order is neither paid nor declined (one extra bank request).';
$_lang['setting_msalfabank_max_amount'] = 'Maximum order amount, RUB';
$_lang['setting_msalfabank_max_amount_desc'] = 'A more expensive order is not registered in the bank; '
    . 'the customer is asked to choose another payment method. For example, the Podeli limit. 0 — no limit.';
$_lang['setting_msalfabank_payable_statuses'] = 'Payable statuses';
$_lang['setting_msalfabank_payable_statuses_desc'] = 'Comma-separated order status IDs '
    . 'in which the order can be paid.';
$_lang['setting_msalfabank_page_success'] = 'Successful payment page';
$_lang['setting_msalfabank_page_success_desc'] = 'Resource ID; ?msorder=<order ID> is appended. '
    . 'Empty — home page.';
$_lang['setting_msalfabank_page_fail'] = 'Failed payment page';
$_lang['setting_msalfabank_page_fail_desc'] = 'Resource ID; ?msorder=<order ID> is appended. '
    . 'Empty — home page.';

$_lang['setting_msalfabank_dynamic_callback'] = 'Notification URL in the order';
$_lang['setting_msalfabank_dynamic_callback_desc'] = 'Send the notification.php URL with every order '
    . '(dynamicCallbackUrl). Requires the “Dynamic” callback type for the merchant. '
    . 'Off — the bank sets the URL in its back office.';
$_lang['setting_msalfabank_callback_secret'] = 'Notification signature key (HMAC)';
$_lang['setting_msalfabank_callback_secret_desc'] = 'Symmetric callback checksum key issued by bank support. '
    . 'Without a signature key (this or the RSA public key) notifications do not change order status.';
$_lang['setting_msalfabank_callback_public_key'] = 'Notification signature public key (RSA)';
$_lang['setting_msalfabank_callback_public_key_desc'] = 'PEM public key if the bank signs notifications '
    . 'asymmetrically. Used when the HMAC key is empty.';
$_lang['setting_msalfabank_status_paid'] = 'Status after payment';
$_lang['setting_msalfabank_status_paid_desc'] = 'Order status ID after successful payment '
    . '(or hold for two-stage).';
$_lang['setting_msalfabank_status_canceled'] = 'Status after payment reversal';
$_lang['setting_msalfabank_status_canceled_desc'] = 'Order status ID after the bank reverses the payment. '
    . 'Empty — status is not changed.';

$_lang['setting_msalfabank_send_cart'] = 'Send cart';
$_lang['setting_msalfabank_send_cart_desc'] = 'Cart for the receipt of the cash register connected '
    . 'in the bank back office. Do not enable if the site sends receipts itself: there will be two receipts.';
$_lang['setting_msalfabank_tax_system'] = 'Tax system';
$_lang['setting_msalfabank_tax_system_desc'] = '0 — general, 1 — simplified (income), '
    . '2 — simplified (income minus expenses), 3 — imputed income, 4 — agricultural, 5 — patent.';
$_lang['setting_msalfabank_vat'] = 'VAT rate';
$_lang['setting_msalfabank_vat_desc'] = 'Bank taxType code: 0 — no VAT, 1 — 0%, 2 — 10%, 4 — 10/110, '
    . '6 — 20%, 7 — 20/120, 10 — 5%, 11 — 5/105, 12 — 7%, 13 — 7/107, 14 — 22%, 15 — 22/122.';
$_lang['setting_msalfabank_payment_method'] = 'Payment method';
$_lang['setting_msalfabank_payment_method_desc'] = '1 — full prepayment, 2 — partial prepayment, '
    . '3 — advance, 4 — full payment.';
$_lang['setting_msalfabank_payment_object'] = 'Payment object for goods';
$_lang['setting_msalfabank_payment_object_desc'] = '1 — goods, 2 — excisable goods, 3 — work, '
    . '4 — service. Delivery is always sent as a service.';
$_lang['setting_msalfabank_measure'] = 'Quantity measure';
$_lang['setting_msalfabank_measure_desc'] = 'FFD 1.2 — measure code (0 — pieces), FFD 1.05 — text ("pcs").';

$_lang['setting_msalfabank_debug'] = 'Verbose log';
$_lang['setting_msalfabank_debug_desc'] = 'Log bank requests (without password) '
    . 'and notification handling to the MODX log.';
