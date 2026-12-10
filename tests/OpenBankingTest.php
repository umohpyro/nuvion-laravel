<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Tests;

use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Nuvion\Exception\ServerException;
use Nuvion\Laravel\Events\PaymentFailed;
use Nuvion\Laravel\Events\PaymentNeedsReview;
use Nuvion\Laravel\Events\PaymentPaid;
use Nuvion\Laravel\Models\Payment;

final class OpenBankingTest extends TestCase
{
    private function start(string $key = 'order-1'): Payment
    {
        return $this->payments()->openBanking($key, 2500, 'gbp', 'https://shop.example/return');
    }

    public function test_starting_twice_with_one_key_opens_one_session(): void
    {
        $first = $this->start();
        $second = $this->start();

        $this->assertSame('https://pay.example/ses-1', $second->checkout_url);
        $this->assertSame($first->id, $second->id);
        $this->assertCount(1, $this->nuvion->sessions);
        $this->assertSame($first->reference, $this->nuvion->sessions['ses-1']['unique_reference']);
        $this->assertSame('GB', $this->nuvion->sessions['ses-1']['country_code']);
    }

    public function test_a_key_cannot_be_reused_for_a_different_amount(): void
    {
        $this->start();

        $this->expectException(InvalidArgumentException::class);
        $this->payments()->openBanking('order-1', 9900, 'GBP', 'https://shop.example/return');
    }

    public function test_euros_need_a_country(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->payments()->openBanking('order-1', 2500, 'EUR', 'https://shop.example/return');
    }

    public function test_confirm_pays_once_from_nuvions_record(): void
    {
        Event::fake([PaymentPaid::class]);
        $payment = $this->start();

        $this->assertFalse($this->payments()->confirm($payment)->isPaid()); // the return URL alone proves nothing

        $this->nuvion->sessions['ses-1']['status'] = 'settled';
        $this->assertTrue($this->payments()->confirm($payment)->isPaid());
        $this->payments()->confirm($payment);
        $this->payments()->confirmSession('ses-1');

        Event::assertDispatchedTimes(PaymentPaid::class, 1);
    }

    public function test_a_different_settled_amount_goes_to_review(): void
    {
        Event::fake([PaymentPaid::class, PaymentNeedsReview::class]);
        $payment = $this->start();
        $this->nuvion->sessions['ses-1'] = ['id' => 'ses-1', 'status' => 'settled', 'amount' => 100, 'currency' => 'GBP'];

        $this->assertSame('review', $this->payments()->confirm($payment)->status);
        Event::assertNotDispatched(PaymentPaid::class);
        Event::assertDispatched(PaymentNeedsReview::class);
    }

    public function test_a_processing_payment_is_not_offered_the_checkout_again(): void
    {
        $this->start();
        $this->nuvion->sessions['ses-1']['status'] = 'processing';

        $again = $this->start();

        $this->assertSame('pending', $again->status);
        $this->assertNull($again->checkout_url);
        $this->assertCount(1, $this->nuvion->sessions);
    }

    public function test_a_failed_payment_gets_a_fresh_attempt(): void
    {
        Event::fake([PaymentFailed::class]);
        $first = $this->start();
        $this->nuvion->sessions['ses-1']['status'] = 'failed';

        $retry = $this->start();

        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        $this->assertSame('pending', $retry->status);
        $this->assertSame('https://pay.example/ses-2', $retry->checkout_url);
        $this->assertNotSame($first->reference, $retry->reference);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_create_with_no_answer_can_be_tried_again(): void
    {
        $this->nuvion->failNextCreate = true;
        try {
            $this->start();
            $this->fail('expected the error');
        } catch (ServerException) {
        }

        $this->assertSame('https://pay.example/ses-1', $this->start()->checkout_url);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_listener_that_throws_leaves_the_payment_pending(): void
    {
        $payment = $this->start();
        $this->nuvion->sessions['ses-1']['status'] = 'settled';
        $broken = true;
        $done = 0;
        Event::listen(PaymentPaid::class, function () use (&$broken, &$done): void {
            if ($broken) {
                throw new \RuntimeException('mailer down');
            }
            $done++;
        });

        $this->payments()->scan();
        $this->assertSame('pending', $payment->refresh()->status);

        $broken = false;
        $this->payments()->scan();
        $this->assertTrue($payment->refresh()->isPaid());
        $this->assertSame(1, $done);
    }
}
