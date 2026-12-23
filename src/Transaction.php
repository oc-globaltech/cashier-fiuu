<?php

namespace OcGlobalTech\CashierFiuu;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;

/**
 * A single movement of money through Fiuu.
 *
 * Fiuu has no invoice object, so this is both Cashier's charge record and its
 * invoice: one row per checkout, renewal or one-off charge.
 */
class Transaction extends Model
{
    /** A payment made on Fiuu's hosted page by the customer. */
    const TYPE_CHECKOUT = 'checkout';

    /** A merchant initiated charge against a stored card token. */
    const TYPE_RECURRING = 'recurring';

    /** A one-off charge against a stored card token. */
    const TYPE_CHARGE = 'charge';

    /** The nominal charge taken to tokenize a card before a trial. */
    const TYPE_VERIFICATION = 'verification';

    /** Money given back, recorded against the payment it came from. */
    const TYPE_REFUND = 'refund';

    /** Money held on a card but not yet taken. Capture it to take it. */
    const TYPE_AUTHORIZATION = 'authorization';

    const STATUS_PENDING = 'pending';

    const STATUS_PAID = 'paid';

    const STATUS_FAILED = 'failed';

    /** The error description of a hold, or an uncleared payment, that was voided. */
    const VOIDED = 'Voided.';

    /** What the package writes into payload for itself. Never taken from a sender. */
    const MARKERS = ['swap_from', 'revive', 'reversal', 'claimed', 'uncounted', 'capturing', 'awaiting'];

    protected $guarded = [];

    /** Rows from 1.x hold a card token in here. */
    protected $hidden = ['payload'];

    protected $casts = [
        'amount' => 'integer',
        'refunded_amount' => 'integer',
        'payload' => 'array',
        'paid_at' => 'datetime',
    ];

    /**
     * Translate a Fiuu status code into one of this model's statuses.
     */
    public static function statusFor(string $code): string
    {
        return match ($code) {
            '00' => static::STATUS_PAID,
            '22' => static::STATUS_PENDING,
            default => static::STATUS_FAILED,
        };
    }

