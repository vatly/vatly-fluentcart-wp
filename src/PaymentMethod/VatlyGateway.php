<?php

declare(strict_types=1);

namespace Vatly\FluentCart\PaymentMethod;

use FluentCart\Api\CurrencySettings;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Services\Payments\PaymentInstance;
use Vatly\FluentCart\Plugin;
use Vatly\FluentCart\Support\FluentCartAmount;
use Vatly\FluentCart\Webhook\IPN;

/**
 * FluentCart payment method binding for Vatly.
 *
 * FluentCart calls makePaymentFromPaymentInstance() during checkout; we hand
 * back a hosted-checkout URL for the customer to be redirected to. Post-payment
 * order state is reconciled via Vatly webhooks (see {@see IPN}). Refunds are
 * initiated by FluentCart admin via processRefund().
 */
final class VatlyGateway extends AbstractPaymentGateway
{
    /** @var array<int, string> */
    public array $supportedFeatures = ['payment', 'webhook', 'refund'];

    public function __construct(private Plugin $plugin)
    {
        // Passing the subscription module adds the `subscriptions` feature.
        parent::__construct(new VatlySettings(), new VatlySubscriptions($plugin));

        add_action('wp_ajax_fluent_cart_vatly_webhook', [$this, 'handleIPN']);
        add_action('wp_ajax_nopriv_fluent_cart_vatly_webhook', [$this, 'handleIPN']);
    }

    /**
     * Gateway metadata.
     *
     * The key set mirrors FluentCart's own gateways (e.g. the COD gateway) and
     * the first-party gateway contract. `GatewayManager::getAllMeta()` throws if
     * any of `brand_color`, `description`, `icon`, `logo`, `route`, `status`,
     * `title` is missing, so all are present. `slug` (consumed by
     * AbstractPaymentGateway::__construct as `$this->methodSlug`, which keys the
     * `fluent_cart/transaction/url_<slug>` filters) and `route` (the
     * payment-listener / order-status routing key) both resolve to the gateway
     * slug. `status` is the enabled flag from the saved settings.
     *
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        $logo = VATLY_FLUENTCART_URL . 'assets/vatly-logo.svg';

        return [
            'title'              => __('Vatly', 'vatly-for-fluentcart'),
            'route'              => VATLY_FLUENTCART_GATEWAY_SLUG,
            'slug'               => VATLY_FLUENTCART_GATEWAY_SLUG,
            'label'              => 'Vatly',
            'admin_title'        => 'Vatly',
            'description'        => __('Merchant of Record — Vatly handles VAT and invoicing for EU/global sales.', 'vatly-for-fluentcart'),
            'logo'               => $logo,
            'icon'               => $logo,
            'brand_color'        => '#0B5FFF',
            'upcoming'           => false,
            'status'             => $this->settings->isActive(),
            'supported_features' => $this->supportedFeatures,
        ];
    }

    public function has(string $feature): bool
    {
        return in_array($feature, $this->supportedFeatures, true);
    }

    /**
     * Front-end checkout handler.
     *
     * FluentCart 2.2.0 keeps the "Place order" button disabled for the selected
     * payment method until that method's own script enables it (via the payment
     * loader dispatched on `fluent_cart_load_payments_<route>`). A gateway that
     * ships no script leaves the button permanently disabled. Vatly is a hosted
     * redirect gateway with nothing to prepare on-page, so we enqueue a tiny
     * handler that just enables the button (same pattern as FluentCart's COD
     * gateway). Enqueued by AbstractPaymentGateway::enqueue() via prepare().
     *
     * verified: FluentCart free 2.2.0 — Cod::getEnqueueScriptSrc()
     * (app/Modules/PaymentMethods/Cod/Cod.php) and the payment-loader gate.
     *
     * @param string $hasSubscription
     * @return array<int, array<string, mixed>>
     */
    public function getEnqueueScriptSrc($hasSubscription = 'no'): array
    {
        return [
            [
                'handle'    => 'vatly-for-fluentcart-checkout',
                'src'       => VATLY_FLUENTCART_URL . 'assets/vatly-checkout.js',
                'in_footer' => true,
            ],
        ];
    }

