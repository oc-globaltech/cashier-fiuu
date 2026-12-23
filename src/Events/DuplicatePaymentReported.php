<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu reported a second successful payment on an order already paid.
 *
 * The transaction keeps the first one. The payload's tranID is the second, which
 * nothing was delivered for, and a repeated notice fires this again.
 */
class DuplicatePaymentReported
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public Transaction $transaction, public array $payload)
    {
    }
}
