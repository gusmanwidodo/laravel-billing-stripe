<?php

declare(strict_types=1);

namespace Gusmanwidodo\BillingStripe\Tests;

use Gusmanwidodo\Billing\BillingServiceProvider;
use Gusmanwidodo\BillingStripe\BillingStripeServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            BillingServiceProvider::class,
            BillingStripeServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('billing-stripe.secret_key', 'sk_test_123');
        $app['config']->set('billing-stripe.webhook_secret', 'whsec_test_secret');
        $app['config']->set('billing-stripe.success_url', 'https://example.com/ok');
        $app['config']->set('billing-stripe.cancel_url', 'https://example.com/cancel');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
        });
    }
}
