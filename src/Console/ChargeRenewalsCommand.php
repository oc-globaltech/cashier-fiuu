<?php

namespace OcGlobalTech\CashierFiuu\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Events\PaymentUnresolved;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\PaymentMethod;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;
use Throwable;

/**
 * Charges every subscription that has come due.
 *
 * Fiuu runs no billing schedule of its own, so this command is what makes a
 * subscription recur. Run it on a schedule, at least hourly.
 */
class ChargeRenewalsCommand extends Command
{
    protected $signature = 'cashier:renew
                            {--limit=200 : How many due subscriptions to charge in one run}';

    protected $description = 'Charge Fiuu subscriptions that are due and reconcile pending charges';

    /** Whether Fiuu refuses further lookups for now. */
    protected bool $blocked = false;

    public function handle(): int
    {
        $this->blocked = false;

        app(Fiuu::class)->pauseBetweenLookups((float) config('cashier-fiuu.requery_pause', 5));

        try {
            return $this->renew();
        } finally {
            app(Fiuu::class)->pauseBetweenLookups(0);
        }
    }

    protected function renew(): int
    {
        $reconciled = true;

        // Whatever is wrong with one row, everyone else's renewal is still due.
        try {
            $this->reconcilePending();
        } catch (Throwable $e) {
            report($e);
            $this->error("Reconciling pending payments failed: {$e->getMessage()}");
            $reconciled = false;
        }

        if ($this->blocked) {
            $this->error('Fiuu blocks further lookups for now. The rest is asked about on the next run.');
        }

        $charged = $this->chargeDue();

        $this->info("Charged {$charged} subscription(s).");

        $this->withdrawRevokedCards();

        if ($unresolved = $this->reportUnresolved()) {
            $this->error("{$unresolved} charge(s) have had no answer from Fiuu and need looking into.");

            return self::FAILURE;
        }

        return $reconciled && ! $this->blocked ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Withdraw the cards Fiuu could not be asked to forget, once a day each.
     */
    protected function withdrawRevokedCards(): void
    {
        try {
            PaymentMethod::query()
                ->whereNotNull('revoked_at')
                ->whereNull('withdrawn_at')
                ->where('updated_at', '<=', Carbon::now()->subDay())
                ->oldest('updated_at')
                ->limit((int) $this->option('limit'))
                ->get()
                ->each(fn (PaymentMethod $method) => $method->withdraw());
        } catch (Throwable $e) {
            $this->error("Withdrawing removed cards failed: {$e->getMessage()}");
        }
    }

    /**
     * Raise the alarm for charges that hold back their subscription.
     *
     * Nothing here may end them, so without this the customer would keep
     * access unbilled and nobody would know.
     */
    protected function reportUnresolved(): int
    {
        $model = Cashier::$transactionModel;
        $reported = 'Fiuu has not said how this charge ended.';

        $unresolved = (new $model)->newQuery()
            ->undecided()
            ->whereIn('type', [Transaction::TYPE_RECURRING, Transaction::TYPE_CHARGE])
            ->where('created_at', '<=', Carbon::now()->subMinutes((int) config('cashier-fiuu.abandon_after', 1440)));

        (clone $unresolved)
            // One recorded as failed still has the reason of that refusal here.
            ->where(fn (Builder $query) => $query->whereNull('error_description')
                ->orWhere(fn (Builder $query) => $query->failed()->where('error_description', '!=', $reported)))
            ->oldest()
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function (Transaction $transaction) use ($reported) {
                try {
                    PaymentUnresolved::dispatch($transaction);

                    $transaction->newQuery()->whereKey($transaction->getKey())->undecided()
                        ->update(['error_description' => $reported]);
                } catch (Throwable $e) {
                    $this->error("Reporting order {$transaction->order_id} failed: {$e->getMessage()}");
                }
            });

        return $unresolved->count();
    }

    /**
     * Charge each due subscription exactly once.
     */
    protected function chargeDue(): int
    {
        $model = Cashier::$subscriptionModel;
        $charged = 0;

        (new $model)->newQuery()
            ->dueForRenewal()
            // One already awaiting Fiuu would only use up the limit.
            ->whereDoesntHave('transactions', fn ($query) => $query
                ->where('type', Transaction::TYPE_RECURRING)
                ->undecided())
            ->orderBy('next_billing_at')
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function (Subscription $subscription) use (&$charged) {
                // renew() skips a subscription with a charge already awaiting
                // Fiuu, or one a webhook settled since this list was read.
                try {
                    if (($transaction = $subscription->renew()) && ! $transaction->failed()) {
                        $charged++;
                    }
                } catch (Throwable $e) {
                    $this->error("Subscription {$subscription->getKey()}: {$e->getMessage()}");
                }
            });

