<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Tests;

use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Nuvion\Laravel\Events\PaymentPaid;
use Nuvion\Laravel\Events\WebhookReceived;

final class WebhookTest extends TestCase
{
    /** @param array<string, mixed> $event */
    private function deliver(array $event, string $secret = 'nv_wsk_test'): TestResponse
    {
        $body = (string) json_encode($event);
        $at = now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        return $this->call('POST', '/nuvion/webhook', [], [], [], [
            'HTTP_X_NUVION_EVENT_TIMESTAMP' => $at,
            'HTTP_X_NUVION_EVENT_SIGNATURE' => hash_hmac('sha256', "$at.$body", $secret),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_an_unsigned_or_wrongly_signed_delivery_is_refused(): void
    {
        Event::fake([WebhookReceived::class]);

        $this->postJson('/nuvion/webhook', ['event' => 'inflows.completed'])->assertStatus(400);
        $this->deliver(['event' => 'inflows.completed'], 'nv_wsk_other')->assertStatus(400);

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_no_secret_means_nothing_is_accepted(): void
    {
        config(['nuvion.webhook_secret' => null]);

        $this->deliver(['event' => 'webhook.health'])->assertStatus(503);
    }

    public function test_a_session_event_is_read_from_nuvion_and_safe_to_receive_twice(): void
    {
        Event::fake([PaymentPaid::class, WebhookReceived::class]);
        $payment = $this->payments()->openBanking('order-1', 2500, 'GBP', 'https://shop.example/return');
        $event = ['event' => 'funding_sessions.updated', 'data' => ['id' => 'ses-1', 'status' => 'settled']];

        // The body says settled; Nuvion does not yet.
        $this->deliver($event)->assertOk();
        $this->assertSame('pending', $payment->refresh()->status);

        $this->nuvion->sessions['ses-1']['status'] = 'settled';
        $this->deliver($event)->assertOk();
        $this->deliver($event)->assertOk();

        $this->assertTrue($payment->refresh()->isPaid());
        Event::assertDispatchedTimes(PaymentPaid::class, 1);
        Event::assertDispatchedTimes(WebhookReceived::class, 1);
    }

    public function test_an_inflow_event_matches_deposits(): void
    {
        $payment = $this->payments()->bankTransfer('order-1', 2500, 'GBP');
        $this->nuvion->deposits[] = [
            'id' => 'dep-1', 'type' => 'inflow', 'status' => 'successful', 'account_id' => 'acc-gbp',
            'currency' => 'GBP', 'amount' => 2500, 'narration' => $payment->reference,
        ];

        $this->deliver(['event' => 'inflows.completed', 'data' => ['id' => 'dep-1']])->assertOk();

        $this->assertTrue($payment->refresh()->isPaid());
    }

    public function test_a_listener_that_fails_gets_the_event_again(): void
    {
        $calls = 0;
        Event::listen(WebhookReceived::class, function () use (&$calls): void {
            if (++$calls === 1) {
                throw new \RuntimeException('database away');
            }
        });

        $this->deliver(['event' => 'outflows.completed'])->assertStatus(500);
        $this->deliver(['event' => 'outflows.completed'])->assertOk();
        $this->assertSame(2, $calls);
    }
}
