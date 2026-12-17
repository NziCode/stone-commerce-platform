<?php

declare(strict_types=1);

namespace App\Modules\Core\Domain;

use InvalidArgumentException;

final readonly class ExchangeRate
{
    /** @param numeric-string $rialPerUnit */
    public function __construct(public string $currency, public string $rialPerUnit)
    {
        if (! in_array($currency, ['IRR', 'USD', 'EUR'], true)
            || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,10})?\z/', $rialPerUnit)
            || bccomp($rialPerUnit, '0', 10) <= 0
            || ($currency === 'IRR' && bccomp($rialPerUnit, '1', 10) !== 0)) {
            throw new InvalidArgumentException('Invalid manual exchange rate.');
        }
    }
}
