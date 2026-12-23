<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu took money for this order, but not the amount or currency it asked for.
 *
 * Nothing is delivered for it. A payment made on the hosted page is recorded as
 * failed; a charge against a stored card stays pending, so it is not charged
 * again. Fiuu holds the money: the payload says how much, for the listener to
 * refund or resolve.
 */
class PaymentMismatched
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public Transaction $transaction, public array $payload)
    {
    }
}
