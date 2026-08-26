<?php

declare(strict_types=1);

use Gusmanwidodo\Billing\BillingManager;
use Gusmanwidodo\Billing\Payments\PaymentProviderManager;
use Gusmanwidodo\Billing\Support\InvoiceStatus;
use Gusmanwidodo\Billing\Support\PaymentIntentStatus;
use Gusmanwidodo\BillingStripe\StripeProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const WEBHOOK_SECRET = 'whsec_test_secret';

function billing(): BillingManager
{
    return app(BillingManager::class);
}

function invoiceFor(int $total = 5000): \Gusmanwidodo\Billing\Models\Invoice
{
    return billing()->newInvoice('USD')->number('INV-ST-1')->addItem('Item', $total)->create();
}

/** Build a Stripe-Signature header for a payload (t=<ts>,v1=<hmac>). */
function stripeSig(string $payload, ?int $timestamp = null, string $secret = WEBHOOK_SECRET): string
{
    $ts = $timestamp ?? time();
    $sig = hash_hmac('sha256', $ts . '.' . $payload, $secret);

    return "t={$ts},v1={$sig}";
}

function checkoutEvent(string $sessionId, string $type = 'checkout.session.completed', array $overrides = []): string
{
    return json_encode([
        'type' => $type,
        'data' => ['object' => array_merge([
            'id' => $sessionId,
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => 5000,
            'currency' => 'usd',
            'payment_intent' => 'pi_123',
        ], $overrides)],
    ]);
}

// ---- REGISTRATION ----

it('registers itself as the stripe provider', function () {
    $providers = app(PaymentProviderManager::class);
    expect($providers->has('stripe'))->toBeTrue()
        ->and($providers->provider('stripe'))->toBeInstanceOf(StripeProvider::class);
});

// ---- CHARGE (Checkout Session) ----

it('creates a Checkout Session and returns the hosted url', function () {
    Http::fake([
        'api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_test_abc',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_abc',
            'payment_intent' => 'pi_123',
        ], 200),
    ]);

    $invoice = invoiceFor(5000);
    $intent = billing()->charge($invoice, provider: 'stripe');

    expect($intent->status)->toBe(PaymentIntentStatus::PENDING)
        ->and($intent->provider)->toBe('stripe')
        ->and($intent->external_id)->toBe('cs_test_abc')
        ->and($intent->meta['redirect_url'])->toContain('checkout.stripe.com')
        ->and($intent->meta['payment_intent'])->toBe('pi_123');

    Http::assertSent(function ($request) {
        $body = $request->data();
        return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $body['mode'] === 'payment'
            && $body['line_items[0][price_data][unit_amount]'] === 5000
            && $body['line_items[0][price_data][currency]'] === 'usd'
            && str_starts_with($request->header('Authorization')[0], 'Bearer sk_test_');
    });
});

it('throws when the Checkout Session fails', function () {
    Http::fake(['*/checkout/sessions' => Http::response(['error' => ['message' => 'bad']], 400)]);

    expect(fn () => billing()->charge(invoiceFor(), provider: 'stripe'))
        ->toThrow(RuntimeException::class);
});

// ---- WEBHOOK signature verification (real HMAC-SHA256 + timestamp) ----

it('verifies a correctly-signed webhook', function () {
    $provider = app(PaymentProviderManager::class)->provider('stripe');
    $payload = checkoutEvent('cs_test_abc');

    expect($provider->verifyWebhook($payload, ['Stripe-Signature' => stripeSig($payload)]))->toBeTrue();
});

it('REJECTS a webhook with a wrong signature', function () {
    $provider = app(PaymentProviderManager::class)->provider('stripe');
    $payload = checkoutEvent('cs_test_abc');
    $bad = 't=' . time() . ',v1=deadbeef';

    expect($provider->verifyWebhook($payload, ['Stripe-Signature' => $bad]))->toBeFalse();
});

it('REJECTS a tampered payload (signature computed for a different body)', function () {
    $provider = app(PaymentProviderManager::class)->provider('stripe');
    $original = checkoutEvent('cs_test_abc');
    $sig = stripeSig($original);
    $tampered = checkoutEvent('cs_test_abc', overrides: ['amount_total' => 999999]);

    expect($provider->verifyWebhook($tampered, ['Stripe-Signature' => $sig]))->toBeFalse();
});

