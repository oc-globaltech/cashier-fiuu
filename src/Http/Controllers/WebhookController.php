<?php

namespace OcGlobalTech\CashierFiuu\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Events\WebhookHandled;
use OcGlobalTech\CashierFiuu\Events\WebhookReceived;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Receives Fiuu's three payment status endpoints.
 *
 * The notification and callback URLs are the only trustworthy ones: the
 * return URL is a browser redirect and is treated as navigation, never as
 * proof of payment.
 */
class WebhookController extends Controller
{
    /**
     * The acknowledgement Fiuu waits for before it stops retrying a webhook.
     */
    const ACKNOWLEDGEMENT = 'CBTOKEN:MPSTATOK';

    public function __construct(protected Fiuu $fiuu)
    {
    }

    /**
     * Server to server notification. This is what actually settles a payment.
     */
    public function notify(Request $request): Response
    {
        return $this->handle($request);
    }

    /**
     * Deferred status change for non-realtime payments and recurring charges.
     */
    public function callback(Request $request): Response
    {
        return $this->handle($request);
    }

    /**
     * Browser redirect back from Fiuu's payment page.
     *
     * Nothing is recorded here. The payload is open to tampering, so the
     * customer is simply sent on their way and the webhook decides.
     */
    public function return(Request $request)
    {
        return redirect(config('cashier-fiuu.redirect_url', '/'));
    }

    /**
     * Apply a payment status notification to the matching transaction.
     */
    protected function handle(Request $request): Response
    {
        // The body only: Fiuu posts, so a query string is somebody else's.
        $payload = $request->post();

        $transaction = $this->transaction($payload['orderid'] ?? null);

        if (! $transaction) {
            $this->log('Fiuu notification for an unknown order.', $payload);

            // No acknowledgement: the row may not be visible yet, so let Fiuu retry.
            return new Response('Unknown order.', 404);
        }

        if (! $this->fiuu->verifyNotification($payload, $transaction->notificationKey())) {
            $this->log('Fiuu notification failed signature verification.', $payload);

            // No acknowledgement: an unverified payload must not stop the retries.
            return new Response('Invalid signature.', 403);
        }

        $payload = $this->withoutToken($payload);

        WebhookReceived::dispatch($payload);

        if (Cashier::$notificationHandler) {
            call_user_func(Cashier::$notificationHandler, $transaction, $payload);

            return $this->respond($payload);
        }

        $transaction->applyNotification($payload);

        WebhookHandled::dispatch($payload);

        return $this->respond($payload);
    }

    protected function transaction(mixed $orderId): ?Transaction
    {
        if (! is_string($orderId) || $orderId === '') {
            return null;
        }

        $model = Cashier::$transactionModel;

        return (new $model)->where('order_id', $orderId)->first();
    }

    /**
     * Take the card token out of a payload that events and handlers may log.
     *
     * It is not covered by the signature either: applyNotification() asks Fiuu
     * for the real one, and only needs to see that there was one.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withoutToken(array $payload): array
    {
        $extra = $payload['extraP'] ?? null;
        $fields = is_string($extra) ? json_decode($extra, true) : $extra;

        if ($extra !== null && str_contains((string) json_encode($extra), 'token')) {
            $payload['extraP'] = json_encode(['token' => '(hidden)'] + (is_array($fields) ? $fields : []));
        }

        return $payload;
    }

    /**
     * Acknowledge the webhook so Fiuu stops retrying it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function respond(array $payload): Response
    {
        if ((string) ($payload['nbcb'] ?? '') === '1') {
            return new Response(static::ACKNOWLEDGEMENT);
        }

        return new Response('OK');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function log(string $message, array $payload): void
    {
        if ($channel = config('cashier-fiuu.logger')) {
            // Anyone can post here, so what they send is kept short.
            $get = fn (string $field) => is_string($payload[$field] ?? null) ? Str::limit($payload[$field], 64) : null;

            Log::channel($channel)->warning($message, [
                'orderid' => $get('orderid'),
                'tranID' => $get('tranID'),
                'status' => $get('status'),
            ]);
        }
    }
}
