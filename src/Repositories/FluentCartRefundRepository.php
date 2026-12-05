<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Repositories;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\Refund;
use RuntimeException;
use Throwable;
use Vatly\API\Resources\RefundLineCollection;
use Vatly\API\Types\RefundStatus as VatlyRefundStatus;
use Vatly\Fluent\Contracts\RefundInterface;
use Vatly\Fluent\Contracts\RefundRepositoryInterface;
use Vatly\Fluent\Data\StoreRefundData;
use Vatly\Fluent\Data\UpdateRefundData;
use Vatly\FluentCart\Support\FluentCartAmount;
use Vatly\FluentCart\Models\FluentCartRefund;
use Vatly\FluentCart\Plugin;

/**
 * Bridges fluent's RefundRepository contract to FluentCart's refund table.
 *
 * Our `RefundService::refund()` creates the local FluentCart row at refund
 * initiation (status `pending`); the built-in
 * {@see \Vatly\Fluent\Webhooks\Reactions\SyncRefundOnStatusChange} reaction
 * then walks it through to its terminal state (`refunded` / `failed`) when
 * `refund.*` webhooks arrive. `store()` is the path for refunds we have no
 * local row for (refunds issued from the Vatly dashboard out-of-band): it
 * resolves the FluentCart charge from the Vatly order id and records the refund
 * against it, so a dashboard-initiated refund shows up in FluentCart's own
 * refund UI and accounting.
 *
 * Status mapping mirrors {@see \Vatly\FluentCart\PaymentMethod\RefundService::toFluentCartStatus()}
 * — kept inline rather than extracted because the input shape differs slightly
 * (API resource vs StoreRefundData/UpdateRefundData).
 */
final class FluentCartRefundRepository implements RefundRepositoryInterface
{
    /**
     * @param Plugin|null $plugin Reads the Vatly order when a refund line has to
     *                            be matched by position; without it such a
     *                            refund is recorded amount-only.
     */
    public function __construct(private ?Plugin $plugin = null) {}

    public function findByVatlyId(string $vatlyId): ?RefundInterface
    {
        $refund = OrderTransaction::query()
            ->where('vendor_charge_id', $vatlyId)
            ->where('payment_method', 'vatly')
            ->where('transaction_type', Status::TRANSACTION_TYPE_REFUND)
            ->first();

        return $refund ? new FluentCartRefund($refund) : null;
    }

    /**
     * Read-side helper that backs fluent's {@see \Vatly\Fluent\OrderHandle}
     * traversal. FluentCart's Refund row carries the Vatly refund id
     * (`vendor_charge_id`) but stores neither the Vatly customer id nor the
     * Vatly original-order id in vendor-neutral terms (see
     * {@see \Vatly\FluentCart\Models\FluentCartRefund::getOriginalOrderId()}),
     * so there's no column to scope a customer-wide lookup against. We return
     * an empty list rather than guess — fluent treats an absent/empty refund
     * reader as "no locally tracked refunds" (`OrderHandle::refunds()` falls
     * back to `?? []`), so this is a correct, non-lossy answer.
     *
     * @return RefundInterface[]
     */
    public function listForCustomer(string $customerId): array
    {
        return [];
    }

    /**
     * Companion to {@see self::listForCustomer()}. The Vatly original-order id
     * isn't persisted on the FluentCart Refund row in vendor-neutral terms
     * (the link runs Refund → parent OrderTransaction → `vendor_charge_id`,
     * which we deliberately don't denormalise), so we can't scope a query by
     * it without a multi-hop lookup the built-in reaction never consumes.
     * Returns an empty list for the same reason as the customer variant.
     *
     * @return RefundInterface[]
     */
    public function listForOrder(string $vatlyOrderId): array
    {
        return [];
    }

