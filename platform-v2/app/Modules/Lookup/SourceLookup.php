<?php

declare(strict_types=1);

namespace App\Modules\Lookup;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SourceLookup
{
    public function query(string $kind, array $f): array
    {
        $parent = (int) ($f['parent'] ?? 0);
        if ($kind === 'advance-source') {
            $invoice = DB::table('ac_sales_invoices')->find($parent);
            $used = DB::table('ac_sale_allocations as a')->whereColumn('a.gateway_advance_id', 't.id')
                ->whereNull('a.removed_at')->selectRaw('COALESCE(SUM(a.advance_irr), 0)');
            return [DB::table('ac_gateway_advances as t')->join('ac_parties as p', 'p.id', '=', 't.buyer_id')
                ->whereNotNull('t.journal_id')->where('t.buyer_id', $invoice?->buyer_id)
                ->whereRaw('t.amount_irr > ('.$used->toSql().')', $used->getBindings())
                ->select('t.id', 't.gateway_reference as label', 'p.name_fa as party', 't.effective_on as date')
                ->selectRaw('t.amount_irr - ('.$used->toSql().') as amount', $used->getBindings()),
                ['t.gateway_reference', 'p.name_fa']];
        }

        $sale = $kind === 'sale-source';
        $purchase = $kind === 'purchase-source';
        $source = $kind === 'expense-cheque' ? 'cheque' : ($f['source'] ?? 'fund');
        $doc = match ($kind) {
            'sale-source' => DB::table('ac_sales_invoices')->where('status', 'posted')->find($parent),
            'purchase-source' => DB::table('ac_purchase_invoices')->where('status', 'posted')->find($parent),
            'expense-source' => DB::table('ac_expenses')->whereNull('reversal_id')->find($parent),
            'waybill-source' => DB::table('ac_waybills')->whereNull('reversal_id')->find($parent),
            default => null,
        };
        [$party, $account, $currency, $rate] = match ($kind) {
            'sale-source' => [$doc?->buyer_id, $doc?->receivable_account_id, $doc?->currency_code,
                $doc?->rate_type === 'fixed' ? $doc->rial_rate : null],
            'purchase-source' => [$doc?->supplier_id, $doc?->payable_account_id, $doc?->currency_code, null],
            'expense-source' => [$doc?->party_id, $doc?->payable_account_id, $doc?->currency_code, $doc?->rial_rate],
            'waybill-source' => [$doc?->driver_id, $source === 'advance' ? config('waybills.driver_advance_account_id') : $doc?->payable_account_id, 'IRR', null],
            default => [$f['party'] ?? null, $f['account'] ?? null, $f['currency'] ?? null, $f['rate'] ?? null],
        };
        $cheque = $source === 'cheque';
        $amount = $sale ? 'l.credit_minor' : 'l.debit_minor';
        $column = $cheque ? 'cheque_id' : 'fund_document_id';
        if ($cheque) {
            $query = DB::table('ac_cheques as t')->join('ac_cheque_events as e', fn ($j) => $j->on('e.cheque_id', '=', 't.id')->where('e.event_no', 1))
                ->join('ac_journals as j', 'j.id', '=', 'e.journal_id')->where('t.direction', $sale ? 'received' : 'issued')
                ->whereIn('t.status', $sale ? ['registered', 'deposited', 'collected'] : ['registered', 'collected'])
                ->select('t.cheque_number as number', 't.bank_name as label');
            $search = ['t.cheque_number', 't.bank_name', 'p.name_fa', 'j.effective_on'];
        } else {
            $query = DB::table('ac_fund_documents as t')->join('ac_journals as j', 'j.id', '=', 't.journal_id')
                ->where('t.kind', $sale ? 'receipt' : 'payment')
                ->whereNotExists(fn ($q) => $q->from('ac_journals as r')->whereColumn('r.reverse_of_id', 'j.id'))
                ->select('j.number', 'j.memo as label');
            $search = ['j.number', 'j.memo', 'p.name_fa', 'j.effective_on'];
        }
        $query->join('ac_journal_lines as l', 'l.journal_id', '=', 'j.id')->join('ac_parties as p', 'p.id', '=', 'l.party_id')
            ->where('l.account_id', $account)->where('l.party_id', $party)
            ->whereIn('l.currency', $purchase && $currency === 'EUR' ? ['EUR', 'IRR'] : [$currency])
            ->where($amount, '>', 0)->addSelect('t.id', 'p.name_fa as party', 'j.effective_on as date', 'l.currency');
        if ($rate !== null) {
            $trim = DB::connection()->getDriverName() === 'sqlite'
                ? "RTRIM(RTRIM(l.rial_rate, '0'), '.')" : "TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM l.rial_rate))";
            $query->whereRaw("CASE WHEN l.rial_rate LIKE '%.%' THEN $trim ELSE l.rial_rate END = ?",
                [str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate]);
        }
        $tables = $sale ? ['ac_sale_allocations'] : ['ac_purchase_allocations', 'ac_expense_settlements', 'ac_waybill_settlements'];
        $balances = [];
        foreach ($tables as $table) {
            $used = DB::table($table.' as a')->whereColumn('a.'.$column, 't.id')
                ->when($sale, fn ($q) => $q->whereNull('a.removed_at'));
            $sum = $table === 'ac_purchase_allocations' ? 'COALESCE(a.source_minor, a.amount_minor)' : 'a.amount_minor';
            $balances[] = $used->selectRaw("COALESCE(SUM($sum), 0)")->toSql();
        }
        // Both database engines handle signed subtraction even when the source has been exhausted.
        $remaining = 'CAST('.$amount.' AS SIGNED) - ('.implode(') - (', $balances).')';
        $query->selectRaw("$remaining AS amount")->whereRaw("$remaining > 0")->distinct();

        return [$query, $search];
    }

