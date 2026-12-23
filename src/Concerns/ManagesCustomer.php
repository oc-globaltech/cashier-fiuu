<?php

namespace OcGlobalTech\CashierFiuu\Concerns;

use OcGlobalTech\CashierFiuu\Exceptions\InvalidCustomer;
use OcGlobalTech\CashierFiuu\Fiuu;

trait ManagesCustomer
{
    /**
     * The Fiuu card token stored for this billable, if any.
     *
     * Fiuu has no customer object: a token issued by a successful payment is
     * the whole of the customer's identity as far as the gateway is concerned.
     */
    public function fiuuToken(): ?string
    {
        return $this->fiuu_token;
    }

    public function hasFiuuToken(): bool
    {
        return ! is_null($this->fiuu_token) && $this->fiuu_token !== '';
    }

    /**
     * @throws InvalidCustomer
     */
    protected function assertTokenExists(): void
    {
        if (! $this->hasFiuuToken()) {
            throw InvalidCustomer::notYetTokenized($this);
        }
    }

    /**
     * The billing name sent to Fiuu.
     *
     * Fiuu ties a saved card to these details, so passing placeholder values
     * detaches the token from the customer and breaks one-click payments.
     */
    public function fiuuName(): ?string
    {
        return $this->name ?? null;
    }

    public function fiuuEmail(): ?string
    {
        return $this->email ?? null;
    }

    public function fiuuPhone(): ?string
    {
        return $this->phone ?? null;
    }

    /**
     * The billing address fields Fiuu accepts, for channels that require them.
     *
     * @return array<string, string|null>
     */
    public function fiuuAddress(): array
    {
        return [];
    }

    /**
     * Metadata to send with token API requests.
     *
     * @return array<string, mixed>
     */
    public function fiuuMetadata(): array
    {
        return [];
    }

    /**
     * Get the buyer details array Fiuu's Token API expects.
     *
     * @return array<string, mixed>
     */
    public function fiuuBuyerDetails(): array
    {
        return [
            'id' => (string) $this->getKey(),
            'name' => $this->fiuuName(),
            'email' => $this->fiuuEmail(),
            'mobile' => $this->fiuuPhone(),
        ];
    }

    /**
     * Retrieve the token details Fiuu holds for this buyer.
     *
     * @return array<string, mixed>
     */
    public function asFiuuToken(): array
    {
        $this->assertTokenExists();

        return app(Fiuu::class)->tokenDetails((string) $this->fiuu_token);
    }

    /**
     * Update the buyer details Fiuu stores against the default card.
     *
     * @param  array<string, string|null>  $options  name, email, mobile or id, where they differ from the customer's
     * @return array<string, mixed> Fiuu's answer; its status is false if nothing changed
     */
    public function updateFiuuCustomer(array $options = []): array
    {
        $this->assertTokenExists();

        $fiuu = app(Fiuu::class);
        $token = (string) $this->fiuu_token;
        $current = $this->fiuuBuyerDetails();

        // Fiuu finds the card by the details it has now, and takes the new ones
        // separately. An account that may not ask for them has to guess.
        $stored = $fiuu->storedBuyer($fiuu->tokenDetails($token)) ?: $current;

        $new = array_merge($current, $options);

        return $fiuu->updateToken($token, $stored, (string) json_encode(array_filter([
            'billing_name' => $new['name'],
            'billing_email' => $new['email'],
            'billing_mobile' => $new['mobile'],
            // Checkout gives Fiuu no customer ID, so one is only added on request.
            'custID' => $options['id'] ?? null,
        ], fn ($value) => (string) $value !== ''), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Push the current name, email and phone to Fiuu, for the default card.
     *
     * @return $this
     */
    public function syncFiuuCustomerDetails(): static
    {
        if ($this->hasFiuuToken()) {
            $this->updateFiuuCustomer();
        }

        return $this;
    }
}
