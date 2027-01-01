<?php

declare(strict_types=1);

namespace App\Modules\Lookup;

use App\Modules\Core\Domain\JalaliDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SearchController
{
    private const PERMISSIONS = [
        'parties' => 'parties.view', 'sales' => 'sales.view', 'purchases' => 'purchases.view',
        'stones' => 'purchases.view', 'cheques' => 'cheques.write', 'waybills' => 'waybills.manage',
        'expenses' => 'expenses.view',
    ];

    public function __invoke(Request $request): array
    {
        $term = SearchText::normalize($request->validate(['q' => 'required|string|max:100'])['q']);
        abort_if(mb_strlen($term) < 2 && !ctype_digit($term), 422);
        $groups = [];
        foreach (self::PERMISSIONS as $type => $permission) {
            if (!$request->user()->permits($permission)) {
                continue;
            }
            [$query, $numbers, $fields] = self::source($type);
            SearchText::apply($query, [...$numbers, ...$fields], $term, $numbers);
            $rows = $query->orderByDesc('t.id')->limit(6)->get();
            $groups[$type] = [
                'has_more' => $rows->count() > 5,
                'items' => $rows->take(5)->map(function ($row) use ($type) {
                    if (isset($row->date)) {
                        $row->date = JalaliDate::fromGregorian($row->date);
                    }
                    if (isset($row->amount)) {
                        $row->amount = (string) $row->amount;
                    }
                    $row->title = (string) ($row->title ?? $row->id);
                    $row->subtitle ??= '';

                    return ['type' => $type] + (array) $row;
                }),
            ];
        }

        return ['groups' => (object) $groups];
    }

    public static function filter($query, Request $request, string $type): void
    {
        $term = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? null;
        if (SearchText::normalize($term) === '') {
            return;
        }
        [$source, $numbers, $fields] = self::source($type);
        SearchText::apply($source, [...$numbers, ...$fields], $term);
        $query->where(function ($where) use ($source, $type, $term) {
            $where->whereIn('id', $source->select('t.id'));
            if (!in_array($type, ['purchases', 'sales', 'expenses', 'waybills'], true)) {
                return;
            }
            $lines = DB::table('ac_purchase_lines as s');
            SearchText::apply($lines, ['s.stone_code', 's.name_fa', 's.name_en'], $term);
            $ids = match ($type) {
                'sales' => $lines->join('ac_sale_lines as l', 'l.product_id', '=', 's.product_id')->select('l.invoice_id'),
                'waybills' => $lines->join('ac_waybill_lines as l', 'l.purchase_line_id', '=', 's.id')->select('l.waybill_id'),
                'expenses' => $lines->select('s.product_id'),
                default => $lines->select('s.invoice_id'),
            };
            $where->orWhereIn($type === 'expenses' ? 'product_id' : 'id', $ids);
        });
    }

    private static function source(string $type): array
    {
        $party = fn ($table, $key) => DB::table("$table as t")->leftJoin('ac_parties as p', 'p.id', '=', "t.$key");
        return match ($type) {
            'parties' => [DB::table('ac_parties as t')->selectRaw('t.id, t.name_fa as title, t.party_code as subtitle, t.is_active as status'),
                ['t.party_code'], ['t.name_fa', 't.name_en']],
            'sales' => [$party('ac_sales_invoices', 'buyer_id')
                ->selectRaw('t.id, COALESCE(t.invoice_number,t.proforma_number) as title, p.name_fa as subtitle, t.invoice_date as date, t.net_minor as amount, t.currency_code as currency, t.status'),
                ['t.invoice_number', 't.proforma_number'], ['p.name_fa']],
            'purchases' => [$party('ac_purchase_invoices', 'supplier_id')->leftJoin('ac_journals as j', 'j.id', '=', 't.journal_id')
                ->selectRaw('t.id, j.number as title, p.name_fa as subtitle, t.invoice_date as date, t.total_minor as amount, t.currency_code as currency, t.status'),
                ['t.id', 'j.number'], ['p.name_fa']],
            'stones' => [DB::table('ac_purchase_lines as t')->join('ac_purchase_invoices as i', 'i.id', '=', 't.invoice_id')
                ->selectRaw('t.id, t.invoice_id as purchase_id, t.stone_code as title, t.name_fa as subtitle, i.invoice_date as date, i.status'),
                ['t.stone_code'], ['t.name_fa', 't.name_en']],
            'cheques' => [$party('ac_cheques', 'party_id')
                ->selectRaw('t.id, t.cheque_number as title, t.bank_name as subtitle, p.name_fa as party, t.due_on as date, t.amount_minor as amount, t.currency_code as currency, t.status'),
                ['t.cheque_number'], ['t.bank_name', 'p.name_fa']],
            'waybills' => [$party('ac_waybills', 'driver_id')
                ->selectRaw("t.id, t.number as title, p.name_fa as subtitle, t.plate, t.transport_on as date, t.freight_irr as amount, 'IRR' as currency, CASE WHEN t.reversal_id IS NULL THEN 'posted' ELSE 'reversed' END as status"),
                ['t.number'], ['p.name_fa', 't.plate']],
            'expenses' => [DB::table('ac_expenses as t')
                ->selectRaw("t.id, t.description as title, t.id as subtitle, t.document_date as date, t.amount_minor as amount, t.currency_code as currency, CASE WHEN t.reversal_id IS NULL THEN 'posted' ELSE 'reversed' END as status"),
                ['t.id'], ['t.description']],
        };
    }
}