    /**
     * FluentCart calls this before it saves the settings screen.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $oldSettings
     * @return array<string, mixed>
     */
    public static function beforeSettingsUpdate($data, $oldSettings): array
    {
        return VatlySettings::encryptSecrets((array) $data);
    }

    /**
     * Settings fields for FluentCart's gateway screen. FluentCart saves them
     * under {@see VatlySettings::METHOD_HANDLER}. Test or live follows the
     * store mode, so both key pairs are always shown.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fields(): array
    {
        return [
            'notice' => [
                'value' => $this->renderStoreModeNotice(),
                'label' => __('Store mode', 'vatly-for-fluentcart'),
                'type'  => 'notice',
            ],
            'test_api_key' => [
                'value' => '',
                'label' => __('Test API key', 'vatly-for-fluentcart'),
                'type'  => 'password',
            ],
            'test_webhook_secret' => [
                'value' => '',
                'label' => __('Test webhook secret', 'vatly-for-fluentcart'),
                'type'  => 'password',
            ],
            'live_api_key' => [
                'value' => '',
                'label' => __('Live API key', 'vatly-for-fluentcart'),
                'type'  => 'password',
            ],
            'live_webhook_secret' => [
                'value' => '',
                'label' => __('Live webhook secret', 'vatly-for-fluentcart'),
                'type'  => 'password',
            ],
            'webhook_info' => [
                'value' => '<p>' . esc_html__('Add this URL as a webhook endpoint in your Vatly dashboard:', 'vatly-for-fluentcart')
                    . '</p><code>' . esc_html($this->plugin->config()->webhookUrl()) . '</code>',
                'label' => __('Webhook URL', 'vatly-for-fluentcart'),
                'type'  => 'html_attr',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * FluentCart leaves a gateway out of checkout when this is false. Its ×100
     * storage cannot hold a three-decimal currency such as BHD, so Vatly is
     * not offered for one.
     */
    public function isCurrencySupported(): bool
    {
        return FluentCartAmount::isSupported((string) CurrencySettings::get('currency'));
    }

    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance): array
    {
        return (new Processor($this->plugin))->process($paymentInstance);
    }

    /**
     * Checkout AJAX hook. Vatly is a hosted/redirect Merchant-of-Record gateway,
     * so there is no on-site payment intent to prepare here: the Vatly checkout
     * session is created at order placement (see makePaymentFromPaymentInstance),
     * and the customer is then redirected to Vatly's hosted checkout. We mirror
     * FluentCart's own hosted-mode gateways and return a minimal success payload
     * so the frontend proceeds to place the order.
     *
     * @param array<string, mixed> $data
     * @return void
     */
    public function getOrderInfo($data)
    {
        wp_send_json(
            [
                'status'       => 'success',
                'message'      => __('Order info retrieved!', 'vatly-for-fluentcart'),
                'data'         => [],
                'payment_args' => [
                    'checkout_mode' => 'hosted',
                ],
            ],
            200
        );
    }

    /**
     * Refund handler — FluentCart calls this with the parent transaction, the
     * refund amount in cents (positional), and any extra payload as args.
     *
     * Returns the scalar vendor (Vatly) refund id on success and a WP_Error on
     * failure, matching FluentCart's gateway contract: core's
     * Refund::processRefund uses the return value as the refund transaction's
     * `vendor_charge_id`.
     * verified: FluentCart free 2.3.3 — app/Services/Payments/Refund.php:229-238
     * (refundOnGateway) and :254 (`'vendor_charge_id' => $vendorRefundId`).
     *
     * Parameters are untyped to stay signature-compatible with FluentCart's
     * untyped AbstractPaymentGateway::processRefund($transaction, $amount, $args);
     * the concrete types live in the docblock and are re-asserted downstream.
     *
     * @param OrderTransaction     $transaction
     * @param int|float            $amount  Refund amount in cents (full or partial).
     * @param array<string, mixed> $args
     * @return string|\WP_Error
     */
    public function processRefund($transaction, $amount, $args = [])
    {
        return (new RefundService($this->plugin))->refund($transaction, (int) $amount, $args);
    }

    public function handleIPN(): void
    {
        (new IPN($this->plugin))->handle();
    }
}
