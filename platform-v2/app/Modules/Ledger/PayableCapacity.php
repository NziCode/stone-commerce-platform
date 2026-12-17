<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use Illuminate\Support\Facades\DB;

final class PayableCapacity
{
    public static function used(string $column, int $source): string
    {
        $purchases = DB::table('ac_purchase_allocations')->where($column, $source)
            ->selectRaw('COALESCE(SUM(COALESCE(source_minor,amount_minor)),0) AS used')->value('used');
        $expenses = DB::table('ac_expense_settlements')->where($column, $source)->sum('amount_minor');
        $waybills = DB::table('ac_waybill_settlements')->where($column, $source)->sum('amount_minor');

        return bcadd(bcadd((string) $purchases, (string) $expenses), (string) $waybills);
    }
}
