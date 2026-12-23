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
        $this->owner->revokePaymentMethod($this);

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
                $owner = $this->owner()->withoutGlobalScopes()->first();

                $result = app(Fiuu::class)->deleteToken((string) $this->token(), $owner
                    ? $owner->fiuuBuyerDetails()
                    : ['id' => (string) $this->getAttribute($this->owner()->getForeignKeyName())]);
            } catch (Throwable $e) {
                report($e);

                $result = ['status' => false, 'error_desc' => $e->getMessage()];
            }
        }

        $row = $this->newQuery()->whereKey($this->getKey())->whereNotNull('revoked_at');

        // TK05: Fiuu has no such token.
        filter_var($result['status'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($result['error_code'] ?? null) === 'TK05'
            ? $row->update(['withdrawn_at' => now()])
            : $row->touch();

        return $result;
    }

    public function __toString(): string
    {
        return trim(($this->brand() ?? 'Card').' •••• '.($this->lastFour() ?? '****'));
    }
}
