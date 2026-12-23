# Cashier Fiuu

[![tests](https://github.com/oc-globaltech/cashier-fiuu/actions/workflows/tests.yml/badge.svg)](https://github.com/oc-globaltech/cashier-fiuu/actions/workflows/tests.yml)

Cashier Fiuu provides an expressive, fluent interface to [Fiuu's](https://fiuu.com) payment and recurring billing services. It handles almost all of the boilerplate subscription billing code you are dreading writing. In addition to basic subscription management, Cashier can handle trials, plan swaps, subscription "quantities", cancellation grace periods, and refunds.

It is modelled directly on [Laravel Cashier (Stripe)](https://laravel.com/docs/billing), so if you know that package you already know this one.

## How Fiuu differs from Stripe

Read this section before anything else. It explains every design decision in the package.

**Fiuu does not run subscriptions.** Stripe holds your plans, bills on its own schedule and tells you what happened. Fiuu charges an amount against a stored card token whenever you ask it to, and nothing more. This package is therefore the billing engine: plans, intervals, trials, grace periods and renewal dates all live in your database, and the `cashier:renew` command is what actually moves money.

**A first card token costs a real payment.** Fiuu rejects any transaction of 1.00 or less. It does publish a Zero Dollar Verification API, but that one needs the raw card number, which would put your application inside PCI scope, or a token it has already issued. Neither can mint a *first* token, so one only exists after a real payment through Fiuu's hosted payment page. This means:

- A new customer's first payment is always a redirect, never an API call.
- A trial still takes one small real payment to tokenize the card. Cashier charges `cashier-fiuu.trial_charge` (default 2.00) once, records it as a `verification` transaction, and starts normal billing when the trial ends.

**Payments are confirmed asynchronously.** A recurring charge returns only `accepted` or `failed`; the real result arrives later on your callback URL. Cashier never marks a payment as paid, and never advances a billing period, until Fiuu confirms it.

**There is no invoice object.** Cashier's `transactions` table is both the charge record and the invoice.

### Prerequisites from Fiuu

Before this package can do anything, ask [support@fiuu.com](mailto:support@fiuu.com) to:

1. **Enable tokenization and the `extraP` response parameter** on your merchant ID. Without it you never receive a card token, and nothing can ever recur.
2. **Enable the Recurring API** for your merchant ID.
3. **Register the domain** your webhook URLs live on. Fiuu refuses callbacks to unregistered domains.

For sandbox testing you must also whitelist your environment's IP address in the sandbox merchant portal, or the demo banks will refuse you.

## Installation

Cashier Fiuu requires PHP 8.1 or higher and Laravel 10, 11, 12 or 13.

The package is hosted in a private repository, so Composer has to be told where
to find it. Add the repository to your application's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/oc-globaltech/cashier-fiuu.git",
            "no-api": true
        }
    ],
    "config": {
        "preferred-install": {
            "oc-globaltech/*": "source"
        }
    }
}
```

Then require the package:

```bash
composer require oc-globaltech/cashier-fiuu:^2.0
```

`no-api` and `preferred-install` are both needed for a private repository:
without them Composer asks GitHub's API for a dist archive, which answers 404
unless the request is authenticated. Together they make Composer clone over
HTTPS with plain git, which reuses the credentials you already use to push.

You need read access to the repository. Locally that means the credential
helper behind your ordinary `git clone`; if you authenticate with SSH instead,
use `git@github.com:oc-globaltech/cashier-fiuu.git` as the URL. On CI, where
neither exists, pass a token with read-only access to the repository:

```yaml
env:
  COMPOSER_AUTH: '{"github-oauth":{"github.com":"${{ secrets.COMPOSER_TOKEN }}"}}'
```

Publish and run the migrations:

```bash
php artisan vendor:publish --tag="cashier-fiuu-migrations"
php artisan migrate
```

No migration runs until you publish it. If you bill a model other than
`App\Models\User`, [name it](#billable-model) before you migrate: the
migrations take its table and foreign key from `Cashier::$customerModel`.

To take one-off payments without the package's subscriptions table or its card
columns on your customer, publish only the transactions table:

```bash
php artisan vendor:publish --tag="cashier-fiuu-transactions"
```

Fiuu may still send a card token, so override
`updateDefaultPaymentMethodFromExtraP()` on your billable model to store it
elsewhere, or return `null` to drop it. Without a subscriptions table, do not
schedule `cashier:renew`: call `reconcile()` on pending payments and
`refundStatus()` on pending refunds yourself, and check your setup with
`php artisan cashier:check --without-renewals`.

Publish the configuration file to `config/cashier-fiuu.php`:

```bash
php artisan vendor:publish --tag="cashier-fiuu-config"
```

Once your credentials are in `.env`, confirm the application can actually bill:

```bash
php artisan cashier:check
```

It reports your credentials, hosts, webhook routes and renewal schedule as
pass, warn or fail rows, calls Fiuu to prove the merchant ID, verify key and
secret key are accepted, and exits non-zero if anything in it failed. A refused
secret key only warns, but fix it: no payment is confirmed without it. Pass `--offline` to skip
the calls to Fiuu. A merchant ID Fiuu calls invalid usually means `FIUU_SANDBOX`
points at the wrong portal; the check says which way to flip it.

### Versioning

Cashier Fiuu follows semantic versioning. Releases are tagged `v2.0.0`, and each minor line keeps its own branch for maintenance:

| Branch | Latest release | Laravel |
| ------ | -------------- | ------- |
| `2.0`  | `v2.0.0`       | 10 - 13 |
| `1.4`  | not released   | 10 - 13 |
| `1.3`  | `v1.3.2`       | 10 - 13 |
| `1.2`  | `v1.2.0`       | 10 - 13 |
| `1.1`  | `v1.1.0`       | 10 - 13 |
| `1.0`  | `v1.0.1`       | 10 - 13 |

Requiring `^2.0` picks up every 2.x release, which is what you want. Composer resolves from the tags, so the branch names only matter if you track unreleased work:

```bash
composer require oc-globaltech/cashier-fiuu:2.0.x-dev
```

That needs `"minimum-stability": "dev"` and `"prefer-stable": true` in your application, and it moves under you. Pin a tag for anything you deploy.

### Configuration

Add your Fiuu credentials to your `.env` file:

```ini
FIUU_MERCHANT_ID=your-merchant-id
FIUU_VERIFY_KEY=your-verify-key
FIUU_SECRET_KEY=your-secret-key
FIUU_SANDBOX=true
FIUU_CURRENCY=MYR
```

If your merchant profile has **extended vcode** switched on, set `FIUU_EXTENDED_VCODE=true`. The setting must match Fiuu's, or every payment request is rejected as tampered.

### Billable model

Add the `Billable` trait to your billable model:

```php
use OcGlobalTech\CashierFiuu\Billable;

class User extends Authenticatable
{
    use Billable;
}
```

Cashier assumes your billable model is `App\Models\User`. To change it, call `useCustomerModel` in a service provider:

```php
use OcGlobalTech\CashierFiuu\Cashier;

Cashier::useCustomerModel(Team::class);
```

Cashier uses your model's `getForeignKey()` to resolve relationship columns, so a `Team` model expects `team_id` in the subscriptions and transactions tables, and the migrations create it. If your custom model uses a different key, override `getForeignKey()`. Cashier reads the customer's `name`, `email` and `phone`; override `fiuuName()`, `fiuuEmail()` and `fiuuPhone()` when they live on another model.

The `subscribed` middleware asks the signed-in user, so if that is not your billable model, give it a `subscribed()` method that asks the one that is.

If your billable model uses soft deletes, `Cashier::findBillable()` will search trashed records too.

### UUID keys

The migrations give each key and foreign key the type its model uses. For UUID
keys, extend the models and register them **before** you migrate:

```php
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Transaction extends \OcGlobalTech\CashierFiuu\Transaction
{
    use HasUuids;
}

Cashier::useTransactionModel(Transaction::class);
Cashier::useSubscriptionModel(Subscription::class);   // extended the same way
```

Your customer model's own key decides the type of the customer column. If you
name a subclass anything else, set its `$table`. Tables that already exist are
not converted. A string key has to be a UUID or ULID from Laravel's own traits.

If your customer table is created by a migration dated after `2024_01_01`, rename
the published `create_customer_columns` file so that it runs later.

`laravel/cashier` also creates a `subscriptions` table. To run both, give your
subscription model another `$table` and use that name in the published migration.

### Webhooks

Cashier registers three routes for you:

| Route | Purpose |
| --- | --- |
| `POST /fiuu/notify` | Server to server notification. **This is what settles a payment.** |
| `POST /fiuu/callback` | Deferred status changes and recurring results. |
| `GET|POST /fiuu/return` | Browser redirect back from the payment page. Redirects only; never trusted. |
| `GET /fiuu/notify`, `GET /fiuu/callback` | Answers `200 OK` for the merchant portal's URL "Check" button. Settles nothing. |

Register the `notify` and `callback` URLs in your Fiuu merchant portal. Cashier verifies every notification's `skey` and refuses anything that does not match, and it acknowledges each callback with `CBTOKEN:MPSTATOK` so Fiuu stops retrying. A notification gets a plain `OK`.

These routes are registered without the `web` middleware group, so they are not subject to CSRF verification.

To define the routes yourself, call `Cashier::ignoreRoutes()` in a service
provider's `register()` method and name yours `cashier.notify`,
`cashier.callback` and `cashier.return`: checkout sends Fiuu those URLs.

#### Handling notifications yourself

A verified notification is settled inside Fiuu's request. To record it first
and settle it from a queue, take it over in a service provider:

```php
Cashier::handleNotificationsUsing(function (Transaction $transaction, array $payload) {
    $receipt = Receipt::create(['order_id' => $transaction->order_id, 'payload' => $payload]);

    SettlePayment::dispatch($receipt);
});
```

The payload is signed, but nobody has asked Fiuu about it yet: record it, and
let `applyNotification()` decide whether it was paid. The callback gets every
verified delivery, repeats included, so recognising a
repeat is up to you. Fiuu is acknowledged when it returns; if it throws, Fiuu
is not, and will retry. `WebhookHandled` does not fire. In the job, settle the
payment as Cashier would have:

```php
$transaction->applyNotification($payload);
```

It throws while Fiuu cannot confirm the payment, so let the job retry.

#### Every payment is confirmed

A notification that says a payment was made is not taken at its word. Cashier
looks the transaction up at Fiuu first, and takes the amount, the currency and
the card from that answer. Until Fiuu says yes, the payment stays pending and
the notification is not acknowledged, so Fiuu sends it again; after that
`cashier:renew` keeps asking, for up to 30 days, or for a charge to a saved card
until it is settled. A sale that Fiuu only holds, which a customer can bring
about by editing the payment request, stays pending until Fiuu takes or releases
the money.

This is one extra request per payment, to `q_by_tid.php` on the API host, and a
second to `q_by_oid.php` when a card was saved and the first answer lacks it.
**Ask Fiuu for the request limit on your account.** Its documentation allows 30
`q_by_tid` and 10 `q_by_oid` requests a second in one place, and one query every
5 seconds in another, and says it blocks IP addresses that ask too often. While
you are blocked, payments stay pending.

`cashier:renew` therefore leaves `FIUU_REQUERY_PAUSE` seconds, 5 by default,
between its lookups, and stops asking until its next run once Fiuu says it is
blocked. It looks up before it charges, so 100 pending payments delay the
renewals by over 8 minutes. Lower the pause only if Fiuu confirms a higher
limit. Lookups for a notification are not held back.

### Scheduling renewals

**Nothing recurs without this.** Schedule the renewal command in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('cashier:renew')->hourly()->withoutOverlapping();
```

The command charges every subscription that has fallen due and requeries any charge whose callback never arrived. A charge already awaiting Fiuu's answer locks its subscription, so overlapping runs cannot bill it twice, but keep `withoutOverlapping()`: a run can take long, and two at once ask Fiuu twice as often. Add `->onOneServer()` if more than one server runs the scheduler.

### Currency configuration

Cashier's default currency is Malaysian Ringgit (MYR). You may change it with the `FIUU_CURRENCY` environment variable, and set the locale used to format money for display with `FIUU_CURRENCY_LOCALE`. Formatting locales other than `en` require the `ext-intl` PHP extension.

### Plans

Naming your prices in `config/cashier-fiuu.php` keeps them out of your controllers:

```php
'plans' => [
    'pro' => [
        'amount' => 4990,      // Minor units: RM 49.90
        'currency' => 'MYR',
        'interval' => 'month',
        'interval_count' => 1,
        'trial_days' => 14,
    ],

    'enterprise' => [
        'amount' => 19900,
        'interval' => 'year',
    ],
],
```

A named plan supplies the defaults for every subscription started on it, so the
call site is just the plan name:

```php
$user->newSubscription('default', 'pro')->checkout();
```

Every value is a default. A fluent call made afterwards still wins, so
`->price(2000)->yearly()` overrides the configured amount and interval, and a
plan name that is not in the config file simply leaves the builder as it was.

A subscription copies the amount and interval at the moment it is created.
**Changing a price here never reprices the customers already on that plan**;
they keep what they agreed to until you `swap()` them onto something else,
which is almost always what you want when a price goes up.

## Customers

### Retrieving customers

```php
$user->hasFiuuToken();  // Has a card been tokenized yet?
$user->fiuuToken();     // The Fiuu card token, or null.
```

Fiuu has no customer object. A card token *is* the customer, as far as the gateway is concerned.

### Syncing customer details

Push the current name, email and phone to Fiuu so the default card stays attached to the right buyer:

```php
$user->syncFiuuCustomerDetails();
```

Or update explicitly:

```php
$result = $user->updateFiuuCustomer(['name' => 'New Name', 'email' => 'new@example.com']);
```

Both ask Fiuu for the details it has now, because it finds the card by those. Fiuu enables both requests on request. `$result['status']` says whether the change was made; `syncFiuuCustomerDetails()` does not.

Retrieve what Fiuu knows about the token:

```php
$details = $user->asFiuuToken();
```

### Billing details

Fiuu ties a saved card to the customer's name, email and mobile number, so passing placeholder values detaches the token from the customer and breaks one-click payments. Override these accessors if your model stores them elsewhere:

```php
public function fiuuName(): ?string
{
    return $this->contact_name;
}

public function fiuuEmail(): ?string
{
    return $this->billing_email;
}

public function fiuuPhone(): ?string
{
    return $this->contact_number;
}
```

## Payment methods

Every card a customer pays with is saved for them. One of them is the default,
which renewals and `charge()` use:

```php
$user->paymentMethods();              // Collection of PaymentMethod, newest first
$user->findPaymentMethod($id);        // PaymentMethod|null, only ever their own
$user->hasDefaultPaymentMethod();
$user->defaultPaymentMethod();        // PaymentMethod|null
$user->updateDefaultPaymentMethod($id);
```

A `PaymentMethod` exposes the card details Fiuu returned with the token:

```php
$method->id;           // safe to put in a form
$method->brand();      // "Visa"
$method->lastFour();   // "0012"
$method->isDefault();
(string) $method;      // "Visa •••• 0012"
```

The token itself is left out of `toArray()` and JSON. It is all it takes to
charge the card through your merchant account, so keep it out of pages and logs.

The methods that take a card accept its ID or a `PaymentMethod`, and throw
`InvalidPaymentMethod` for a card that is not this customer's. Always go through
the customer: `PaymentMethod::find($id)` and route model binding find anybody's.

### Adding a payment method

Send the customer through a checkout. Cashier saves the card once Fiuu confirms the payment, makes it the default, and moves every subscription onto it.

If Fiuu already holds a card for the customer, save it by its token:

```php
$user->addPaymentMethod($token);
```

This asks Fiuu's Token API for the customer's cards, and throws `InvalidPaymentMethod` for a token it does not list. Fiuu enables that API on request. The card does not become the default. Fiuu may go by the name, email and phone on the customer, so only take a token from somebody who has verified those.

### Deleting a payment method

```php
$user->revokePaymentMethod($id);   // stop charging it, and withdraw it at Fiuu
$method->delete();                 // the same
$user->deletePaymentMethod($id);   // only stop charging it here
```

Without an argument the first and last remove the default card. When a customer asks you to remove their card, use `revokePaymentMethod()`: `deletePaymentMethod()` leaves the token valid at Fiuu.

A removed card is taken off the customer and their subscriptions at once, whatever Fiuu answers. Fiuu finds a card by the name, email and phone it was paid with, so Cashier asks Fiuu for those first, in case the customer's have changed. Fiuu enables that lookup and the deletion on request. If Fiuu could not withdraw it, `cashier:renew` tries again once a day. Its row stays, marked as removed, so a payment made before the removal does not bring the card back when Fiuu confirms it. A card another customer has saved too is only withdrawn when the last of them removes it.

**Remove a customer's cards before you delete the customer.** Nothing does it for you, and the cards would stay valid at Fiuu:

```php
$user->paymentMethods()->each->delete();
$user->delete();
```

Removing the default card does not promote another one. Subscriptions then fail their next renewal and lapse after `FIUU_MAX_RETRIES`, unless you call `updateDefaultPaymentMethod()` or a new card is stored.

### 3-D Secure and card verification

The `Payment` class wraps a transaction and exposes Fiuu's 3-D Secure and zero-dollar verification APIs with an API similar to Cashier Stripe:

```php
use OcGlobalTech\CashierFiuu\Payment;

$payment = $transaction->asPayment();

$payment->isSuccessful();          // bool
$payment->isPending();             // bool
$payment->requiresConfirmation();  // bool — true when 3-D Secure may be needed
$payment->amount();                // "RM 50.00"
$payment->rawAmount();             // 5000
$payment->refresh();               // read it again, asking Fiuu unless it was paid

$payment->capture();               // take money held on the card, or part of it
$payment->cancel();                // release it instead

$payment->authenticate(['return_url' => route('cashier.return')]);
$payment->verifyCard('12', '2030');
```

`authenticate()` returns the redirect URL Fiuu gives for 3-D Secure. `verifyCard()` checks whether a stored token is still live without charging it.

## Subscriptions

### Creating subscriptions

For a customer with no card on file, start a checkout. This returns a redirect to Fiuu's hosted payment page:

```php
use Illuminate\Http\Request;

Route::post('/subscribe', function (Request $request) {
    return $request->user()
        ->newSubscription('default', 'pro')
        ->price(2900)      // Minor units: RM 29.00
        ->monthly()
        ->checkout();
});
```

The subscription is created immediately in an `incomplete` state and becomes `active` when Fiuu confirms the payment on your notification URL.

For a customer whose card is already tokenized, charge it directly:

```php
$subscription = $user->newSubscription('default', 'pro')
    ->price(2900)
    ->monthly()
    ->create();
```

`create()` throws `InvalidPaymentMethod` if no token is on file, and `PaymentFailed` if Fiuu refuses the first charge.

Available intervals are `daily()`, `weekly()`, `monthly()` and `yearly()`, each accepting an interval count, or `interval('month', 3)` directly.

#### Quantities

```php
$user->newSubscription('default', 'seats')
    ->price(1000)
    ->quantity(5)
    ->monthly()
    ->checkout();
```

The charged amount is `price × quantity`.

#### Choosing a payment channel

Only card channels issue the token that recurring billing needs, so a subscription checkout should name one rather than show Fiuu's full channel list:

```php
->checkout(['channel' => 'creditAN']);
```

Set a default with `FIUU_CHANNEL`.

### Protecting routes

The `subscribed` middleware turns away a customer with no active subscription:

```php
Route::get('/dashboard', ...)->middleware('subscribed');

// A specific plan, on a specific subscription type:
Route::get('/reports', ...)->middleware('subscribed:default,enterprise');
```

A browser is redirected to `config('cashier-fiuu.subscribe_redirect')`, which
defaults to `/billing`; a request that expects JSON gets a `402 Payment
Required` instead.

### Checking subscription status

```php
if ($user->subscribed('default')) {
    // ...
}

if ($user->subscribedToPlan('pro', 'default')) {
    // ...
}

if ($user->onPlan('pro')) {
    // ...
}
```

`subscribed()` returns `true` for subscriptions that are active, on trial, or within their cancellation grace period, which makes it well suited to a middleware:

```php
public function handle($request, Closure $next)
{
    if ($request->user() && ! $request->user()->subscribed('default')) {
        return redirect('/billing');
    }

    return $next($request);
}
```

#### Incomplete state

A subscription awaiting its first payment is `incomplete`. It grants nothing:

```php
if ($user->subscription('default')->incomplete()) {
    // The first payment has not cleared yet.
}
```

#### Incomplete payments

`hasIncompletePayment()` covers both a first payment that has not cleared and a refused renewal, and `latestPayment()` is the newest payment, paid or not:

```php
if ($user->hasIncompletePayment('default')) {
    $payment = $user->subscription('default')->latestPayment();   // Payment|null

    $payment?->isFailed();
}
```

#### Past due state

If a renewal is refused, the subscription becomes `past_due` and its billing date moves to the retry window rather than staying in the past, so the renewal command does not charge the same declining card on every run. It still counts as valid, which gives you room to warn the customer:

```php
if ($user->subscription('default')->pastDue()) {
    // ...
}
```

To take access away as soon as a renewal is refused, call this in a service provider:

```php
Cashier::deactivatePastDue();
```

`valid()`, `active()`, the `active` scope, `subscribed()` and the `subscribed` middleware then say no until a retry is paid. Renewals are still retried. Canceling a past due subscription ends it at once, as there is no paid period left.

After `FIUU_MAX_RETRIES` consecutive refusals the subscription is canceled outright. Both knobs live in `config/cashier-fiuu.php`:

```
FIUU_RETRY_AFTER=1440   # minutes to wait before retrying a refused renewal
FIUU_MAX_RETRIES=3      # refusals accepted before the subscription is canceled
```

#### Subscription scopes

```php
$active = Subscription::query()->active()->get();
$due = Subscription::query()->dueForRenewal()->get();
```

Available scopes: `active`, `incomplete`, `pastDue`, `canceled`, `notCanceled`, `ended`, `recurring`, `onTrial`, `notOnTrial`, `expiredTrial`, `onGracePeriod`, `notOnGracePeriod`, `dueForRenewal`.

### Changing plans

```php
$user->subscription('default')->swap('premium', 4900);
```

The customer keeps the period they paid for, and the new price applies from the next charge onwards. Fiuu charges a flat amount per request, so there is nothing to prorate.

To charge the new plan's full price immediately instead:

```php
$user->subscription('default')->swapAndInvoice('premium', 4900);
```

`swapAndInvoice()` throws `SubscriptionUpdateFailure` for a subscription that is incomplete, canceled or already has a charge pending. If Fiuu declines the charge, the previous plan is restored and the period already paid for is left alone.

### Subscription quantity

```php
$subscription->incrementQuantity();
$subscription->incrementQuantity(5);
$subscription->decrementQuantity();
$subscription->updateQuantity(10);
```

The new quantity applies at the next renewal.

### Subscription trials

Fiuu cannot verify a card for free, so a trial takes one small real payment to tokenize it:

```php
$user->newSubscription('default', 'pro')
    ->price(2900)
    ->monthly()
    ->trialDays(14)
    ->checkout();
```

The customer is charged `cashier-fiuu.trial_charge` once, the subscription is put on trial, and normal billing begins when the trial ends. `trialUntil()` accepts a date instead of a number of days.

```php
$subscription->onTrial();
$subscription->hasExpiredTrial();
$subscription->endTrial();
$subscription->extendTrial(now()->addDays(7));
$subscription->skipTrial();
```

#### Trials without a card

To offer a trial without collecting payment at all, set `trial_ends_at` on the customer record:

```php
$user = User::create([
    // ...
    'trial_ends_at' => now()->addDays(10),
]);

$user->onGenericTrial();  // true
```

Start a normal subscription when the trial ends.

### Cancelling subscriptions

```php
$user->subscription('default')->cancel();
```

The subscription stays valid until the end of the period already paid for. During that window `subscribed()` still returns `true` and `onGracePeriod()` returns `true`.

```php
$user->subscription('default')->cancelNow();       // Immediately.
$user->subscription('default')->cancelAt($date);   // At a specific date.
```

### Resuming subscriptions

```php
$user->subscription('default')->resume();
```

A subscription may only be resumed while it is within its grace period. Cancelling one whose first payment never cleared ends it at once, as there is no paid period to run out.

## Charges

### Simple charge

Charge the stored card token for a one-off amount in minor units:

```php
$transaction = $user->charge(5000, ['description' => 'One month of support']);
```

The transaction is `pending` until Fiuu's callback confirms it.

If Fiuu's reply is lost, `charge()` throws and the charge stays pending. Calling it again for the same amount throws `FiuuRequestFailed`, with that charge in `$e->transaction`, until it is settled. 

**A queued job that may run twice must pass an `order_id` of its own**, at most 32 characters and the same on every attempt. It can only be used once. Without it, a job retried after the first charge was settled as paid charges again.

**Do not call `charge()`, `refund()`, `capture()` or `void()` inside a database transaction of your own.** When they throw, your rollback also removes the record that something was sent, and the next attempt could move the money a second time.

### Charge with a hosted payment page

For a customer with no token, or for a channel other than card:

```php
return $user->checkout(5000, ['bill_desc' => 'Annual conference ticket']);
```

Any extra option is passed through to Fiuu's payment page as a request parameter. The ones worth knowing have methods of their own:

```php
return $user->checkout(5000)
    ->channel('credit')          // open straight onto one payment channel
    ->saveCard()                 // tick "save this card" for them; 'force' locks it ticked
    ->installments(12)           // offer the amount as a 12 month plan
    ->language('cn')             // 'en' or 'cn'
    ->country('MY')
    ->cancelUrl(route('cart'))   // where to send them if they abandon the page
    ->hideSavedCards()           // do not offer cards they have saved before
    ->escrow();                  // hold the payment in escrow
```

No saved card means no token, and no token means no recurring billing, so `saveCard()` matters on any checkout you intend to renew.

### Authorizing without charging

Fiuu can hold an amount on a card and take it later:

```php
$checkout = $user->authorize(5000);
```

The transaction is recorded as an authorization rather than a payment, because the money has not moved. Take it when you are ready to:

```php
$transaction->capture();        // take the whole amount held
$transaction->capture(3000);    // or less; never more
$transaction->void();           // release it instead
```

A hold is captured once. If Fiuu's answer never arrives, call `capture()` again: it asks Fiuu whether the money was taken before it sends anything. After a lost answer to a **partial** capture it may throw instead, because Fiuu does not document what the hold looks like then. Look it up in the merchant portal, and record what you find: `$transaction->update(['payload' => null])` if nothing was taken, so that you can capture again, or `$transaction->update(['type' => 'checkout', 'amount' => 3000, 'payload' => null])` if it was. `capture()` and `void()` throw `FiuuRequestFailed` once the money is no longer held.

Capturing turns the row into an ordinary `checkout` payment, for the amount actually taken. `authorized()` tells the two apart, and `void()` also works on a payment you want to cancel outright — Fiuu allows that only on the day it was made, and it is a refund after that. A voided payment stays `paid`: the reversal is recorded in `$transaction->refunds`, already `paid`, for the whole amount. Once any of it was refunded, or a refund is pending, `void()` throws: a reversal names no amount, so refund the rest instead. If Fiuu's answer never arrives, the reversal stays pending with the money reserved until you call `void()` again. A voided hold becomes `failed`.

Tell Fiuu before you start using pre-authorization; they enable it per merchant.

### Refunding charges

```php
$user->refund($orderId);         // Full refund.
$user->refund($orderId, 1000);   // Partial refund of RM 10.00.
```

Or straight from a transaction:

```php
$transaction->refund();
$transaction->refundable();   // Amount left to refund, in minor units.
```

Each refund is recorded as its own transaction hanging off the payment it came from, because Fiuu can accept a refund today and reject it a week later:

```php
$transaction->refunds;           // every refund taken out of this payment
$transaction->refunded_amount;   // the total that has not been rejected
```

A refund starts `pending` and is settled by `cashier:renew`, which asks Fiuu for its status. A rejected refund returns its amount to `refundable()`. Fiuu accepts refunds within 180 days of the transaction and takes 7-14 days to process them. A same-day void uses a different API, exposed as `Fiuu::reverse()`.

Refunds and money only held on a card share the `transactions` table, so exclude them when you total revenue:

```php
$user->transactions()->paid()->whereNotIn('type', [Transaction::TYPE_REFUND, Transaction::TYPE_AUTHORIZATION])->sum('amount');
```

## Transactions

```php
$transactions = $user->transactions;

foreach ($transactions as $transaction) {
    $transaction->amount();        // "RM 29.00"
    $transaction->paid_at;
    $transaction->channel;
}
```

```php
$transaction->paid();
$transaction->pending();
$transaction->failed();
$transaction->requery();   // Ask Fiuu for the authoritative status.
$transaction->reconcile(); // Requery and apply the answer, as cashier:renew does.
```

`reconcile()` is what an app polling for a payment it just started should
call. Until `FIUU_REQUERY_AFTER` has passed, a refusal that Fiuu gave no
transaction ID leaves the row pending, since it only means the customer has
not paid yet.

Transaction types are `checkout`, `recurring`, `charge` and `verification`.

## Invoices

Fiuu has no native invoice object, so Cashier treats each successful transaction as an invoice. This provides API parity with Laravel Cashier (Stripe):

```php
$invoices = $user->invoices();

foreach ($invoices as $invoice) {
    $invoice->date();           // Carbon|null
    $invoice->total();          // "RM 29.00"
    $invoice->rawTotal();       // 2900 (minor units)
    $invoice->amountRefunded(); // "RM 0.00"
    $invoice->refunds();        // Collection of refund transactions
}
```

Find one by order ID:

```php
$invoice = $user->findInvoice('ord-1');
```

Create an invoice for a one-off charge:

```php
$invoice = $user->invoiceFor('Annual conference ticket', 5000);
```

## Events

| Event | Fired when |
| --- | --- |
| `WebhookReceived` | A payment notification with a valid signature arrived. |
| `WebhookHandled` | A verified notification has been applied. Not fired when you handle notifications yourself. |
| `PaymentSucceeded` | Fiuu confirmed a payment. |
| `PaymentFailed` | Fiuu refused a payment. |
| `PaymentPaidLate` | Fiuu took the money for a payment already recorded as failed. See [Late payments](#late-payments). |
| `PaymentMismatched` | Fiuu took another amount or currency than the order asked for. See [Money that does not match](#money-that-does-not-match). |
| `DuplicatePaymentReported` | An order already paid was paid again. See [Money that does not match](#money-that-does-not-match). |
| `PaymentUnresolved` | Fiuu has not said how a renewal or `charge()` ended. See [Unanswered charges](#unanswered-charges). |
| `FailureReportedAfterPaid` | Fiuu reported a failure for a payment already paid. See [Failures after payment](#failures-after-payment). |
| `SubscriptionCreated` | A subscription record was created. |
| `SubscriptionRenewed` | A subscription's payment cleared and its period advanced. |
| `SubscriptionPaymentSucceeded` | A subscription payment cleared (distinct from one-off charges). |
| `SubscriptionPaymentFailed` | A subscription payment was refused. |
| `SubscriptionCanceled` | A subscription was canceled. |
| `SubscriptionResumed` | A canceled subscription was resumed within its grace period. |

Payment and subscription events fire inside the database transaction that settles the payment. A listener that throws rolls the settlement back, and Fiuu's retry or the next `cashier:renew` applies it again, so make fulfilment listeners `ShouldQueue` rather than doing slow or non-repeatable work inline. Give them `public $afterCommit = true;` (or set `after_commit` on the queue connection), or a worker may pick the job up before the settlement commits, or even after it rolls back.

```php
use OcGlobalTech\CashierFiuu\Events\PaymentFailed;

Event::listen(function (PaymentFailed $event) {
    $event->transaction->owner->notify(new PaymentProblem($event->transaction));
});
```

### Late payments

Fiuu can confirm a payment after it was recorded as failed: the customer
retried a declined card on the same order, or the confirmation came after the
payment was written off. The transaction becomes `paid` and `PaymentPaidLate`
fires in place of `PaymentSucceeded`.

A renewal still pays for the period it was meant for, so the customer is not
charged again, and `$event->renewed` is true. If the subscription has ended
since, it stays ended, and the period paid for becomes its grace period.

For anything else `$event->renewed` is false: a first payment, a plan change, a
renewal whose retry was paid already, or one of an ended subscription that the
customer has replaced. No subscription starts or moves and no
card is stored. **Listen for it: you hold money for something not delivered.**
Refund it, or deliver after all:

```php
use OcGlobalTech\CashierFiuu\Events\PaymentPaidLate;

Event::listen(function (PaymentPaidLate $event) {
    if ($event->renewed) {
        return;
    }

    RefundLatePayment::dispatch($event->transaction)->afterCommit();
});
```

To deliver, call `$transaction->storeToken($event->card)`, then
`$subscription->recordFirstPayment($transaction)` to start the subscription or
`recordSuccessfulPayment($transaction)` to renew it. Without the card a started
subscription has nothing to charge.

If a retry is on its way to Fiuu when the first renewal turns out to be paid, it
cannot be called back. Should it be paid too, it buys the period after.

### Unanswered charges

When the reply to a renewal or a `charge()` is lost, Fiuu may or may not have
taken the money. Cashier keeps asking, and neither gives the charge up nor sends
it again, so its subscription is not billed and stays valid meanwhile. The same
goes for one Fiuu refused, then reported paid, and never confirmed. After
`FIUU_ABANDON_AFTER` minutes, `PaymentUnresolved` fires once and `cashier:renew`
exits non-zero on every run until the charge is settled. Look the order up in the
merchant portal, then:

```php
$transaction->settle('paid', ['tranID' => '77001']);   // Fiuu took it: its ID is needed to refund it
$transaction->settle('failed');                        // it did not: a renewal is tried again
```

### Money that does not match

The customer's browser carries the payment request to Fiuu, so its amount or
currency can be edited on the way. When Fiuu reports a payment that is not what
the order asked for, the transaction becomes `failed`, nothing is delivered, and
`PaymentMismatched` fires after `PaymentFailed`. **Fiuu holds that money:**
`$event->payload` says how much, so refund it through the merchant portal or
settle it with the customer.

A renewal or `charge()` cannot be edited by the customer, so a difference there
means Fiuu took another amount than you asked for. It stays `pending`, which also
holds back the next renewal, until you look into it and call
`$transaction->settle('paid')` or `$transaction->settle('failed')`.

`DuplicatePaymentReported` fires when an order already paid is paid again. The
transaction keeps the first payment; `$event->payload['tranID']` is the second,
which you will usually want to refund.

### Failures after payment

A paid transaction stays paid whatever Fiuu says later, but a failure reported
for it, by webhook or by `reconcile()`, fires `FailureReportedAfterPaid` with
Fiuu's own payload. It can be a chargeback, a reversal (including one you asked
for with `void()`), or a late notice for another attempt on the same order:
compare `$event->payload['tranID']` (`TranID` from a requery) with
`$event->transaction->fiuu_id`. Fiuu repeats notices, so the listener must cope
with seeing one twice.

## Testing

`Cashier::fake()` stands in for Fiuu. It intercepts every outbound call to your
configured Fiuu hosts, and settles payments by driving your own webhook route
with correctly signed payloads, so you never have to compute an `skey` yourself:

```php
use OcGlobalTech\CashierFiuu\Cashier;

public function test_a_customer_can_subscribe(): void
{
    $fiuu = Cashier::fake();

    $user = User::factory()->create();

    $checkout = $user->newSubscription('default', 'pro')->checkout();

    // Nothing is active until Fiuu confirms the payment.
    $this->assertFalse($user->subscribed());

    $fiuu->settle($checkout->transaction(), token: 'TK_TEST_1');

    $this->assertTrue($user->fresh()->subscribed());
}
```

The three outcomes Fiuu can report:

```php
$fiuu->settle($transaction);                 // paid
$fiuu->settle($transaction, 'TK_TEST_1');    // paid, and a card token stored
$fiuu->fail($transaction, 'Do not honour');  // refused
$fiuu->pend($transaction);                   // accepted but not yet cleared
```

Each drives the real webhook controller, so the signature check, the token
storage, the dunning rules and your event listeners all run. A notification the
controller rejects raises a `RuntimeException` rather than quietly returning,
because a helper named `settle()` that settles nothing is worse than a failure.

Renewals are charged against the fake too, and can be refused:

```php
$fiuu->refuseRecurring('Token not found');

$transaction = $subscription->charge();

$this->assertTrue($transaction->failed());
```

Asked what became of a payment, by `reconcile()` or `cashier:renew`, the fake says
an accepted charge was paid and a checkout you never settled was not.

`Cashier::fake()` is additive: it only stubs the Fiuu hosts, so your own
`Http::fake()` calls for other services keep working. Calling it twice returns
the same instance rather than a second, inert one.

To drive a webhook by hand instead, the package's own test suite shows the full
payload and how its `skey` is computed. Run it with:

```bash
composer test
composer analyse   # Larastan, level 5
```

The tests use SQLite in memory. To run them on Postgres, name an empty
database; **everything in it is dropped before each test**:

```bash
CASHIER_TEST_PGSQL_URL=pgsql://user:password@127.0.0.1:5432/cashier_test composer test
```

CI runs both on every push and pull request, across Laravel 10 to 13, once
with the lowest versions `composer.json` allows, and once on Postgres. Existing type noise is
kept in `phpstan-baseline.neon`; new code should not add to it.

## The Fiuu API

Cashier wraps the endpoints it needs to bill. Every other endpoint Fiuu publishes is on the client, reached through `Cashier::fiuu()`, and each returns Fiuu's response as an array.

```php
use OcGlobalTech\CashierFiuu\Cashier;
```

### Status and reconciliation

```php
Cashier::fiuu()->requery('77001', '50.00');           // one payment, by transaction ID
Cashier::fiuu()->queryByOrderId('ord-1', '50.00');    // one payment, by order ID
Cashier::fiuu()->queryOrderAttempts('ord-1');         // every attempt on one order
Cashier::fiuu()->queryByOrderIds(['ord-1']);          // bulk, last 24 hours
Cashier::fiuu()->queryByTransactionIds(['77001']);    // bulk, last 30 days
Cashier::fiuu()->queryMaster('77001');                // a sub merchant's payment
Cashier::fiuu()->gateQuery('77001', '50.00');         // the gateway's own view
Cashier::fiuu()->dailyReport('2024-01-01');           // every transaction in a window
Cashier::fiuu()->settlementReport('2024-01-01');      // end of day settlement
Cashier::fiuu()->refundReport('2024-01-01');          // held back from a batch
Cashier::fiuu()->requestNotification($payload);       // ask Fiuu to resend a notification
```

Each lookup reaches back a different distance: 180 days by transaction ID, 7 days by order ID, 30 days for bulk transaction IDs, and only 24 hours for bulk order IDs or the gateway query. Rate limits run from 5 to 30 requests per second and Fiuu blocks excessive callers without warning, so schedule these rather than calling them per request.

### Merchant information

```php
Cashier::fiuu()->channels();              // which channels are enabled and up
Cashier::fiuu()->channelSuccessRate();    // recent success rate per channel
Cashier::fiuu()->balance();               // settled merchant balance
Cashier::fiuu()->fxRates();               // exchange rates against the ringgit
Cashier::fiuu()->binInfo('519603');       // brand, bank and country behind a card
Cashier::fiuu()->recurringPlans();        // plans defined in the merchant portal
```

### Money

```php
Cashier::fiuu()->refundStatusByTransaction('77001');       // every refund on a payment
Cashier::fiuu()->staticQr('DuitNowSQR', 'ord-1', '50.00'); // a QR code to scan and pay
Cashier::fiuu()->voidPendingCash('77001', '50.00');        // cancel an unpaid cash order
Cashier::fiuu()->voidPendingNonCash('ref-1', 'FPX', '50.00');
```

### Cards

```php
Cashier::fiuu()->verifyCard('tok_1', 'ref-1', '12', '2030');
Cashier::fiuu()->authenticateCard('ref-1', '50.00', $returnUrl);  // run 3-D Secure
Cashier::fiuu()->authenticationStatus('auth-9');                  // and read its result
```

`verifyCard()` is Fiuu's zero dollar verification: it says whether a stored card is still live without charging it.

### Tokens

Fiuu's Token API manages stored cards directly, and Cashier exposes all five actions:

```php
$buyer = ['id' => $user->id, 'name' => 'Ali', 'email' => 'ali@example.com', 'mobile' => '0163331111'];

Cashier::fiuu()->retrieveToken($buyer);              // find the token Fiuu holds for a buyer
Cashier::fiuu()->tokenDetails('tok_1');              // the buyer behind a token
Cashier::fiuu()->updateToken('tok_1', $buyer, $new); // change those details, $new as JSON
Cashier::fiuu()->deleteToken('tok_1', $buyer);       // revoke it
Cashier::fiuu()->tokenize($buyer, $encryptedCard);   // create one outright
```

Most applications want `$user->revokePaymentMethod()` rather than `deleteToken()` directly; it does the same thing and forgets the token locally too.

### What Cashier will not do for you

Three of Fiuu's endpoints want the card number itself: `tokenize()` and `installmentTenures()` take it as a blob encrypted with Fiuu's RSA public key, and Fiuu's direct server payment API takes it outright. Cashier will pass an encrypted value you have prepared, but it will never build one, and it has no method that accepts a plain card number.

This is not squeamishness. A card number reaching your servers puts your application inside PCI DSS scope, which is a compliance programme, not a library feature. Take cards on Fiuu's hosted page and you stay outside it, which is why `checkout()` is the only way this package starts a first payment.

### Hosts

Fiuu serves its API from four hosts, and Cashier routes each call to the right one: the API host for lookups, the payment host for channel status and tokens, and two legacy Razer hosts for the Card APIs and recurring charges. Fiuu publishes no sandbox equivalent for the Card or recurring hosts, so Cashier throws rather than send a sandbox request to production. Ask Fiuu support for yours:

```ini
FIUU_SANDBOX_RECURRING_URL=
FIUU_SANDBOX_CARD_URL=
FIUU_SANDBOX_CARD_API_URL=
```

## Upgrading to 2.0

- A successful payment is looked up at Fiuu before it is recorded, and its card
  comes from that answer rather than from `extraP`. See
  [Every payment is confirmed](#every-payment-is-confirmed). A test that posts a
  signed notification itself has to fake that lookup, or send it with
  `Cashier::fake()->notify()`, `settle()` or `fail()`.
- Customers can have several saved cards, in a new `fiuu_payment_methods` table.
  Publish the migrations again and migrate in the same deploy: it copies the
  card each customer has now. Until then payments are recorded and renewed, but
  a customer cannot list or remove a card. See [Payment methods](#payment-methods).
- `PaymentMethod` is a model. `owner()` is its relation, so use `$method->owner`,
  and `toArray()` returns `id`, `brand` and `last_four`, without the token.
  `new PaymentMethod($user)` no longer works: use `$user->defaultPaymentMethod()`.
- `revokePaymentMethod()` and `deletePaymentMethod()` take the card to remove. If
  you override one without that parameter, it removes the default card instead.
- `syncSubscriptionTokens()` is gone. `updateDefaultPaymentMethod()` does its work.
- The card token is hidden from the JSON of customers and subscriptions, and
  `payload` from that of transactions.
- `revokePaymentMethod()` removes the card here even if Fiuu cannot be reached,
  where it used to throw and leave the card in use.
- `$transaction->payload` and the payment events no longer hold `extraP`. In the
  webhook events, and in what `handleNotificationsUsing()` receives, the token in
  it reads `(hidden)`. Take the card from the customer once the payment is settled.
- A payment confirmed after it was recorded as failed fires `PaymentPaidLate`,
  not `PaymentSucceeded`, and no longer starts or revives its subscription. A
  renewal still counts, and sets `$event->renewed`: do not refund that one. See
  [Late payments](#late-payments).
- `WebhookReceived` fires once the signature is checked. It no longer fires for
  forged notifications or unknown orders.
- `void()` on a payment records a reversal in `$transaction->refunds` and
  leaves the payment `paid`. It used to rewrite the payment to `failed`.
  Voiding a hold still does.
- A failure reported for a paid payment fires `FailureReportedAfterPaid`. It
  used to be ignored. The payment still stays paid.
- If you extended `WebhookController` and overrode `apply()` or `extraP()`,
  that work is now `Transaction::applyNotification()`. An override of
  `transaction()` must accept `mixed`, and `respond()` lost its `$status`. An
  override of `ChargeRenewalsCommand::reconcile()` must return `bool`.
- A `capture()` of part of a hold is not sent again when Fiuu's answer was lost.
- The config key is `cashier-fiuu`, so the package can run beside
  `laravel/cashier`. Rename `config/cashier.php` to `config/cashier-fiuu.php`
  and change `config('cashier.…')` to `config('cashier-fiuu.…')`. Route names
  and commands are unchanged.
- `laravel/cashier` reads four of the old environment variables too. Rename
  `CASHIER_PATH`, `CASHIER_CURRENCY`, `CASHIER_CURRENCY_LOCALE` and
  `CASHIER_LOGGER` to `FIUU_PATH`, `FIUU_CURRENCY`, `FIUU_CURRENCY_LOCALE` and
  `FIUU_LOGGER`, both in `.env` and in the renamed config file, whose `env()`
  calls still carry the old names. If you changed the path and miss this, the webhook moves back
  to `/fiuu` and Fiuu's notices get a 404.
- `cashier:renew` no longer writes off a charge against a stored card, even one
  whose reply from Fiuu was lost. It stays pending until Fiuu says how it ended,
  and its subscription is not charged again meanwhile. Past `FIUU_ABANDON_AFTER`
  it fires `PaymentUnresolved` and the command exits non-zero. See
  [Unanswered charges](#unanswered-charges).
- A renewal Fiuu turns away because it is busy, or because of your merchant ID
  or key, no longer counts towards `max_retries`.
- `requery()` and `reconcile()` on a failed payment first ask Fiuu for every
  attempt on the order, so a payment made with a second card is found.
- A subscription canceled while its renewal is pending stays canceled when Fiuu
  confirms the charge. The period it paid for becomes the grace period.
- `cashier:renew` waits `FIUU_REQUERY_PAUSE` seconds, 5 by default, between its
  lookups, so a run can take many minutes. Schedule it `withoutOverlapping()`. Set
  the pause to 0 in tests that run it without `Cashier::fake()`.
- A renewal for a deleted customer is recorded as failed instead of charging the
  card the subscription still holds.
- `charge()` on a subscription that has ended brings it back, with a new period
  from the day it is paid. During the grace period it extends that period.
- A refused `charge()` before the billing date leaves the subscription as it is.
- `quantity()` and `updateQuantity()` throw for anything below 1. A subscription
  that already has such a quantity fails its renewals and lapses.
- `subscription()` returns a valid subscription before a newer one that is not.
- `Subscription::recordSuccessfulPayment()` takes a second parameter. Add it if
  you override the method.
- A declined `swapAndInvoice()` no longer counts towards `max_retries`.
- Webhooks read the request body only, and refuse a payload whose `status` is not
  `00`, `11` or `22` or whose `domain` is not your merchant ID. A notification
  for an unknown order is no longer acknowledged, so Fiuu sends it again.
- `void()` throws `FiuuRequestFailed` once any of the payment was refunded, while a
  refund of it is pending, and when it was voided already.
- `charge()` throws `FiuuRequestFailed` while an earlier one for the same customer
  and amount has had no answer, unless you pass an `order_id`. So does
  `newSubscription()->add()` for the same type. A timeout in `charge()` is a
  `FiuuRequestFailed` too, no longer a `ConnectionException`.
- Order IDs are at most 32 characters, the length Fiuu documents for the ones it
  sends back. Those of customers with UUID keys used to have 40.
- A payment whose amount or currency is not what the order asked for delivers
  nothing and fires `PaymentMismatched`. See
  [Money that does not match](#money-that-does-not-match).
- A second successful payment on a paid order fires `DuplicatePaymentReported`.
- `refund()` throws `FiuuRequestFailed` for more than is left of the payment. If
  the request itself fails, or the answer is unclear, the refund stays pending with its money reserved, and
  calling `refund()` again with the same amount sends that same refund.
  `cashier:renew` frees the money if Fiuu never received it.
- `cashier:check` fails while a 1.x `config/cashier.php` is still there, while the
  config file reads an old variable name, and while a table is missing. It also
  takes `--without-renewals`.
- `invoices()` no longer lists money that is only held.
- The `subscribed` middleware no longer replaces one of your own with that name.
- A captured hold becomes a `checkout` transaction, not a `charge`. `capture()`
  throws for anything but a paid hold, and for more than was held.
- `settle()` throws for any status but `paid`, `failed` and `pending`.
- No migration runs unless you publish it. If you never published them, do so
  now: the file names are the same, so tables you already have are not created
  again. Or set `Cashier::$runsMigrations = true` in a service provider's
  `register()` method to load them from the package as before.
- The published migrations take key types from your models, so UUID keys work.
  See [UUID keys](#uuid-keys). Integer keys are created as before.
- New: `Cashier::handleNotificationsUsing()` hands verified notifications to
  your application instead of settling them inline. See
  [Handling notifications yourself](#handling-notifications-yourself).

## Upgrading to 1.3.2

Nothing to migrate and nothing breaking.

- `Transaction::reconcile()` requeries a transaction and applies the answer,
  as `cashier:renew` does. Call it instead of copying the command's code. A
  refusal with no transaction ID, on a row younger than `FIUU_REQUERY_AFTER`,
  leaves the row pending.
- `GET /fiuu/notify` and `GET /fiuu/callback` answer `200 OK`, so the merchant
  portal's URL check passes. If you added your own GET routes for this, you
  can remove them.
- `cashier:check` also tests the secret key, and suggests flipping
  `FIUU_SANDBOX` when Fiuu calls the merchant ID invalid.

## Upgrading to 1.3.1

A security patch for the billing lifecycle, with nothing to migrate. Some
behaviour is deliberately stricter:

- `valid()` and `subscribed()` no longer count a trial whose first payment has
  not cleared, or one canceled outright. `cancel()` on an incomplete
  subscription now ends it at once, so it can no longer be resumed.
- `Subscription::charge()` no longer throws `InvalidPaymentMethod` when no card
  is on file. It records a failed charge instead, so the subscription goes
  past due and lapses after `FIUU_MAX_RETRIES`. It throws
  `SubscriptionUpdateFailure` if a charge is already pending. The new
  `renew()` is what `cashier:renew` calls: it charges only if the
  subscription is still due once the lock is held, and returns `null`
  otherwise.
- `deletePaymentMethod()` and `revokePaymentMethod()` clear the token from the
  customer's subscriptions too, and a new card reaches all of them.
- `swapAndInvoice()` refuses incomplete, canceled and pending subscriptions,
  and restores the previous plan when the charge is declined.
- `Payment::validate()` throws `IncompletePayment` for a failed payment, not
  only for a pending one.
- A paid transaction is final: a later failure notice for it is acknowledged
  and ignored. Settling a payment, from the webhook or from a requery, now
  happens in one locked database transaction, so a retry cannot apply it
  twice and a failure half way rolls it back. See [Events](#events) for what
  that means for listeners.
- A renewal Fiuu confirms after it was written off, and after the
  subscription was canceled for it, revives the subscription: the money was
  taken. A cancellation still inside its grace period is left alone.
- Before writing off an abandoned charge, `cashier:renew` asks Fiuu about it
  one last time. Pending refunds are reconciled in their own pass.
- The default order ID keeps its random suffix for long (UUID) customer keys.
  Renewals for UUID-keyed customers were failing on a duplicate order ID.
- Add `->withoutOverlapping()` to your `cashier:renew` schedule.

## Upgrading to 1.3

Nothing to migrate and nothing breaking: 1.3 only adds. Worth knowing:

- `php artisan cashier:check` reports whether the application can bill at all.
- Prices can be named under `plans` in `config/cashier.php`. Existing call
  sites that pass `->price()` keep working and still win over a named plan.
- `swap()`'s second argument is now optional: `swap('enterprise')` takes the
  amount from the named plan, and leaves the seat count alone. Passing an
  amount explicitly behaves exactly as before.
- `Cashier::fake()` replaces hand-built webhook payloads in your tests. See
  [Testing](#testing).
- The `subscribed` middleware is registered for you.
- An empty `merchant_id`, `verify_key` or `secret_key` now throws
  `InvalidConfiguration` naming the missing variable, instead of signing
  requests with an empty string and leaving Fiuu to reject them.
- If you extended `WebhookController` and overrode `keyFor()`, that method is
  now `Transaction::notificationKey()`.

## Upgrading to 1.2

Nothing to migrate and nothing breaking: 1.2 only adds. Worth knowing:

- Every endpoint Fiuu publishes is now reachable through `Cashier::fiuu()`, bar the three that want a raw card number.
- `$user->revokePaymentMethod()` withdraws a token at Fiuu. The README previously said no such API existed; it does.
- `$user->authorize()` holds money without taking it, and `$transaction->capture()` takes it.
- Payment page options such as `saveCard()`, `installments()` and `language()` have methods on `Checkout`.

## Upgrading to 1.1

Publish and run the new migration, which adds `parent_id` to the transactions table:

```bash
php artisan vendor:publish --tag="cashier-fiuu-migrations" --force
php artisan migrate
```

Two behaviour changes worth knowing:

- `$transaction->refund()` and `$user->refund()` now return the `Transaction` they refunded rather than Fiuu's raw response array. Read the refund itself from `$transaction->refunds`.
- `refunded_amount` is now derived from refund rows. A transaction refunded under 1.0 has an amount but no rows, so its next refund recalculates from zero. Refund those through the merchant portal instead, or backfill a refund row for them.

Payments now expire: a pending payment older than `FIUU_ABANDON_AFTER` minutes (a day by default) is written off as failed, rather than being requeried forever.

## Notes and limitations

- **The recurring endpoint is still on Fiuu's legacy Razer domain.** Fiuu's specification publishes it as `https://pay.merchant.razer.com/RMS/API/Recurring/input_v7.php`. Override `FIUU_RECURRING_URL` when that changes.
- **There is no published sandbox host for the recurring endpoint.** Ask Fiuu support for yours and set `FIUU_SANDBOX_RECURRING_URL`. Until you do, Cashier throws rather than send a sandbox charge to the production host.
- **Recurring callbacks are signed with the verify key**, per the Recurring API specification, while hosted payment callbacks are signed with the secret key. If your account signs recurring callbacks with the secret key instead, set `FIUU_RECURRING_CALLBACK_KEY=secret`.
- **DirectDebit e-mandates are processed in batches**, twice per working day, with results arriving the next working day. Set `FIUU_RECORD_TYPE=E` to use them and expect the delay.
- **No coupons, tax handling, metered billing, multi-price subscriptions or proration.** None of these exist in Fiuu's API; building them would mean building a second billing system on top of this one.
- **Invoices are transaction wrappers, not PDFs.** Fiuu has no native invoice object, so Cashier's `Invoice` class wraps a `Transaction`. It provides API parity with Cashier Stripe but cannot generate PDFs.
- **3-D Secure is exposed via the `Payment` class.** Fiuu runs 3-D Secure on its hosted page by default, but `$transaction->asPayment()->authenticate()` exposes the standalone Card Authentication API for applications that need to run it themselves.
- **Cashier never touches a card number.** Fiuu's direct server payment API, `tokenize()` and `installmentTenures()` all want one, so the first two take an already encrypted blob and the third is not wrapped at all. See "What Cashier will not do for you".
- **Fiuu's legacy recurring endpoint (`Recurring/input.php`) is not wrapped**; the v7 endpoint supersedes it. Nor is `query/vcode.php`, which is a checksum calculator for developers rather than a payment API.

## License

Cashier Fiuu is open-sourced software licensed under the [MIT license](LICENSE.md).