    public function store(StoreRefundData $data): ?RefundInterface
    {
        // Out-of-band refund (issued from the Vatly dashboard, so FluentCart has
        // no local row). Only a completed refund moved money and is worth
        // recording: a failed/canceled refund that we never tracked has nothing
        // to reconcile on the FluentCart side.
        $status = self::toFluentCartStatus($data->status);
        if ($status !== Status::TRANSACTION_REFUNDED) {
            error_log(sprintf(
                '[vatly-for-fluentcart] refund.* %s arrived out-of-band in non-completed state "%s"; nothing to record locally. Skipping.',
                $data->vatlyId,
                $data->status,
            ));

            return null;
        }

        // Resolve the FluentCart charge this refund belongs to. We stamp the
        // Vatly order id onto the charge transaction's vendor_charge_id at
        // payment time, and the refund webhook carries that same id as
        // originalOrderId, so it's the same lookup the order repository uses.
        $parent = OrderTransaction::query()
            ->where('vendor_charge_id', $data->originalOrderId)
            ->where('payment_method', 'vatly')
            ->first();

        if (! $parent instanceof OrderTransaction) {
            error_log(sprintf(
                '[vatly-for-fluentcart] refund %s references Vatly order %s with no matching FluentCart charge (likely an order from another system). Skipping local create.',
                $data->vatlyId,
                $data->originalOrderId,
            ));

            return null;
        }

        // Merchant-of-Record accounting: record the NET refund (subtotal),
        // matching the net the charge side books, not Vatly's gross `total`
        // (net + VAT). Fall back to the gross only if Vatly sent no subtotal.
        $net = FluentCartAmount::fromMinorUnits($data->subtotal ?? $data->total, $data->currency);
        if ($net <= 0) {
            error_log(sprintf(
                '[vatly-for-fluentcart] refund %s has no positive net amount to record. Skipping.',
                $data->vatlyId,
            ));

            return null;
        }

        $refundData = [
            'vendor_charge_id' => $data->vatlyId,
            'payment_method'   => 'vatly',
            'status'           => $status,
            'total'            => $net,
        ];

        // Say which FluentCart order items the refund was for, so FluentCart
        // credits those lines and passes them to `fluent_cart/order_refunded`
        // as `refunded_items`. FluentCart reads them from the row's meta, the
        // same keys its own item refunds store; passing meta replaces the
        // default one, so parent_id and reason are carried here too. Without
        // lines (older payloads) or when a line can't be mapped, the refund
        // stays amount-only, as before.
        $refundedItems = $data->lines === null ? [] : $this->refundedItems($data->lines, $parent, $data, $net);
        if ($refundedItems !== []) {
            $refundData['meta'] = [
                'parent_id'      => $parent->id,
                'reason'         => '',
                'is_item_refund' => true,
                'refunded_items' => $refundedItems,
                'manage_stock'   => false,
            ];
        }

        // createOrRecordRefund records the refund against the parent charge
        // (setting order_id, parent_id meta and the order's refunded total) and
        // is idempotent on vendor_charge_id, so a redelivered webhook returns
        // the existing row rather than creating a duplicate.
        $recorded = Refund::createOrRecordRefund($refundData, $parent);

        if (is_wp_error($recorded) && $recorded->get_error_code() === 'refund_lock_timeout') {
            // Another refund held the order: fail the webhook so Vatly
            // redelivers it instead of losing the refund.
            throw new RuntimeException(esc_html(sprintf(
                '[vatly-for-fluentcart] could not record refund %s: %s',
                $data->vatlyId,
                $recorded->get_error_message(),
            )));
        }

        if (is_wp_error($recorded)) {
            error_log(sprintf(
                '[vatly-for-fluentcart] failed to record out-of-band refund %s: %s',
                $data->vatlyId,
                $recorded->get_error_message(),
            ));

            return null;
        }

        return new FluentCartRefund($recorded);
    }

