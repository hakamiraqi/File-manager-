<?php

namespace App\Support;

/**
 * Amounts of money (library fines) written into messages, in the
 * installation's currency (config filenest.currency, an ISO code; its
 * translation gives the local symbol, e.g. IQD → د.ع in Arabic).
 */
class Money
{
    public static function currency(): string
    {
        return (string) (config('filenest.currency') ?: 'USD');
    }

    public static function format(int|float|string|null $amount): string
    {
        return number_format((float) $amount).' '.__(self::currency());
    }
}