        return $charged;
    }

    /**
     * Give up on payments Fiuu was never going to confirm.
     *
     * A customer who closed the hosted page leaves a row Fiuu may have no
     * record of at all, so requerying it can never resolve it. Left alone it
     * would be polled on every run. Each gets one last requery first, since
     * the regular pass may never have reached it, and is kept for the next run
     * if that gave no answer.
     *
     * A row with a Fiuu ID is one Fiuu took, and a charge against a stored card
     * may have been taken even though its reply was lost. Only Fiuu's own
     * answer ends those: failing one on a guess would charge the customer again
     * for money already taken. Holding the renewal back is the safer mistake.
     */
    protected function writeOffAbandoned(): void
    {
        $model = Cashier::$transactionModel;

        (new $model)->newQuery()
            ->pending()
            ->where($this->abandoned(...))
            ->oldest('updated_at')
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function (Transaction $transaction) {
                if ($this->blocked) {
                    return false;
                }

                if (! $this->reconcile($transaction) || $this->claimed($transaction)) {
                    $transaction->newQuery()->whereKey($transaction->getKey())->touch();

                    return null;
                }

                // A listener that throws must not stop everyone else's renewal.
                try {
                    $transaction->settle(Transaction::STATUS_FAILED, [], [], 'Abandoned: Fiuu never confirmed this payment.');
                } catch (Throwable $e) {
                    $this->error("Writing off order {$transaction->order_id} failed: {$e->getMessage()}");
                }

                return null;
            });
    }

    /**
     * How long Fiuu is asked about a payment it reported but does not confirm.
     */
    protected function claimsExpire(): Carbon
    {
        return Carbon::now()->subDays(30);
    }

    protected function claimed(Transaction $transaction): bool
    {
        $fresh = $transaction->fresh();

        return (isset($fresh?->payload['claimed']) || isset($fresh?->payload['awaiting'])) && $fresh->created_at?->gte($this->claimsExpire());
    }

    protected function abandoned(Builder $query): void
    {
        $query->whereNotIn('type', [Transaction::TYPE_REFUND, Transaction::TYPE_RECURRING, Transaction::TYPE_CHARGE])
            ->whereNull('fiuu_id')
            // Fiuu says somebody paid or still may, so silence proves nothing.
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('payload->claimed')->whereNull('payload->awaiting'))
                ->orWhere('created_at', '<', $this->claimsExpire()))
            ->where('created_at', '<=', Carbon::now()->subMinutes((int) config('cashier-fiuu.abandon_after', 1440)));
    }

    /**
     * Refunds settle over days and never call back, so they are polled.
     */
    protected function reconcileRefund(Transaction $refund): void
    {
        try {
            $refund->refundStatus();
        } catch (Throwable $e) {
            $this->noteBlock($e);

            $this->error("Refund status of {$refund->order_id} failed: {$e->getMessage()}");
        }
    }

    /**
     * Asking on while Fiuu refuses to answer would only prolong it, so the
     * rest waits for the next run.
     */
    protected function noteBlock(Throwable $e): void
    {
        $this->blocked = $this->blocked || ($e instanceof FiuuRequestFailed && $e->getCode() === 429);
    }

    /**
     * Ask Fiuu about charges whose callback never arrived.
     */
    protected function reconcilePending(): void
    {
        $model = Cashier::$transactionModel;

        $cutoff = Carbon::now()->subMinutes((int) config('cashier-fiuu.requery_after', 120));

        $this->writeOffAbandoned();

        // Checkouts are reconciled too: an abandoned hosted page never calls
        // back, and without this its subscription stays incomplete forever.
        // Refunds get their own pass, as they take days and would otherwise
        // crowd charges out of the batch until those were written off. The one
        // asked about longest ago goes first, so rows Fiuu never answers for
        // cannot fill the batch on every run.
        foreach ([true, false] as $refunds) {
            (new $model)->newQuery()
                ->undecided()
                ->where('type', $refunds ? '=' : '!=', Transaction::TYPE_REFUND)
                // Asked about above. In both passes, rows could take turns in
                // such a way that some never reach the write-off.
                ->whereNot($this->abandoned(...))
                ->where('created_at', '<=', $cutoff)
                ->oldest('updated_at')
                ->limit((int) $this->option('limit'))
                ->get()
                ->each(function (Transaction $transaction) use ($refunds) {
                    if ($this->blocked) {
                        return false;
                    }

                    $refunds ? $this->reconcileRefund($transaction) : $this->reconcile($transaction);

                    // Through the query: a settlement that failed half way may
                    // have left the model with changes that must not be saved.
                    $transaction->newQuery()->whereKey($transaction->getKey())->touch();

                    return null;
                });
        }
    }

    /**
     * @return bool whether Fiuu gave an answer and it was dealt with
     */
    protected function reconcile(Transaction $transaction): bool
    {
        try {
            $transaction->reconcile();
        } catch (Throwable $e) {
            $this->noteBlock($e);

            $this->error("Reconciling order {$transaction->order_id} failed: {$e->getMessage()}");

            // An answer that makes no sense counts: Fiuu may have no record of
            // the order. Being down does not, and neither does a listener that
            // threw, as Fiuu may just have said the payment was made.
            return $e instanceof FiuuRequestFailed && $e->getCode() === 0;
        }

        return true;
    }
}
