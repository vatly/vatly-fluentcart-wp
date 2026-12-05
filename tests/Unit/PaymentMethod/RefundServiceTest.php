<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Tests\Unit\PaymentMethod;

use Brain\Monkey\Functions;
use FluentCart\App\Builder;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\Refund;
use Mockery;
use Vatly\API\Endpoints\OrderEndpoint;
use Vatly\API\Endpoints\OrderRefundEndpoint;
use Vatly\API\Resources\Order;
use Vatly\API\Resources\OrderLineCollection;
use Vatly\API\Resources\Refund as ApiRefund;
use Vatly\API\Resources\RefundCollection;
use Vatly\API\VatlyApiClient;
use Vatly\Fluent\Vatly;
use Vatly\FluentCart\Config\VatlyConfig;
use Vatly\FluentCart\PaymentMethod\RefundService;
use Vatly\FluentCart\Plugin;
use Vatly\FluentCart\Tests\TestCase;
use WP_Error;

/**
 * Refund routing: full vs partial, single- vs multi-line partials, and the
 * API-error surface.
 *
 * Full refunds hit `createFullRefundForOrderId`; partials on a single-line
 * order hit the item-level `createForOrderId`; multi-line partials short out
 * to a `WP_Error` with no API call.
 *
 * @covers \Vatly\FluentCart\PaymentMethod\RefundService
 */
class RefundServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Refund::$lastRecorded = null;
        Builder::reset();
    }

    public function test_full_refund_routes_to_full_endpoint(): void
    {
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createFullRefundForOrderId')
            ->once()
            ->with('order_abc', Mockery::type('array'))
            ->andReturn($this->refundResource('refund_1', 'refunded'));
        // No item-level call, and no GET of the order, on the full path.
        $refunds->shouldNotReceive('createForOrderId');

        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldNotReceive('get');

        $service = $this->serviceWith($orders, $refunds);
        // amount 0 → full refund.
        $result  = $service->refund($this->transaction('order_abc', 2300), 0);

        // Contract: scalar vendor refund id back to FluentCart.
        self::assertSame('refund_1', $result);
        self::assertSame([
            'vendor_charge_id' => 'refund_1',
            'payment_method'   => 'vatly',
            'payment_mode'     => 'live',
            'status'           => 'refunded',
            'total'            => 2300,
        ], Refund::$lastRecorded[0]);
    }

    public function test_single_line_partial_refund_calls_item_level_endpoint_and_records_refund(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')
            ->once()
            ->with('order_abc')
            ->andReturn($this->orderWithLines([
                $this->line('order_item_1', 'EUR'),
            ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            ->with('order_abc', [
                'items' => [
                    [
                        'itemId'      => 'order_item_1',
                        'amount'      => ['value' => '5.00', 'currency' => 'EUR'],
                        'description' => 'Customer changed mind',
                    ],
                ],
            ])
            ->andReturn($this->refundResource('refund_2', 'pending'));
        $refunds->shouldNotReceive('createFullRefundForOrderId');

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund(
            $this->transaction('order_abc', 2300),
            500,
            ['reason' => 'Customer changed mind']
        );

        self::assertSame('refund_2', $result);
        // Records the *partial* amount (500), not the transaction total.
        self::assertSame([
            'vendor_charge_id' => 'refund_2',
            'payment_method'   => 'vatly',
            'payment_mode'     => 'live',
            'status'           => 'pending',
            'total'            => 500,
            'reason'           => 'Customer changed mind',
        ], Refund::$lastRecorded[0]);
    }

    /**
     * FluentCart hands over ¥500 as 50000; the API wants "500" for JPY, which
     * takes no decimals, and "5.00" for EUR.
     *
     * @dataProvider partialRefundCurrencies
     */
    public function test_partial_refund_sends_the_amount_with_the_currencys_decimals(string $currency, int $stored, string $value): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->andReturn($this->orderWithLines([$this->line('order_item_1', $currency)]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            // Strict: Mockery's plain `with()` compares loosely, and '500.00' == '500'.
            ->with('order_abc', Mockery::on(static fn (array $body): bool => $body === [
                'items' => [['itemId' => 'order_item_1', 'amount' => ['value' => $value, 'currency' => $currency]]],
            ]))
            ->andReturn($this->refundResource('refund_minor', 'pending'));

        $result = $this->serviceWith($orders, $refunds)->refund($this->transaction('order_abc', $stored * 4, $currency), $stored, []);

        self::assertSame('refund_minor', $result);
        self::assertSame($stored, Refund::$lastRecorded[0]['total']);
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function partialRefundCurrencies(): array
    {
        return [
            'EUR, unchanged' => ['EUR', 500, '5.00'],
            'JPY, no decimals' => ['JPY', 50000, '500'],
        ];
    }

    public function test_single_line_partial_refund_omits_description_when_no_reason(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_1', 'EUR'),
        ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            ->with('order_abc', [
                'items' => [
                    [
                        'itemId' => 'order_item_1',
                        'amount' => ['value' => '5.00', 'currency' => 'EUR'],
                    ],
                ],
            ])
            ->andReturn($this->refundResource('refund_3', 'pending'));

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction('order_abc', 2300), 500);

        // The `description` key is dropped from the items payload (asserted by
        // the exact-match `->with()` on createForOrderId above).
        self::assertSame('refund_3', $result);
    }

    public function test_single_line_partial_falls_back_to_transaction_currency(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        // Line whose total currency is null → fall back to the transaction's.
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_1', null),
        ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            ->with('order_abc', Mockery::on(function (array $data): bool {
                return ($data['items'][0]['amount']['currency'] ?? null) === 'USD';
            }))
            ->andReturn($this->refundResource('refund_4', 'pending'));

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction('order_abc', 2300, 'USD'), 500);

        self::assertSame('refund_4', $result);
    }

    public function test_multi_line_partial_refund_returns_error_without_api_call(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_1', 'EUR'),
            $this->line('order_item_2', 'EUR'),
        ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');
        $refunds->shouldNotReceive('createFullRefundForOrderId');

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction('order_abc', 2300), 500);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_partial_refund_multiline_unsupported', $result->get_error_code());
    }

    public function test_multi_line_partial_refund_sends_each_selected_item_for_its_own_line(): void
    {
        // FluentCart items 11 (Course A) and 12 (Course B), sent to Vatly in
        // that order. The admin refunds €4 of B and €2.50 of A.
        $this->stageOrderItems([[11, 101], [12, 102]]);

        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_a', 'EUR', 'one_off_product_A'),
            $this->line('order_item_b', 'EUR', 'one_off_product_B'),
        ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            ->with('order_abc', [
                'items' => [
                    ['itemId' => 'order_item_b', 'amount' => ['value' => '4.00', 'currency' => 'EUR']],
                    ['itemId' => 'order_item_a', 'amount' => ['value' => '2.50', 'currency' => 'EUR']],
                ],
            ])
            ->andReturn($this->refundResource('refund_items', 'pending'));

        $result = $this->serviceWith($orders, $refunds)->refund(
            $this->transaction('order_abc', 2000),
            650,
            $this->itemRefundArgs([12 => 400, 11 => 250, 13 => 0])
        );

        self::assertSame('refund_items', $result);
        self::assertSame(650, Refund::$lastRecorded[0]['total']);
        self::assertContains(['method' => 'where', 'column' => 'order_id', 'value' => 70], Builder::$recordedCalls);
        self::assertContains(['method' => 'orderBy', 'column' => 'id', 'value' => 'asc'], Builder::$recordedCalls);
    }

    public function test_multi_line_item_refund_including_shipping_is_refused_without_api_call(): void
    {
        $this->stageOrderItems([[11, 101], [12, 102]]);

        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_a', 'EUR', 'one_off_product_A'),
            $this->line('order_item_b', 'EUR', 'one_off_product_B'),
        ]));
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');

        // €4 of item 12 plus €3 shipping.
        $result = $this->serviceWith($orders, $refunds)->refund(
            $this->transaction('order_abc', 2300),
            700,
            $this->itemRefundArgs([12 => 400])
        );

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_partial_refund_shipping_unsupported', $result->get_error_code());
    }

    public function test_single_line_item_refund_including_shipping_is_refused_without_api_call(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_a', 'EUR', 'one_off_product_A'),
        ]));
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');

        // Shipping only: FluentCart selects no items.
        $result = $this->serviceWith($orders, $refunds)->refund(
            $this->transaction('order_abc', 2300),
            300,
            $this->itemRefundArgs([])
        );

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_partial_refund_shipping_unsupported', $result->get_error_code());
    }

    public function test_multi_line_item_refund_is_refused_when_the_order_has_more_items_than_vatly_lines(): void
    {
        $this->stageOrderItems([[11, 101], [12, 102], [14, 102]]);

        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_a', 'EUR', 'one_off_product_A'),
            $this->line('order_item_b', 'EUR', 'one_off_product_B'),
        ]));
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');

        $result = $this->serviceWith($orders, $refunds)->refund(
            $this->transaction('order_abc', 2000),
            400,
            $this->itemRefundArgs([12 => 400])
        );

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_partial_refund_items_unmatched', $result->get_error_code());
    }

    public function test_multi_line_item_refund_is_refused_when_the_lines_do_not_match_the_items(): void
    {
        // Item 12's product is B, but the Vatly order's second line is C.
        $this->stageOrderItems([[11, 101], [12, 102]]);

        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_a', 'EUR', 'one_off_product_A'),
            $this->line('order_item_c', 'EUR', 'one_off_product_C'),
        ]));
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');

        $result = $this->serviceWith($orders, $refunds)->refund(
            $this->transaction('order_abc', 2000),
            400,
            $this->itemRefundArgs([12 => 400])
        );

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_partial_refund_items_unmatched', $result->get_error_code());
    }

    public function test_partial_refund_api_error_returns_wp_error(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andReturn($this->orderWithLines([
            $this->line('order_item_1', 'EUR'),
        ]));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createForOrderId')
            ->once()
            ->andThrow(new \RuntimeException('item amount exceeds refundable'));

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction('order_abc', 2300), 500);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_refund_api_failed', $result->get_error_code());
    }

    public function test_partial_refund_order_fetch_error_returns_wp_error(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldReceive('get')->once()->andThrow(new \RuntimeException('order not found'));

        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction('order_abc', 2300), 500);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_refund_api_failed', $result->get_error_code());
    }

    public function test_missing_order_id_returns_error_before_any_api_call(): void
    {
        $orders = Mockery::mock(OrderEndpoint::class);
        $orders->shouldNotReceive('get');
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldNotReceive('createForOrderId');
        $refunds->shouldNotReceive('createFullRefundForOrderId');

        $service = $this->serviceWith($orders, $refunds);
        $result  = $service->refund($this->transaction(null, 2300), 500);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('vatly_refund_missing_order', $result->get_error_code());
    }

    // --- helpers ---

    public function test_a_timed_out_full_refund_adopts_the_refund_vatly_created(): void
    {
        // The create call times out after Vatly already made the refund.
        // Reporting a failure would invite a second, local refund; the
        // refund created since the request for this net amount is adopted.
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createFullRefundForOrderId')->once()
            ->andThrow(new \RuntimeException('Curl error: Operation timed out after 10002 milliseconds'));
        $refunds->shouldReceive('pageForOrderId')->once()->with('order_abc')->andReturn($this->refundPage([
            $this->listedRefund('refund_old', 'refunded', 2300, '-1 day'),
            $this->listedRefund('refund_other_amount', 'processing', 500, 'now'),
            $this->listedRefund('refund_new', 'processing', 2300, 'now'),
        ]));

        $result = $this->serviceWith(Mockery::mock(OrderEndpoint::class), $refunds)
            ->refund($this->transaction('order_abc', 2300), 0);

        self::assertSame('refund_new', $result);
        self::assertSame('refund_new', Refund::$lastRecorded[0]['vendor_charge_id']);
        self::assertSame('pending', Refund::$lastRecorded[0]['status']);
    }

    public function test_a_timed_out_refund_stays_a_failure_unless_exactly_one_refund_matches(): void
    {
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createFullRefundForOrderId')->once()
            ->andThrow(new \RuntimeException('Operation timed out'));
        $refunds->shouldReceive('pageForOrderId')->once()->andReturn($this->refundPage([
            $this->listedRefund('refund_a', 'processing', 2300, 'now'),
            $this->listedRefund('refund_b', 'processing', 2300, 'now'),
        ]));

        $result = $this->serviceWith(Mockery::mock(OrderEndpoint::class), $refunds)
            ->refund($this->transaction('order_abc', 2300), 0);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertNull(Refund::$lastRecorded);
    }

    public function test_a_refund_rejected_by_vatly_is_not_looked_up(): void
    {
        $refunds = Mockery::mock(OrderRefundEndpoint::class);
        $refunds->shouldReceive('createFullRefundForOrderId')->once()
            ->andThrow(new \RuntimeException('The order is already fully refunded'));
        $refunds->shouldNotReceive('pageForOrderId');

        $result = $this->serviceWith(Mockery::mock(OrderEndpoint::class), $refunds)
            ->refund($this->transaction('order_abc', 2300), 0);

        self::assertInstanceOf(WP_Error::class, $result);
    }

    private function listedRefund(string $id, string $status, int $netCents, string $createdAt): ApiRefund
    {
        $refund            = $this->refundResource($id, $status);
        $refund->createdAt = gmdate('c', (int) strtotime($createdAt));
        $refund->subtotal  = new \Vatly\API\Types\Money('EUR', number_format($netCents / 100, 2, '.', ''));

        return $refund;
    }

    /**
     * @param array<int, ApiRefund> $refunds
     */
    private function refundPage(array $refunds): RefundCollection
    {
        $page = new RefundCollection(Mockery::mock(VatlyApiClient::class), count($refunds), null);
        foreach ($refunds as $refund) {
            $page[] = $refund;
        }

        return $page;
    }

    private function transaction(?string $orderId, int $total, string $currency = 'EUR'): OrderTransaction
    {
        $tx                  = new OrderTransaction();
        $tx->id              = 5;
        $tx->uuid            = 'txn-uuid';
        $tx->vendor_charge_id = $orderId;
        $tx->total           = $total;
        $tx->currency        = $currency;
        $tx->payment_mode    = 'live';
        $tx->order_id        = 70;

        return $tx;
    }

    /**
     * The endpoints are typed to return a real Refund resource (api-php
     * alpha.42+), so a mock has to hand one back.
     */
    private function refundResource(string $id, string $status): ApiRefund
    {
        $refund         = new ApiRefund(Mockery::mock(VatlyApiClient::class));
        $refund->id     = $id;
        $refund->status = $status;

        return $refund;
    }

    private function line(string $id, ?string $currency, ?string $productId = null): object
    {
        $total = $currency === null
            ? (object) ['currency' => null]
            : (object) ['currency' => $currency];

        return (object) ['id' => $id, 'total' => $total, 'productId' => $productId];
    }

    /**
     * The order's FluentCart items as [itemId, postId] pairs. Post 101 sells
     * Vatly product A, 102 product B.
     *
     * @param array<int, array{0: int, 1: int}> $items
     */
    private function stageOrderItems(array $items): void
    {
        $rows = [];
        foreach ($items as [$id, $postId]) {
            $item           = new OrderItem();
            $item->id       = $id;
            $item->order_id = 70;
            $item->post_id  = $postId;
            $rows[]         = $item;
        }
        Builder::$nextCollections = [$rows];

        Functions\when('get_post_meta')->alias(static fn ($postId) => [
            101 => 'one_off_product_A',
            102 => 'one_off_product_B',
        ][(int) $postId] ?? '');
    }

    /**
     * The args FluentCart passes the gateway for an item refund from the
     * admin refund modal (RefundPlanner::plan()'s refund_info).
     *
     * @param array<int, int> $amountByItemId
     *
     * @return array<string, mixed>
     */
    private function itemRefundArgs(array $amountByItemId): array
    {
        $rows = [];
        foreach ($amountByItemId as $id => $cents) {
            $rows[] = ['id' => $id, 'refund_qty' => 1, 'restore_quantity' => 1, 'refund_amount' => $cents];
        }

        return [
            'reason'         => '',
            'item_ids'       => array_map('intval', array_keys($amountByItemId)),
            'refunded_items' => $rows,
            'is_item_refund' => true,
            'manageStock'    => true,
        ];
    }

    /**
     * An Order test double whose lines() returns a real OrderLineCollection
     * seeded with the given lines. Extends the real Order so the SUT's
     * `instanceof Order` narrowing is satisfied, and returns the real
     * collection type so the override is covariant.
     *
     * @param array<int, object> $lines
     */
    private function orderWithLines(array $lines): Order
    {
        $client     = Mockery::mock(VatlyApiClient::class);
        $collection = new OrderLineCollection($client, count($lines), null);
        foreach ($lines as $line) {
            $collection[] = $line;
        }

        return new class ($collection) extends Order {
            public function __construct(private OrderLineCollection $stubLines) {}

            public function lines(): OrderLineCollection
            {
                return $this->stubLines;
            }
        };
    }

    private function serviceWith(object $orders, object $refunds): RefundService
    {
        $client               = Mockery::mock(VatlyApiClient::class);
        $client->orders       = $orders;
        $client->orderRefunds = $refunds;

        $vatly = Mockery::mock(Vatly::class);
        $vatly->shouldReceive('getApiClient')->andReturn($client);

        $ref    = new \ReflectionClass(Plugin::class);
        $plugin = $ref->newInstanceWithoutConstructor();

        $config = $ref->getProperty('config');
        $config->setAccessible(true);
        $config->setValue($plugin, new VatlyConfig());

        $vatlyProp = $ref->getProperty('vatly');
        $vatlyProp->setAccessible(true);
        $vatlyProp->setValue($plugin, $vatly);

        // RefundService selects its client via vatlyForTestmode($transaction's
        // mode), so pre-seed the per-mode cache (both test and live) with the
        // same mock — the tests assert on the API calls, not on key selection.
        $byMode = $ref->getProperty('vatlyByMode');
        $byMode->setAccessible(true);
        $byMode->setValue($plugin, [0 => $vatly, 1 => $vatly]);

        return new RefundService($plugin);
    }
}
