<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu took the money for a payment already recorded as failed.
 *
 * If $renewed is true it was a renewal, and it has paid for the period it was
 * meant for: do not refund it. Otherwise nothing was delivered, no card is
 * stored and no subscription moved, and the listener decides whether to refund
 * it or deliver after all.
 */
class PaymentPaidLate
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $card  pass it to Transaction::storeToken()
     */
    public function __construct(public Transaction $transaction, public array $card = [], public bool $renewed = false)
    {
    }
}
