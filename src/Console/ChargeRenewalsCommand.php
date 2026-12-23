<?php

namespace OcGlobalTech\CashierFiuu\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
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

    public function handle(): int
    {
        $this->reconcilePending();

        $charged = $this->chargeDue();

        $this->info("Charged {$charged} subscription(s).");

        return self::SUCCESS;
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
                ->pending())
            ->orderBy('next_billing_at')
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function (Subscription $subscription) use (&$charged) {
                // renew() skips a subscription with a charge already awaiting
                // Fiuu, or one a webhook settled since this list was read.
                try {
                    if ($subscription->renew()) {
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

        $cutoff = Carbon::now()->subMinutes((int) config('cashier-fiuu.abandon_after', 1440));

        (new $model)->newQuery()
            ->pending()
            ->whereNotIn('type', [Transaction::TYPE_REFUND, Transaction::TYPE_RECURRING, Transaction::TYPE_CHARGE])
            ->whereNull('fiuu_id')
            ->where('created_at', '<=', $cutoff)
            ->oldest()
            ->limit((int) $this->option('limit'))
            ->get()
            ->each(function (Transaction $transaction) {
                if (! $this->reconcile($transaction)) {
                    return;
                }

                // A listener that throws must not stop everyone else's renewal.
                try {
                    $transaction->settle(Transaction::STATUS_FAILED, [], [], 'Abandoned: Fiuu never confirmed this payment.');
                } catch (Throwable $e) {
                    $this->error("Writing off order {$transaction->order_id} failed: {$e->getMessage()}");
                }
            });
    }

    /**
     * Refunds settle over days and never call back, so they are polled.
     */
    protected function reconcileRefund(Transaction $refund): void
    {
        try {
            $refund->refundStatus();
        } catch (Throwable $e) {
            $this->error("Refund status of {$refund->order_id} failed: {$e->getMessage()}");
        }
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
                ->pending()
                ->where('type', $refunds ? '=' : '!=', Transaction::TYPE_REFUND)
                ->where('created_at', '<=', $cutoff)
                ->oldest('updated_at')
                ->limit((int) $this->option('limit'))
                ->get()
                ->each(function (Transaction $transaction) use ($refunds) {
                    $refunds ? $this->reconcileRefund($transaction) : $this->reconcile($transaction);

                    // Through the query: a settlement that failed half way may
                    // have left the model with changes that must not be saved.
                    $transaction->newQuery()->whereKey($transaction->getKey())->touch();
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
            $this->error("Reconciling order {$transaction->order_id} failed: {$e->getMessage()}");

            // An answer that makes no sense counts: Fiuu may have no record of
            // the order. Being down does not, and neither does a listener that
            // threw, as Fiuu may just have said the payment was made.
            return $e instanceof FiuuRequestFailed
                && $e->getCode() < 500 && ! in_array($e->getCode(), [408, 429], true);
        }

        return true;
    }
}
