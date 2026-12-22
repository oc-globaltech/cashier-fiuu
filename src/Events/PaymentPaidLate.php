<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu took the money for a payment already recorded as failed.
 *
 * Nothing was delivered for it: no card is stored and no subscription moves.
 * The listener decides whether to refund it or deliver after all.
 */
class PaymentPaidLate
{
    use Dispatchable, SerializesModels;

    public function __construct(public Transaction $transaction)
    {
    }
}
