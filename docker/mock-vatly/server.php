<?php
/**
 * Minimal mock of the Vatly REST API for local development.
 *
 * Speaks v1 of the API — the version vatly/vatly-api-php targets — and
 * implements just enough surface to exercise the gateway end-to-end:
 *
 *   POST /v1/customers                       → create customer
 *   GET  /v1/customers/{id}                  → fetch customer
 *   POST /v1/checkouts                       → create checkout (returns href)
 *   GET  /v1/checkouts/{id}                  → fetch checkout
 *   GET  /v1/subscriptions/{id}              → fetch subscription
 *   DELETE /v1/subscriptions/{id}            → cancel subscription
 *   GET  /v1/orders/{id}                     → fetch order (with lines[]; ?lines=N)
 *   POST /v1/orders/{orderId}/refunds/full   → full refund
 *   POST /v1/orders/{orderId}/refunds        → item-level (partial) refund
 *
 *   POST /__webhook/{event}                  → dev helper: signs & POSTs a webhook
 *   POST /__dashboard/orders/{id}/refunds    → dev helper: refund order lines as if
 *                                              from the Vatly dashboard, then deliver
 *                                              refund.completed with its lines
 *   GET  /__hosted/{checkout_id}             → browser hosted-checkout simulator
 *
 * State lives in /tmp/mock-vatly-state.json (override with the
 * MOCK_VATLY_STATE_FILE env var). Safe to nuke; the next call recreates
 * anything it needs.
 */

declare(strict_types=1);

final class MockVatly
{

    private const STATE_FILE_DEFAULT = '/tmp/mock-vatly-state.json';
    private const WEBHOOK_SECRET     = 'mock-secret-for-dev-only-do-not-use-in-prod';
    private const HOSTED_BASE        = 'http://localhost:8081/__hosted';

    /**
     * Where state is persisted. Overridable via `MOCK_VATLY_STATE_FILE` so
     * tests (which run their own `php -S` instance) can point at an isolated,
     * inspectable file instead of the shared `/tmp` default.
     */
    private function stateFile(): string
    {
        return getenv('MOCK_VATLY_STATE_FILE') ?: self::STATE_FILE_DEFAULT;
    }

    public function handle(string $method, string $path): void
    {
        header('Content-Type: application/json');

        try {
            $response = $this->route($method, $path);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => $e->getMessage()]);

