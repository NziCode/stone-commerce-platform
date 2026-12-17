<?php

declare(strict_types=1);

namespace App\Modules\Purchases;

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\Money;
use Illuminate\Validation\ValidationException;

final class PurchaseCost
{
    /** Rounded invoice-currency amount per line and matching cumulative IRR allocation. */
    public static function calculate(array $lines, ExchangeRate $rate): array
    {
        $total = $priorRial = 0;
        $costs = [];
        try {
            foreach ($lines as $line) {
                $amount = self::integer(bcadd(bcdiv(bcmul((string) $line->purchase_weight_grams, (string) $line->price_per_ton_minor, 0), '1000000', 6), '0.5', 0));
                if ($amount === 0) {
                    throw new \OverflowException('Zero purchase line');
                }
                $total = self::integer(bcadd((string) $total, (string) $amount, 0));
                $rial = (new Money($total, $rate->currency))->toRial($rate)->minor;
                $landed = self::integer(bcadd((string) ($rial - $priorRial), (string) $line->freight_irr, 0));
                $costs[$line->id] = ['supplier_minor' => $amount, 'landed_irr' => $landed];
                $priorRial = $rial;
            }
        } catch (\OverflowException $error) {
            throw ValidationException::withMessages(['lines' => $error->getMessage()]);
        }

        return [$total, $costs];
    }

    private static function integer(string $amount): int
    {
        if (bccomp($amount, (string) PHP_INT_MAX, 0) > 0) {
            throw new \OverflowException('Purchase amount exceeds storage range');
        }

        return (int) $amount;
    }
}
