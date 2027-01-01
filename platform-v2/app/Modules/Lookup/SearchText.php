<?php

declare(strict_types=1);

namespace App\Modules\Lookup;

use Illuminate\Support\Facades\DB;

final class SearchText
{
    private static function replacements(): array
    {
        $digits = mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩');

        return array_combine($digits, str_split('01234567890123456789'))
            + ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', '‌' => '', ' ' => '', "\t" => '', "\n" => '', "\r" => '', "\u{a0}" => ''];
    }

    public static function normalize(?string $text): string
    {
        return mb_strtolower(strtr($text ?? '', self::replacements()));
    }

    // Columns are supplied exclusively by the server's fixed lookup definitions.
    private static function expression(string $column): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $pdo = DB::connection()->getReadPdo();
            $pdo->sqliteCreateFunction('search_text', self::normalize(...), 1);

            return "search_text($column)";
        }
        $sql = "LOWER(COALESCE($column, ''))";
        foreach (self::replacements() as $from => $to) {
            $sql = "REPLACE($sql, '$from', '$to')";
        }

        return $sql;
    }

    public static function apply($query, array $columns, ?string $text, array $exact = []): void
    {
        $term = self::normalize($text);
        if ($term === '') {
            return;
        }
        $pattern = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $fields = array_map(self::expression(...), $columns);
        $query->where(function ($where) use ($fields, $pattern) {
            foreach ($fields as $field) {
                $where->orWhereRaw("$field LIKE ? ESCAPE '!'", ['%'.$pattern]);
            }
        });
        if ($exact) {
            $numbers = array_map(self::expression(...), $exact);
            $equals = implode(' OR ', array_map(fn ($sql) => "$sql = ?", $numbers));
            $starts = implode(' OR ', array_map(fn ($sql) => "$sql LIKE ? ESCAPE '!'", $fields));
            $query->orderByRaw("CASE WHEN $equals THEN 0 WHEN $starts THEN 1 ELSE 2 END",
                [...array_fill(0, count($numbers), $term), ...array_fill(0, count($fields), $pattern)]);
        }
    }
}
