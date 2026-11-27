<?php

namespace App\Enums;

/**
 * What the webhook handler did with a (new) payment notification.
 */
enum PaymentOutcome: string
{
    case Applied = 'applied';                         // order marked paid
    case IgnoredFailedPayment = 'ignored_failed';     // provider reported a failed charge
    case IgnoredOrderNotPending = 'ignored_not_pending'; // order already paid / cancelled / shipped
    case IgnoredAmountMismatch = 'ignored_amount_mismatch';
}
