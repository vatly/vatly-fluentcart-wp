<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Webhook\Reactions;

use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use RuntimeException;
use Vatly\API\Webhooks\Events\OrderPaid;
use Vatly\Fluent\Contracts\WebhookReactionInterface;

/**
 * Fails an order.paid whose checkout subscription is still unlinked, so Vatly
 * redelivers it.
 *
 * Vatly fills an order line's `relatedResources.subscriptionId` once it has
 * created the subscription, which can be after it sends order.paid. The order
 * repository then confirms the payment but can't link the subscription (see
 * FluentCartOrderRepository::activateCheckoutSubscription()), and the
 * redelivery links it. Throwing here, after every other reaction ran, keeps
 * the confirmed order, its invoice meta and the order-created hook intact on
 * the first delivery. Register it last.
 */
final class RetryOrderPaidUntilSubscriptionLinked implements WebhookReactionInterface
{
    public function supports(object $event): bool
    {
        return $event instanceof OrderPaid;
    }

    public function handle(object $event): void
    {
        if (! $event instanceof OrderPaid) {
            return;
        }

        $fluentCartSubId = (int) (($event->metadata ?? [])['fluentcart_subscription_id'] ?? 0);
        if ($fluentCartSubId === 0) {
            return;
        }

        $subscription = Subscription::query()->find($fluentCartSubId);
        if ($subscription === null || (string) $subscription->vendor_subscription_id !== '') {
            return;
        }

        // Only an order whose payment the plugin confirmed: an order it couldn't
        // route is logged by the repository and isn't retried.
        $confirmed = OrderTransaction::query()
            ->where('vendor_charge_id', $event->orderId)
            ->where('payment_method', 'vatly')
            ->first();
        if ($confirmed === null) {
            return;
        }

        throw new RuntimeException(esc_html(sprintf(
            '[vatly-for-fluentcart] order.paid %s: Vatly has not linked its subscription to the order yet, so FluentCart subscription %d stays pending; Vatly will retry',
            $event->orderId,
            $fluentCartSubId,
        )));
    }
}