            return;
        }

        if ($response === null) {
            // Routes like hosted_page() write their own response.
            $this->flushDeferredWebhooks();

            return;
        }

        $body = json_encode($response, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        header('Content-Length: ' . strlen($body));
        echo $body;

        // Send the response to the caller BEFORE delivering any deferred
        // webhooks. Vatly delivers events like refund.completed out of band,
        // after the API response — so the caller (the gateway) has already
        // recorded its local refund row by the time the webhook arrives.
        // Delivering it inline would race that write. The brief sleep inside
        // flushDeferredWebhooks() gives the caller time to persist.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            flush();
        }

        $this->flushDeferredWebhooks();
    }

    /** @var array<int, array{url:string,event:string,object:array<string,mixed>,type:string,id:string}> */
    private array $deferredWebhooks = [];

    /** @param array<string, mixed> $object */
    private function defer_webhook(string $url, string $event, array $object, string $type, string $id): void
    {
        $this->deferredWebhooks[] = compact('url', 'event', 'object', 'type', 'id');
    }

    private function flushDeferredWebhooks(): void
    {
        if ($this->deferredWebhooks === []) {
            return;
        }

        // `php -S` only sends the response when the script ends, so delivering
        // here would hold the caller's API request open until the webhook
        // returns. FluentCart 2.3 records refunds under a per-order lock that
        // the admin refund request holds while it waits for this response, so
        // an inline refund.completed would wait on that lock and both sides
        // stall until the client times out. Hand delivery to a detached
        // process instead, as real Vatly delivers out of band.
        $file = tempnam(sys_get_temp_dir(), 'mock-vatly-hooks-');
        file_put_contents($file, json_encode($this->deferredWebhooks));
        $this->deferredWebhooks = [];

        exec(sprintf(
            '%s %s %s > /dev/null 2>&1 &',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/deliver.php'),
            escapeshellarg($file)
        ));
    }

    /**
     * Deliver webhooks queued by {@see flushDeferredWebhooks()}; run by
     * deliver.php in its own process.
     */
    public function deliverQueued(string $file): void
    {
        $hooks = json_decode((string) file_get_contents($file), true) ?: [];
        @unlink($file);

        // Let the caller finish persisting its local record first.
        usleep(300000);

        foreach ($hooks as $hook) {
            $this->emit_webhook($hook['url'], $hook['event'], $hook['object'], $hook['type'], $hook['id']);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function route(string $method, string $path): ?array
    {
        $method = strtoupper($method);

        if ($method === 'POST' && $path === '/v1/customers') {
            return $this->create_customer();
        }

        if ($method === 'POST' && $path === '/v1/checkouts') {
            return $this->create_checkout();
        }

        if ($method === 'GET' && preg_match('#^/v1/customers/(.+)$#', $path, $m)) {
            return $this->get_customer($m[1]);
        }

        if ($method === 'GET' && preg_match('#^/v1/checkouts/(.+)$#', $path, $m)) {
            return $this->get_checkout($m[1]);
        }

        if ($method === 'GET' && preg_match('#^/v1/subscriptions/(.+)$#', $path, $m)) {
            return $this->get_subscription($m[1]);
        }

        if ($method === 'DELETE' && preg_match('#^/v1/subscriptions/(.+)$#', $path, $m)) {
            return $this->cancel_subscription($m[1]);
        }

        if ($method === 'GET' && preg_match('#^/v1/refunds/(.+)$#', $path, $m)) {
            return $this->get_refund($m[1]);
        }

        if ($method === 'GET' && preg_match('#^/v1/orders/(.+)$#', $path, $m)) {
            return $this->get_order($m[1]);
        }

        // SDK call: `createFullRefundForOrderId($orderId, ...)` → sets
        // parentId=$orderId, resourcePath="orders_refunds/full" → BaseEndpoint
        // splits on the first underscore: `orders/{orderId}/refunds/full`.
        //
        // NB: register the more specific `/refunds/full` route BEFORE the
        // generic `/refunds` route below, or `/full` would match the generic
        // item-level handler instead.
        if ($method === 'POST' && preg_match('#^/v1/orders/([^/]+)/refunds/full$#', $path, $m)) {
            return $this->full_refund($m[1]);
        }

        // SDK call: `createForOrderId($orderId, ['items' => [...]])` → sets
        // parentId=$orderId, resourcePath="orders_refunds" → BaseEndpoint
        // splits: `orders/{orderId}/refunds`. This is the item-level (partial)
        // refund endpoint.
        if ($method === 'POST' && preg_match('#^/v1/orders/([^/]+)/refunds$#', $path, $m)) {
            return $this->partial_refund($m[1]);
        }

        // Dev helper: send order.paid before linking its subscription (see hosted_page()).
        if ($method === 'POST' && $path === '/__mock/late-subscription-link') {
            $on = ! empty($this->json_body()['on']);
            $this->store('settings', 'lateSubscriptionLink', ['on' => $on]);

            return ['lateSubscriptionLink' => $on];
        }

        // Dev helper: link a late order's subscription and redeliver order.paid,
        // as Vatly retries a webhook that failed.
        if ($method === 'POST' && preg_match('#^/__dashboard/orders/([^/]+)/link-subscription$#', $path, $m)) {
            return $this->link_subscription($m[1]);
        }

        // Dev helper: a refund issued from the Vatly dashboard.
        if ($method === 'POST' && preg_match('#^/__dashboard/orders/([^/]+)/refunds$#', $path, $m)) {
            return $this->dashboard_refund($m[1]);
        }

        // Dev helper for forging webhook deliveries.
        if ($method === 'POST' && preg_match('#^/__webhook/(.+)$#', $path, $m)) {
            return $this->forge_webhook($m[1]);
        }

        // Static "hosted checkout" landing page so a browser can complete a
        // checkout without a real Vatly account.
        if ($method === 'GET' && str_starts_with($path, '/__hosted/')) {
            $this->hosted_page(substr($path, strlen('/__hosted/')));

            return null;
        }

        http_response_code(404);

        return ['error' => "no mock route for {$method} {$path}"];
    }

    // --- API endpoints ---

    /** @return array<string, mixed> */
    private function create_customer(): array
    {
        $body = $this->json_body();
        $id   = 'customer_' . bin2hex(random_bytes(6));

        $customer = [
            'resource'  => 'customer',
            'id'        => $id,
            'email'     => $body['email'] ?? null,
            'name'      => $body['name'] ?? null,
            'testmode'  => true,
            'createdAt' => date('c'),
        ];

        $this->store('customers', $id, $customer);

        return $customer;
    }

    /** @return array<string, mixed> */
    private function get_customer(string $id): array
    {
        return $this->load('customers', $id) ?? [
            'resource' => 'customer',
            'id'       => $id,
            'email'    => null,
            'testmode' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function create_checkout(): array
    {
        $body = $this->json_body();
        $id   = 'checkout_' . bin2hex(random_bytes(6));

        $products = $body['products'] ?? [];
        $plan_id  = is_array($products) && isset($products[0]['id'])
            ? (string) $products[0]['id']
            : 'plan_unknown';

        // One-off and subscription checkouts both arrive as `products[]`; the
        // id prefix is what distinguishes them (one_off_product_… vs
        // subscription_plan_…). Only a real subscription plan drives the
        // subscription.started webhook on payment.
        $is_subscription = str_starts_with($plan_id, 'subscription_plan_');

        $checkout = [
            'resource'            => 'checkout',
            'id'                  => $id,
            'isSubscription'      => $is_subscription,
            'status'              => 'open',
            'customerId'          => (string) ($body['customerId'] ?? ''),
            'redirectUrlSuccess'  => (string) ($body['redirectUrlSuccess'] ?? ''),
            'redirectUrlCanceled' => (string) ($body['redirectUrlCanceled'] ?? ''),
            'planId'              => $plan_id,
            // Carry the per-product trial (set by the gateway's subscription
            // builder as products[0].trialDays) so the subscription resource
            // can report a real trialUntil / nextRenewalAt at payment time.
            'trialDays'           => (is_array($products) && isset($products[0]['trialDays']))
                ? (int) $products[0]['trialDays']
                : null,
            'metadata'            => $body['metadata'] ?? null,
            // The products as sent, so the paid order gets one line per product.
            'products'            => is_array($products) ? array_values($products) : [],
            'href'                => self::HOSTED_BASE . '/' . $id,
            'links'               => [
                // vatly-api-php's Link type requires both href and type.
                'checkoutUrl' => ['href' => self::HOSTED_BASE . '/' . $id, 'type' => 'text/html'],
            ],
            'createdAt'           => date('c'),
            'testmode'            => true,
        ];

        $this->store('checkouts', $id, $checkout);

        return $checkout;
    }

    /** @return array<string, mixed> */
    private function get_checkout(string $id): array
    {
        $checkout = $this->load('checkouts', $id);

        if (! $checkout) {
            http_response_code(404);

            return ['error' => "checkout {$id} not found"];
        }

        return $checkout;
    }

    /** @return array<string, mixed> */
    private function get_subscription(string $id): array
    {
        return $this->load('subscriptions', $id)
            ?? $this->subscription_payload($id, 'customer_unknown', 'subscription_plan_local_dev');
    }

    /** @return array<string, mixed> */
    private function cancel_subscription(string $id): array
    {
        $sub = $this->load('subscriptions', $id) ?? [
            'resource' => 'subscription',
            'id'       => $id,
        ];

        $sub['status']      = 'canceled';
        $sub['cancelledAt'] = date('c');
        $sub['endedAt']     = date('c');

        $this->store('subscriptions', $id, $sub);

        return $sub;
    }

    /**
     * Fetch an order.
     *
     * Stored orders (created via the hosted-checkout flow) are returned as-is.
     * For ad-hoc ids that were never stored, we synthesize a realistic paid
     * order so the refund flows can be exercised in isolation.
     *
     * The synthesized order carries a `lines[]` array shaped exactly like the
     * real Vatly `OrderLine` resource — item-level refunds (`POST
     * /orders/{id}/refunds`) refund against these lines, so the partial-refund
     * path needs them. By default it's a single-line order (the unambiguous
     * partial-refund happy path). Pass `?lines=2` to get a two-line order for
     * exercising the multi-line branch.
     */
    /** @return array<string, mixed> */
    private function get_order(string $id): array
    {
        $stored = $this->load('orders', $id);
        if ($stored) {
            return $stored;
        }

        $lineCount = max(1, (int) ($_GET['lines'] ?? 1));

        return $this->order_payload($id, 'customer_unknown', $lineCount);
    }

    /**
     * Canonical paid-order payload, shaped to hydrate cleanly through
     * api-php's `Order`/`OrderLine` resources (Money is `{value,currency}`,
     * tax summary items are `{taxRate, amount}`).
     *
     * @param  array<string, mixed> $extra Extra top-level keys to merge in (e.g. metadata).
     * @return array<string, mixed>
     */
    private function order_payload(string $id, string $customerId, int $lineCount = 1, array $extra = []): array
    {
        $base = [
            'resource'           => 'order',
            'id'                 => $id,
            'status'             => 'paid',
            'createdAt'          => date('c'),
            'invoiceNumber'      => 'INV-' . substr($id, 0, 6),
            'paymentMethod'      => 'creditcard',
            'customerId'         => $customerId,
            'customerDetails'    => $this->address(),
            'total'              => ['value' => '23.00', 'currency' => 'EUR'],
            'subtotal'           => ['value' => '19.00', 'currency' => 'EUR'],
            'reversedSubtotal'   => ['value' => '0.00', 'currency' => 'EUR'],
            'refundableSubtotal' => ['value' => '19.00', 'currency' => 'EUR'],
            'taxSummary'         => $this->tax_summary(),
            'lines'              => $this->order_lines($id, $lineCount),
            // vatly-api-php's Link type requires both href and type. The
            // customerInvoice link is the legally valid MoR invoice the
            // gateway stamps onto the FluentCart order.
            'links'              => [
                'customerInvoice' => [
                    'href' => self::HOSTED_BASE . '/invoice/' . $id . '.pdf',
                    'type' => 'application/pdf',
                ],
            ],
            'testmode'           => true,
        ];

        return array_merge($base, $extra);
    }

    /**
     * Build a realistic `lines[]` array matching api-php's `OrderLine` shape.
     *
     * Line ids are deterministic (`order_item_{orderId}_{n}`) so a test can
     * predict the `itemId` it expects in the partial-refund `items` payload.
     *
     * @return array<int, array<string, mixed>>
     */
    private function order_lines(string $orderId, int $count): array
    {
        $lines = [];

        for ($n = 1; $n <= $count; $n++) {
            $lines[] = [
                'id'          => 'order_item_' . $orderId . '_' . $n,
                'resource'    => 'orderline',
                'description' => 'Mock product ' . $n,
                'quantity'    => 1,
                'productType' => 'subscription',
                'productId'   => 'subscription_' . $orderId . '_' . $n,
                'basePrice'   => ['value' => '19.00', 'currency' => 'EUR'],
                'subtotal'    => ['value' => '19.00', 'currency' => 'EUR'],
                'total'       => ['value' => '23.00', 'currency' => 'EUR'],
                'taxes'       => $this->tax_summary(),
            ];
        }

        return $lines;
    }

    /**
     * Order lines for a one-off checkout: one per product sent, in order, at
     * a fixed mock price of €10.00 net per unit.
     *
     * @param  array<int, array<string, mixed>> $products
     * @return array<int, array<string, mixed>>
     */
    private function product_lines(string $orderId, array $products): array
    {
        $lines = [];
        foreach ($products as $n => $product) {
            $quantity = max(1, (int) ($product['quantity'] ?? 1));
            $net      = number_format(10 * $quantity, 2, '.', '');
            $lines[]  = [
                'id'          => 'order_item_' . $orderId . '_' . ($n + 1),
                'resource'    => 'orderline',
                'description' => 'Mock ' . (string) ($product['id'] ?? 'product'),
                'quantity'    => $quantity,
                'productType' => 'one_off_product',
                'productId'   => (string) ($product['id'] ?? ''),
                'basePrice'   => ['value' => '10.00', 'currency' => 'EUR'],
                'subtotal'    => ['value' => $net, 'currency' => 'EUR'],
                'total'       => ['value' => number_format((float) $net * 1.21, 2, '.', ''), 'currency' => 'EUR'],
                'taxes'       => $this->tax_summary(),
            ];
        }

        return $lines;
    }

    /**
     * Tax summary as the real API serializes it: a *bare JSON array* of
     * `{taxRate, amount}` items (not wrapped in an `items` key). api-php
     * decodes responses as objects and hydrates this list straight into a
     * `TaxSummaryCollection`, so the wrapper shape would break hydration.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tax_summary(): array
    {
        return [
            [
                'taxRate' => ['name' => 'NL standard', 'percentage' => 21.0, 'taxablePercentage' => 100.0],
                'amount'  => ['value' => '4.00', 'currency' => 'EUR'],
            ],
        ];
    }

    /**
     * A full `Address` shape (all keys the api-php Address type carries), so a
     * resource that hydrates an Address never reads an uninitialized property.
     *
     * @return array<string, mixed>
     */
    private function address(): array
    {
        return [
            'fullName'         => 'Mock Customer',
            'streetAndNumber'  => 'Keizersgracht 123',
            'streetAdditional' => '',
            'postalCode'       => '1015 CJ',
            'city'             => 'Amsterdam',
            'region'           => '',
            'countryCode'      => 'NL',
            'country'          => 'Netherlands',
            'companyName'      => '',
            'taxId'            => '',
            'email'            => 'customer@example.com',
        ];
    }

    /**
     * Canonical subscription payload, shaped to hydrate cleanly through
     * api-php's `Subscription` resource (every non-nullable typed property is
     * populated: testmode, basePrice/Money, billingAddress/Address, interval,
     * status, startedAt, and a `customer` link — SubscriptionLinks requires it).
     *
     * @return array<string, mixed>
     */
    private function subscription_payload(string $id, string $customerId, string $planId, ?int $trialDays = null): array
    {
        $now = time();

        // A trialing subscription takes its first charge at trial end, so
        // nextRenewalAt == trialUntil during the trial; otherwise the next
        // charge is one interval out. These drive the FluentCart row's
        // next_billing_date / trial_ends_at once the gateway back-fills them
        // from this resource (without them the admin shows "Invalid Date").
        if ($trialDays !== null && $trialDays > 0) {
            $trialUntil  = date('c', $now + $trialDays * 86400);
            $nextRenewal = $trialUntil;
        } else {
            $trialUntil  = null;
            $nextRenewal = date('c', strtotime('+1 month', $now) ?: $now);
        }

        return [
            'resource'           => 'subscription',
            'id'                 => $id,
            'customerId'         => $customerId,
            'subscriptionPlanId' => $planId,
            'testmode'           => true,
            'name'               => 'Mock Subscription',
            'description'        => 'Mock subscription for local dev',
            'billingAddress'     => $this->address(),
            'basePrice'          => ['value' => '19.00', 'currency' => 'EUR'],
            'quantity'           => 1,
            'interval'           => 'month',
            'intervalCount'      => 1,
            'status'             => 'active',
            'startedAt'          => date('c', $now),
            'endedAt'            => null,
            'canceledAt'         => null,
            'cancelledAt'        => null,
            'renewedAt'          => null,
            'renewedUntil'       => $nextRenewal,
            'nextRenewalAt'      => $nextRenewal,
            'trialUntil'         => $trialUntil,
            'mandate'            => ['method' => 'creditcard', 'maskedIdentifier' => '4242'],
            // Like the real API, a subscription carries no metadata: checkout
            // metadata stays on the order.
            'links'              => [
                'customer' => ['href' => self::HOSTED_BASE . '/portal/' . $id, 'type' => 'text/html'],
            ],
        ];
    }

    /**
     * Canonical refund payload, shaped to hydrate cleanly through
     * vatly-api-php's `Refund` resource (every non-nullable typed property is
     * populated: customerId, total/subtotal Money, taxSummary, originalOrderId,
     * lines, and a RefundLinks `originalOrder`). Vatly models a refund as a
     * credit order; for the mock the credit order (`orderId`) points back at the
     * original order, whose customerInvoice link serves as the credit note the
     * gateway stamps onto the FluentCart refund.
     *
     * @return array<string, mixed>
     */
    private function refund_payload(string $refundId, string $originalOrderId, string $status, string $total): array
    {
        $order      = $this->load('orders', $originalOrderId);
        $customerId = (string) ($order['customerId'] ?? 'customer_unknown');

        return [
            'resource'        => 'refund',
            'id'              => $refundId,
            'status'          => $status,
            'createdAt'       => date('c'),
            'testmode'        => true,
            'total'           => ['value' => $total, 'currency' => 'EUR'],
            'subtotal'        => ['value' => $total, 'currency' => 'EUR'],
            'taxSummary'      => $this->tax_summary(),
            'customerId'      => $customerId,
            'lines'           => [],
            'originalOrderId' => $originalOrderId,
            'orderId'         => $originalOrderId,
            'links'           => [
                'originalOrder' => ['href' => self::HOSTED_BASE . '/' . $originalOrderId, 'type' => 'text/html'],
                'order'         => ['href' => self::HOSTED_BASE . '/' . $originalOrderId, 'type' => 'text/html'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function get_refund(string $id): array
    {
        return $this->load('refunds', $id)
            ?? $this->refund_payload($id, 'order_unknown', 'refunded', '23.00');
    }

    /** @return array<string, mixed> */
    private function full_refund(string $orderId): array
    {
        $refundId = 'refund_' . bin2hex(random_bytes(6));

        $refund = $this->refund_payload($refundId, $orderId, 'refunded', '23.00');

        $this->store('refunds', $refundId, $refund);

        // Deliver refund.completed AFTER this API response (see handle()), the
        // way Vatly delivers it out of band, so the gateway has recorded its
        // local refund row before the credit-note reaction runs.
        $webhook_url = getenv('VATLY_WEBHOOK_URL') ?: 'http://localhost/wp-admin/admin-ajax.php?action=fluent_cart_vatly_webhook';
        $this->defer_webhook($webhook_url, 'refund.completed', $refund, 'refund', $refundId);

        return $refund;
    }

    /**
     * Item-level (partial) refund: `POST /v1/orders/{id}/refunds`.
     *
     * Reads the `{items: [{itemId, amount: {value, currency}, description?}]}`
     * body the SDK sends, echoes back a `refund` resource summing the item
     * amounts, and stores it. The stored refund records the originating
     * `items` payload under `requestItems` so a test can introspect exactly
     * what the SDK posted (see the `GET /v1/orders/{id}/refunds` listing).
     *
     * @return array<string, mixed>
     */
    private function partial_refund(string $orderId): array
    {
        $body  = $this->json_body();
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];

        $currency = 'EUR';
        $total    = '0.00';
        foreach ($items as $item) {
            $amount = $item['amount'] ?? [];
            if (isset($amount['currency'])) {
                $currency = (string) $amount['currency'];
            }
            // bcadd keeps the decimal-string arithmetic exact.
            $total = function_exists('bcadd')
                ? bcadd($total, (string) ($amount['value'] ?? '0'), 2)
                : number_format((float) $total + (float) ($amount['value'] ?? 0), 2, '.', '');
        }

        $refundId = 'refund_' . bin2hex(random_bytes(6));

        $refund = $this->refund_payload($refundId, $orderId, 'pending', $total);
        $refund['total']['currency']    = $currency;
        $refund['subtotal']['currency'] = $currency;
        // Not part of the real Refund resource — a test seam so the integration
        // suite can assert the SDK posted the right `items`.
        $refund['requestItems'] = $items;

        $this->store('refunds', $refundId, $refund);

        return $refund;
    }

    /** @return array<string, mixed> */
    private function link_subscription(string $orderId): array
    {
        $order   = $this->load('orders', $orderId);
        $pending = $this->load('pendingSubscriptionLinks', $orderId);
        if (! $order || ! $pending) {
            http_response_code(404);

            return ['error' => "order {$orderId} has no subscription waiting to be linked"];
        }

        $order['lines'][0]['relatedResources'] = ['subscriptionId' => $pending['subscriptionId']];
        $this->store('orders', $orderId, $order);
        $this->withStateLock(function () use ($orderId): void {
            $state = $this->state();
            unset($state['pendingSubscriptionLinks'][$orderId]);
            $this->writeStateAtomically($state);
        });

        $webhook_url = getenv('VATLY_WEBHOOK_URL') ?: 'http://localhost/wp-admin/admin-ajax.php?action=fluent_cart_vatly_webhook';
        $delivered   = $this->emit_webhook($webhook_url, 'order.paid', $order, 'order', $orderId);

        return ['delivered' => $delivered['ok'], 'status' => $delivered['status']];
    }

    /**
     * A completed refund issued from the Vatly dashboard, which FluentCart
     * learns about only from the `refund.completed` webhook.
     *
     * Body: `{items: [{itemId, amount: {value, currency}}], lineExtra?: {...}}`.
     * Each refund line carries the refunded order line's id, productType and
     * productId, as the real API does; a partial line is quantity 1 plus an
     * amount. `lineExtra` is merged into every refund line, to send fields
     * or values the plugin doesn't know.
     *
     * @return array<string, mixed>
     */
    private function dashboard_refund(string $orderId): array
    {
        $order = $this->load('orders', $orderId);
        if (! $order) {
            http_response_code(404);

            return ['error' => "order {$orderId} not found"];
        }

        $body      = $this->json_body();
        $lineExtra = is_array($body['lineExtra'] ?? null) ? $body['lineExtra'] : [];
        $byId      = array_column($order['lines'] ?? [], null, 'id');

        $lines = [];
        $net   = 0;
        foreach ((array) ($body['items'] ?? []) as $n => $item) {
            $orderLine = $byId[(string) ($item['itemId'] ?? '')] ?? null;
            if ($orderLine === null) {
                http_response_code(422);

                return ['error' => 'unknown itemId ' . (string) ($item['itemId'] ?? '')];
            }

            $value  = (string) ($item['amount']['value'] ?? $orderLine['subtotal']['value']);
            $cents  = (int) round((float) $value * 100);
            $net   += $cents;
            $money  = ['value' => $value, 'currency' => 'EUR'];
            $lines[] = array_merge([
                'id'                  => 'refund_item_' . bin2hex(random_bytes(4)) . '_' . ($n + 1),
                'resource'            => 'refundline',
                'description'         => 'Refund ' . (string) ($orderLine['description'] ?? ''),
                'quantity'            => 1,
                'basePrice'           => $money,
                'subtotal'            => $money,
                'total'               => ['value' => number_format($cents * 1.21 / 100, 2, '.', ''), 'currency' => 'EUR'],
                'taxes'               => $this->tax_summary(),
                'originalOrderLineId' => $orderLine['id'],
                'productType'         => $orderLine['productType'] ?? null,
                'productId'           => $orderLine['productId'] ?? null,
            ], $lineExtra);
        }

        $refundId = 'refund_' . bin2hex(random_bytes(6));
        $refund   = $this->refund_payload($refundId, $orderId, 'refunded', number_format($net / 100, 2, '.', ''));
        $refund['total']['value'] = number_format($net * 1.21 / 100, 2, '.', '');
        $refund['lines']          = $lines;

        $this->store('refunds', $refundId, $refund);

        $webhook_url = getenv('VATLY_WEBHOOK_URL') ?: 'http://localhost/wp-admin/admin-ajax.php?action=fluent_cart_vatly_webhook';
        $delivered   = $this->emit_webhook($webhook_url, 'refund.completed', $refund, 'refund', $refundId);

        return ['refund' => $refund, 'delivered' => $delivered['ok'], 'status' => $delivered['status']];
    }

    // --- Hosted-checkout simulator ---

    private function hosted_page(string $checkout_id): void
    {
        header('Content-Type: text/html; charset=utf-8');

        $checkout = $this->load('checkouts', $checkout_id);
        if (! $checkout) {
            http_response_code(404);
            echo "<h1>Unknown checkout</h1>";

            return;
        }

        // On click of "Pay", flip status to paid, fire webhooks, redirect.
        if (($_GET['action'] ?? '') === 'pay') {
            $checkout['status']  = 'paid';
            $checkout['orderId'] = 'order_' . bin2hex(random_bytes(6));
            $this->store('checkouts', $checkout_id, $checkout);

            // Store the order so subsequent /v1/orders/{id} requests work.
            // vatly-api-php's OrderPaid event hydrates straight from the signed
            // webhook `object` (it is byte-identical to GET /orders/{id}), so
            // the webhook object must be this full order resource, not a stub.
            // A one-off checkout's order has one line per product sent, in
            // order, as Vatly creates it.
            $extra = ['metadata' => $checkout['metadata'] ?? null];
            if (empty($checkout['isSubscription']) && ! empty($checkout['products'])) {
                $extra['lines'] = $this->product_lines($checkout['orderId'], $checkout['products']);
            }
            $order = $this->order_payload(
                $checkout['orderId'],
                (string) $checkout['customerId'],
                1,
                $extra
            );
            $this->store('orders', $checkout['orderId'], $order);

            $webhook_url = getenv('VATLY_WEBHOOK_URL') ?: 'http://localhost/wp-admin/admin-ajax.php?action=fluent_cart_vatly_webhook';

            // Only a subscription checkout (a plan, not a one-off product)
            // emits subscription.started. Firing it for a one-off would be
            // wrong (and the SubscriptionStarted event requires a plan id +
            // full subscription resource).
            if (! empty($checkout['isSubscription'])) {
                $sub_id = 'subscription_' . bin2hex(random_bytes(6));
                $subscription = $this->subscription_payload(
                    $sub_id,
                    (string) $checkout['customerId'],
                    (string) $checkout['planId'],
                    isset($checkout['trialDays']) ? (int) $checkout['trialDays'] : null
                );
                $this->store('subscriptions', $sub_id, $subscription);

                // The order's plan line links the subscription, as the real
                // API does. With the late-link switch on, the link stays null
                // until POST /__dashboard/orders/{id}/link-subscription, to
                // simulate Vatly sending order.paid before it linked the line.
                $late = ! empty($this->state()['settings']['lateSubscriptionLink']['on']);
                $order['lines'] = [array_merge($order['lines'][0], [
                    'productType'      => 'subscription_plan',
                    'productId'        => (string) $checkout['planId'],
                    'relatedResources' => ['subscriptionId' => $late ? null : $sub_id],
                ])];
                $this->store('orders', $checkout['orderId'], $order);
                if ($late) {
                    $this->store('pendingSubscriptionLinks', $checkout['orderId'], ['subscriptionId' => $sub_id]);
                }

                $this->emit_webhook($webhook_url, 'subscription.started', $subscription, 'subscription', $sub_id);
            }

            $this->emit_webhook($webhook_url, 'order.paid', $order, 'order', $checkout['orderId']);

            header('Location: ' . $checkout['redirectUrlSuccess']);

            return;
        }

        ?>
        <!doctype html>
        <html lang="en">
            <head>
                <meta charset="utf-8">
                <title>Mock Vatly hosted checkout</title>
                <style>
                    body { font-family: -apple-system, BlinkMacSystemFont, sans-serif; max-width: 480px; margin: 4rem auto; padding: 2rem; border: 1px solid #ddd; border-radius: 12px; }
                    h1 { font-size: 1.25rem; margin: 0 0 1rem; }
                    .kv { color: #666; font-size: 0.875rem; }
                    .kv code { color: #111; }
                    button { background: #111; color: #fff; border: 0; padding: 0.75rem 1.25rem; border-radius: 8px; font-size: 1rem; cursor: pointer; }
                    button.cancel { background: #fff; color: #111; border: 1px solid #ddd; margin-left: 0.5rem; }
                </style>
            </head>
            <body>
                <h1>Mock Vatly hosted checkout</h1>
                <p class="kv">Checkout: <code><?= htmlspecialchars($checkout_id) ?></code></p>
                <p class="kv">Customer: <code><?= htmlspecialchars((string) ($checkout['customerId'] ?? '')) ?></code></p>
                <p class="kv">Plan: <code><?= htmlspecialchars((string) ($checkout['planId'] ?? '')) ?></code></p>
                <p class="kv">Net &euro;19.00 + VAT &euro;4.00 (computed &amp; collected by Vatly as Merchant of Record) = <strong>&euro;23.00</strong></p>
                <p>
                    <form method="get">
                        <input type="hidden" name="action" value="pay">
                        <button type="submit">Pay &euro;23.00</button>
                        <a class="cancel" href="<?= htmlspecialchars((string) $checkout['redirectUrlCanceled']) ?>">
                            <button type="button" class="cancel">Cancel</button>
                        </a>
                    </form>
                </p>
                <p class="kv" style="margin-top: 2rem;">This is the mock Vatly server. No real money will move.</p>
            </body>
        </html>
        <?php
    }

    // --- Dev helper: forge & deliver a signed webhook ---

    /** @return array<string, mixed> */
    private function forge_webhook(string $event_name): array
    {
        $body = $this->json_body();

        $target      = (string) ($body['url'] ?? (getenv('VATLY_WEBHOOK_URL') ?: 'http://localhost/wp-admin/admin-ajax.php?action=fluent_cart_vatly_webhook'));
        $entity_type = (string) ($body['entityType'] ?? 'subscription');
        $entity_id   = (string) ($body['entityId'] ?? 'subscription_dev');
        $object      = (array) ($body['object'] ?? []);

        $delivered = $this->emit_webhook($target, $event_name, $object, $entity_type, $entity_id);

        return [
            'delivered' => $delivered['ok'],
            'status'    => $delivered['status'],
            'url'       => $target,
        ];
    }

    /**
     * @param  array<string, mixed> $object
     * @return array{ok: bool, status: int}
     */
    private function emit_webhook(string $url, string $event_name, array $object, string $entity_type, string $entity_id): array
    {
        $resource = explode('.', $event_name)[0];

        $payload = [
            'id'         => 'evt_' . bin2hex(random_bytes(6)),
            'resource'   => $resource,
            'eventName'  => $event_name,
            'entityType' => $entity_type,
            'entityId'   => $entity_id,
            'testmode'   => true,
            'createdAt'  => date('c'),
            'object'     => array_merge(['customerId' => $object['customerId'] ?? null], $object),
        ];

        $body      = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $signature = $this->sign($timestamp, $body);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Vatly-Signature: t=' . $timestamp . ',v1=' . $signature,
            ],
            CURLOPT_TIMEOUT        => 10,
        ]);

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['ok' => $status >= 200 && $status < 300, 'status' => $status];
    }

    private function sign(string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, self::WEBHOOK_SECRET);
    }

    // --- Tiny state store ---
    //
    // We run several `php -S` worker processes (PHP_CLI_SERVER_WORKERS) so a
    // webhook delivered during the hosted-checkout "pay" request can be handled
    // while that request is still open (the gateway's webhook handler calls back
    // into this mock). Those workers share a single JSON state file, so the
    // store must be concurrency-safe:
    //
    //   - store() serializes the whole read-modify-write under an exclusive lock
    //     so concurrent writes (e.g. the order write and a customer binding
    //     write) can't clobber each other.
    //   - writes are atomic (temp file + rename), so a reader never sees a
    //     half-written file. Without this, a torn read made the order.paid
    //     handler's GetOrder fall back to a metadata-less synthesized order,
    //     which skipped payment confirmation intermittently.

    /** @param array<string, mixed> $value */
    private function store(string $bucket, string $id, array $value): void
    {
        $this->withStateLock(function () use ($bucket, $id, $value): void {
            $state               = $this->state();
            $state[$bucket]      = $state[$bucket] ?? [];
            $state[$bucket][$id] = $value;

            $this->writeStateAtomically($state);
        });
    }

    /** @return array<string, mixed>|null */
    private function load(string $bucket, string $id): ?array
    {
        $state = $this->state();

        return $state[$bucket][$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private function state(): array
    {
        $file = $this->stateFile();

        if (! file_exists($file)) {
            return [];
        }

        // Atomic rename on write guarantees this read sees a complete file.
        return json_decode((string) file_get_contents($file), true) ?: [];
    }

    /**
     * Run $fn while holding an exclusive lock on a dedicated lock file, so the
     * read-modify-write in store() is serialized across worker processes.
     */
    private function withStateLock(callable $fn): void
    {
        $lockHandle = fopen($this->stateFile() . '.lock', 'c');
        if ($lockHandle === false) {
            $fn();
            return;
        }

        flock($lockHandle, LOCK_EX);
        try {
            $fn();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** @param array<string, array<string, mixed>> $state */
    private function writeStateAtomically(array $state): void
    {
        $file = $this->stateFile();
        $tmp  = $file . '.' . getmypid() . '.tmp';

        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        rename($tmp, $file);
    }

    /** @return array<string, mixed> */
    private function json_body(): array
    {
        $raw = file_get_contents('php://input') ?: '';

        return $raw === '' ? [] : (array) json_decode($raw, true);
    }
}
