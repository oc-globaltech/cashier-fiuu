<?php

namespace OcGlobalTech\CashierFiuu\Concerns;

use Illuminate\Support\Arr;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Checkout;
use Illuminate\Http\Client\ConnectionException;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Exceptions\InvalidPaymentMethod;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

trait PerformsCharges
{
    /**
     * Charge the stored card token for a one-off amount, in minor units.
     *
     * Fiuu answers a merchant initiated charge asynchronously, so the returned
     * transaction stays pending until the callback confirms or refuses it.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidPaymentMethod
     * @throws FiuuRequestFailed when Fiuu gave no answer, now or to an earlier charge like this one
     */
    public function charge(int $amount, array $options = []): Transaction
    {
        if (! $this->hasFiuuToken()) {
            throw InvalidPaymentMethod::notFound($this);
        }

        $currency = strtoupper($options['currency'] ?? config('cashier-fiuu.currency'));

        Subscription::guardAgainstMinimum($amount, $currency);

        $fiuu = app(Fiuu::class);
        $fiuu->ensureCanCharge();

        $transaction = $this->getConnection()->transaction(function () use ($amount, $currency, $options): Transaction {
            // Two attempts at once must not both find nothing unanswered.
            $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->first();

            // An order ID of the caller's own is unique, so it cannot repeat.
            if (! isset($options['order_id']) && $unanswered = $this->unansweredCharge($amount, $currency)) {
                throw FiuuRequestFailed::unanswered($unanswered);
            }

            /** @var Transaction $transaction */
            $transaction = $this->transactions()->create([
                'order_id' => $options['order_id'] ?? Cashier::orderId($this, 'chg'),
                'type' => Transaction::TYPE_CHARGE,
                'status' => Transaction::STATUS_PENDING,
                'amount' => $amount,
                'currency' => $currency,
            ]);

            return $transaction;
        });

        $records = [[
            'token' => $this->fiuu_token,
            'order_id' => $transaction->order_id,
            'currency' => $currency,
            'amount' => $fiuu->formatAmount($amount),
            'name' => $this->fiuuName(),
            'email' => $this->fiuuEmail(),
            'mobile' => $this->fiuuPhone(),
            'description' => $options['description'] ?? config('app.name'),
            'customer_id' => (string) $this->getKey(),
        ]];

        try {
            $result = $fiuu->recurring($records)[0] ?? [];
        } catch (ConnectionException|FiuuRequestFailed $e) {
            throw FiuuRequestFailed::unanswered($transaction, $e);
        }

        // Neither yes nor no, so Fiuu may have taken it.
        if (! isset($result['status'])) {
            throw FiuuRequestFailed::unanswered($transaction);
        }

        if ($result['status'] !== 'accepted') {
            $transaction->markAsFailed($result, $result['reason'] ?? 'Fiuu did not accept the charge.');

            event(new \OcGlobalTech\CashierFiuu\Events\PaymentFailed($transaction));

            return $transaction;
        }

        $transaction->forceFill([
            'fiuu_id' => $result['tranID'] ?? null,
            'payload' => $result,
        ])->save();

        return $transaction;
    }

    /**
     * A charge like this one that Fiuu never answered, and may have taken.
     */
    protected function unansweredCharge(int $amount, string $currency): ?Transaction
    {
        /** @var Transaction|null $unanswered */
        $unanswered = $this->transactions()
            ->unanswered()
            ->where('type', Transaction::TYPE_CHARGE)
            ->where('amount', $amount)
            ->where('currency', $currency)
            ->first();

        return $unanswered;
    }

    /**
     * Send the customer to Fiuu's hosted payment page for a one-off amount.
     *
     * This is also how a card first gets tokenized: a successful payment here
     * returns the token that every later merchant initiated charge needs.
     *
     * @param  array<string, mixed>  $options
     */
    public function checkout(int $amount, array $options = []): Checkout
    {
        $currency = strtoupper($options['currency'] ?? config('cashier-fiuu.currency'));

        Subscription::guardAgainstMinimum($amount, $currency);

        $transaction = $this->transactions()->create([
            'order_id' => $options['order_id'] ?? Cashier::orderId($this, 'chk'),
            'type' => ($options['tcctype'] ?? null) === 'AUTH'
                ? Transaction::TYPE_AUTHORIZATION
                : Transaction::TYPE_CHECKOUT,
            'status' => Transaction::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
        ]);

        return Checkout::make($this, $transaction, Arr::except($options, ['currency', 'order_id', 'channel']))
            ->channel($options['channel'] ?? config('cashier-fiuu.channel'));
    }

    /**
     * Hold an amount on a customer's card without taking it.
     *
     * The transaction is recorded as an authorization, not a payment, and
     * becomes one when you capture it.
     *
     * @param  array<string, mixed>  $options
     */
    public function authorize(int $amount, array $options = []): Checkout
    {
        return $this->checkout($amount, $options + ['tcctype' => 'AUTH'])->authorizeOnly();
    }

    /**
     * Refund one of this billable's transactions.
     */
    public function refund(string $orderId, ?int $amount = null): Transaction
    {
        $transaction = $this->findTransaction($orderId);

        if (! $transaction) {
            throw new \InvalidArgumentException("No transaction found for order [{$orderId}].");
        }

        return $transaction->refund($amount);
    }
}
