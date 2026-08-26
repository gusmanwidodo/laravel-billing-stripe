<?php

declare(strict_types=1);

namespace Gusmanwidodo\BillingStripe;

use Gusmanwidodo\Billing\Payments\PaymentProviderManager;
use Illuminate\Support\ServiceProvider;

class BillingStripeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/billing-stripe.php', 'billing-stripe');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/billing-stripe.php' => $this->app->configPath('billing-stripe.php'),
        ], 'billing-stripe-config');

        $this->app->afterResolving(PaymentProviderManager::class, function (PaymentProviderManager $manager): void {
            $manager->register($this->makeProvider(), asDefault: (bool) config('billing-stripe.as_default', false));
        });

        if ($this->app->resolved(PaymentProviderManager::class)) {
            $this->app->make(PaymentProviderManager::class)
                ->register($this->makeProvider(), asDefault: (bool) config('billing-stripe.as_default', false));
        }
    }

    private function makeProvider(): StripeProvider
    {
        return new StripeProvider(
            secretKey: (string) config('billing-stripe.secret_key', ''),
            webhookSecret: (string) config('billing-stripe.webhook_secret', ''),
            successUrl: (string) config('billing-stripe.success_url', ''),
            cancelUrl: (string) config('billing-stripe.cancel_url', ''),
            signatureTolerance: (int) config('billing-stripe.signature_tolerance', 300),
        );
    }
}
