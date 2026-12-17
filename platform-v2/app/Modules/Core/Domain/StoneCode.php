<?php

declare(strict_types=1);

namespace App\Modules\Core\Domain;

use Illuminate\Http\Request;

final class StoneCode
{
    public static function normalize(?string $value): ?string
    {
        $value = preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value ?? '');
        if ($value === '') {
            return null;
        }

        $digits = preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY);
        $value = mb_convert_case(strtr($value, array_combine($digits, str_split('01234567890123456789'))), MB_CASE_FOLD, 'UTF-8');
        if (mb_strlen($value) > 100) {
            throw StoneCodeValidation::withMessages(['stone_code' => 'کد سنگ باید حداکثر ۱۰۰ نویسه باشد.']);
        }

        return $value;
    }

    public static function filter(Request $request): ?string
    {
        return self::normalize($request->validate(['stone_code' => 'nullable|string|max:100'])['stone_code'] ?? null);
    }
}
