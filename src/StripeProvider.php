<?php

declare(strict_types=1);

namespace Gusmanwidodo\BillingStripe;

use Gusmanwidodo\Billing\Models\Invoice;
use Gusmanwidodo\Billing\Models\PaymentIntent;
use Gusmanwidodo\Billing\Payments\ChargeResult;
use Gusmanwidodo\Billing\Payments\PaymentProvider;
use Gusmanwidodo\Billing\Payments\RefundResult;
use Gusmanwidodo\Billing\Payments\WebhookEvent;
use Gusmanwidodo\Billing\Support\PaymentIntentStatus;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stripe payment provider for laravel-billing.
 *
 * - createCharge(): creates a Checkout Session and returns its id + hosted URL.
 * - verifyWebhook(): validates the Stripe-Signature header
 *   (t=<ts>,v1=<HMAC-SHA256(ts + "." + payload, webhookSecret)>) with a timestamp
 *   tolerance to reject replays.
 * - parseWebhook(): maps Stripe event types to a normalized WebhookEvent.
 * - refund(): creates a refund for the session's payment intent.
 *
 * All HTTP uses Laravel's Http facade so it is fully fakeable in tests.
 */
class StripeProvider implements PaymentProvider
{
    private const API_BASE = 'https://api.stripe.com/v1';

    public function __construct(
        private readonly string $secretKey,
        private readonly string $webhookSecret,
        private readonly string $successUrl = '',
        private readonly string $cancelUrl = '',
        private readonly int $signatureTolerance = 300,
    ) {
    }

    public function name(): string
    {
        return 'stripe';
    }

    public function createCharge(Invoice $invoice, int $amount, string $currency, array $options = []): ChargeResult
    {
        // Stripe uses the smallest currency unit (cents) — same as our minor units.
        $form = [
            'mode' => 'payment',
            'success_url' => $options['success_url'] ?? $this->successUrl,
            'cancel_url' => $options['cancel_url'] ?? $this->cancelUrl,
            'client_reference_id' => (string) $invoice->id,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($currency),
                    'unit_amount' => $amount,
                    'product_data' => ['name' => 'Invoice ' . $invoice->number],
                ],
            ]],
        ];

        $response = Http::asForm()
            ->withToken($this->secretKey)
            ->post(self::API_BASE . '/checkout/sessions', $this->flatten($form));

        if (! $response->successful()) {
            throw new RuntimeException('Stripe Checkout Session failed: ' . $response->body());
        }

        $data = $response->json();

        return new ChargeResult(
            externalId: $data['id'] ?? '',
            status: PaymentIntentStatus::PENDING,
            redirectUrl: $data['url'] ?? null,
            meta: ['payment_intent' => $data['payment_intent'] ?? null],
        );
    }

    /**
     * Verify the Stripe-Signature header:
     *   t=<timestamp>,v1=<HMAC-SHA256(timestamp + "." + payload, webhookSecret)>
     */
    public function verifyWebhook(string $payload, array $headers): bool
    {
        $header = $this->headerValue($headers, 'Stripe-Signature');
        if ($header === null) {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $segment) {
            [$k, $v] = array_pad(explode('=', trim($segment), 2), 2, '');
            $parts[$k][] = $v;
        }

        $timestamp = $parts['t'][0] ?? null;
        $signatures = $parts['v1'] ?? [];
        if ($timestamp === null || $signatures === []) {
            return false;
        }

        // Reject stale timestamps (replay protection).
        if ($this->signatureTolerance > 0 && abs(time() - (int) $timestamp) > $this->signatureTolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $this->webhookSecret);

        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    public function parseWebhook(string $payload, array $headers): WebhookEvent
    {
        $event = json_decode($payload, true) ?: [];
        $type = $event['type'] ?? 'unknown';
        $object = $event['data']['object'] ?? [];

        $status = $this->mapEventType($type, $object);

        // For checkout.session.* the id is the session id (our external_id).
        $externalId = $object['id'] ?? '';
        $amount = $object['amount_total'] ?? ($object['amount'] ?? null);
        $currency = isset($object['currency']) ? strtoupper((string) $object['currency']) : null;

        return new WebhookEvent(
            type: $type,
            externalId: (string) $externalId,
            status: $status,
            amount: $amount !== null ? (int) $amount : null,
            currency: $currency,
            raw: $event,
        );
    }

    /** Map a Stripe event type (+ object) to a billing status. */
    public function mapEventType(string $type, array $object): string
    {
        return match ($type) {
            'checkout.session.completed' => ($object['payment_status'] ?? 'paid') === 'paid'
                ? PaymentIntentStatus::SUCCEEDED
                : PaymentIntentStatus::PENDING,
            'checkout.session.async_payment_succeeded',
            'payment_intent.succeeded' => PaymentIntentStatus::SUCCEEDED,
            'checkout.session.expired' => PaymentIntentStatus::CANCELED,
            'checkout.session.async_payment_failed',
            'payment_intent.payment_failed' => PaymentIntentStatus::FAILED,
            'charge.refunded' => PaymentIntentStatus::REFUNDED,
            default => PaymentIntentStatus::PENDING,
        };
    }

    public function refund(PaymentIntent $intent, ?int $amount = null): RefundResult
    {
        // Prefer the payment_intent captured at charge time; fall back to session lookup.
        $paymentIntentId = $intent->meta['payment_intent'] ?? null;

        if ($paymentIntentId === null) {
            $session = Http::withToken($this->secretKey)
                ->get(self::API_BASE . '/checkout/sessions/' . $intent->external_id);
            $paymentIntentId = $session->json('payment_intent');
        }

        if (! $paymentIntentId) {
            throw new RuntimeException('Stripe refund failed: no payment_intent for this charge.');
        }

        $form = ['payment_intent' => $paymentIntentId];
        if ($amount !== null) {
            $form['amount'] = $amount;
        }

        $response = Http::asForm()
            ->withToken($this->secretKey)
            ->post(self::API_BASE . '/refunds', $form);

        if (! $response->successful()) {
            throw new RuntimeException('Stripe refund failed: ' . $response->body());
        }

        return new RefundResult(
            externalId: $response->json('id') ?? '',
            amount: $amount ?? $intent->amount,
            meta: ['response' => $response->json()],
        );
    }

    /** @param array<string, string> $headers */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return is_array($v) ? ($v[0] ?? null) : $v;
            }
        }

        return null;
    }

    /** Flatten a nested array into Stripe's bracketed form-encoding. */
    private function flatten(array $data, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                $result += $this->flatten($value, $name);
            } else {
                $result[$name] = $value;
            }
        }

        return $result;
    }
}
