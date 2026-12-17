<?php

declare(strict_types=1);

namespace App\Modules\Core\Domain;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use InvalidArgumentException;

final class JalaliDate
{
    public static function fromGregorian(string $date): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Expected valid ISO Gregorian date.');
        }

        $formatter = new IntlDateFormatter('en_US@calendar=persian', 0, 0, 'UTC', IntlDateFormatter::TRADITIONAL, 'yyyy-MM-dd');

        return $formatter->format($day) ?: throw new InvalidArgumentException('Unable to format date.');
    }

    public static function toGregorian(string $date): string
    {
        $date = strtr($date, array_combine(
            preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY) ?: [],
            str_split('01234567890123456789')
        ));
        if (! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)
            || (int) substr($date, 0, 4) < 1 || (int) substr($date, 0, 4) > 9377) {
            throw new InvalidArgumentException('Expected a valid Jalali date.');
        }

        $formatter = new IntlDateFormatter('en_US@calendar=persian', 0, 0, 'UTC', IntlDateFormatter::TRADITIONAL, 'yyyy-MM-dd');
        $formatter->setLenient(false);
        $timestamp = $formatter->parse($date);
        if ($timestamp === false || $formatter->format($timestamp) !== $date) {
            throw new InvalidArgumentException('Invalid Jalali month or day.');
        }

        return gmdate('Y-m-d', (int) $timestamp);
    }
}