    public function reversibleWaybills(): array
    {
        $query = DB::table('ac_waybills as t')->join('ac_parties as p', 'p.id', '=', 't.driver_id')
            ->whereNull('t.reversal_id')->whereNotNull('t.journal_id')
            ->whereNotExists(fn ($q) => $q->from('ac_waybill_lines as w')
                ->join('ac_purchase_lines as l', 'l.id', '=', 'w.purchase_line_id')
                ->join('products as stone', 'stone.id', '=', 'l.product_id')
                ->whereColumn('w.waybill_id', 't.id')->where('w.cost_adjustment_irr', '!=', 0)
                ->whereNotIn('stone.status', ['available', 'unpublished']))
            ->whereNotExists(fn ($q) => $q->from('ac_waybill_settlements as s')
                ->leftJoin('ac_fund_documents as f', 'f.id', '=', 's.fund_document_id')
                ->leftJoin('ac_journals as r', 'r.reverse_of_id', '=', 'f.journal_id')
                ->leftJoin('ac_cheques as c', 'c.id', '=', 's.cheque_id')
                ->whereColumn('s.waybill_id', 't.id')
                ->where(fn ($a) => $a->where(fn ($b) => $b->whereNotNull('s.fund_document_id')->whereNull('r.id'))
                    ->orWhereIn('c.status', ['registered', 'collected'])))
            ->select('t.id', 't.number', 't.transport_on as date', 'p.name_fa as party')
            ->selectRaw('t.freight_irr - t.advance_irr AS amount');
        return [$query, ['t.number', 'p.name_fa', 't.plate']];
    }

    public function invoices(string $kind, array $f): array
    {
        $sale = $kind === 'sale';
        $query = DB::table(($sale ? 'ac_sales_invoices' : 'ac_purchase_invoices').' as t')
            ->join('ac_parties as p', 'p.id', '=', $sale ? 't.buyer_id' : 't.supplier_id')
            ->leftJoin('ac_journals as j', 'j.id', '=', 't.journal_id')
            ->when(isset($f['party']), fn ($q) => $q->where('p.id', $f['party']))
            ->select('t.id', 't.invoice_date as date', 'p.name_fa as party', 't.currency_code as currency', 't.status')
            ->selectRaw($sale ? 'COALESCE(t.invoice_number, t.proforma_number) as number' : 'j.number as number');
        if ($sale) {
            return [$query, ['t.invoice_number', 't.proforma_number', 'p.name_fa', 't.invoice_date']];
        }

        return [$query, ['j.number', 'p.name_fa', 't.invoice_date']];
    }
}
