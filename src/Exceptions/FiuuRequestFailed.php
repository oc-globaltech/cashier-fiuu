<?php

namespace OcGlobalTech\CashierFiuu\Exceptions;

use Exception;

class FiuuRequestFailed extends Exception
{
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

    public static function unreadable(string $body): static
    {
        // An error page is as good as no answer; an empty one is what Fiuu says
        // when it has nothing on the payment.
        return new static("Fiuu returned an unreadable response: {$body}", trim($body) === '' ? 0 : 502);
    }
}