    public function update(RefundInterface $refund, UpdateRefundData $data): RefundInterface
    {
        if (! $refund instanceof FluentCartRefund) {
            return $refund;
        }

        $row = $refund->refund;
        $dirty = [];

        if ($data->status !== null) {
            $dirty['status'] = self::toFluentCartStatus($data->status);
        }

        // Merchant-of-Record accounting: we deliberately do NOT overwrite the
        // refund row's `total`/`currency` with the Vatly refund resource's
        // figures. Vatly is the Merchant of Record, so the Vatly refund total is
        // the gross (tax-inclusive) amount Vatly returned to the customer (net +
        // VAT), whereas FluentCart records the merchant's own NET refund — the
        // amount RefundService stamped at initiation, matching the net charge
        // FluentCart booked for the order. Writing Vatly's gross here would make
        // the refund row disagree with the order's own net refund total and with
        // the charge side (which keeps FluentCart's net in confirmInitialPayment,
        // not the Vatly gross). Vatly's gross/VAT and the legal credit note are
        // surfaced separately via refund meta (see
        // StampVatlyCreditNoteOnRefundCompleted). This reaction only owns the
        // status transition (pending -> refunded / failed).

        if ($dirty === []) {
            return $refund;
        }

        // Hand the transition to FluentCart, which moves the row out of
        // pending, recounts the order's refunded totals and fires its
        // OrderRefund event (`fluent_cart/order_refunded`) that other plugins
        // listen to. A plain column write would skip all three.
        $parent = $this->parentCharge($row);
        if ($parent instanceof OrderTransaction) {
            $recorded = Refund::createOrRecordRefund([
                'vendor_charge_id' => (string) $row->vendor_charge_id,
                'payment_method'   => 'vatly',
                'status'           => $dirty['status'],
                'total'            => (int) $row->total,
            ], $parent);

            if (is_wp_error($recorded)) {
                // The order's refund lock stayed busy: fail the webhook so
                // Vatly redelivers it instead of losing the transition.
                throw new RuntimeException(esc_html(sprintf(
                    '[vatly-for-fluentcart] could not record refund %s: %s',
                    (string) $row->vendor_charge_id,
                    $recorded->get_error_message(),
                )));
            }

            return new FluentCartRefund($recorded);
        }

        $row->fill($dirty)->save();

        return new FluentCartRefund($row);
    }

    /**
     * Map the Vatly refund's lines to the FluentCart order items they refund,
     * in the shape FluentCart's own item refunds store as `refunded_items`.
     *
     * At checkout the plugin sends Vatly one line per FluentCart order item,
     * in order, with the product's `_vatly_product_id` (see
     * {@see \Vatly\FluentCart\PaymentMethod\Processor}). So a refund line's
     * `productId` names the order item whose product carries that id. When an
     * order has the product twice, the line's `originalOrderLineId` is looked
     * up in the Vatly order's lines and its position picks the order item. An
     * order with a single item takes every line.
     *
     * A refund line's quantity is not a number of refunded units (a partial
     * refund line is quantity 1 plus an amount), so the items carry money
     * only: no refunded units and no restock. `productType` is not read, so
     * new product types need nothing here.
     *
     * Returns [] (record the refund amount-only, as before) unless every line
     * with an amount maps to an item and the lines add up to the refund's net.
     *
     * @return array<int, array<string, int|string>>
     */
    private function refundedItems(RefundLineCollection $lines, OrderTransaction $parent, StoreRefundData $data, int $net): array
    {
        $orderItems = [];
        foreach (OrderItem::query()->where('order_id', $parent->order_id)->orderBy('id')->get() as $orderItem) {
            $orderItems[] = $orderItem;
        }

        if ($orderItems === []) {
            return [];
        }

        $amounts = [];
        $vatlyOrderLineIds = null;
        foreach ($lines as $line) {
            $amount = isset($line->subtotal) ? FluentCartAmount::fromMoney($line->subtotal) : 0;
            if ($amount === 0) {
                continue;
            }

            $item = $amount > 0 ? $this->orderItemForLine($line, $orderItems, $data, $vatlyOrderLineIds) : null;
            if ($item === null) {
                error_log(sprintf(
                    '[vatly-for-fluentcart] refund %s: line %s could not be matched to an order item; recording the refund without items.',
                    $data->vatlyId,
                    (string) ($line->id ?? ''),
                ));

                return [];
            }

            $amounts[(int) $item->id] = ($amounts[(int) $item->id] ?? 0) + $amount;
        }

        if ($amounts === [] || array_sum($amounts) !== $net) {
            return [];
        }

        $refundedItems = [];
        foreach ($amounts as $itemId => $amount) {
            $refundedItems[] = [
                'id'               => $itemId,
                'refund_qty'       => 0,
                'restore_quantity' => 0,
                'restock_type'     => 'no_restock',
                'refund_amount'    => $amount,
            ];
        }

        return $refundedItems;
    }

