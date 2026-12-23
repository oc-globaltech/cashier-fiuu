<?php

namespace OcGlobalTech\CashierFiuu\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use OcGlobalTech\CashierFiuu\Exceptions\InvalidPaymentMethod;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\PaymentMethod;
use RuntimeException;

trait ManagesPaymentMethods
{
    /**
     * The token charges the card, so it stays out of the customer's JSON.
     */
    public function initializeManagesPaymentMethods(): void
    {
        $this->makeHidden('fiuu_token');
    }

    /**
     * Determine if a card token is on file for merchant initiated charges.
     */
    public function hasDefaultPaymentMethod(): bool
    {
        return $this->hasFiuuToken();
    }

    /**
     * The card renewals and charges use.
     */
    public function defaultPaymentMethod(): ?PaymentMethod
    {
        if (! $this->hasFiuuToken()) {
            return null;
        }

        /** @var PaymentMethod $method */
        $method = $this->cardQuery(fn () => $this->savedCards()->firstOrNew(['token' => $this->fiuu_token], [
            'brand' => $this->fiuu_card_brand,
            'last_four' => $this->fiuu_card_last_four,
        ]));

        return $method->setRelation('owner', $this);
    }

    /**
     * Every card this customer has saved, newest first.
     *
     * @return Collection<int, PaymentMethod>
     */
    public function paymentMethods(): Collection
    {
        return $this->savedCards()->whereNull('revoked_at')->latest('id')->get()
            ->each(fn (PaymentMethod $method) => $method->setRelation('owner', $this))
            ->toBase();
    }

    /**
     * Find one of this customer's own cards. Another customer's is not found.
     */
    public function findPaymentMethod(int|string $id): ?PaymentMethod
    {
        // Straight from a URL, and Postgres refuses to compare it to a number.
        if (($id = filter_var($id, FILTER_VALIDATE_INT)) === false) {
            return null;
        }

        /** @var PaymentMethod|null $method */
        $method = $this->savedCards()->whereNull('revoked_at')->find($id);

        return $method?->setRelation('owner', $this);
    }

