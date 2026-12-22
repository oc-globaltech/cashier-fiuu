<?php

namespace OcGlobalTech\CashierFiuu\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu took the money for a payment already recorded as failed.
 *
 * Nothing was delivered for it: no card is stored and no subscription moves.
 * The listener decides whether to refund it or deliver after all. Fiuu hands
 * the card over only once, so $card is the listener's one chance to store it.
 */
class PaymentPaidLate
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $card  pass it to Transaction::storeToken()
     */
    public function __construct(public Transaction $transaction, public array $card = [])
    {
    }
}
