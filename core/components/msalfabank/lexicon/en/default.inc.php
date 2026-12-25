<?php

$_lang['msalfabank'] = 'Alfa-Bank';
$_lang['msalfabank_delivery'] = 'Delivery';

$_lang['msalfabank_err_order_status'] = 'The order cannot be paid in its current status.';
$_lang['msalfabank_err_register'] = 'Could not proceed to payment. Please try again or choose another payment method.';
$_lang['msalfabank_err_payment_nf'] = 'The Alfa-Bank payment for this order was not found.';
$_lang['msalfabank_err_already_paid'] = 'The order is already paid, the bank is confirming the payment. '
    . 'Please refresh the page in a minute.';
$_lang['msalfabank_err_refund_amount'] = 'The refund amount must be positive and not exceed the remaining payment.';
$_lang['msalfabank_err_deposit_amount'] = 'The capture amount cannot be negative or exceed the payment amount.';
$_lang['msalfabank_err_max_amount'] = 'This payment method is available for orders up to [[+max]] RUB. '
    . 'Please choose another payment method.';
$_lang['msalfabank_err_needs_review'] = 'A payment for this order has already been received and is being reviewed '
    . 'by a manager. We will contact you, there is no need to pay again.';
$_lang['msalfabank_err_previous_open'] = 'The previous payment link is still active and the bank has not confirmed '
    . 'closing it. Please try again in a minute.';
$_lang['msalfabank_err_in_progress'] = 'A payment for this order is in progress. Please wait for the result.';
$_lang['msalfabank_err_busy'] = 'A payment for this order is being processed. Please try again in a minute.';
$_lang['msalfabank_err_bank'] = 'Alfa-Bank did not respond. Please try again later.';
$_lang['msalfabank_err_refund_synced'] = 'The bank has already made a refund the site did not know about: '
    . '[[+refunded]] refunded in total. It has been recorded, no new refund was made. Repeat if another '
    . 'refund is needed.';
$_lang['msalfabank_err_refund_unknown'] = 'The bank did not confirm the refund and did not answer the check. '
    . 'Check the refund in the bank account before repeating.';
