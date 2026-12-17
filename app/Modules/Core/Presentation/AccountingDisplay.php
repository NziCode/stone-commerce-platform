<?php

declare(strict_types=1);

namespace App\Modules\Core\Presentation;

final class AccountingDisplay
{
    public const CURRENCIES = ['IRR' => 'ریال', 'USD' => 'دلار', 'EUR' => 'یورو'];

    public static function digits(string $value): string
    {
        return strtr($value, array_combine(range(0, 9), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
    }

    public static function date(string $value): string
    {
        return self::digits(str_replace('-', '/', $value));
    }

    public static function money(string $minor, string $currency): string
    {
        $negative = str_starts_with($minor, '-');
        $absolute = ltrim($minor, '-');
        $fraction = '';
        if (in_array($currency, ['USD', 'EUR'], true)) {
            $absolute = str_pad($absolute, 3, '0', STR_PAD_LEFT);
            $fraction = '٫'.substr($absolute, -2);
            $absolute = substr($absolute, 0, -2);
        }
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', '٬', $absolute);

        return self::digits(($negative ? '-' : '').$grouped.$fraction);
    }

    public static function cell(string $key, array $row): string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return '—';
        }
        if ($key === 'currency') {
            return self::CURRENCIES[$value] ?? $value;
        }
        if (str_ends_with($key, '_minor')) {
            return self::money((string) $value, $row['currency'] ?? 'IRR');
        }
        if ($key === 'date') {
            return self::date((string) $value);
        }

        return self::digits((string) $value);
    }
}
