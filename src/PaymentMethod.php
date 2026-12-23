<?php

namespace OcGlobalTech\CashierFiuu;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * A card Fiuu tokenized for a billable.
 *
 * @property string $token
 * @property string|null $brand
 * @property string|null $last_four
 * @property \Illuminate\Support\Carbon|null $revoked_at removed here
 * @property \Illuminate\Support\Carbon|null $withdrawn_at nothing left to do at Fiuu
 */
class PaymentMethod extends Model
{
    protected $table = 'fiuu_payment_methods';

    protected $guarded = [];

    /** The token charges the card, so it stays out of anything serialized. */
    protected $visible = ['id', 'brand', 'last_four'];

    protected $casts = [
        'revoked_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function owner(): BelongsTo
    {
        $model = Cashier::$customerModel;

        return $this->belongsTo($model, (new $model)->getForeignKey());
    }

    public function token(): ?string
    {
        return $this->getAttributes()['token'] ?? null;
    }

    public function brand(): ?string
    {
        return $this->getAttributes()['brand'] ?? null;
    }

    public function lastFour(): ?string
    {
        return $this->getAttributes()['last_four'] ?? null;
    }

    /**
     * Whether this is the card renewals and charges use.
     */
    public function isDefault(): bool
    {
        return $this->owner !== null && $this->owner->fiuu_token === $this->token();
    }

    /**
     * Remove the card: stop charging it here and withdraw it at Fiuu.
     */
    public function delete(): bool
    {
        $owner = $this->owner ?? $this->owner()->withoutGlobalScopes()->first();

        if ($owner) {
            $owner->revokePaymentMethod($this);
        } else {
            // The customer was deleted, and their card stayed behind.
            $this->forceFill(['revoked_at' => now()])->save();
            $this->withdraw();
        }

        return true;
    }

    /**
     * Withdraw a revoked card at Fiuu.
     *
     * Nothing here charges a revoked card, so a failure only means the token
     * still exists at Fiuu. cashier:renew tries again.
     *
     * @return array<string, mixed>
     */
    public function withdraw(): array
    {
        // Fiuu may give two customers who share a card the same token.
        if (Cashier::findBillable($this->token())
            || $this->newQuery()->where('token', $this->token())->whereNull('revoked_at')->exists()) {
            $result = ['status' => false, 'error_desc' => 'Another customer still uses this card.'];
        } else {
            try {
                $result = $this->deleteAtFiuu();
            } catch (Throwable $e) {
                report($e);

                $result = ['status' => false, 'error_desc' => $e->getMessage()];
            }
        }

        $row = $this->newQuery()->whereKey($this->getKey())->whereNotNull('revoked_at');

        filter_var($result['status'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($result['gone'] ?? false)
            ? $row->update(['withdrawn_at' => now()])
            : $row->touch();

        return $result;
    }

    /**
     * Delete the token under the buyer details Fiuu stored with it.
     *
     * Fiuu matches a token by the name, email and phone it was paid with, which
     * may not be the customer's any more.
     *
     * @return array<string, mixed>
     */
    protected function deleteAtFiuu(): array
    {
        $fiuu = app(Fiuu::class);
        $token = (string) $this->token();

        $stored = $fiuu->tokenDetails($token);

        // TK05, record not found. Asked by the token alone, so it is gone. The
        // same answer to a deletion may only mean that the buyer did not match.
        if (($stored['error_code'] ?? null) === 'TK05') {
            return ['gone' => true] + $stored;
        }

        $buyer = $fiuu->storedBuyer($stored);

        // Fiuu enables that question separately from the deletion.
        if (! $buyer) {
            $owner = $this->owner()->withoutGlobalScopes()->first();

            $buyer = $owner
                ? $owner->fiuuBuyerDetails()
                : ['id' => (string) $this->getAttribute($this->owner()->getForeignKeyName())];
        }

        return $fiuu->deleteToken($token, $buyer);
    }

    public function __toString(): string
    {
        return trim(($this->brand() ?? 'Card').' •••• '.($this->lastFour() ?? '****'));
    }
}
