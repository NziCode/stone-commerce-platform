<?php

declare(strict_types=1);

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\Money;

it('rounds exact half away from zero without floats', function () {
    expect((new Money(1, 'USD'))->toRial(new ExchangeRate('USD', '50'))->minor)->toBe(1)
        ->and((new Money(-1, 'USD'))->toRial(new ExchangeRate('USD', '50'))->minor)->toBe(-1)
        ->and((new Money(1, 'USD'))->toRial(new ExchangeRate('USD', '49.9999999999'))->minor)->toBe(0);
});

it('converts toman and guards overflow', function () {
    expect(Money::fromToman(12)->minor)->toBe(120);
    expect(fn () => Money::fromToman(PHP_INT_MAX))->toThrow(OverflowException::class);
});

it('rejects invalid rates and currencies', function () {
    expect(fn () => new ExchangeRate('IRR', '2'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ExchangeRate('USD', '1e3'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new Money(10, 'EUR'))->toRial(new ExchangeRate('USD', '1')))->toThrow(InvalidArgumentException::class);
});

it('round trips Jalali month ends and the leap boundary', function (string $iso, string $jalali) {
    expect(JalaliDate::fromGregorian($iso))->toBe($jalali)
        ->and(JalaliDate::toGregorian($jalali))->toBe($iso);
})->with([
    ['2025-03-20', '1403-12-30'], ['2025-03-21', '1404-01-01'],
    ['2026-09-22', '1405-06-31'], ['2026-09-23', '1405-07-01'],
]);

it('rejects nonexistent days and accepts Persian digits', function () {
    expect(JalaliDate::toGregorian('۱۴۰۴-۰۱-۰۱'))->toBe('2025-03-21')
        ->and(fn () => JalaliDate::toGregorian('1404-12-30'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => JalaliDate::fromGregorian('2025-02-29'))->toThrow(InvalidArgumentException::class);
});
