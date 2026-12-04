<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Tests\Unit\Repositories;

use Brain\Monkey\Functions;
use FluentCart\App\Builder;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;
use Mockery;
use Vatly\Fluent\Contracts\OrderInterface;
use Vatly\Fluent\Data\StoreOrderData;
use Vatly\Fluent\Data\UpdateOrderData;
use Vatly\FluentCart\Models\FluentCartOrder;
use Vatly\FluentCart\Plugin;
use Vatly\FluentCart\Repositories\FluentCartOrderRepository;
use Vatly\FluentCart\Tests\TestCase;

/**
 * Unit coverage of the FluentCartOrderRepository::update() routing, and of
 * which subscription store() records a renewal on.
 *
 * The rest of the store()-side routing (initial payment, guest claim-back,
 * orphan-wrap) is dominated by static query() calls on FluentCart Eloquent
 * models — that surface is covered by integration tests (PR C).
 *
 * @covers \Vatly\FluentCart\Repositories\FluentCartOrderRepository
 */
class FluentCartOrderRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Builder::reset();
        SubscriptionService::$lastRecorded = null;
    }

    protected function tearDown(): void
    {
        Builder::reset();
        parent::tearDown();
    }

    public function test_renewal_is_recorded_on_the_subscription_the_order_lines_link_to(): void
    {
        // The customer has two Vatly subscriptions; the renewal's line names
        // the older one. It must be resolved by its Vatly id, not picked as
        // the customer's newest active subscription.
        $linked = $this->subscription(12, 'active');
        Builder::$nextResults = [$linked, $this->renewalTransaction()];

        $this->storeRenewal(['subscriptionId' => 'subscription_B']);

        self::assertSame($linked, SubscriptionService::$lastRecorded[0] ?? null);
        self::assertContains(['vendor_subscription_id', 'subscription_B'], Builder::$wheres);
        self::assertContains(['current_payment_method', 'vatly'], Builder::$wheres);
        self::assertNotContains(['customer_id', '42'], Builder::$wheres);
    }

    public function test_a_guests_renewal_is_recorded_by_its_line_link_without_a_customer_binding(): void
    {
        // A guest checkout records no customer binding, so hostCustomerId is
        // null. The line link alone must route the renewal.
        $linked = $this->subscription(12, 'active');
        Builder::$nextResults = [$linked, $this->renewalTransaction()];

        $line   = ['id' => 'orderline_1', 'productType' => 'subscription_plan', 'productId' => 'plan_1', 'relatedResources' => ['subscriptionId' => 'subscription_B']];
        $plugin = $this->pluginReturningOrder($this->vatlyOrder('order_renewal_1', [$line]));

        (new FluentCartOrderRepository($plugin))->store(new StoreOrderData(
            vatlyId:  'order_renewal_1',
            customerId: 'customer_1',
            status:   'paid',
            total:    2420,
            currency: 'EUR',
            testmode: false,
        ));

        self::assertSame($linked, SubscriptionService::$lastRecorded[0] ?? null);
    }

    public function test_a_renewal_is_routed_by_the_events_own_lines_when_the_order_lookup_fails(): void
    {
        // A guest's renewal (no customer binding) while the Vatly API is
        // unreachable: the signed event's lines still name the subscription.
        // Vatly's next renewal date can't be read either, and the fallback
        // guess must not move an already later billing date back.
        $linked = $this->subscription(12, 'active');
        $linked->next_billing_date = '2199-01-01 00:00:00';
        Builder::$nextResults = [$linked, $this->renewalTransaction()];

        (new FluentCartOrderRepository($this->pluginWhoseOrderLookupFails()))->store(new StoreOrderData(
            vatlyId:  'order_renewal_1',
            customerId: 'customer_1',
            status:   'paid',
            total:    2420,
            currency: 'EUR',
            testmode: false,
            subtotal: 2000,
            lines:    [$this->linkedLine('subscription_B')],
        ));

        self::assertSame($linked, SubscriptionService::$lastRecorded[0] ?? null);
        self::assertSame(2000, SubscriptionService::$lastRecorded[1]['total'] ?? null);
        self::assertSame('2199-01-01 00:00:00', $linked->next_billing_date);
        self::assertContains(['vendor_subscription_id', 'subscription_B'], Builder::$wheres);
    }

    public function test_a_paid_order_that_cannot_be_routed_because_the_lookup_failed_fails_the_webhook(): void
    {
        // Acknowledging it would stop Vatly retrying a payment that was never
        // booked; the 500 this causes makes Vatly redeliver later.
        Functions\when('error_log')->justReturn(true);
        $this->expectException(\RuntimeException::class);

        (new FluentCartOrderRepository($this->pluginWhoseOrderLookupFails()))->store(new StoreOrderData(
            vatlyId:  'order_renewal_1',
            customerId: 'customer_1',
            status:   'paid',
            total:    2420,
            currency: 'EUR',
            testmode: false,
        ));
    }

    private function pluginWhoseOrderLookupFails(): Plugin
    {
        $plugin   = $this->pluginReturningOrder($this->vatlyOrder('order_renewal_1', []));
        $getOrder = Mockery::mock(\Vatly\Fluent\Actions\GetOrder::class);
        $getOrder->shouldReceive('execute')->andThrow(new \RuntimeException('Unauthorized'));
        $vatly = Mockery::mock(\Vatly\Fluent\Vatly::class);
        $vatly->shouldReceive('getOrder')->andReturn($getOrder);
        $vatly->shouldReceive('getSubscription')->andThrow(new \RuntimeException('Unauthorized'));

        $ref = new \ReflectionClass(Plugin::class);
        foreach (['vatly' => $vatly, 'vatlyByMode' => [0 => $vatly, 1 => $vatly]] as $name => $value) {
            $property = $ref->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($plugin, $value);
        }

        return $plugin;
    }

    private function linkedLine(string $vatlySubscriptionId): \Vatly\API\Types\OrderLineData
    {
        return new \Vatly\API\Types\OrderLineData(
            vatlyId: 'orderline_1',
            description: 'Pro plan',
            quantity: 1,
            basePrice: new \Vatly\API\Types\Money('EUR', '20.00'),
            total: new \Vatly\API\Types\Money('EUR', '24.20'),
            subtotal: new \Vatly\API\Types\Money('EUR', '20.00'),
            productType: 'subscription_plan',
            productId: 'subscription_plan_1',
            relatedResources: new \Vatly\API\Types\OrderLineRelatedResources($vatlySubscriptionId),
        );
    }

    public function test_a_renewal_linked_to_an_unknown_subscription_fails_the_webhook_instead_of_booking_the_customers_other_one(): void
    {
        // The customer is bound and has another renewable subscription, but
        // the line names one FluentCart doesn't know. Booking the other one
        // would charge the wrong product; the 500 makes Vatly redeliver.
        $other = $this->subscription(30, 'active');
        Builder::$nextResults = [null, $other];

        try {
            $this->storeRenewal(['subscriptionId' => 'subscription_unknown']);
            self::fail('expected the webhook to fail');
        } catch (\Vatly\FluentCart\Webhook\SubscriptionNotFoundException $e) {
            self::assertStringContainsString('subscription_unknown', $e->getMessage());
        }

        self::assertNull(SubscriptionService::$lastRecorded);
        self::assertContains(['vendor_subscription_id', 'subscription_unknown'], Builder::$wheres);
        self::assertNotContains(['customer_id', '42'], Builder::$wheres);
    }

    public function test_a_guests_renewal_linked_to_an_unknown_subscription_fails_the_webhook(): void
    {
        // No customer binding: this used to answer 200 with nothing booked,
        // so Vatly never redelivered it.
        $this->expectException(\Vatly\FluentCart\Webhook\SubscriptionNotFoundException::class);

        try {
            (new FluentCartOrderRepository($this->pluginWhoseOrderLookupFails()))->store(new StoreOrderData(
                vatlyId:  'order_renewal_1',
                customerId: 'customer_1',
                status:   'paid',
                total:    2420,
                currency: 'EUR',
                testmode: false,
                lines:    [$this->linkedLine('subscription_unknown')],
            ));
        } finally {
            self::assertNull(SubscriptionService::$lastRecorded);
        }
    }

    public function test_renewal_falls_back_to_the_customers_newest_subscription_without_a_link(): void
    {
        // A line from before Vatly shipped the link carries no relatedResources.
        $newest = $this->subscription(30, 'past_due');
        Builder::$nextResults = [$newest, $this->renewalTransaction()];

        $this->storeRenewal(null);

        self::assertSame($newest, SubscriptionService::$lastRecorded[0] ?? null);
        self::assertContains(['customer_id', '42'], Builder::$wheres);
        self::assertSame('active', $newest->status, 'a renewal recovers a subscription in dunning');
    }

    public function test_renewal_is_not_recorded_on_another_subscription_when_the_linked_one_is_not_renewable(): void
    {
        Builder::$nextResults = [$this->subscription(12, 'canceled'), $this->subscription(30, 'active')];
        Functions\expect('error_log')->once();

        $result = $this->storeRenewal(['subscriptionId' => 'subscription_B']);

        self::assertNull(SubscriptionService::$lastRecorded);
        self::assertSame('order_renewal_1', $result->getVatlyId());
    }

    public function test_renewal_moves_the_next_billing_date_to_vatlys_next_renewal(): void
    {
        // FluentCart's hourly job expires an active subscription once
        // next_billing_date plus the grace period has passed, and its renewal
        // sync only moves that date when it's passed in. So a paid renewal must
        // carry Vatly's next renewal date, or a paying member loses access.
        $linked = $this->subscription(12, 'active');
        $linked->vendor_subscription_id = 'subscription_B';
        $linked->next_billing_date = '2026-11-19 10:00:00';
        Builder::$nextResults = [$linked, $this->renewalTransaction()];

        $this->storeRenewal(
            ['subscriptionId' => 'subscription_B'],
            $this->vatlySubscription('subscription_B', ['nextRenewalAt' => '2026-12-19T10:00:00+01:00']),
        );

        self::assertSame(
            ['status' => 'active', 'next_billing_date' => '2026-12-19 09:00:00'],
            SubscriptionService::$lastRecorded[2] ?? null,
        );
        self::assertSame('2026-12-19 09:00:00', $linked->next_billing_date);
        self::assertSame(1000, SubscriptionService::$lastRecorded[1]['total'] ?? null, 'the net, not Vatly\'s gross');
    }

    public function test_the_initial_paid_order_links_and_activates_the_checkout_subscription(): void
    {
        // Vatly copies checkout metadata onto the order, not the subscription.
        // So the signup's order.paid links the two: its metadata names the
        // FluentCart subscription, its line the Vatly one.
        $checkout = new OrderTransaction();
        $checkout->id = 5;
        $checkout->status = 'pending';
        $subscription = $this->subscription(12, 'intended');
        Builder::$nextResults = [$checkout, $subscription, $checkout];

        $plugin = $this->pluginReturningOrder(
            $this->vatlyOrder('order_signup_1', []),
            $this->vatlySubscription('subscription_B', [
                'customerId'         => 'customer_1',
                'subscriptionPlanId' => 'subscription_plan_1',
                'quantity'           => 1,
                'nextRenewalAt'      => '2026-12-19T10:24:16+00:00',
            ]),
        );

        (new FluentCartOrderRepository($plugin))->store(new StoreOrderData(
            vatlyId:  'order_signup_1',
            customerId: 'customer_1',
            status:   'paid',
            total:    2420,
            currency: 'EUR',
            testmode: false,
            metadata: ['fluentcart_transaction_id' => '5', 'fluentcart_subscription_id' => '12'],
            lines:    [new \Vatly\API\Types\OrderLineData(
                vatlyId: 'orderline_1',
                description: 'Pro plan',
                quantity: 1,
                basePrice: new \Vatly\API\Types\Money('EUR', '20.00'),
                total: new \Vatly\API\Types\Money('EUR', '24.20'),
                subtotal: new \Vatly\API\Types\Money('EUR', '20.00'),
                productType: 'subscription_plan',
                productId: 'subscription_plan_1',
                relatedResources: new \Vatly\API\Types\OrderLineRelatedResources('subscription_B'),
            )],
        ));

        self::assertSame('succeeded', $checkout->status);
        self::assertSame('active', $subscription->status);
        self::assertSame('subscription_B', $subscription->vendor_subscription_id);
        self::assertSame('2026-12-19 10:24:16', $subscription->next_billing_date);
        self::assertCount(1, \FluentCart\App\Events\Subscription\SubscriptionActivated::$dispatched);
    }

    public function test_a_subscription_link_that_arrives_late_is_made_on_redelivery(): void
    {
        // Vatly sends order.paid before it has linked the order line to the new
        // subscription. The payment is confirmed and the subscription left
        // pending; RetryOrderPaidUntilSubscriptionLinked then fails the webhook
        // so Vatly redelivers it.
        $checkout = new OrderTransaction();
        $checkout->id = 5;
        $checkout->status = 'pending';
        $subscription = $this->subscription(12, 'intended');
        Builder::$nextResults = [$checkout, $subscription];

        $unlinked = $this->vatlyOrder('order_signup_2', [['id' => 'orderline_1', 'productType' => 'subscription_plan', 'relatedResources' => ['subscriptionId' => null]]]);
        $metadata = ['fluentcart_transaction_id' => '5', 'fluentcart_subscription_id' => '12'];

        (new FluentCartOrderRepository($this->pluginReturningOrder($unlinked)))->store(new StoreOrderData(
            vatlyId: 'order_signup_2', customerId: 'customer_1', status: 'paid', total: 2420,
            currency: 'EUR', testmode: false, metadata: $metadata, lines: [],
        ));

        self::assertSame('succeeded', $checkout->status, 'the payment is confirmed on the first delivery');
        self::assertSame('intended', $subscription->status);
        self::assertSame([], \FluentCart\App\Events\Subscription\SubscriptionActivated::$dispatched);

        // A redelivery that comes before Vatly links the subscription leaves it pending.
        $checkout->vendor_charge_id = 'order_signup_2';
        $update = new UpdateOrderData(status: 'paid', metadata: $metadata);
        Builder::$nextResults = [$subscription];
        (new FluentCartOrderRepository($this->pluginReturningOrder($unlinked)))->update(new FluentCartOrder($checkout), $update);

        self::assertSame('intended', $subscription->status);
        self::assertSame('', (string) $subscription->vendor_subscription_id);

        // The next redelivery finds the order's line linked to the subscription.
        $linked = $this->vatlyOrder('order_signup_2', [['id' => 'orderline_1', 'productType' => 'subscription_plan', 'relatedResources' => ['subscriptionId' => 'subscription_C']]]);
        $plugin = $this->pluginReturningOrder($linked, $this->vatlySubscription('subscription_C', [
            'customerId'    => 'customer_1',
            'nextRenewalAt' => '2026-12-19T10:24:16+00:00',
        ]));

        Builder::$nextResults = [$subscription];
        (new FluentCartOrderRepository($plugin))->update(new FluentCartOrder($checkout), $update);

        self::assertSame('active', $subscription->status);
        self::assertSame('subscription_C', $subscription->vendor_subscription_id);
        self::assertCount(1, \FluentCart\App\Events\Subscription\SubscriptionActivated::$dispatched);

        // A later redelivery, after the subscription was canceled, neither asks
        // Vatly for the order nor changes anything.
        $subscription->status = 'canceled';
        $neverFetches = Mockery::mock(\Vatly\Fluent\Vatly::class);
        $neverFetches->shouldReceive('getOrder')->never();
        $property = (new \ReflectionClass(Plugin::class))->getProperty('vatly');
        $property->setAccessible(true);
        $property->setValue($plugin, $neverFetches);
        Builder::$nextResults = [$subscription];
        (new FluentCartOrderRepository($plugin))->update(new FluentCartOrder($checkout), $update);

        self::assertSame('canceled', $subscription->status);
        self::assertCount(1, \FluentCart\App\Events\Subscription\SubscriptionActivated::$dispatched);
    }

    public function test_a_failed_payment_never_confirms_or_records_a_payment(): void
    {
        // order.payment_failed for an order with no local row reaches store()
        // with Vatly's unpaid status. Neither the checkout transaction nor a
        // renewal may be marked paid from it.
        $checkout = new OrderTransaction();
        $checkout->id = 5;
        $checkout->status = 'pending';
        Builder::$nextResults = [$checkout, $this->subscription(12, 'active')];

        $repository = new FluentCartOrderRepository($this->pluginReturningOrder($this->vatlyOrder('order_failed_1', [])));
        foreach ([['fluentcart_transaction_id' => '5'], []] as $metadata) {
            $result = $repository->store(new StoreOrderData(
                vatlyId:        'order_failed_1',
                customerId:     'customer_1',
                status:         'pending',
                total:          1210,
                currency:       'EUR',
                testmode:       false,
                hostCustomerId: '42',
                metadata:       $metadata,
            ));
            self::assertSame('order_failed_1', $result->getVatlyId());
        }

        self::assertSame('pending', $checkout->status);
        self::assertNull(SubscriptionService::$lastRecorded);
        self::assertSame([], Builder::$wheres, 'no FluentCart row was looked up');
    }

    /**
     * Run store() for a paid renewal: no checkout transaction metadata, and a
     * host customer resolved through the customer bindings.
     *
     * @param array<string, mixed>|null $relatedResources the line's relatedResources, or null to leave it out
     */
    private function storeRenewal(?array $relatedResources, ?\Vatly\API\Resources\Subscription $vatlySubscription = null): OrderInterface
    {
        $line = ['id' => 'orderline_1', 'productType' => 'subscription', 'productId' => 'subscription_B'];
        if ($relatedResources !== null) {
            $line['relatedResources'] = $relatedResources;
        }

        $plugin = $this->pluginReturningOrder($this->vatlyOrder('order_renewal_1', [$line]), $vatlySubscription);

        return (new FluentCartOrderRepository($plugin))->store(new StoreOrderData(
            vatlyId:        'order_renewal_1',
            customerId:     'customer_1',
            status:         'paid',
            total:          1210,
            currency:       'EUR',
            testmode:       false,
            subtotal:       1000,
            hostCustomerId: '42',
        ));
    }

    private function subscription(int $id, string $status): Subscription
    {
        $subscription = new Subscription();
        $subscription->id = $id;
        $subscription->status = $status;
        $subscription->current_payment_method = 'vatly';

        return $subscription;
    }

    private function renewalTransaction(): OrderTransaction
    {
        $transaction = new OrderTransaction();
        $transaction->id = 99;
        $transaction->vendor_charge_id = 'order_renewal_1';

        return $transaction;
    }

    public function test_update_short_circuits_for_foreign_order_interface(): void
    {
        $foreign = Mockery::mock(OrderInterface::class);

        $result = (new FluentCartOrderRepository($this->plugin()))->update(
            $foreign,
            new UpdateOrderData(status: 'paid'),
        );

        self::assertSame($foreign, $result);
    }

    /**
     * The repository's update() never reads from Plugin, but the constructor
     * is typed against the final class — so we bypass the private constructor
     * via reflection rather than trying to mock the unmockable.
     */
    private function plugin(): Plugin
    {
        return (new \ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
    }

    public function test_update_does_not_write_paid_status_back(): void
    {
        // FluentCart's local enum uses `succeeded` (set during store()).
        // Writing back `paid` would push the transaction out of FluentCart's
        // documented state — and re-deliveries hit update() with `paid` every
        // time. So `paid` must be silently dropped from the dirty set.
        $tx = Mockery::mock(OrderTransaction::class);
        $tx->shouldNotReceive('fill');
        $tx->shouldNotReceive('save');

        $order = new FluentCartOrder($tx);

        (new FluentCartOrderRepository($this->plugin()))->update(
            $order,
            new UpdateOrderData(status: 'paid'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_propagates_canceled_status(): void
    {
        // `canceled` IS a real state transition only Vatly knows about
        // (alpha.7's CancelOrderOnCanceled reaction), so it does flow through.
        $tx = Mockery::mock(OrderTransaction::class);
        $tx->shouldReceive('fill')->once()->with(['status' => 'canceled'])->andReturnSelf();
        $tx->shouldReceive('save')->once()->andReturn(true);

        (new FluentCartOrderRepository($this->plugin()))->update(
            new FluentCartOrder($tx),
            new UpdateOrderData(status: 'canceled'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_keeps_fluentcarts_amounts(): void
    {
        // Vatly's total is the gross the customer paid Vatly as Merchant of
        // Record; FluentCart keeps the merchant's net sale. A re-delivered
        // order.paid must not overwrite it, or FluentCart shows an overpayment.
        $tx = Mockery::mock(OrderTransaction::class);
        $tx->shouldNotReceive('fill');
        $tx->shouldNotReceive('save');

        (new FluentCartOrderRepository($this->plugin()))->update(
            new FluentCartOrder($tx),
            new UpdateOrderData(status: 'paid', total: 2420, currency: 'EUR', invoiceNumber: 'INV-42'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_with_no_changes_does_not_touch_the_row(): void
    {
        $tx = Mockery::mock(OrderTransaction::class);
        $tx->shouldNotReceive('fill');
        $tx->shouldNotReceive('save');

        (new FluentCartOrderRepository($this->plugin()))->update(
            new FluentCartOrder($tx),
            new UpdateOrderData(),
        );

        $this->assertHookExpectations();
    }

    /**
     * Regression for the wrong-transaction confirmation bug: `confirmInitialPayment`
     * used to resolve the transaction with `where('uuid', $id)->orWhere('id', $id)`.
     * Because `fluentcart_transaction_id` is a 32-char hex uuid and `id` is an
     * integer column, MySQL coerced e.g. `"1b9c29a0..."` to its leading integer (1)
     * and confirmed transaction #1 instead of the real one — presenting as
     * intermittent "Payment Pending". The fix matches on `uuid` and only adds
     * `orWhere('id', ...)` when the value is numeric. Assert a hex uuid never
     * touches the `id` column.
     */
    public function test_confirm_initial_payment_matches_uuid_without_coercing_a_hex_id(): void
    {
        Builder::reset();

        $uuid = '1b9c29a0e4f14d2e9a7c3b8f5d6e7a90'; // hex, leading digit — the coercion trap
        $tx = new OrderTransaction();
        $tx->id = 1;
        $tx->uuid = $uuid;
        Builder::$nextResults = [$tx];

        (new FluentCartOrderRepository($this->plugin()))->store(
            $this->storeData(['fluentcart_transaction_id' => $uuid]),
        );

        $idColumnCalls = array_values(array_filter(
            Builder::$recordedCalls,
            static fn (array $c): bool => $c['column'] === 'id',
        ));
        self::assertSame([], $idColumnCalls, 'a hex uuid must never be matched against the integer id column');

        $uuidCalls = array_values(array_filter(
            Builder::$recordedCalls,
            static fn (array $c): bool => $c['method'] === 'where' && $c['column'] === 'uuid' && $c['value'] === $uuid,
        ));
        self::assertCount(1, $uuidCalls, 'the transaction must be resolved by its uuid');
    }

    /**
     * The flip side: a purely numeric `fluentcart_transaction_id` (a transaction
     * with no uuid, stamped with its integer id at checkout) must still be
     * matched on the `id` column via the guarded `orWhere`.
     */
    public function test_confirm_initial_payment_also_matches_a_numeric_id(): void
    {
        Builder::reset();

        $tx = new OrderTransaction();
        $tx->id = 7;
        Builder::$nextResults = [$tx];

        (new FluentCartOrderRepository($this->plugin()))->store(
            $this->storeData(['fluentcart_transaction_id' => '7']),
        );

        $idOrWhere = array_values(array_filter(
            Builder::$recordedCalls,
            static fn (array $c): bool => $c['method'] === 'orWhere' && $c['column'] === 'id' && $c['value'] === 7,
        ));
        self::assertCount(1, $idOrWhere, 'a numeric transaction id must still be matched on the id column (as an int)');
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function storeData(array $metadata): StoreOrderData
    {
        return new StoreOrderData(
            vatlyId: 'order_vatly_1',
            customerId: 'cus_1',
            status: 'paid',
            total: 1900,
            currency: 'EUR',
            testmode: true,
            metadata: $metadata,
        );
    }
}
