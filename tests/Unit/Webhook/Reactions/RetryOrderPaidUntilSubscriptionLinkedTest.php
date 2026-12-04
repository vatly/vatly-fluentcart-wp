<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Tests\Unit\Webhook\Reactions;

use FluentCart\App\Builder;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use Vatly\API\Types\Money;
use Vatly\API\Types\TaxSummaryCollection;
use Vatly\API\Webhooks\Events\OrderPaid;
use Vatly\FluentCart\Tests\TestCase;
use Vatly\FluentCart\Webhook\Reactions\RetryOrderPaidUntilSubscriptionLinked;

/**
 * @covers \Vatly\FluentCart\Webhook\Reactions\RetryOrderPaidUntilSubscriptionLinked
 */
final class RetryOrderPaidUntilSubscriptionLinkedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Builder::reset();
    }

    protected function tearDown(): void
    {
        Builder::reset();
        parent::tearDown();
    }

    public function test_fails_a_confirmed_order_whose_subscription_is_unlinked(): void
    {
        Builder::$nextResults = [$this->subscription(''), new OrderTransaction()];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Vatly will retry');

        (new RetryOrderPaidUntilSubscriptionLinked())->handle($this->event(['fluentcart_subscription_id' => '12']));
    }

    public function test_lets_the_webhook_succeed_otherwise(): void
    {
        $reaction = new RetryOrderPaidUntilSubscriptionLinked();

        // Linked subscription.
        Builder::$nextResults = [$this->subscription('subscription_C')];
        $reaction->handle($this->event(['fluentcart_subscription_id' => '12']));

        // Unlinked, but the plugin never confirmed this order's payment.
        Builder::$nextResults = [$this->subscription('')];
        $reaction->handle($this->event(['fluentcart_subscription_id' => '12']));

        // Deleted FluentCart subscription.
        Builder::$nextResults = [];
        $reaction->handle($this->event(['fluentcart_subscription_id' => '12']));

        // A one-off order, or one with metadata the plugin doesn't know.
        Builder::$nextResults = [];
        $reaction->handle($this->event(['fluentcart_order_id' => 7, 'unknown' => ['x' => 1]]));
        $reaction->handle($this->event(null));

        self::assertTrue(true);
    }

    private function subscription(string $vatlyId): Subscription
    {
        $subscription = new Subscription();
        $subscription->id = 12;
        $subscription->vendor_subscription_id = $vatlyId;

        return $subscription;
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private function event(?array $metadata): OrderPaid
    {
        return new OrderPaid(
            customerId: 'customer_1',
            orderId: 'order_signup_2',
            status: 'paid',
            total: new Money('EUR', '24.20'),
            subtotal: new Money('EUR', '20.00'),
            taxSummary: new TaxSummaryCollection([]),
            invoiceNumber: 'INV-1',
            paymentMethod: 'card',
            testmode: false,
            metadata: $metadata,
            lines: [],
        );
    }
}
