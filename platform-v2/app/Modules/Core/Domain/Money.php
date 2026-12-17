<?php

declare(strict_types=1);

namespace App\Modules\Core\Domain;

use InvalidArgumentException;
use OverflowException;

final readonly class Money
{
    private const SCALE = ['IRR' => 0, 'USD' => 2, 'EUR' => 2];

    public function __construct(public int $minor, public string $currency)
    {
        if (! isset(self::SCALE[$currency])) {
            throw new InvalidArgumentException('Unsupported currency.');
        }
    }

    public static function fromToman(int $toman): self
    {
        return new self(self::checkedInteger(bcmul((string) $toman, '10', 0)), 'IRR');
    }

    public function toRial(ExchangeRate $rate): self
    {
        if ($rate->currency !== $this->currency) {
            throw new InvalidArgumentException('Rate currency does not match amount.');
        }

        $major = bcdiv((string) $this->minor, '1'.str_repeat('0', self::SCALE[$this->currency]), 2);
        $exact = bcmul($major, $rate->rialPerUnit, 12);
        $adjustment = $this->minor < 0 ? '-0.5' : '0.5';

        return new self(self::checkedInteger(bcadd($exact, $adjustment, 0)), 'IRR');
    }

    /** @param numeric-string $value */
    private static function checkedInteger(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MIN, 0) < 0 || bccomp($value, (string) PHP_INT_MAX, 0) > 0) {
            throw new OverflowException('Amount exceeds the supported range.');
        }

        return (int) $value;
    }
}