    /**
     * @param array<int, OrderItem> $orderItems        The order's items, in checkout order.
     * @param array<int, string>|null $vatlyOrderLineIds The Vatly order's line ids, fetched once when needed.
     */
    private function orderItemForLine(object $line, array $orderItems, StoreRefundData $data, ?array &$vatlyOrderLineIds): ?OrderItem
    {
        if (count($orderItems) === 1) {
            return $orderItems[0];
        }

        $productId = (string) ($line->productId ?? '');
        if ($productId === '') {
            return null;
        }

        $candidates = array_values(array_filter(
            $orderItems,
            static fn (OrderItem $item): bool => (string) get_post_meta((int) $item->post_id, '_vatly_product_id', true) === $productId,
        ));

        if (count($candidates) <= 1) {
            return $candidates[0] ?? null;
        }

        // The product is on the order more than once: the line's position in
        // the Vatly order is the position of the item it was sent for.
        $vatlyOrderLineIds ??= $this->vatlyOrderLineIds($data);
        $position = array_search((string) ($line->originalOrderLineId ?? ''), $vatlyOrderLineIds, true);
        if ($position === false || count($vatlyOrderLineIds) !== count($orderItems)) {
            return null;
        }

        $item = $orderItems[$position];

        return in_array($item, $candidates, true) ? $item : null;
    }

    /**
     * The line ids of the refunded Vatly order, in order, or [] when the order
     * can't be read.
     *
     * @return array<int, string>
     */
    private function vatlyOrderLineIds(StoreRefundData $data): array
    {
        if ($this->plugin === null) {
            return [];
        }

        try {
            $order = $this->plugin->vatlyForTestmode($data->testmode)->getOrder()->execute($data->originalOrderId);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[vatly-for-fluentcart] refund %s: could not load Vatly order %s to match its lines: %s',
                $data->vatlyId,
                $data->originalOrderId,
                $e->getMessage(),
            ));

            return [];
        }

        $ids = [];
        foreach ($order->lines() as $orderLine) {
            $ids[] = (string) $orderLine->id;
        }

        return $ids;
    }

    /**
     * The charge a refund row belongs to. FluentCart stamps it as `parent_id`
     * in the refund's meta whenever it records a refund.
     */
    private function parentCharge(OrderTransaction $row): ?OrderTransaction
    {
        $parentId = (int) ($row->meta['parent_id'] ?? 0);
        if ($parentId <= 0) {
            return null;
        }

        $parent = OrderTransaction::query()
            ->where('id', $parentId)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->first();

        return $parent instanceof OrderTransaction ? $parent : null;
    }

    /**
     * Vatly's pending/queued/processing all map to FluentCart's `pending`;
     * `refunded` to `refunded`; failed/canceled to `failed`. Defensive default
     * is `pending` (under-claim rather than over-claim).
     */
    private static function toFluentCartStatus(string $vatlyStatus): string
    {
        return match ($vatlyStatus) {
            VatlyRefundStatus::REFUNDED  => 'refunded',
            VatlyRefundStatus::FAILED,
            VatlyRefundStatus::CANCELED  => 'failed',
            default                      => 'pending',
        };
    }
}
