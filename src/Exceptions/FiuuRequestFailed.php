<?php

namespace OcGlobalTech\CashierFiuu\Exceptions;

use Exception;
use OcGlobalTech\CashierFiuu\Transaction;

class FiuuRequestFailed extends Exception
{
    /** The charge that is still waiting for an answer, if that is the problem. */
    public ?Transaction $transaction = null;

    public static function status(int $status, string $body): static
    {
        return new static("Fiuu returned HTTP {$status}: {$body}", $status);
    }

    public static function unverifiable(string $orderId): static
    {
        return new static("The result Fiuu returned for order {$orderId} did not carry a valid signature.");
    }

    public static function unconfirmed(string $orderId): static
    {
        return new static("Fiuu reported order {$orderId} paid, but did not confirm it when asked.");
    }

    public static function unanswered(Transaction $transaction, ?\Throwable $previous = null): self
    {
        $exception = new self("Fiuu has not said whether order {$transaction->order_id} was charged. Settle it before charging the same amount again.", 0, $previous);
        $exception->transaction = $transaction;

        return $exception;
    }

    public static function unreadable(string $body): static
    {
        // An error page is as good as no answer; an empty one is what Fiuu says
        // when it has nothing on the payment.
        return new static("Fiuu returned an unreadable response: {$body}", trim($body) === '' ? 0 : 502);
    }
}
