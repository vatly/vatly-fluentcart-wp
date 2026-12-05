<?php

declare(strict_types=1);

namespace Vatly\FluentCart\Support;

use UnexpectedValueException;
use Vatly\API\Types\Money;

/**
 * Converts between Vatly amounts and FluentCart's stored amounts.
 *
 * FluentCart stores every currency ×100, also one without a minor unit:
 * €12.34 is 1234 and ¥7400 is 740000. Vatly sends decimal strings
 * (`Money`), and vatly-fluent-php's `Store*Data` carry integer minor units
 * of the currency (1234 for €12.34, 7400 for ¥7400).
 *
 * FluentCart's ×100 storage cannot hold a currency with more than two
 * decimals, and FluentCart refuses those currencies at its own gateways. So
 * does this plugin: {@see self::isSupported()} keeps Vatly out of checkout
 * for them, and every conversion here refuses them.
 */
final class FluentCartAmount
{
    /**
     * ISO 4217 three-decimal currencies, as FluentCart lists them in
     * `Money::THREE_DECIMAL_CURRENCIES`. Vatly sells in BHD, KWD, OMR and TND.
     */
    public const UNSUPPORTED_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Whether FluentCart can store amounts in `$currency`. */
    public static function isSupported(string $currency): bool
    {
        return ! in_array(strtoupper($currency), self::UNSUPPORTED_CURRENCIES, true)
            && self::decimals($currency) <= 2;
    }

    /** A Vatly `Money` → FluentCart's stored amount. */
    public static function fromMoney(Money $money): int
    {
        return self::fromMinorUnits($money->toMinorUnits(), $money->currency);
    }

    /** Integer minor units of `$currency` → FluentCart's stored amount. */
    public static function fromMinorUnits(int $minor, string $currency): int
    {
        self::assertSupported($currency);

        return $minor * 10 ** (2 - self::decimals($currency));
    }

    /**
     * FluentCart's stored amount → the decimal string the Vatly API takes,
     * with the currency's own decimals: 500 EUR → "5.00", 740000 JPY → "7400".
     */
    public static function toApiValue(int $stored, string $currency): string
    {
        self::assertSupported($currency);
        $decimals = self::decimals($currency);

        return number_format(intdiv($stored, 10 ** (2 - $decimals)) / 10 ** $decimals, $decimals, '.', '');
    }

    /**
     * @throws UnexpectedValueException for a currency FluentCart cannot store.
     */
    public static function assertSupported(string $currency): void
    {
        if (! self::isSupported($currency)) {
            throw new UnexpectedValueException(esc_html(sprintf(
                'FluentCart cannot store amounts in %s, which has more than 2 decimals; Vatly does not book them in FluentCart.',
                strtoupper($currency),
            )));
        }
    }

    /** ISO 4217 decimals, from the same ICU data `Money::toMinorUnits()` uses. */
    public static function decimals(string $currency): int
    {
        $formatter = new \NumberFormatter('en@currency=' . strtoupper($currency), \NumberFormatter::CURRENCY);

        return (int) $formatter->getAttribute(\NumberFormatter::FRACTION_DIGITS);
    }
}
