<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu reported a failure for a payment already paid, which stays paid.
 *
 * It may be a chargeback, a reversal, or a late notice for another attempt on
 * the same order. The payload is what Fiuu sent, for the listener to judge,
 * and a repeated notice fires this again.
 */
class FailureReportedAfterPaid
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public Transaction $transaction, public array $payload)
    {
    }
}
