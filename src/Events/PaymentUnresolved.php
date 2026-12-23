<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * A charge against a stored card is still pending after abandon_after.
 *
 * Fiuu may have taken the money, so it is neither given up nor sent again, and
 * its subscription is not charged meanwhile. Somebody has to look it up in the
 * merchant portal and settle it. Fires once per charge.
 */
class PaymentUnresolved
{
    use Dispatchable, SerializesModels;

    public function __construct(public Transaction $transaction)
    {
    }
}
