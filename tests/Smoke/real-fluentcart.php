<?php
/**
 * Smoke check against a real FluentCart install, run by `wp eval-file`.
 *
 * The unit suite and PHPStan resolve FluentCart against tests/FluentCartStubs.php,
 * so they can't see a real FluentCart API change. This loads the built plugin
 * next to the real FluentCart and exercises the surfaces FluentCart calls into:
 * gateway registration, the settings store, and the refund entrypoint.
 * Exits non-zero on the first failure.
 *
 *   wp eval-file tests/Smoke/real-fluentcart.php          # saves settings, checks
 *   wp eval-file tests/Smoke/real-fluentcart.php saved    # next request: reads them back
 *
 * The second run is a separate request because FluentCart caches every
 * gateway's settings for the rest of the request they were first read in.
 */

// No declare(strict_types=1): wp eval-file evals this file, and PHP only
// accepts that declaration as the first statement of a real file.

use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use Vatly\FluentCart\Config\VatlyConfig;
use Vatly\FluentCart\PaymentMethod\VatlyGateway;
use Vatly\FluentCart\PaymentMethod\VatlySettings;

$check = static function (bool $ok, string $what): void {
    if (! $ok) {
        WP_CLI::error('FAIL: ' . $what);
    }
    WP_CLI::log('ok   ' . $what);
};

WP_CLI::log('FluentCart ' . (defined('FLUENTCART_VERSION') ? FLUENTCART_VERSION : 'unknown'));

$gateway = GatewayManager::getInstance('vatly');
$check($gateway instanceof VatlyGateway, 'Vatly gateway is registered with FluentCart');

if (($args[0] ?? '') === 'saved') {
    $check($gateway->isEnabled(), 'FluentCart sees the saved gateway as enabled');
    $check(is_array($gateway->settings->get()) && $gateway->settings->get('is_active') === 'yes', 'FluentCart reads the saved settings');

    return;
}

// The same call FluentCart's settings screen makes on Save.
$gateway->updateSettings([
    'is_active'           => 'yes',
    'test_api_key'        => 'test_smokekeyXXXXXXXXXXXX',
    'test_webhook_secret' => 'smoke-secret',
]);
$stored = fluent_cart_get_option(VatlySettings::METHOD_HANDLER, []);
$check(($stored['is_active'] ?? '') === 'yes', 'settings save through FluentCart');
$check(($stored['test_api_key'] ?? '') !== 'test_smokekeyXXXXXXXXXXXX', 'API key is stored encrypted');

$config = new VatlyConfig();
$check($config->getApiKey() === 'test_smokekeyXXXXXXXXXXXX', 'settings decrypt back to the saved API key');
$check($config->getWebhookSecret() === 'smoke-secret', 'settings decrypt back to the saved webhook secret');

// A charge without a Vatly order id must fail cleanly, without an API call.
$transaction = new OrderTransaction();
$transaction->total = 1900;
$result = $gateway->processRefund($transaction, 1900, []);
$check(is_wp_error($result) && $result->get_error_code() === 'vatly_refund_missing_order', 'processRefund returns a WP_Error for an unpaid charge');
