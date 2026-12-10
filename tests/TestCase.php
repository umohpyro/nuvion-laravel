<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Nuvion\Client;
use Nuvion\Laravel\NuvionServiceProvider;
use Nuvion\Laravel\Payments;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected FakeNuvion $nuvion;

    protected function getPackageProviders($app): array
    {
        return [NuvionServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('nuvion.accounts', ['GBP' => 'acc-gbp', 'EUR' => 'acc-eur', 'NGN' => 'acc-ngn']);
        $app['config']->set('nuvion.webhook_secret', 'nv_wsk_test');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->nuvion = new FakeNuvion;
        $this->app->instance(Client::class, new Client([
            'api_key' => 'test-key',
            'environment' => 'sandbox',
            'transport' => $this->nuvion,
            'retry_delay' => 0,
        ]));
    }

    protected function payments(): Payments
    {
        return $this->app->make(Payments::class);
    }
}
