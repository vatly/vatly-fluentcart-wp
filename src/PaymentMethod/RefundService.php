<?php

declare(strict_types=1);

namespace Vatly\FluentCart\PaymentMethod;

use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\Refund;
use Throwable;
use Vatly\API\Types\RefundStatus as VatlyRefundStatus;
use Vatly\API\VatlyApiClient;
use Vatly\FluentCart\Plugin;
use Vatly\FluentCart\Support\FluentCartAmount;
use WP_Error;

/**
 * Initiates a refund at Vatly and records it on the FluentCart transaction.
 *
 * **Full refunds** route to Vatly's `POST /orders/{id}/refunds/full` endpoint
 * and need no item breakdown.
 *
 * **Partial refunds** route to Vatly's item-level `POST /orders/{id}/refunds`
 * endpoint, which refunds against specific order lines. On a single-line
 * order the amount attributes cleanly to the one line; on a multi-line order
 * each item the admin selected is refunded against its own line. A flat
 * amount on a multi-line order returns a clear `WP_Error`, since distributing
 * it across lines would make implicit accounting decisions (see issue #4).
 *
 * **Async state caveat.** Vatly's refund API is asynchronous: the response to
 * `createFullRefundForOrderId` is a `Refund` resource in `pending` (or
 * `queued`) state. The actual money movement — and the transition to either
 * `refunded` or `failed` — happens later. We therefore record the local
 * FluentCart refund with the *initial* Vatly status mapped into FluentCart's
 * enum, so downstream "refund completed" hooks don't fire prematurely.
 *
 * Terminal reconciliation (pending → refunded / failed) needs a webhook
 * reaction that vatly-fluent-php doesn't yet ship — once upstream surfaces
 * typed Refund events, add a reaction that updates the FluentCart refund row.
 *
 * ── Return contract (verified against FluentCart free 2.3.3) ────────────────
 * FluentCart's `Refund::processRefund` calls `$gateway->processRefund(...)`
 * under the order's refund lock and uses the *scalar* return value as the
 * refund OrderTransaction's `vendor_charge_id`
 * (app/Services/Payments/Refund.php:229-238, :254). So a gateway's refund entrypoint
 * must return the vendor refund id (string) on success, or a WP_Error on
 * failure — NOT an array. (The integration-guide prose mentions an
 * `['success'=>true,'refund_id'=>…]` array, but the canonical Paystack gateway
 * and the core consumer both use a scalar id: PaystackRefund returns
 * `Arr::get($refund,'data.id')`.) We therefore return `$refund->id`. The same
 * id is also stamped onto our locally-recorded refund row via
 * `Refund::createOrRecordRefund`, and core adopts that row instead of
 * inserting a second one, so both sides converge on one refund transaction.
 */
final class RefundService
{
    public function __construct(private Plugin $plugin) {}

    /**
     * Resolve the Vatly API client pinned to the transaction's *own* test/live
     * mode (frozen at checkout in FluentCart's `payment_mode`), so a refund on
     * an old test order keeps hitting the test key even if the gateway has
     * since been flipped to live — and vice versa. Falls back to live when the
     * transaction carries no mode.
     */
    private function apiClientFor(OrderTransaction $transaction): VatlyApiClient
    {
        $testmode = ($transaction->payment_mode ?? null) === 'test';

        return $this->plugin->vatlyForTestmode($testmode)->getApiClient();
    }

