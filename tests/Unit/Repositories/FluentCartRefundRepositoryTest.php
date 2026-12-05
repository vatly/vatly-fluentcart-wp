<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Tests\Unit\Repositories;

use Brain\Monkey\Functions;
use FluentCart\App\Builder;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\Refund;
use Mockery;
use Vatly\API\Resources\RefundLine;
use Vatly\API\Resources\RefundLineCollection;
use Vatly\API\Resources\ResourceFactory;
use Vatly\API\VatlyApiClient;
use Vatly\Fluent\Contracts\RefundInterface;
use Vatly\Fluent\Data\StoreRefundData;
use Vatly\Fluent\Data\UpdateRefundData;
use Vatly\FluentCart\Models\FluentCartRefund;
use Vatly\FluentCart\Repositories\FluentCartRefundRepository;
use Vatly\FluentCart\Tests\TestCase;

/**
 * @covers \Vatly\FluentCart\Repositories\FluentCartRefundRepository
 */
class FluentCartRefundRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Builder::reset();
        Refund::$lastRecorded = null;
        Functions\when('error_log')->justReturn(true);
        Functions\when('is_wp_error')->alias(static fn ($thing): bool => $thing instanceof \WP_Error);
    }

    protected function tearDown(): void
    {
        Builder::reset();
        Refund::$lastRecorded = null;
        parent::tearDown();
    }

    public function test_store_records_a_completed_out_of_band_refund_as_net_against_the_charge(): void
    {
        // Out-of-band refund (issued from the Vatly dashboard). store() resolves
        // the charge it belongs to by the Vatly order id we stamped on
        // vendor_charge_id at payment time, then records it.
        $charge     = new OrderTransaction();
        $charge->id = 7;
        Builder::$nextResults = [$charge];

        $result = (new FluentCartRefundRepository())->store(new StoreRefundData(
            vatlyId: 'rfd_1',
            customerId: 'cus_1',
            status: 'refunded',
            total: 2300,            // gross (net + VAT)
            currency: 'EUR',
            originalOrderId: 'order_9',
            testmode: true,
            subtotal: 1900,         // net
        ));

        self::assertInstanceOf(FluentCartRefund::class, $result);

        // Charge resolved by the Vatly order id + the vatly method.
        self::assertContains(
            ['method' => 'where', 'column' => 'vendor_charge_id', 'value' => 'order_9'],
            Builder::$recordedCalls,
        );
        self::assertContains(
            ['method' => 'where', 'column' => 'payment_method', 'value' => 'vatly'],
            Builder::$recordedCalls,
        );

        // Recorded the NET amount against the resolved charge, not Vatly's gross.
        [$args, $parent] = Refund::$lastRecorded;
        self::assertSame('rfd_1', $args['vendor_charge_id']);
        self::assertSame('refunded', $args['status']);
        self::assertSame(1900, $args['total']);
        self::assertSame('vatly', $args['payment_method']);
        self::assertSame($charge, $parent);
    }

    /**
     * A signed refund.completed webhook books the net in FluentCart's storage,
     * which is ×100 for every currency: €16.50 → 1650, ¥1650 → 165000.
     *
     * @dataProvider refundWebhookCurrencies
     */
    public function test_a_refund_webhook_books_the_net_in_fluentcarts_storage_for_every_currency(string $currency, string $net, int $stored): void
    {
        $charge     = new OrderTransaction();
        $charge->id = 7;
        // findByVatlyId() finds no refund row yet; store() then finds the charge.
        Builder::$nextResults = [null, $charge];

        $this->processRefundWebhook($currency, $net);

        [$args] = Refund::$lastRecorded;
        self::assertSame($stored, $args['total']);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function refundWebhookCurrencies(): array
    {
        return [
            'EUR, unchanged'            => ['EUR', '16.50', 1650],
            'JPY, stored x100'          => ['JPY', '1650', 165000],
        ];
    }

    /**
     * FluentCart cannot store a three-decimal currency, so its amounts are
     * refused, never rounded or truncated, even when the last digit is 0.
     *
     * @dataProvider threeDecimalAmounts
     */
    public function test_a_refund_webhook_in_a_three_decimal_currency_is_refused_not_booked(string $currency, string $net): void
    {
        $charge     = new OrderTransaction();
        $charge->id = 7;
        Builder::$nextResults = [null, $charge];

        try {
            $this->processRefundWebhook($currency, $net);
            self::fail("A {$currency} refund must not be booked.");
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString($currency, $e->getMessage());
        }
        self::assertNull(Refund::$lastRecorded);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function threeDecimalAmounts(): array
    {
        return [
            'BHD with fils'    => ['BHD', '16.505'],
            'BHD, 3rd digit 0' => ['BHD', '16.500'],
            'KWD'              => ['KWD', '3.250'],
        ];
    }

    private function processRefundWebhook(string $currency, string $net): void
    {
        $money   = static fn (string $value): array => ['currency' => $currency, 'value' => $value];
        $payload = (string) json_encode([
            'id'         => 'webhook_event_minor',
            'resource'   => 'webhook_event',
            'eventName'  => 'refund.completed',
            'entityType' => 'refund',
            'entityId'   => 'rfd_minor',
            'testmode'   => true,
            'createdAt'  => '2026-01-01T00:00:00Z',
            'object'     => [
                'id'              => 'rfd_minor',
                'resource'        => 'refund',
                'createdAt'       => '2026-01-01T00:00:00+00:00',
                'testmode'        => true,
                'status'          => 'refunded',
                'customerId'      => 'cus_1',
                'originalOrderId' => 'order_9',
                'total'           => $money($net),
                'subtotal'        => $money($net),
                'taxSummary'      => [],
            ],
        ]);

        $bindings = Mockery::mock(\Vatly\Fluent\Contracts\CustomerBindingRepository::class);
        $bindings->shouldReceive('hostCustomerIdFor')->andReturnNull();
        $bindings->shouldReceive('record');
        $calls = Mockery::mock(\Vatly\Fluent\Contracts\WebhookCallRepositoryInterface::class);
        $calls->shouldReceive('record');
        $dispatcher = Mockery::mock(\Vatly\Fluent\Contracts\EventDispatcherInterface::class);
        $dispatcher->shouldReceive('dispatch');

        $timestamp = time();
        (new \Vatly\Fluent\Webhooks\WebhookProcessor(
            new \Vatly\API\Webhooks\WebhookEventFactory(new VatlyApiClient()),
            $calls,
            $dispatcher,
            'secret',
            reactions: [new \Vatly\Fluent\Webhooks\Reactions\SyncRefundOnStatusChange(new FluentCartRefundRepository(), $bindings)],
        ))->handle($payload, "t={$timestamp},v1=" . hash_hmac('sha256', $timestamp . '.' . $payload, 'secret'));
    }

    public function test_store_skips_when_no_matching_charge_transaction(): void
    {
        // Nothing staged, so the charge lookup returns null: the Vatly order
        // belongs to another system. Skip rather than insert a parent-less row.
        $result = (new FluentCartRefundRepository())->store(new StoreRefundData(
            vatlyId: 'rfd_2',
            customerId: 'cus_1',
            status: 'refunded',
            total: 2300,
            currency: 'EUR',
            originalOrderId: 'order_unknown',
            testmode: true,
            subtotal: 1900,
        ));

        self::assertNull($result);
        self::assertNull(Refund::$lastRecorded, 'No refund row is recorded without a parent charge.');
    }

    public function test_store_skips_a_non_completed_out_of_band_refund(): void
    {
        // A failed/canceled refund we never tracked moved no money, so there is
        // nothing to reconcile: skip before even resolving a charge.
        foreach (['failed', 'canceled'] as $terminal) {
            Refund::$lastRecorded = null;

            $result = (new FluentCartRefundRepository())->store(new StoreRefundData(
                vatlyId: 'rfd_x',
                customerId: 'cus_1',
                status: $terminal,
                total: 2300,
                currency: 'EUR',
                originalOrderId: 'order_9',
                testmode: true,
                subtotal: 1900,
            ));

            self::assertNull($result);
            self::assertNull(Refund::$lastRecorded, "A {$terminal} refund records nothing.");
        }
    }

    public function test_store_falls_back_to_gross_when_vatly_sends_no_subtotal(): void
    {
        $charge = new OrderTransaction();
        Builder::$nextResults = [$charge];

        (new FluentCartRefundRepository())->store(new StoreRefundData(
            vatlyId: 'rfd_3',
            customerId: 'cus_1',
            status: 'refunded',
            total: 500,
            currency: 'EUR',
            originalOrderId: 'order_1',
            testmode: true,
            // no subtotal: fall back to the gross total.
        ));

        [$args] = Refund::$lastRecorded;
        self::assertSame(500, $args['total']);
    }

    public function test_store_records_which_order_item_a_dashboard_refund_was_for(): void
    {
        // Two products on one order; Vatly refunded the second one.
        $this->stageChargeWithItems([[11, 101], [12, 102]]);

        (new FluentCartRefundRepository())->store($this->storeData(1500, [
            $this->refundLine('refund_item_1', 1500, 'one_off_product_B', 'order_item_b'),
        ]));

        [$args] = Refund::$lastRecorded;
        self::assertSame(1500, $args['total']);
        self::assertSame(7, $args['meta']['parent_id']);
        self::assertTrue($args['meta']['is_item_refund']);
        self::assertFalse($args['meta']['manage_stock']);
        self::assertSame([[
            'id'               => 12,
            'refund_qty'       => 0,
            'restore_quantity' => 0,
            'restock_type'     => 'no_restock',
            'refund_amount'    => 1500,
        ]], $args['meta']['refunded_items']);
    }

    public function test_store_ignores_fields_and_product_types_it_does_not_know(): void
    {
        $this->stageChargeWithItems([[11, 101], [12, 102]]);

        $line = $this->refundLine('refund_item_1', 900, 'one_off_product_A', 'order_item_a', [
            'productType'  => 'something_new',
            'brandNewField' => ['nested' => true],
        ]);
        (new FluentCartRefundRepository())->store($this->storeData(900, [$line]));

        [$args] = Refund::$lastRecorded;
        self::assertSame(11, $args['meta']['refunded_items'][0]['id']);
    }

    public function test_store_stays_amount_only_without_lines_or_when_a_line_does_not_map(): void
    {
        // Older payload: no lines.
        $this->stageChargeWithItems([[11, 101], [12, 102]]);
        (new FluentCartRefundRepository())->store($this->storeData(1500, null));
        self::assertArrayNotHasKey('meta', Refund::$lastRecorded[0]);

        // A product this order doesn't have.
        $this->stageChargeWithItems([[11, 101], [12, 102]]);
        (new FluentCartRefundRepository())->store($this->storeData(1500, [
            $this->refundLine('refund_item_1', 1500, 'one_off_product_unknown', 'order_item_x'),
        ]));
        self::assertArrayNotHasKey('meta', Refund::$lastRecorded[0]);
        self::assertSame(1500, Refund::$lastRecorded[0]['total']);

        // Lines that don't add up to the refund's net.
        $this->stageChargeWithItems([[11, 101], [12, 102]]);
        (new FluentCartRefundRepository())->store($this->storeData(1500, [
            $this->refundLine('refund_item_1', 1000, 'one_off_product_B', 'order_item_b'),
        ]));
        self::assertArrayNotHasKey('meta', Refund::$lastRecorded[0]);
    }

    public function test_store_matches_a_product_on_the_order_twice_by_its_vatly_order_line_position(): void
    {
        // Product A is on the order twice; the refund is for its second line.
        $this->stageChargeWithItems([[11, 101], [12, 102], [13, 101]]);

        $vatlyOrder = $this->vatlyOrder('order_9', [
            ['id' => 'order_item_a1', 'productId' => 'one_off_product_A'],
            ['id' => 'order_item_b', 'productId' => 'one_off_product_B'],
            ['id' => 'order_item_a2', 'productId' => 'one_off_product_A'],
        ]);

        (new FluentCartRefundRepository($this->pluginReturningOrder($vatlyOrder)))->store($this->storeData(700, [
            $this->refundLine('refund_item_1', 700, 'one_off_product_A', 'order_item_a2'),
        ]));

        [$args] = Refund::$lastRecorded;
        self::assertSame(13, $args['meta']['refunded_items'][0]['id']);
    }

    /**
     * Stages the charge lookup (id 7, order 70) and the order's items as
     * [itemId, postId] pairs. Post 101 sells Vatly product A, 102 product B.
     *
     * @param array<int, array{0: int, 1: int}> $items
     */
    private function stageChargeWithItems(array $items): void
    {
        Builder::reset();
        Refund::$lastRecorded = null;

        $charge           = new OrderTransaction();
        $charge->id       = 7;
        $charge->order_id = 70;
        Builder::$nextResults = [$charge];

        $rows = [];
        foreach ($items as [$id, $postId]) {
            $item          = new OrderItem();
            $item->id      = $id;
            $item->order_id = 70;
            $item->post_id = $postId;
            $rows[]        = $item;
        }
        Builder::$nextCollections = [$rows];

        Functions\when('get_post_meta')->alias(static fn ($postId) => [
            101 => 'one_off_product_A',
            102 => 'one_off_product_B',
        ][(int) $postId] ?? '');
    }

    /**
     * @param array<int, object>|null $lines
     */
    private function storeData(int $net, ?array $lines): StoreRefundData
    {
        return new StoreRefundData(
            vatlyId: 'rfd_lines',
            customerId: 'cus_1',
            status: 'refunded',
            total: $net,
            currency: 'EUR',
            originalOrderId: 'order_9',
            testmode: true,
            subtotal: $net,
            lines: $lines === null ? null : ResourceFactory::createCursorResourceCollection(
                Mockery::mock(VatlyApiClient::class),
                $lines,
                RefundLine::class,
                null,
                RefundLineCollection::class,
            ),
        );
    }

    /**
     * A refund line as the API sends it, hydrated by the SDK.
     *
     * @param array<string, mixed> $extra
     */
    private function refundLine(string $id, int $netCents, string $productId, string $orderLineId, array $extra = []): object
    {
        $money = ['currency' => 'EUR', 'value' => number_format($netCents / 100, 2, '.', '')];

        return (object) array_merge([
            'id'                  => $id,
            'resource'            => 'refundline',
            'description'         => 'Refund',
            'quantity'            => 1,
            'basePrice'           => $money,
            'total'               => $money,
            'subtotal'            => $money,
            'taxes'               => [],
            'originalOrderLineId' => $orderLineId,
            'productType'         => 'one_off_product',
            'productId'           => $productId,
        ], $extra);
    }

    public function test_list_for_customer_returns_empty_array(): void
    {
        // FluentCart's Refund row carries no vendor-neutral Vatly customer id,
        // so the read-side helper returns an empty (but valid) list.
        $result = (new FluentCartRefundRepository())->listForCustomer('cus_1');

        self::assertSame([], $result);
    }

    public function test_list_for_order_returns_empty_array(): void
    {
        // The Vatly original-order id isn't denormalised onto the Refund row,
        // so the order-scoped read returns an empty list rather than guess.
        $result = (new FluentCartRefundRepository())->listForOrder('ord_1');

        self::assertSame([], $result);
    }

    public function test_update_short_circuits_for_foreign_refund_interface(): void
    {
        $foreign = Mockery::mock(RefundInterface::class);

        $result = (new FluentCartRefundRepository())->update(
            $foreign,
            new UpdateRefundData(status: 'refunded'),
        );

        self::assertSame($foreign, $result);
    }

    public function test_update_maps_vatly_refunded_to_fluentcart_refunded(): void
    {
        $row    = $this->makeRowMock(expectFill: ['status' => 'refunded']);
        $refund = new FluentCartRefund($row);

        $result = (new FluentCartRefundRepository())->update(
            $refund,
            new UpdateRefundData(status: 'refunded'),
        );

        self::assertInstanceOf(FluentCartRefund::class, $result);
    }

    public function test_update_maps_vatly_failed_and_canceled_to_fluentcart_failed(): void
    {
        // failed
        $row1 = $this->makeRowMock(expectFill: ['status' => 'failed']);
        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row1),
            new UpdateRefundData(status: 'failed'),
        );

        // canceled
        $row2 = $this->makeRowMock(expectFill: ['status' => 'failed']);
        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row2),
            new UpdateRefundData(status: 'canceled'),
        );

        // Two mocks both received fill()+save(); Mockery's tearDown verifies.
        $this->assertHookExpectations();
    }

    public function test_update_defaults_unknown_status_to_pending(): void
    {
        $row = $this->makeRowMock(expectFill: ['status' => 'pending']);
        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row),
            new UpdateRefundData(status: 'queued'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_ignores_vatly_gross_total_and_currency(): void
    {
        // MoR accounting: the Vatly refund resource carries the gross (tax-inclusive)
        // amount Vatly returned to the customer, but FluentCart's refund row must
        // keep the NET amount RefundService stamped at initiation. A status-only
        // webhook (total/currency present, no status) must therefore not touch the
        // row at all.
        $row = Mockery::mock(OrderTransaction::class);
        $row->shouldNotReceive('fill');
        $row->shouldNotReceive('save');

        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row),
            new UpdateRefundData(total: 2300, currency: 'EUR'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_syncs_status_only_even_when_gross_total_is_present(): void
    {
        // The common refund.completed case: Vatly sends the terminal status plus
        // its gross total. Only the status transition is applied; the gross total
        // is dropped so the row keeps FluentCart's net refund figure.
        $row = $this->makeRowMock(expectFill: ['status' => 'refunded']);

        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row),
            new UpdateRefundData(status: 'refunded', total: 2300, currency: 'EUR'),
        );

        $this->assertHookExpectations();
    }

    public function test_update_completes_the_refund_through_fluentcart_so_its_refund_event_fires(): void
    {
        // A pending refund recorded at initiation, linked to charge 1. When
        // refund.completed arrives, FluentCart's createOrRecordRefund must make
        // the transition (it recounts totals and fires OrderRefund); the row
        // is never written directly, and the net total is kept, not the gross.
        $row = Mockery::mock(OrderTransaction::class);
        $row->shouldNotReceive('fill');
        $row->vendor_charge_id = 'refund_1';
        $row->total            = 1000;
        $row->meta             = ['parent_id' => 1];

        $charge     = new OrderTransaction();
        $charge->id = 1;
        Builder::$nextResults = [$charge];

        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row),
            new UpdateRefundData(status: 'refunded', total: 1210, currency: 'EUR'),
        );

        self::assertNotNull(Refund::$lastRecorded);
        [$args, $parent] = Refund::$lastRecorded;
        self::assertSame($charge, $parent);
        self::assertSame('refund_1', $args['vendor_charge_id']);
        self::assertSame('refunded', $args['status']);
        self::assertSame(1000, $args['total']);
    }

    public function test_update_with_no_changes_does_not_touch_the_row(): void
    {
        $row = Mockery::mock(OrderTransaction::class);
        $row->shouldNotReceive('fill');
        $row->shouldNotReceive('save');

        (new FluentCartRefundRepository())->update(
            new FluentCartRefund($row),
            new UpdateRefundData(),
        );

        $this->assertHookExpectations();
    }

    /**
     * @param array<string, mixed> $expectFill
     */
    private function makeRowMock(array $expectFill): OrderTransaction
    {
        $row = Mockery::mock(OrderTransaction::class);
        $row->shouldReceive('fill')->once()->with($expectFill)->andReturnSelf();
        $row->shouldReceive('save')->once()->andReturn(true);

        return $row;
    }
}