    /**
     * The payment this row refunds, if it is a refund.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id');
    }

    /**
     * The refunds taken out of this payment.
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id');
    }

    public function owner(): BelongsTo
    {
        $model = Cashier::$customerModel;

        return $this->belongsTo($model, (new $model)->getForeignKey());
    }

    public function user(): BelongsTo
    {
        return $this->owner();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function pending(): bool
    {
        return $this->status === static::STATUS_PENDING;
    }

    public function paid(): bool
    {
        return $this->status === static::STATUS_PAID;
    }

    public function failed(): bool
    {
        return $this->status === static::STATUS_FAILED;
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', static::STATUS_PENDING);
    }

    /**
     * Payments whose outcome only Fiuu can tell: the pending ones, and those
     * recorded as failed that Fiuu has reported paid since. A charge to a saved
     * card stays so until somebody settles it, a hosted payment for 30 days.
     */
    public function scopeUndecided(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->where('status', static::STATUS_PENDING)
            ->orWhere(fn (Builder $query) => $query->where('status', static::STATUS_FAILED)
                ->whereNotNull('payload->claimed')
                ->where(fn (Builder $query) => $query
                    ->whereIn('type', [static::TYPE_RECURRING, static::TYPE_CHARGE])
                    ->orWhere('created_at', '>=', \Carbon\Carbon::now()->subDays(30)))));
    }

    /**
     * Charges to a saved card that got no reply at all, so that sending another
     * could take the money twice. Any reply leaves an ID or a status.
     */
    public function scopeUnanswered(Builder $query): void
    {
        $query->where('status', static::STATUS_PENDING)
            ->whereIn('type', [static::TYPE_RECURRING, static::TYPE_CHARGE])
            ->whereNull('fiuu_id')
            ->whereNull('payload->status');
    }

    public function scopePaid(Builder $query): void
    {
        $query->where('status', static::STATUS_PAID);
    }

    public function scopeFailed(Builder $query): void
    {
        $query->where('status', static::STATUS_FAILED);
    }

    /**
     * Mark the transaction as paid from a Fiuu notification payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function markAsPaid(array $payload = []): static
    {
        $payload = $this->storable($payload);

        $this->forceFill([
            'status' => static::STATUS_PAID,
            'fiuu_id' => $payload['tranID'] ?? $this->fiuu_id,
            'channel' => $payload['channel'] ?? $this->channel,
            'appcode' => $payload['appcode'] ?? $this->appcode,
            'error_code' => null,
            'error_description' => null,
            'paid_at' => $this->paidAtFrom($payload),
            'payload' => $payload ?: $this->payload,
        ])->save();

        return $this;
    }

    /**
     * Mark the transaction as failed from a Fiuu notification payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function markAsFailed(array $payload = [], ?string $reason = null): static
    {
        $payload = $this->storable($payload);

        $this->forceFill([
            'status' => static::STATUS_FAILED,
            'fiuu_id' => $payload['tranID'] ?? $this->fiuu_id,
            'channel' => $payload['channel'] ?? $this->channel,
            'error_code' => $payload['error_code'] ?? $this->error_code,
            // The sender's words must not pass for the two the package looks for.
            'error_description' => $reason ?: (isset($payload['error_desc'])
                ? preg_replace('/^(?=Voided\.|Fiuu took )/', 'Fiuu: ', (string) $payload['error_desc'])
                : $this->error_description),
            // Merged, so the swap_from marker charge() stored survives until
            // recordFailedPayment() reads it.
            'payload' => array_merge($this->payload ?? [], $payload),
        ])->save();

        return $this;
    }

    /**
     * What of a payload may be kept. Fields outside Fiuu's signature are the
     * sender's to choose, so none may pass for one of the package's own.
     *
     * A NUL goes too: Postgres stores one in json, and then refuses every query
     * that looks inside.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function storable(array $payload): array
    {
        $clean = function (array $values) use (&$clean): array {
            $kept = [];

            foreach ($values as $key => $value) {
                $kept[is_string($key) ? str_replace("\0", '', $key) : $key] = match (true) {
                    is_array($value) => $clean($value),
                    is_string($value) => str_replace("\0", '', $value),
                    default => $value,
                };
            }

            return $kept;
        };

        // Cleaned first, or a NUL inside a marker's name would hide it.
        return Arr::except($clean($payload), static::MARKERS);
    }

    /**
     * Apply the outcome Fiuu reported, together with everything it implies.
     *
     * The webhook, its retries and the renewal command's requery can all
     * report one payment. The row is re-read under a lock and the transition
     * commits as a whole, so it is applied once, and a failure half way rolls
     * back to pending for Fiuu's retry. A paid row is final: money comes back
     * through a refund or void, never a late failure notice.
     *
     * A payment confirmed after it was recorded as failed is only recorded and
     * announced: the subscription was already ended or billed again without it.
     *
     * Listeners run inside the transaction; one that throws undoes the
     * transition. Queue slow fulfilment work rather than doing it inline.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $card  where Fiuu put the tokenized card
     */
    public function settle(string $status, array $payload = [], array $card = [], ?string $reason = null): bool
    {
        if ($status === static::STATUS_PENDING) {
            return false;
        }

        if (! in_array($status, [static::STATUS_PAID, static::STATUS_FAILED], true)) {
            throw new \InvalidArgumentException("A payment cannot be settled as [{$status}].");
        }

        return $this->getConnection()->transaction(function () use ($status, $payload, $card, $reason) {
            $fresh = $this->newQuery()->lockForUpdate()->find($this->getKey());

            // Without a payload it is the application that decides, so whatever
            // Fiuu reported and never confirmed is dealt with.
            if ($status === static::STATUS_FAILED && ! $payload && isset($fresh?->payload['claimed'])) {
                $fresh->payload = Arr::except($fresh->payload, 'claimed') ?: null;
                $fresh->save();
            }

            if (! $fresh || $fresh->status === $status || $fresh->paid()) {
                return false;
            }

            $this->setRawAttributes($fresh->getAttributes(), true);
            $this->unsetRelations();

            // Storing the card writes to the customer and then to all of their
            // subscriptions, so two payments of theirs take turns here.
            if (! empty($card['token'])) {
                $this->lockedOwner();
            }

            // Two payments settling at once must not both move the same date,
            // and a cancellation must not be half overwritten.
            if ($this->subscription_id) {
                $this->setRelation('subscription', $this->subscription()->lockForUpdate()->first());
            }

            // Fiuu released the money, so an old notice must not bring it back.
            // A new payment on the same order has an ID of its own.
            if ($this->failed() && $this->error_description === static::VOIDED
                && (string) ($payload['tranID'] ?? $this->fiuu_id) === (string) $this->fiuu_id) {
                return false;
            }

            if ($status === static::STATUS_PAID && $mismatch = $this->mismatch($payload)) {
                return $this->rejectMismatch($payload, $mismatch);
            }

            if ($status === static::STATUS_FAILED) {
                $this->markAsFailed($payload, $reason);

                $this->subscription?->recordFailedPayment($this);

                Events\PaymentFailed::dispatch($this);

                return true;
            }

            if ($this->failed()) {
                $subscription = $this->subscriptionStillOwed();

                $this->markAsPaid($payload);

                // The refusals were for a period that is paid now.
                $subscription?->transactions()->failed()->where('type', static::TYPE_RECURRING)->get()
                    ->each(fn (self $refused) => $refused->forceFill([
                        'payload' => ['uncounted' => true] + ($refused->payload ?? []),
                    ])->save());

                // The failure moved the date on by the retry wait, which is not
                // part of what this payment was for.
                if ($subscription?->pastDue() && $subscription->next_billing_at?->gt($this->created_at)) {
                    $subscription->next_billing_at = $this->created_at;
                }

                // A subscription that ended stays ended: only the customer may
                // have it charged again. They keep the period they paid for.
                $subscription?->recordSuccessfulPayment($this, $subscription->canceled());

                Events\PaymentPaidLate::dispatch($this, $card, $subscription !== null);

                return true;
            }

            $revived = $this->payload['revive'] ?? false;

            $this->storeToken($card);

            $this->markAsPaid($payload);

            /** @var Subscription|null $subscription */
            $subscription = $this->subscription;

            if ($subscription) {
                // A pending renewal's subscription can only have been canceled
                // on purpose. A hosted page paid after canceling is a new choice,
                // and so is charge() on a subscription that had already ended.
                $canceled = $this->type === static::TYPE_RECURRING && $subscription->canceled() && ! $revived;

                $canceled || $subscription->hasBegun($this)
                    ? $subscription->recordSuccessfulPayment($this, $canceled)
                    : $subscription->recordFirstPayment($this);
            }

            Events\PaymentSucceeded::dispatch($this);

            return true;
        });
    }

    /**
     * How the money Fiuu reports differs from what this order asked for.
     *
     * The customer carries the payment request to Fiuu and can edit it on the
     * way, so a valid signature proves who answered, not that the price was
     * paid. A field Fiuu left out is not held against the payment.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function mismatch(array $payload): ?string
    {
        $amount = str_replace(',', '', (string) ($payload['amount'] ?? ''));

        // Fiuu allows a two letter code, which for ringgit is the old one.
        $code = fn (?string $currency) => strtoupper((string) $currency) === 'RM' ? 'MYR' : strtoupper((string) $currency);
        $currency = $code($payload['currency'] ?? null);

        $same = ($amount === '' || (is_numeric($amount) && (int) round((float) $amount * 100) === $this->amount))
            && ($currency === '' || $currency === $code($this->currency));

        return $same ? null : trim("Fiuu took {$currency} {$amount} for an order of {$this->currency} ")
            .' '.app(Fiuu::class)->formatAmount($this->amount).'.';
    }

    /**
     * Record money that does not match the order as a failed payment.
     *
     * A charge against a stored card never passed through the customer's hands,
     * so nobody edited it and Fiuu did take money. It stays pending: failing it
     * would have the renewal command charge the customer again.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function rejectMismatch(array $payload, string $reason): bool
    {
        if ($this->pending() && in_array($this->type, [static::TYPE_RECURRING, static::TYPE_CHARGE], true)) {
            if ($this->error_description === $reason) {
                return false;
            }

            $this->forceFill(['error_description' => $reason])->save();

            Events\PaymentMismatched::dispatch($this, $payload);

            return true;
        }

        if ($this->failed()
            && $this->error_description === $reason
            && $this->fiuu_id === (string) ($payload['tranID'] ?? '')) {
            return false;
        }

        $wasPending = $this->pending();

        $this->markAsFailed($payload, $reason);

        if ($wasPending) {
            $this->subscription?->recordFailedPayment($this);

            Events\PaymentFailed::dispatch($this);
        }

        Events\PaymentMismatched::dispatch($this, $payload);

        return true;
    }

    /**
     * The subscription whose period this failed renewal was for, if nothing
     * has paid for that period since.
     */
    protected function subscriptionStillOwed(): ?Subscription
    {
        if ($this->type !== static::TYPE_RECURRING || isset($this->payload['swap_from'])) {
            return null;
        }

        /** @var Subscription|null $subscription */
        $subscription = $this->subscription;

        if (! $subscription
            // A first payment: its failure ended a subscription that never began.
            || ($subscription->canceled() && ! $subscription->hasBegun($this))
            // The customer has subscribed again since.
            || ($subscription->ended() && $subscription->owner?->subscription($subscription->type)?->valid())) {
            return null;
        }

        $paidSince = $subscription->transactions()
            ->paid()
            ->where('type', '!=', static::TYPE_REFUND)
            ->where('created_at', '>', $this->created_at)
            ->exists();

        return $paidSince ? null : $subscription;
    }

    /**
     * Apply a payment status notification whose signature has been verified.
     *
     * Fiuu retries a webhook up to four times, and a pending charge may be
     * confirmed later, so only a real change of status is acted upon.
     *
     * @param  array<string, mixed>  $payload
     * @return bool whether the row changed
     */
    public function applyNotification(array $payload): bool
    {
        $status = static::statusFor((string) ($payload['status'] ?? ''));

        // Holds a card token that is not covered by the signature, so it only
        // says whether there is one to ask Fiuu for.
        $tokenized = str_contains(json_encode($payload['extraP'] ?? '') ?: '', 'token');
        unset($payload['extraP']);

        if ($status !== static::STATUS_PAID) {
            $settled = $this->settle($status, $payload);
        } else {
            $transactionId = (string) ($payload['tranID'] ?? '');
            $fresh = $this->fresh();

            // Fiuu reports one payment up to three times over, and the customer
            // can post their copy as often as they like.
            if ($fresh && $fresh->fiuu_id === $transactionId
                && ($fresh->paid() || ($fresh->failed() && str_starts_with((string) $fresh->error_description, 'Fiuu took ')))) {
                return false;
            }

            try {
                $card = $this->confirm($payload);

                if ($tokenized) {
                    $card = $this->withCard($card);
                }

                foreach (['amount' => 'Amount', 'currency' => 'Currency', 'channel' => 'Channel'] as $field => $answer) {
                    $payload[$field] = ($card[$answer] ?? null) ?: ($payload[$field] ?? null);
                }

                $settled = $this->settle($status, $payload, $card);
            } catch (\Throwable $e) {
                // Fiuu gives up after a few tries. cashier:renew does not.
                rescue(fn () => $this->claim($transactionId));

                throw $e;
            }
        }

        if (! $settled) {
            $this->reportAfterPaid($status, $payload);
        }

        return $settled;
    }

    /**
     * Ask Fiuu about the payment a notification says was made.
     *
     * The signature leaves out the card and whether the money was taken or only
     * held, and the customer's browser is handed a signed copy to alter. Fiuu
     * may also have joined its fields for another order. So the answer decides,
     * and without a clear yes nothing is recorded: Fiuu sends the notification
     * again, and cashier:renew asks later.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function confirm(array $payload): array
    {
        $fiuu = app(Fiuu::class);

        $transactionId = (string) ($payload['tranID'] ?? '');

        // The amount it reports, not the one asked for, or a payment of the
        // wrong amount could not be found.
        $result = $transactionId === '' ? [] : $fiuu->requery(
            $transactionId,
            str_replace(',', '', (string) ($payload['amount'] ?? $fiuu->formatAmount($this->amount)))
        );

        if (! $fiuu->verifyRequery($result)
            || (string) ($result['TranID'] ?? '') !== $transactionId
            || (string) ($result['OrderID'] ?? '') !== (string) $this->order_id
            || $this->statusOf($result) !== static::STATUS_PAID) {
            throw FiuuRequestFailed::unconfirmed((string) $this->order_id);
        }

        return $result;
    }

    /**
     * Remember, or with null forget, the payment Fiuu says was made for this
     * order while it is not settled. Such a row is not written off, and is asked
     * about by that ID, even if it was recorded as failed.
     *
     * With 'awaiting' it is one Fiuu has not finished with, such as a cash slip.
     * That is not written off either, but asked about by order ID as before, as
     * the customer may still pay another way.
     */
    protected function claim(?string $transactionId, string $marker = 'claimed'): void
    {
        $this->getConnection()->transaction(function () use ($transactionId, $marker) {
            $fresh = $this->newQuery()->lockForUpdate()->find($this->getKey());

            if ($fresh && ! $fresh->paid() && ($fresh->payload[$marker] ?? null) !== $transactionId) {
                $fresh->forceFill(['payload' => array_filter(
                    [$marker => $transactionId] + ($fresh->payload ?? []),
                    fn ($value) => $value !== null
                ) ?: null])->save();
            }
        });
    }

    /**
     * Add the saved card to an answer about a transaction ID.
     *
     * Fiuu documents the card only in its answer about an order ID, so ask that
     * too when the first answer lacks it.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function withCard(array $result): array
    {
        if (! empty($result['token']) || in_array($this->type, [static::TYPE_RECURRING, static::TYPE_CHARGE], true)) {
            return $result;
        }

        $fiuu = app(Fiuu::class);

        try {
            $order = $fiuu->queryByOrderId((string) $this->order_id, (string) $result['Amount']);

            if (! $fiuu->verifyRequery($order, true)
                || (string) ($order['OrderID'] ?? '') !== (string) $this->order_id
                || (string) ($order['TranID'] ?? '') !== (string) $result['TranID']) {
                throw FiuuRequestFailed::unverifiable((string) $this->order_id);
            }
        } catch (FiuuRequestFailed $e) {
            if ($e->getCode() >= 500 || in_array($e->getCode(), [408, 429], true)) {
                throw $e;
            }

            // The payment itself was confirmed, so it counts without the card.
            report($e);

            return $result;
        }

        return array_merge($result, array_intersect_key($order, array_flip(['token', 'ccbrand', 'cclast4'])));
    }

    /**
     * What a requery says about this payment.
     *
     * Fiuu answers "00" for a card hold too. The customer can turn a sale into
     * one by editing the payment request, so a hold only counts where one was
     * asked for. A stored card charge never passes through their browser.
     *
     * @param  array<string, mixed>  $result
     */
    protected function statusOf(array $result): string
    {
        $held = strtolower((string) ($result['StatName'] ?? '')) === 'authorized'
            && ! in_array($this->type, [static::TYPE_AUTHORIZATION, static::TYPE_RECURRING, static::TYPE_CHARGE], true);

        $status = static::statusFor((string) ($result['StatCode'] ?? ''));

        return $held && $status === static::STATUS_PAID ? static::STATUS_PENDING : $status;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function reportAfterPaid(string $status, array $payload): void
    {
        $fresh = $this->fresh();

        if (! $fresh?->paid()) {
            return;
        }

        if ($status === static::STATUS_FAILED) {
            Events\FailureReportedAfterPaid::dispatch($fresh, $payload);
        }

        $transactionId = (string) ($payload['tranID'] ?? $payload['TranID'] ?? '');

        if ($status === static::STATUS_PAID
            && $transactionId !== '' && $fresh->fiuu_id && $transactionId !== $fresh->fiuu_id) {
            Events\DuplicatePaymentReported::dispatch($fresh, $payload);
        }
    }

    /**
     * Take money that was only authorized.
     *
     * Fiuu allows capturing less than was held, but never more, and only
     * inside the window its acquirer allows.
     *
     * @return array<string, mixed>
     */
    public function capture(?int $amount = null): array
    {
        if (! $this->fiuu_id) {
            throw new FiuuRequestFailed('Cannot capture a transaction that Fiuu never assigned an ID.');
        }

        // Written down before it is sent. Fiuu lets one hold be captured in
        // parts, so sending it again after a lost answer could take it twice.
        [$amount, $unanswered] = $this->whileHeld(function () use ($amount) {
            $unanswered = $this->payload['capturing'] ?? null;
            $amount ??= $unanswered ?? $this->amount;

            if ($amount < 1 || $amount > $this->amount) {
                throw new FiuuRequestFailed('Cannot capture more than was held.');
            }

            if ($unanswered && $unanswered !== $amount) {
                throw new FiuuRequestFailed("Fiuu has not answered an earlier capture of {$unanswered}. Capture that amount again to find out.");
            }

            $this->forceFill(['payload' => ['capturing' => $amount] + ($this->payload ?? [])])->save();

            return [$amount, $unanswered !== null];
        });

        return $this->whileHeld(function () use ($amount, $unanswered) {
            $fiuu = app(Fiuu::class);

            if ($unanswered) {
                $result = $this->requery();
                $state = strtolower((string) ($result['StatName'] ?? ''));

                if (in_array($state, ['captured', 'settled'], true)) {
                    return $this->recordCapture($amount, $result);
                }

                if ($state !== 'authorized') {
                    throw FiuuRequestFailed::unverifiable((string) $this->order_id);
                }

                // Fiuu gives a partial capture an ID of its own and does not say
                // what the hold looks like afterwards. All of it is safe to send
                // again: Fiuu refuses to capture more than is left.
                if ($amount < $this->amount) {
                    throw new FiuuRequestFailed("Fiuu does not say whether {$amount} of order {$this->order_id} was captured. Look it up in the merchant portal.");
                }
            }

            $result = $fiuu->capture((string) $this->fiuu_id, $fiuu->formatAmount($amount));
            $code = $result['StatCode'] ?? null;

            if ($code === '00') {
                return $this->recordCapture($amount, $result);
            }

            // 24 is captured already and 99 a general error. Any other code is
            // a plain no, which leaves the hold as it was.
            if ($code !== null && ! in_array($code, ['24', '99'], true)) {
                $this->forceFill(['payload' => Arr::except($this->payload ?? [], 'capturing') ?: null])->save();
            }

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function recordCapture(int $amount, array $result): array
    {
        $this->forceFill([
            // Still a payment made on the hosted page, so Fiuu keeps signing
            // its notifications the way it did for the hold.
            'type' => static::TYPE_CHECKOUT,
            'amount' => $amount,
            'payload' => Arr::except($result, ['token', 'ccbrand', 'cclast4']),
        ])->save();

        return $result;
    }

    /**
     * Do something with money that is held, one request at a time and only
     * while it still is, whatever this copy of the row says.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    protected function whileHeld(\Closure $callback): mixed
    {
        return $this->getConnection()->transaction(function () use ($callback) {
            $fresh = $this->newQuery()->lockForUpdate()->findOrFail($this->getKey());

            $this->setRawAttributes($fresh->getAttributes(), true);

            if (! $this->authorized() || ! $this->paid()) {
                throw new FiuuRequestFailed('This money is not held on a card, or no longer.');
            }

            return $callback();
        });
    }

    /**
     * Cancel a payment outright, rather than refunding it.
     *
     * Fiuu only allows this on the day the transaction was created; after
     * that it is a refund.
     *
     * A payment stays paid, with the reversal recorded beside its refunds. A
     * hold, or a payment that never cleared, took no money and becomes failed.
     *
     * Refused once any of the payment was given back, as a reversal names no
     * amount: Fiuu could return all of it on top of that. Refund the rest.
     *
     * @return array<string, mixed>
     */
    public function void(): array
    {
        if (! $this->fiuu_id) {
            throw new FiuuRequestFailed('Cannot void a transaction that Fiuu never assigned an ID.');
        }

        // Confirmed since this copy was read, it is a hold too, or was captured.
        if ($this->authorized() && ($this->paid() || $this->fresh()?->paid())) {
            return $this->whileHeld(function () {
                $result = app(Fiuu::class)->reverse((string) $this->fiuu_id);

                // 22 is a duplicate request: the answer to the first was lost.
                if (in_array($result['StatCode'] ?? null, ['00', '22'], true)) {
                    $this->recordVoid($result, null);
                }

                return $result;
            });
        }

        $reversal = $this->reserveReversal();

        $result = app(Fiuu::class)->reverse((string) $this->fiuu_id);

        $code = $result['StatCode'] ?? null;
        $retried = $reversal && ! $reversal->wasRecentlyCreated;

        // 22 is a duplicate request: Fiuu has reversed this payment already,
        // because of an answer that was lost or in the merchant portal.
        if (in_array($code, ['00', '22'], true)) {
            $this->recordVoid($result, $reversal);
        } elseif ($reversal && $code !== null && (! $retried || in_array($code, ['13', '14', '15', '17'], true))) {
            // No code is no answer. On a retry most refusals could mean the
            // first try went through. Not refundable, too late, settlement day
            // and no such payment cannot.
            $reversal->delete();
            $this->syncRefundedAmount();
        }

        return $result;
    }

    /**
     * Take what a void gives back out of the balance, before Fiuu is asked.
     *
     * Should its answer never arrive, the reversal stays pending with the money
     * reserved, and calling void() again asks about the same one.
     *
     * @return self|null null when there is no payment to give back
     */
    protected function reserveReversal(): ?self
    {
        return $this->getConnection()->transaction(function () {
            $fresh = $this->newQuery()->lockForUpdate()->findOrFail($this->getKey());

            $this->setRawAttributes($fresh->getAttributes(), true);
            $this->syncRefundedAmount();

            $reversal = $this->refunds()->where('status', static::STATUS_PENDING)->get()
                ->first(fn (self $refund) => $refund->isReversal());

            if ($reversal) {
                return $reversal;
            }

            if ($this->refunded_amount > 0) {
                throw new FiuuRequestFailed('Cannot void a transaction that has a refund or was voided already.');
            }

            if (! $this->paid() || $this->authorized()) {
                return null;
            }

            $reversal = $this->newReversal();

            $this->syncRefundedAmount();

            return $reversal;
        });
    }

    protected function newReversal(): self
    {
        /** @var self $reversal */
        $reversal = $this->refunds()->create([
            ...$this->only($this->owner()->getForeignKeyName(), 'subscription_id'),
            'order_id' => Cashier::orderId($this->owner ?? $this, 'rev'),
            'type' => static::TYPE_REFUND,
            'status' => static::STATUS_PENDING,
            'amount' => $this->refundable(),
            'currency' => $this->currency,
            'payload' => ['reversal' => true],
        ]);

        return $reversal;
    }

    /**
     * Determine if this gives a payment back by voiding it, not by a refund.
     */
    protected function isReversal(): bool
    {
        return $this->type === static::TYPE_REFUND && ($this->payload['reversal'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function recordVoid(array $result, ?self $reversal): void
    {
        $this->getConnection()->transaction(function () use ($result, $reversal) {
            $fresh = $this->newQuery()->lockForUpdate()->findOrFail($this->getKey());

            $this->setRawAttributes($fresh->getAttributes(), true);

            // Still pending when it was voided, and confirmed as paid since.
            if (! $reversal && $this->paid() && ! $this->authorized() && $this->refundable()) {
                $reversal = $this->newReversal();
            }

            $reversal?->forceFill([
                'status' => static::STATUS_PAID,
                'fiuu_id' => $result['refundID'] ?? null,
                'payload' => ['reversal' => true] + $result,
                'paid_at' => \Carbon\Carbon::now(),
            ])->save();

            if (! $this->paid() || $this->authorized()) {
                $this->markAsFailed($result, static::VOIDED);
            }

            $this->syncRefundedAmount();
        });
    }

    /**
     * Which of the two keys signs this transaction's status notification.
     *
     * Hosted payment callbacks are signed with the secret key; the Recurring
     * API signs its own with the verify key, per its specification.
     */
    public function notificationKey(): string
    {
        return in_array($this->type, [static::TYPE_RECURRING, static::TYPE_CHARGE], true)
            ? (string) config('cashier-fiuu.recurring_callback_key', 'verify')
            : 'secret';
    }

    /**
     * Determine if this is money held on a card rather than taken from it.
     */
    public function authorized(): bool
    {
        return $this->type === static::TYPE_AUTHORIZATION;
    }

    /**
     * Refund this transaction, in full or in part.
     *
     * The amount is in minor units and defaults to whatever is left unrefunded.
     *
     * If the request fails on the way, nobody knows whether Fiuu took it, so the
     * refund stays pending and its money reserved. Calling this again with the
     * same amount sends the same refund, which Fiuu will not pay twice.
     */
    public function refund(?int $amount = null): static
    {
        if (! $this->fiuu_id) {
            throw new FiuuRequestFailed('Cannot refund a transaction that Fiuu never assigned an ID.');
        }

        $refund = $this->reserveRefund($amount);

        $fiuu = app(Fiuu::class);

        $result = $fiuu->refund(
            (string) $this->fiuu_id,
            $fiuu->formatAmount($refund->amount),
            (string) $refund->order_id
        );

        // Only '00' and '22' mean Fiuu took the refund, and only when signed.
        $accepted = in_array($result['Status'] ?? null, ['00', '22'], true) && $fiuu->verifyRefund($result);

        // An error code or '11' is a refusal, except PR016: Fiuu has this
        // reference already. Nor is it one when an earlier request went
        // unanswered, as Fiuu may be paying that.
        $refused = $refund->wasRecentlyCreated
            && ($result['error_code'] ?? null) !== 'PR016'
            && (! empty($result['error_code']) || ($result['Status'] ?? null) === '11');

        if ($accepted) {
            // refundStatus() may have given it up as lost while it was sent again.
            $refund->refresh();
            $refund->forceFill([
                'status' => $refund->failed() ? static::STATUS_PENDING : $refund->status,
                'fiuu_id' => $result['RefundID'] ?? null,
                'payload' => $result,
            ])->save();
        } elseif ($refused) {
            $refund->markAsFailed($result, $result['error_desc'] ?? 'Fiuu refused the refund.');
        } else {
            // Still reserved: refundStatus() has to find out.
            $refund->forceFill(['error_description' => $result['error_desc'] ?? 'Fiuu gave no clear answer.'])->save();
        }

        return $this->syncRefundedAmount();
    }

    /**
     * Take the refund's money out of what is left, before Fiuu is asked.
     *
     * Under a lock, so two refunds at once cannot both spend the same balance.
     */
    protected function reserveRefund(?int $amount): self
    {
        return $this->getConnection()->transaction(function () use ($amount) {
            $fresh = $this->newQuery()->lockForUpdate()->findOrFail($this->getKey());

            $this->setRawAttributes($fresh->getAttributes(), true);
            $this->syncRefundedAmount();

            // Sent before, but Fiuu's answer never arrived.
            $unanswered = $this->refunds()->where('status', static::STATUS_PENDING)->whereNull('fiuu_id')->get()
                ->reject(fn (self $refund) => $refund->isReversal());

            $amount ??= $this->refundable() ?: $unanswered->first()?->amount;

            if ($refund = $unanswered->firstWhere('amount', $amount)) {
                return $refund;
            }

            if (! $amount || $amount < 0 || $amount > $this->refundable()) {
                throw new FiuuRequestFailed('Cannot refund more than is left of the payment.');
            }

            // Fiuu settles refunds over days, so the refund is its own record and
            // starts pending. Only once Fiuu says 'success' is the money gone.
            $refund = $this->refunds()->create([
                ...$this->only($this->owner()->getForeignKeyName(), 'subscription_id'),
                'order_id' => Cashier::orderId($this->owner ?? $this, 'rfd'),
                'type' => static::TYPE_REFUND,
                'status' => static::STATUS_PENDING,
                'amount' => $amount,
                'currency' => $this->currency,
            ]);

            $this->syncRefundedAmount();

            return $refund;
        });
    }

    /**
     * Ask Fiuu whether a refund has actually gone through.
     *
     * @return array<string, mixed>
     */
    public function refundStatus(): array
    {
        // A void has no status to ask for: calling void() again resolves it.
        if ($this->isReversal()) {
            return $this->payload;
        }

        $result = app(Fiuu::class)->refundStatus((string) $this->order_id);

        // The request never arrived, so the money it reserved is free again.
        $lost = ($result['error_code'] ?? null) === 'INQ006' && ! $this->fiuu_id
            && $this->created_at?->lte(\Carbon\Carbon::now()->subMinutes((int) config('cashier-fiuu.requery_after', 120)));

        $status = $lost ? static::STATUS_FAILED : match (strtolower((string) ($result['Status'] ?? ''))) {
            'success' => static::STATUS_PAID,
            'rejected' => static::STATUS_FAILED,
            default => static::STATUS_PENDING,
        };

        // Fiuu has it after all, though its first answer was lost. Without this
        // the next refund of the same amount would be taken for a retry.
        if (! $this->fiuu_id && ! empty($result['RefundID'])) {
            $this->forceFill(['fiuu_id' => (string) $result['RefundID']])->save();
        }

        if ($status !== $this->status) {
            $status === static::STATUS_PAID
                ? $this->markAsPaid($result)
                : ($status === static::STATUS_FAILED ? $this->markAsFailed($result) : null);

            $this->parent?->syncRefundedAmount();
        }

        return $result;
    }

    /**
     * Recalculate how much of this payment has been given back.
     *
     * A rejected refund must stop counting, so this is derived from the
     * refund rows rather than accumulated as they are requested.
     */
    public function syncRefundedAmount(): static
    {
        $this->forceFill([
            'refunded_amount' => (int) $this->refunds()->where('status', '!=', static::STATUS_FAILED)->sum('amount'),
        ])->save();

        return $this;
    }

    /**
     * The amount, in minor units, still available to refund.
     */
    public function refundable(): int
    {
        return max(0, $this->amount - $this->refunded_amount);
    }

    /**
     * Save the card Fiuu tokenized for this payment.
     *
     * Both the webhook and a requery can be the first to learn of a token, so
     * they share this. Fiuu only ever hands one over once.
     *
     * @param  array<string, mixed>  $card
     */
    public function storeToken(array $card): void
    {
        if (empty($card['token'])) {
            return;
        }

        try {
            $this->saveToken($card);
        } catch (QueryException $e) {
            // Its message spells out the token, and ends up in the log.
            throw new \RuntimeException("The card of order {$this->order_id} could not be stored (SQLSTATE {$e->getCode()}).");
        }
    }

    /**
     * @param  array<string, mixed>  $card
     */
    protected function saveToken(#[\SensitiveParameter] array $card): void
    {
        $this->getConnection()->transaction(function () use ($card) {
            $owner = $this->lockedOwner();

            // Paid before the customer had the card removed, and reported after.
            if (! $owner || (method_exists($owner, 'revokedPaymentMethodSince')
                && $owner->revokedPaymentMethodSince((string) $card['token'], $this->created_at))) {
                return;
            }

            $this->setRelation('owner', $owner);

            if (method_exists($owner, 'updateDefaultPaymentMethodFromExtraP')) {
                $owner->updateDefaultPaymentMethodFromExtraP($card);
            }

            $this->subscription?->forceFill(['fiuu_token' => $card['token']])->save();
        });
    }

    /**
     * The customer, held until the transaction ends so that a card is not
     * stored while it is being removed. Null once they are deleted.
     *
     * Looked up past global scopes: a webhook has no tenant or signed in user.
     */
    protected function lockedOwner(): ?Model
    {
        $owner = $this->owner()->withoutGlobalScopes()->lockForUpdate()->first();

        return $owner && method_exists($owner, 'trashed') && $owner->trashed() ? null : $owner;
    }

    /**
     * Ask Fiuu for the authoritative status of this transaction.
     *
     * @return array<string, mixed>
     */
    public function requery(): array
    {
        $fiuu = app(Fiuu::class);

        $amount = $fiuu->formatAmount($this->amount);

        // A refused attempt leaves its ID on the row, but the customer may have
        // paid the same order with another card since, under a new ID.
        $claimed = $this->payload['claimed'] ?? null;
        $transactionId = $claimed ?? ($this->failed() ? $this->paidAttempt() : null) ?? $this->fiuu_id;

        // A payment that never reported back has no transaction ID, so the
        // order ID is the only handle we have left on it.
        $byOrderId = ! $transactionId;

        $result = $byOrderId
            ? $fiuu->queryByOrderId((string) $this->order_id, $amount)
            : $fiuu->requery((string) $transactionId, $amount);

        // Signed, and about the payment that was asked for. The signature of a
        // transaction ID lookup leaves the order ID out, so it is only checked
        // when Fiuu sent one.
        $matches = (string) ($result['OrderID'] ?? ($byOrderId || $claimed ? '' : $this->order_id)) === (string) $this->order_id
            && ($byOrderId || (string) ($result['TranID'] ?? '') === (string) $transactionId);

        // Fiuu says the payment it reported is another order's, so what became
        // of this one is still open.
        if ($claimed && ! $matches && isset($result['OrderID']) && $fiuu->verifyRequery($result)
            && (string) ($result['TranID'] ?? '') === (string) $claimed) {
            $this->claim(null);

            return $this->refresh()->requery();
        }

        if (! $matches || ! $fiuu->verifyRequery($result, $byOrderId)) {
            throw FiuuRequestFailed::unverifiable((string) $this->order_id);
        }

        return $result;
    }

    /**
     * The transaction ID of a successful attempt on this order, if there is one.
     *
     * Fiuu does not sign this list, so it only says which transaction to ask
     * about. The signed requery of that one decides.
     */
    protected function paidAttempt(): ?string
    {
        $attempts = app(Fiuu::class)->queryOrderAttempts((string) $this->order_id);

        $paid = collect($attempts)->first(fn ($attempt) => is_array($attempt)
            && ($attempt['StatCode'] ?? null) === '00'
            && ! empty($attempt['TranID']));

        return $paid ? (string) $paid['TranID'] : null;
    }

    /**
     * Requery Fiuu and apply what it says, as the renewal command does.
     *
     * Safe to call while the customer is still on the payment page: until
     * cashier-fiuu.requery_after has passed, a refusal with no transaction ID only
     * means Fiuu has no payment yet, so the row stays pending instead of
     * failing an order the customer is about to pay.
     *
     * @return bool whether the row changed
     */
    public function reconcile(): bool
    {
        $result = $this->requery();

        $status = $this->statusOf($result);

        $young = $this->created_at?->gt(\Carbon\Carbon::now()->subMinutes((int) config('cashier-fiuu.requery_after', 120)));

        if ($status === static::STATUS_FAILED && empty($result['TranID']) && $young) {
            return false;
        }

        if ($status === static::STATUS_PAID && ($this->payload['claimed'] ?? null)) {
            $result = $this->withCard($result);
        }

        $settled = $this->settle($status, $status === static::STATUS_FAILED ? [
            'error_code' => $result['ErrorCode'] ?? null,
            'error_desc' => $result['ErrorDesc'] ?? null,
            'channel' => $result['Channel'] ?? null,
        ] : [
            'tranID' => $result['TranID'] ?? $this->fiuu_id,
            'channel' => $result['Channel'] ?? null,
            'amount' => $result['Amount'] ?? null,
            'currency' => $result['Currency'] ?? null,
        ], $result);

        // Paid but only held: keep the order open for as long as Fiuu does.
        // Anything final has answered the question.
        if ($status !== static::STATUS_PENDING) {
            $this->claim(null);
        } elseif (($result['StatCode'] ?? null) === '00' && ! empty($result['TranID'])) {
            $this->claim((string) $result['TranID']);
        } elseif (! empty($result['TranID']) && $this->pending()) {
            $this->claim((string) $result['TranID'], 'awaiting');
        }

        if (! $settled) {
            $this->reportAfterPaid($status, $result);
        }

        return $settled;
    }

    public function amount(): string
    {
        return Cashier::formatAmount($this->amount, $this->currency);
    }

    /**
     * Wrap this transaction in a Payment instance.
     */
    public function asPayment(): Payment
    {
        return new Payment($this);
    }

    public function refundedAmount(): string
    {
        return Cashier::formatAmount($this->refunded_amount, $this->currency);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function paidAtFrom(array $payload): CarbonInterface
    {
        $paydate = $payload['paydate'] ?? null;

        return $paydate ? \Carbon\Carbon::parse($paydate) : \Carbon\Carbon::now();
    }
}
