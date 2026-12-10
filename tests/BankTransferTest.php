<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Tests;

use Illuminate\Support\Facades\Event;
use Nuvion\Laravel\Events\PaymentFailed;
use Nuvion\Laravel\Events\PaymentNeedsReview;
use Nuvion\Laravel\Events\PaymentPaid;
use Nuvion\Laravel\Matching;
use Nuvion\Laravel\Models\Payment;

final class BankTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([PaymentPaid::class, PaymentFailed::class, PaymentNeedsReview::class]);
    }

    private function order(string $key, string $payer = 'Ada Lovelace', int $amount = 2500, string $currency = 'GBP'): Payment
    {
        return $this->payments()->bankTransfer($key, $amount, $currency, $payer);
    }

    /** @param array<string, mixed> $change */
    private function deposit(string $narration, array $change = [], string $id = 'dep-1'): void
    {
        $this->nuvion->deposits[] = $change + [
            'id' => $id, 'type' => 'inflow', 'status' => 'successful', 'payment_type' => 'bank-transfer',
            'account_id' => 'acc-gbp', 'currency' => 'GBP', 'amount' => 2500, 'narration' => $narration,
            'created' => now()->getTimestampMs() + 1000,
        ];
    }

    public function test_references_survive_what_banks_do_to_them(): void
    {
        $ref = Matching::newReference();
        $mangled = 'fps '.strtolower(substr($ref, 0, 4)).' '.strtolower(substr($ref, 4)).' thanks';

        $this->assertSame([$ref], Matching::findReferences($mangled));
    }

    public function test_names(): void
    {
        $this->assertTrue(Matching::namesMatch('Lovelace, Ada', 'ADA B LOVELACE'));
        $this->assertTrue(Matching::namesMatch('Chinwé Okafor', 'NIP/OKAFOR CHINWE/'));
        $this->assertFalse(Matching::namesMatch('Ada', 'Ada Okafor'));
        $this->assertFalse(Matching::namesMatch('Ada Lovelace', 'Grace Hopper'));
    }

    public function test_a_deposit_quoting_the_reference_pays_once(): void
    {
        $payment = $this->order('order-1');
        $this->deposit('Payment '.$payment->reference);

        $this->payments()->scan();
        $this->payments()->scan();

        $this->assertTrue($payment->refresh()->isPaid());
        $this->assertSame('dep-1', $payment->deposit_id);
        Event::assertDispatchedTimes(PaymentPaid::class, 1);
    }

    public function test_the_reference_with_the_wrong_amount_asks_for_review_once(): void
    {
        $payment = $this->order('order-1');
        $this->deposit($payment->reference, ['amount' => 2400]);

        $this->payments()->scan();
        $this->payments()->scan();

        $this->assertSame('pending', $payment->refresh()->status);
        Event::assertDispatchedTimes(PaymentNeedsReview::class, 1);
    }

    public function test_deposits_that_are_not_the_payers_money_are_ignored(): void
    {
        $payment = $this->order('order-1');
        $this->deposit($payment->reference, ['account_id' => 'acc-eur'], 'a');
        $this->deposit($payment->reference, ['payment_type' => 'book-transfer'], 'b');
        $this->deposit($payment->reference, ['payment_type' => 'funding-session'], 'c');
        $this->deposit($payment->reference, ['status' => 'pending'], 'd');
        $this->deposit('Ada Lovelace', ['created' => now()->subDay()->getTimestampMs()], 'e'); // before the order

        $this->payments()->scan();

        $this->assertSame('pending', $payment->refresh()->status);
        Event::assertNotDispatched(PaymentNeedsReview::class);
    }

    public function test_without_a_reference_amount_and_sender_name_decide(): void
    {
        $ada = $this->order('order-1');
        $grace = $this->order('order-2', 'Grace Hopper');
        $this->deposit('NIP/HOPPER GRACE/');

        $this->payments()->scan();

        $this->assertTrue($grace->refresh()->isPaid());
        $this->assertSame('pending', $ada->refresh()->status);
    }

    public function test_a_strangers_name_or_two_fitting_payments_settle_nothing(): void
    {
        $one = $this->order('order-1');
        $this->deposit('Charles Babbage', [], 'dep-stranger');
        $this->payments()->scan();
        $this->assertSame('pending', $one->refresh()->status);
        Event::assertDispatchedTimes(PaymentNeedsReview::class, 1);

        $two = $this->order('order-2');
        $this->deposit('Ada Lovelace', [], 'dep-either');
        $this->payments()->scan();

        $this->assertSame('pending', $one->refresh()->status);
        $this->assertSame('pending', $two->refresh()->status);
        Event::assertNotDispatched(PaymentPaid::class);
    }

    public function test_two_deposits_pay_two_identical_orders_only_by_reference(): void
    {
        $one = $this->order('order-1');
        $two = $this->order('order-2');
        $this->deposit($two->reference, [], 'dep-1');
        $this->deposit('Ada Lovelace', [], 'dep-2'); // only order-1 is left for it

        $this->payments()->scan();

        $this->assertSame('dep-1', $two->refresh()->deposit_id);
        $this->assertSame('dep-2', $one->refresh()->deposit_id);
        Event::assertDispatchedTimes(PaymentPaid::class, 2);
    }

    public function test_one_deposit_pays_one_payment(): void
    {
        $one = $this->order('order-1');
        $this->deposit('Ada Lovelace');
        $this->payments()->scan();
        $two = $this->order('order-2');

        $this->payments()->scan();

        $this->assertTrue($one->refresh()->isPaid());
        $this->assertSame('pending', $two->refresh()->status);
    }

    public function test_money_quoting_a_paid_payments_reference_stays_its_own(): void
    {
        $one = $this->order('order-1');
        $this->deposit($one->reference);
        $this->payments()->scan();
        $two = $this->order('order-2');
        $this->deposit('Ada Lovelace '.$one->reference, [], 'dep-again'); // sent twice by the payer

        $this->payments()->scan();

        $this->assertSame('pending', $two->refresh()->status);
    }

    public function test_unpaid_transfers_expire_and_a_late_deposit_still_pays(): void
    {
        $payment = $this->order('order-1');
        $this->travel(73)->hours();
        $this->payments()->scan();
        $this->assertSame('expired', $payment->refresh()->status);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);

        $this->deposit($payment->reference);
        $this->payments()->scan();

        $this->assertTrue($payment->refresh()->isPaid());
    }

    public function test_the_command_scans(): void
    {
        $payment = $this->order('order-1', 'Ada Lovelace', 100000, 'NGN');
        $this->deposit('NIP/ADA LOVELACE', ['account_id' => 'acc-ngn', 'currency' => 'NGN', 'amount' => 100000]);

        $this->artisan('nuvion:scan')->assertSuccessful();

        $this->assertTrue($payment->refresh()->isPaid());
    }

    public function test_receiving_details_are_asked_for_once_then_returned(): void
    {
        $this->assertNull($this->payments()->receivingDetails('GBP'));
        $this->assertContains('POST /account-details', $this->nuvion->requests);

        $this->nuvion->details = [['status' => 'active', 'account_number' => '12345678']];

        $this->assertSame('12345678', $this->payments()->receivingDetails('GBP')['account_number'] ?? null);
    }
}