    /**
     * @param int                  $amount  Refund amount in cents. 0 means full refund.
     * @param array<string, mixed> $args    Optional: reason.
     *
     * @return string|WP_Error Vendor (Vatly) refund id on success, WP_Error on failure.
     */
    public function refund(OrderTransaction $transaction, int $amount, array $args = [])
    {
        $vatlyOrderId = $transaction->vendor_charge_id ?? null;
        if (! $vatlyOrderId || ! str_starts_with((string) $vatlyOrderId, 'order_')) {
            return new WP_Error(
                'vatly_refund_missing_order',
                __('Original Vatly order ID not found on transaction. Refunds can only be issued after the order has been paid.', 'vatly-for-fluentcart')
            );
        }

        $transactionTotal = (int) ($transaction->total ?? 0);
        $isFullRefund = $amount <= 0 || $amount >= $transactionTotal;

        if (! $isFullRefund) {
            return $this->partialRefund($transaction, (string) $vatlyOrderId, $amount, $args);
        }

        $metadata = array_filter([
            'fluentcart_transaction_id' => (string) ($transaction->uuid ?? $transaction->id),
            'reason'                    => $args['reason'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $payload = $metadata !== [] ? ['metadata' => $metadata] : [];

        $requestedAt = time();
        try {
            $refund = $this->apiClientFor($transaction)->orderRefunds->createFullRefundForOrderId(
                (string) $vatlyOrderId,
                $payload
            );
        } catch (Throwable $e) {
            $refund = $this->refundCreatedDespite($e, $transaction, (string) $vatlyOrderId, $transactionTotal, $requestedAt);
        }

        if ($refund instanceof Throwable) {
            return new WP_Error(
                'vatly_refund_api_failed',
                /* translators: %s: error message returned by the Vatly API */
                sprintf(__('Vatly refund failed: %s', 'vatly-for-fluentcart'), $refund->getMessage())
            );
        }

        Refund::createOrRecordRefund([
            'vendor_charge_id' => $refund->id ?? null,
            'payment_method'   => 'vatly',
            'payment_mode'     => $transaction->payment_mode,
            'status'           => $this->toFluentCartStatus($refund),
            'total'            => $transactionTotal,
        ] + $this->reason($args), $transaction);

        // Scalar vendor refund id → FluentCart stamps it on the refund txn it created.
        return (string) ($refund->id ?? '');
    }

    /**
     * Partial (item-level) refund.
     *
     * Vatly's `POST /orders/{id}/refunds` endpoint refunds against specific
     * order lines, so we first `GET` the Vatly order to read its `lines[]`.
     *
     * **Single-line orders** map cleanly: the requested amount is a partial
     * refund of that one line, so we send one `items` entry with the line's
     * `itemId` and the amount in Vatly's Money shape.
     *
     * **Multi-line orders** are refunded per item when the admin picked items
     * in FluentCart's refund modal: FluentCart passes them as
     * `refunded_items`, each with its own `refund_amount`, and each one is
     * sent as one `items` entry for its Vatly order line (see
     * {@see self::itemRefunds()}). A flat amount without items, or one that
     * includes shipping, stays ambiguous (see issue #4): splitting it across
     * lines would make implicit accounting decisions, and Vatly has no
     * shipping line to refund it against. Rather than guess, we return a
     * clear `WP_Error` and make no refund call.
     *
     * @param int                  $amount Refund amount in cents (already known partial).
     * @param array<string, mixed> $args   Optional: reason.
     *
     * @return string|WP_Error Vendor (Vatly) refund id on success, WP_Error on failure.
     */
    private function partialRefund(OrderTransaction $transaction, string $vatlyOrderId, int $amount, array $args)
    {
        try {
            $order = $this->apiClientFor($transaction)->orders->get($vatlyOrderId);
        } catch (Throwable $e) {
            return new WP_Error(
                'vatly_refund_api_failed',
                /* translators: %s: error message returned by the Vatly API */
                sprintf(__('Vatly refund failed: %s', 'vatly-for-fluentcart'), $e->getMessage())
            );
        }

        $lines = $order->lines();

        // An item refund from FluentCart's refund screen: the selected items'
        // amounts, by order item id. Anything above them is shipping, which
        // Vatly never charged, so there is no line to refund it against.
        $selected = $this->selectedItemAmounts($args);
        if (! empty($args['is_item_refund']) && array_sum($selected) !== $amount) {
            return new WP_Error(
                'vatly_partial_refund_shipping_unsupported',
                __('Vatly can refund the selected items, but not shipping. Refund the items without shipping.', 'vatly-for-fluentcart')
            );
        }

        if (count($lines) === 1) {
            // Exactly one line — safe to attribute the whole partial amount to it.
            $items = [$this->refundItem($this->firstLine($lines), $amount, $transaction, $args)];
        } else {
            $items = $this->itemRefunds($lines, $transaction, $selected, $args);
            if ($items instanceof WP_Error) {
                return $items;
            }
        }

        $requestedAt = time();
        try {
            $refund = $this->apiClientFor($transaction)->orderRefunds->createForOrderId(
                $vatlyOrderId,
                ['items' => $items]
            );
        } catch (Throwable $e) {
            $refund = $this->refundCreatedDespite($e, $transaction, $vatlyOrderId, $amount, $requestedAt);
        }

        if ($refund instanceof Throwable) {
            return new WP_Error(
                'vatly_refund_api_failed',
                /* translators: %s: error message returned by the Vatly API */
                sprintf(__('Vatly refund failed: %s', 'vatly-for-fluentcart'), $refund->getMessage())
            );
        }

        Refund::createOrRecordRefund([
            'vendor_charge_id' => $refund->id ?? null,
            'payment_method'   => 'vatly',
            'payment_mode'     => $transaction->payment_mode,
            'status'           => $this->toFluentCartStatus($refund),
            'total'            => $amount,
        ] + $this->reason($args), $transaction);

        // Scalar vendor refund id → FluentCart stamps it on the refund txn it created.
        return (string) ($refund->id ?? '');
    }

    /**
     * The admin's selected items, one Vatly refund item each.
     *
     * At checkout the plugin sends Vatly one line per FluentCart order item,
     * in order (see {@see Processor}), so an order item's position among the
     * order's items is the position of its Vatly line. The match is only
     * trusted when both sides have the same number of lines and the Vatly
     * line's productId is the product's `_vatly_product_id`.
     *
     * @param iterable<int, object> $lines
     * @param array<int, int>       $selected Refund amount in cents by FluentCart order item id.
     * @param array<string, mixed>  $args     Optional: reason.
     *
     * @return array<int, array<string, mixed>>|WP_Error
     */
    private function itemRefunds(iterable $lines, OrderTransaction $transaction, array $selected, array $args)
    {
        if ($selected === []) {
            return new WP_Error(
                'vatly_partial_refund_multiline_unsupported',
                __('To partially refund an order with several items, select the items to refund. You can also refund a specific item from the Vatly dashboard.', 'vatly-for-fluentcart')
            );
        }

        $vatlyLines = [];
        foreach ($lines as $line) {
            $vatlyLines[] = $line;
        }

        $orderItems = [];
        foreach (OrderItem::query()->where('order_id', $transaction->order_id)->orderBy('id')->get() as $orderItem) {
            $orderItems[] = $orderItem;
        }

        $unmatched = new WP_Error(
            'vatly_partial_refund_items_unmatched',
            __('The selected items could not be matched to the Vatly order. Refund them from the Vatly dashboard.', 'vatly-for-fluentcart')
        );

        if (count($orderItems) !== count($vatlyLines)) {
            return $unmatched;
        }

        $items = [];
        foreach ($selected as $itemId => $cents) {
            $position = null;
            foreach ($orderItems as $index => $orderItem) {
                if ((int) $orderItem->id === $itemId) {
                    $position = $index;
                    break;
                }
            }

            if ($position === null) {
                return $unmatched;
            }

            $line      = $vatlyLines[$position];
            $productId = (string) get_post_meta((int) $orderItems[$position]->post_id, '_vatly_product_id', true);
            if ($productId === '' || (string) ($line->productId ?? '') !== $productId) {
                return $unmatched;
            }

            $items[] = $this->refundItem($line, $cents, $transaction, $args);
        }

        return $items;
    }

    /**
     * The items FluentCart's refund screen selected, as refund amounts in
     * cents by order item id. Rows with no amount left (FluentCart caps the
     * refund at what was paid) are skipped. Empty for a plain amount refund.
     *
     * @param array<string, mixed> $args FluentCart's refund args: is_item_refund, refunded_items.
     *
     * @return array<int, int>
     */
    private function selectedItemAmounts(array $args): array
    {
        $selected = [];
        if (empty($args['is_item_refund']) || ! is_array($args['refunded_items'] ?? null)) {
            return $selected;
        }

        foreach ($args['refunded_items'] as $row) {
            $itemId = (int) ($row['id'] ?? 0);
            $cents  = (int) ($row['refund_amount'] ?? 0);
            if ($cents > 0) {
                $selected[$itemId] = ($selected[$itemId] ?? 0) + $cents;
            }
        }

        return $selected;
    }

    /**
     * One entry of the item-level refund request.
     *
     * @param array<string, mixed> $args Optional: reason.
     *
     * @return array<string, mixed>
     */
    private function refundItem(object $line, int $cents, OrderTransaction $transaction, array $args): array
    {
        $currency = $line->total->currency ?? ($transaction->currency ?? null);
        $item = [
            'itemId' => $line->id,
            'amount' => [
                'value'    => FluentCartAmount::toApiValue($cents, (string) $currency),
                'currency' => $currency,
            ],
        ];
        if ((string) ($args['reason'] ?? '') !== '') {
            $item['description'] = $args['reason'];
        }

        return $item;
    }

    /**
     * The admin's refund reason for the refund row; FluentCart keeps the row
     * we record, so its reason has to come from here.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, string>
     */
    private function reason(array $args): array
    {
        $reason = (string) ($args['reason'] ?? '');

        return $reason !== '' ? ['reason' => $reason] : [];
    }

    /**
     * A create call that timed out can still have created the refund: Vatly
     * may finish it before its response reaches us. Reporting that as a
     * failure invites the merchant to record the refund a second time, so
     * look it up instead and adopt it when exactly one refund for this net
     * amount was created at Vatly since the request started.
     *
     * @return object|Throwable The adopted Vatly refund, or the original error.
     */
    private function refundCreatedDespite(Throwable $error, OrderTransaction $transaction, string $vatlyOrderId, int $netAmount, int $requestedAt)
    {
        if (stripos($error->getMessage(), 'timed out') === false) {
            return $error;
        }

        try {
            $refunds = $this->apiClientFor($transaction)->orderRefunds->pageForOrderId($vatlyOrderId);
        } catch (Throwable) {
            return $error;
        }

        $matches = [];
        foreach ($refunds as $refund) {
            $createdAt = strtotime((string) ($refund->createdAt ?? ''));
            if ($createdAt === false || $createdAt < $requestedAt - 60) {
                continue;
            }
            if (in_array((string) ($refund->status ?? ''), [VatlyRefundStatus::FAILED, VatlyRefundStatus::CANCELED], true)) {
                continue;
            }
            if (! isset($refund->subtotal) || FluentCartAmount::fromMoney($refund->subtotal) !== $netAmount) {
                continue;
            }
            $matches[] = $refund;
        }

        return count($matches) === 1 ? $matches[0] : $error;
    }

    /**
     * Pull the single line out of a one-element OrderLineCollection.
     *
     * The collection is an ArrayObject (iterable, not array-indexable), so we
     * read the first element via iteration. Callers must have already verified
     * `count() === 1`.
     *
     * @param iterable<int, object> $lines
     */
    private function firstLine(iterable $lines): object
    {
        foreach ($lines as $line) {
            return $line;
        }

        // Unreachable: callers guard on count() === 1.
        throw new \LogicException('Expected exactly one order line.');
    }

    /**
     * Translate Vatly's refund status into FluentCart's refund-state enum.
     *
     * Vatly's intermediate states (pending / queued / processing) map to
     * FluentCart's `pending`; the terminal success state maps to `refunded`;
     * terminal failures map to `failed`. The defensive default is `pending`
     * — better to under-claim than over-claim refund completion.
     *
     * @param object $refund Vatly's API Refund resource (duck-typed: ->status).
     */
    private function toFluentCartStatus(object $refund): string
    {
        $vatlyStatus = (string) ($refund->status ?? VatlyRefundStatus::PENDING);

        return match ($vatlyStatus) {
            VatlyRefundStatus::REFUNDED  => 'refunded',
            VatlyRefundStatus::FAILED,
            VatlyRefundStatus::CANCELED  => 'failed',
            default                      => 'pending', // pending, queued, processing
        };
    }
}
