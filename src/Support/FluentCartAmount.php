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
 * of the currency (1234 for €12.34, 7400 for ¥7400, 12345 for 12.345 BHD).
 * FluentCart refuses three-decimal currencies, so an amount with a
 * non-zero third decimal cannot be stored and is refused here too.
 */
final class FluentCartAmount
{
    /** A Vatly `Money` → FluentCart's stored amount. */
    public static function fromMoney(Money $money): int
    {
        return self::fromMinorUnits($money->toMinorUnits(), $money->currency);
    }

    /** Integer minor units of `$currency` → FluentCart's stored amount. */
    public static function fromMinorUnits(int $minor, string $currency): int
    {
        $decimals = self::decimals($currency);

        if ($decimals <= 2) {
            return $minor * 10 ** (2 - $decimals);
        }

        $divisor = 10 ** ($decimals - 2);
        if ($minor % $divisor !== 0) {
            throw new UnexpectedValueException(esc_html(sprintf(
                'FluentCart stores %s with 2 decimals and cannot hold %d minor units of it.',
                strtoupper($currency),
                $minor,
            )));
        }

        return intdiv($minor, $divisor);
    }

    /**
     * FluentCart's stored amount → the decimal string the Vatly API takes,
     * with the currency's own decimals: 500 EUR → "5.00", 740000 JPY → "7400".
     */
    public static function toApiValue(int $stored, string $currency): string
    {
        $decimals = self::decimals($currency);
        $minor = $decimals <= 2 ? intdiv($stored, 10 ** (2 - $decimals)) : $stored * 10 ** ($decimals - 2);

        return number_format($minor / 10 ** $decimals, $decimals, '.', '');
    }

    /** ISO 4217 decimals, from the same ICU data `Money::toMinorUnits()` uses. */
    public static function decimals(string $currency): int
    {
        $formatter = new \NumberFormatter('en@currency=' . strtoupper($currency), \NumberFormatter::CURRENCY);

        return (int) $formatter->getAttribute(\NumberFormatter::FRACTION_DIGITS);
    }
}
