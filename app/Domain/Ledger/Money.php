<?php

namespace App\Domain\Ledger;

use InvalidArgumentException;

final class Money
{
    public const ZERO = '0.00';

    public static function positive(string $amount): string
    {
        if (! preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/', $amount) || bccomp($amount, self::ZERO, 2) <= 0) {
            throw new InvalidArgumentException('Provide a positive decimal amount with at most two fractional digits.');
        }

        return bcadd($amount, self::ZERO, 2);
    }

    /** Calculate quantity × unit price less fixed discount; round half-up once per item. */
    public static function line(string $quantity, string $price, string $discount): string
    {
        foreach ([$quantity, $price, $discount] as $value) {
            if (! preg_match('/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', $value)) {
                throw new InvalidArgumentException('Invalid item precision.');
            }
        }
        $net = bcsub(bcmul($quantity, $price, 8), $discount, 8);
        if (bccomp($quantity, '0', 4) <= 0 || bccomp($net, '0', 8) < 0) {
            throw new InvalidArgumentException('Invalid quantity or excessive discount.');
        }
        $rounded = bcadd($net, '0.005', 2);

        return $rounded === self::ZERO ? $rounded : self::positive($rounded);
    }
}