    /**
     * Save a card Fiuu already holds for this customer.
     *
     * The token is only taken if Fiuu lists it among the customer's own, so one
     * that came from a request cannot charge somebody else's card.
     */
    public function addPaymentMethod(#[\SensitiveParameter] string $token): PaymentMethod
    {
        $card = collect(app(Fiuu::class)->retrieveToken($this->fiuuBuyerDetails())['tokens'] ?? [])
            ->first(fn ($card) => is_array($card) && $token !== '' && ($card['token'] ?? null) === $token);

        if (! $card) {
            throw InvalidPaymentMethod::notOwned($this);
        }

        return $this->saveCard($token, $card['card_brand'] ?? null, $card['bin4'] ?? null);
    }

    /**
     * Charge this card from now on, for every subscription too.
     */
    public function updateDefaultPaymentMethod(PaymentMethod|int|string $method): PaymentMethod
    {
        $method = $this->ownPaymentMethod($method);

        $this->cardQuery(fn () => $this->makeDefault($method->token(), $method->brand(), $method->lastFour()));

        return $method;
    }

    /**
     * Store the card details Fiuu returned with a successful payment.
     *
     * @param  array<string, mixed>  $extraP
     */
    public function updateDefaultPaymentMethodFromExtraP(array $extraP): ?PaymentMethod
    {
        if (empty($extraP['token'])) {
            return null;
        }

        $card = [(string) $extraP['token'], $extraP['ccbrand'] ?? null, $extraP['cclast4'] ?? null];

        $this->makeDefault(...$card);

        try {
            // The payment this came with must be recorded even if the list of
            // cards cannot be, and the card itself is stored above.
            return $this->saveCard(...$card);
        } catch (RuntimeException $e) {
            report($e);

            return null;
        }
    }

    /**
     * Whether the customer removed this card after the given moment.
     */
    public function revokedPaymentMethodSince(#[\SensitiveParameter] string $token, ?DateTimeInterface $since): bool
    {
        if ($since === null) {
            return false;
        }

        $removed = $this->savedCards()->where('token', $token)->where('revoked_at', '>=', $since);

        try {
            // A savepoint, as an application may keep its cards elsewhere and
            // not have this table: its payments must be recorded all the same.
            return $removed->getConnection()->transaction(fn () => $removed->exists());
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Stop charging a card and withdraw it at Fiuu, the default one if none is given.
     *
     * Use this rather than deletePaymentMethod() when a customer asks you to
     * remove their card: it stops the token working anywhere, not just here.
     * If Fiuu cannot be reached the card is still gone here, and cashier:renew
     * withdraws it later.
     *
     * @return array<string, mixed> Fiuu's answer
     */
    public function revokePaymentMethod(PaymentMethod|int|string|null $method = null): array
    {
        $method = $method === null ? $this->defaultPaymentMethod() : $this->ownPaymentMethod($method);

        if (! $method) {
            return [];
        }

        $this->removeCard($method);

        return $method->withdraw();
    }

    /**
     * Stop charging a card here, the default one if none is given.
     *
     * The token stays valid at Fiuu until revokePaymentMethod() withdraws it.
     */
    public function deletePaymentMethod(PaymentMethod|int|string|null $method = null): void
    {
        $method = $method === null ? $this->defaultPaymentMethod() : $this->ownPaymentMethod($method);

        if ($method) {
            $this->removeCard($method, ['withdrawn_at' => now()]);
        }
    }

    protected function savedCards(): HasMany
    {
        return $this->hasMany(PaymentMethod::class, $this->getForeignKey());
    }

    protected function saveCard(#[\SensitiveParameter] string $token, ?string $brand, ?string $lastFour): PaymentMethod
    {
        /** @var PaymentMethod $method */
        $method = $this->cardQuery(fn () => $this->savedCards()->updateOrCreate(['token' => $token], [
            'brand' => $brand, 'last_four' => $lastFour, 'revoked_at' => null, 'withdrawn_at' => null,
        ]));

        return $method->setRelation('owner', $this);
    }

    /**
     * Take the card off everything that charges it and mark it removed, or neither.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function removeCard(PaymentMethod $method, array $attributes = []): void
    {
        $this->cardQuery(function () use ($method, $attributes) {
            // A payment storing this card right now goes first, or waits.
            $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->first();

            $this->forgetCard((string) $method->token());

            $method->forceFill(['revoked_at' => now(), 'withdrawn_at' => null, ...$attributes])->save();
        });
    }

    /**
     * Run queries that name a card token, and keep it out of the error: a
     * QueryException spells out its bindings, and ends up in the log.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $queries
     * @return TResult
     */
    protected function cardQuery(callable $queries): mixed
    {
        try {
            return $this->savedCards()->getRelated()->getConnection()->transaction($queries);
        } catch (QueryException $e) {
            throw new RuntimeException("The saved cards could not be read or written (SQLSTATE {$e->getCode()}). Has the fiuu_payment_methods table been migrated?");
        }
    }

    /**
     * Look the card up again among the customer's own, whatever was passed in.
     */
    protected function ownPaymentMethod(PaymentMethod|int|string $method): PaymentMethod
    {
        if ($method instanceof PaymentMethod) {
            // A default card that never made it into the table.
            if (! $method->exists && $method->token() !== null && $method->token() === $this->fiuu_token) {
                return $method;
            }

            $method = $method->getKey() ?? '';
        }

        return $this->findPaymentMethod($method) ?? throw InvalidPaymentMethod::notOwned($this);
    }

    protected function makeDefault(#[\SensitiveParameter] string $token, ?string $brand, ?string $lastFour): void
    {
        $this->forceFill([
            'fiuu_token' => $token,
            'fiuu_card_brand' => $brand,
            'fiuu_card_last_four' => $lastFour,
        ])->save();

        // Subscriptions keep their own copy of the token, which renewals charge
        // first, so it has to follow the customer's card.
        $this->subscriptions()->reorder()->update(['fiuu_token' => $token]);
    }

    /**
     * Take a card off the customer and every subscription that charges it.
     */
    protected function forgetCard(#[\SensitiveParameter] string $token): void
    {
        $gone = ['fiuu_token' => null, 'fiuu_card_brand' => null, 'fiuu_card_last_four' => null];

        // In the database, as this instance may have been loaded before the
        // card became the default.
        $this->newQueryWithoutScopes()->whereKey($this->getKey())->where('fiuu_token', $token)->update($gone);

        if ($this->fiuu_token === $token) {
            $this->forceFill($gone)->syncOriginalAttributes(array_keys($gone));
        }

        $this->subscriptions()->reorder()->where('fiuu_token', $token)->update(['fiuu_token' => null]);
    }
}