it('REJECTS a replayed webhook outside the timestamp tolerance', function () {
    $provider = app(PaymentProviderManager::class)->provider('stripe');
    $payload = checkoutEvent('cs_test_abc');
    $old = time() - 4000; // beyond the 300s tolerance

    expect($provider->verifyWebhook($payload, ['Stripe-Signature' => stripeSig($payload, $old)]))->toBeFalse();
});

it('rejects a webhook with no Stripe-Signature header', function () {
    expect(app(PaymentProviderManager::class)->provider('stripe')->verifyWebhook('{}', []))->toBeFalse();
});

// ---- WEBHOOK end-to-end ----

it('handles a verified checkout.session.completed and records a payment', function () {
    Http::fake(['*/checkout/sessions' => Http::response(['id' => 'cs_test_abc', 'url' => 'https://x', 'payment_intent' => 'pi_123'], 200)]);
    $invoice = invoiceFor(5000);
    billing()->charge($invoice, provider: 'stripe'); // external_id = cs_test_abc

    $payload = checkoutEvent('cs_test_abc');
    $intent = billing()->handleWebhook('stripe', $payload, ['Stripe-Signature' => stripeSig($payload)]);
    $invoice->refresh();

    expect($intent->status)->toBe(PaymentIntentStatus::SUCCEEDED)
        ->and($invoice->amount_paid)->toBe(5000)
        ->and($invoice->status)->toBe(InvoiceStatus::PAID);
});

it('rejects a forged webhook end-to-end (records nothing)', function () {
    Http::fake(['*/checkout/sessions' => Http::response(['id' => 'cs_test_abc', 'url' => 'https://x', 'payment_intent' => 'pi_123'], 200)]);
    $invoice = invoiceFor(5000);
    billing()->charge($invoice, provider: 'stripe');

    $payload = checkoutEvent('cs_test_abc');
    expect(fn () => billing()->handleWebhook('stripe', $payload, ['Stripe-Signature' => 't=' . time() . ',v1=forged']))
        ->toThrow(RuntimeException::class);

    expect($invoice->fresh()->amount_paid)->toBe(0);
});

// ---- EVENT MAPPING ----

it('maps Stripe event types to billing statuses', function () {
    $p = app(PaymentProviderManager::class)->provider('stripe');

    expect($p->mapEventType('checkout.session.completed', ['payment_status' => 'paid']))->toBe(PaymentIntentStatus::SUCCEEDED)
        ->and($p->mapEventType('checkout.session.completed', ['payment_status' => 'unpaid']))->toBe(PaymentIntentStatus::PENDING)
        ->and($p->mapEventType('payment_intent.succeeded', []))->toBe(PaymentIntentStatus::SUCCEEDED)
        ->and($p->mapEventType('checkout.session.expired', []))->toBe(PaymentIntentStatus::CANCELED)
        ->and($p->mapEventType('payment_intent.payment_failed', []))->toBe(PaymentIntentStatus::FAILED)
        ->and($p->mapEventType('charge.refunded', []))->toBe(PaymentIntentStatus::REFUNDED);
});

// ---- REFUND ----

it('refunds a succeeded intent via the Stripe API', function () {
    Http::fake([
        '*/checkout/sessions' => Http::response(['id' => 'cs_test_abc', 'url' => 'https://x', 'payment_intent' => 'pi_123'], 200),
        '*/refunds' => Http::response(['id' => 're_123', 'status' => 'succeeded'], 200),
    ]);

    $invoice = invoiceFor(5000);
    billing()->charge($invoice, provider: 'stripe');
    $payload = checkoutEvent('cs_test_abc');
    $intent = billing()->handleWebhook('stripe', $payload, ['Stripe-Signature' => stripeSig($payload)]);
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::PAID);

    $intent = billing()->refund($intent);
    $invoice->refresh();

    expect($intent->status)->toBe(PaymentIntentStatus::REFUNDED)
        ->and($invoice->amount_paid)->toBe(0);

    // Refund used the payment_intent captured at charge time.
    Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/refunds')
        && ($request->data()['payment_intent'] ?? null) === 'pi_123');
});
