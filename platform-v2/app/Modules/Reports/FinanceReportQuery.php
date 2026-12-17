<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Core\Domain\JalaliDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class FinanceReportQuery
{
    public const REPORTS = ['liquidity', 'payables', 'receivables', 'upcoming-cheques', 'profit-monthly',
        'profit-yearly', 'profit-stone', 'inventory', 'cash-flow', 'weight-differences'];

    public function run(string $report, array $f): array
    {
        [$rows, $values, $groups, $order] = match ($report) {
            'liquidity', 'cash-flow' => $this->cash($report, $f),
            'payables', 'receivables' => $this->obligations($report, $f),
            'upcoming-cheques' => $this->cheques($f),
            'profit-stone' => $this->stoneProfit($f),
            'inventory', 'weight-differences' => $this->stock($report, $f),
            default => [null, [], [], []],
        };
        if ($rows === null) {
            return $this->periodProfit($report, $f);
        }

        return $this->table($rows, $values, $groups, $order);
    }

    public function table(Builder $rows, array $values, array $groups, array $order): array
    {
        $aggregate = DB::query()->fromSub(clone $rows, 'report_rows')->select($groups);
        if ($groups) {
            $aggregate->groupBy(...$groups);
        }
        foreach ($values as $column) {
            $aggregate->selectRaw("COALESCE(SUM($column), 0) AS $column");
        }
        foreach ($groups as $column) {
            $aggregate->orderBy($column);
        }
        $totals = $aggregate->get()->map(fn ($row) => self::exact($row, $values));

        $page = DB::query()->fromSub($rows, 'report_rows');
        foreach ($order as $column) {
            $page->orderBy($column);
        }

        return ['totals' => $totals, 'page' => $page->paginate(30)->through(function ($row) use ($values) {
            $data = self::exact($row, $values);
            foreach (['due_on', 'purchase_on'] as $date) {
                if (isset($data[$date])) {
                    $data[$date] = JalaliDate::fromGregorian($data[$date]);
                }
            }

            return $data;
        })];
    }

    public static function exact(object $row, array $fields): array
    {
        $data = (array) $row;
        foreach ($fields as $field) {
            $data[$field] = $data[$field] === null ? null : (string) $data[$field];
        }

        return $data;
    }

    private function ledger(array $f, bool $range): Builder
    {
        return DB::table('ac_journal_lines as l')->join('ac_journals as j', 'j.id', '=', 'l.journal_id')
            ->join('ac_accounts as a', 'a.id', '=', 'l.account_id')
            ->when(isset($f['currency']), fn ($q) => $q->where('l.currency', $f['currency']))
            ->when(isset($f['account_id']), fn ($q) => $q->where('l.account_id', $f['account_id']))
            ->when($range && isset($f['from']), fn ($q) => $q->where('j.effective_on', '>=', $f['from']))
            ->when(isset($f['to']), fn ($q) => $q->where('j.effective_on', '<=', $f['to']));
    }

    private function cash(string $report, array $f): array
    {
        $flow = $report === 'cash-flow';
        $query = $this->ledger($f, $flow)
            ->join('ac_cash_accounts as c', 'c.ledger_account_id', '=', 'l.account_id')
            ->whereColumn('l.currency', 'c.currency')->groupBy('c.id', 'c.name', 'l.currency')
            ->select(['c.id as fund_id', 'c.name as account', 'l.currency'])
            ->selectRaw('SUM(l.debit_minor - l.credit_minor) AS balance_minor');
        $values = ['balance_minor'];
        if ($flow) {
            $query->where('j.source_type', '!=', 'opening')
                ->selectRaw('SUM(l.debit_minor) AS debit_minor, SUM(l.credit_minor) AS credit_minor');
            array_push($values, 'debit_minor', 'credit_minor');
        }

        return [$query, $values, ['currency'], ['currency', 'fund_id']];
    }

    private function obligations(string $report, array $f): array
    {
        $payables = $report === 'payables';
        $query = $this->ledger($f, false)->leftJoin('ac_parties as p', 'p.id', '=', 'l.party_id')
            ->where('a.type', $payables ? 'liability' : 'asset')
            ->groupBy('a.id', 'a.name_fa', 'l.party_id', 'p.name_fa', 'l.currency')
            ->select(['a.id as account_id', 'a.name_fa as account', 'l.party_id', 'p.name_fa as party', 'l.currency'])
            ->selectRaw($payables ? 'SUM(l.credit_minor - l.debit_minor) AS balance_minor' : 'SUM(l.debit_minor - l.credit_minor) AS balance_minor');
        if (! $payables) {
            $query->whereNotNull('l.party_id')->whereNotExists(fn ($q) => $q->from('ac_cash_accounts as c')->whereColumn('c.ledger_account_id', 'a.id'));
        }

        return [DB::query()->fromSub($query, 'position')->where('balance_minor', '!=', 0),
            ['balance_minor'], ['currency'], ['currency', 'account_id', 'party_id']];
    }

    private function cheques(array $f): array
    {
        $query = DB::table('ac_cheques as c')->join('ac_parties as p', 'p.id', '=', 'c.party_id')
            ->whereExists(fn ($q) => $q->from('ac_cheque_events as e')->whereColumn('e.cheque_id', 'c.id')
                ->where('e.event_no', 1)->whereNotNull('e.journal_id'))
            ->whereIn('c.status', ['registered', 'deposited'])
            ->where('c.due_on', '>=', $f['from'] ?? today('Asia/Tehran')->toDateString())
            ->when(isset($f['to']), fn ($q) => $q->where('c.due_on', '<=', $f['to']))
            ->when(isset($f['currency']), fn ($q) => $q->where('c.currency_code', $f['currency']))
            ->when(isset($f['direction']), fn ($q) => $q->where('c.direction', $f['direction']))
            ->select(['c.id', 'c.cheque_number', 'p.name_fa as party', 'c.due_on', 'c.direction', 'c.currency_code as currency',
                'c.amount_minor', 'c.status', 'c.bank_name'])->selectRaw('1 AS item_count');

        return [$query, ['amount_minor', 'item_count'], ['currency', 'direction'], ['due_on', 'id']];
    }

    private function periodProfit(string $report, array $f): array
    {
        $byDay = $this->ledger($f, true)->whereIn('a.type', ['revenue', 'expense'])
            ->groupBy('j.effective_on')->orderBy('j.effective_on')->select('j.effective_on')
            ->selectRaw("SUM(CASE WHEN a.type = 'revenue' THEN -l.rial_minor ELSE 0 END) AS revenue_irr")
            ->selectRaw("SUM(CASE WHEN a.type = 'expense' THEN l.rial_minor ELSE 0 END) AS cost_irr")->get();
        $rows = [];
        $totals = ['currency' => 'IRR', 'revenue_irr' => '0', 'cost_irr' => '0', 'profit_irr' => '0'];
        foreach ($byDay as $day) {
            $period = substr(JalaliDate::fromGregorian($day->effective_on), 0, $report === 'profit-monthly' ? 7 : 4);
            $row = $rows[$period] ?? ['period' => $period] + $totals;
            $row['revenue_irr'] = bcadd($row['revenue_irr'], (string) $day->revenue_irr);
            $row['cost_irr'] = bcadd($row['cost_irr'], (string) $day->cost_irr);
            $row['profit_irr'] = bcsub($row['revenue_irr'], $row['cost_irr']);
            $rows[$period] = $row;
        }
        foreach ($rows as $row) {
            foreach (['revenue_irr', 'cost_irr', 'profit_irr'] as $key) {
                $totals[$key] = bcadd($totals[$key], $row[$key]);
            }
        }
        $page = LengthAwarePaginator::resolveCurrentPage();

        return ['totals' => $rows ? [$totals] : [], 'page' => new LengthAwarePaginator(
            array_slice(array_values($rows), ($page - 1) * 30, 30), count($rows), 30, $page
        )];
    }

    private function stoneProfit(array $f): array
    {
        $expenses = $this->ledger($f, true)
            ->join('ac_expenses as e', fn ($join) => $join->on('j.id', '=', 'e.journal_id')->orOn('j.id', '=', 'e.reversal_id'))
            ->whereColumn('l.account_id', 'e.expense_account_id')->whereNotNull('e.product_id')
            ->groupBy('e.product_id')->select('e.product_id')->selectRaw('SUM(l.rial_minor) AS expense_irr');
        $query = DB::table('ac_sale_lines as l')->join('ac_sales_invoices as s', 's.id', '=', 'l.invoice_id')
            ->join('ac_journals as j', fn ($join) => $join->on('j.id', '=', 's.journal_id')->orOn('j.id', '=', 's.reversal_id'))
            ->join('products as p', 'p.id', '=', 'l.product_id')->leftJoin('ac_purchase_lines as k', 'k.product_id', '=', 'p.id')
            ->leftJoinSub($expenses, 'e', 'e.product_id', '=', 'p.id')
            ->when(isset($f['from']), fn ($q) => $q->where('j.effective_on', '>=', $f['from']))
            ->when(isset($f['to']), fn ($q) => $q->where('j.effective_on', '<=', $f['to']))
            ->when(isset($f['product_id']), fn ($q) => $q->where('p.id', $f['product_id']))
            ->groupBy('p.id', 'p.name_fa', 'k.stone_code', 'e.expense_irr')
            ->select(['p.id as product_id', 'p.name_fa as stone', 'k.stone_code'])->selectRaw("'IRR' AS currency")
            ->selectRaw('SUM(CASE WHEN j.reverse_of_id IS NULL THEN l.profit_irr + l.landed_irr ELSE -(l.profit_irr + l.landed_irr) END) AS revenue_irr')
            ->selectRaw('SUM(CASE WHEN j.reverse_of_id IS NULL THEN l.landed_irr ELSE -l.landed_irr END) AS cost_irr')
            ->selectRaw('SUM(CASE WHEN j.reverse_of_id IS NULL THEN l.profit_irr ELSE -l.profit_irr END) AS profit_irr, COALESCE(e.expense_irr, 0) AS expense_irr');

        return [$query, ['revenue_irr', 'cost_irr', 'profit_irr', 'expense_irr'], ['currency'], ['product_id']];
    }

    private function stock(string $report, array $f): array
    {
        $cutoff = $f['to'] ?? today('Asia/Tehran')->toDateString();
        $query = DB::table('ac_purchase_lines as l')->join('ac_purchase_invoices as i', 'i.id', '=', 'l.invoice_id')
            ->join('ac_journals as j', 'j.id', '=', 'i.journal_id')->leftJoin('ac_journals as r', 'r.id', '=', 'i.reversal_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')->where('j.effective_on', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.effective_on', '>', $cutoff))
            ->when(isset($f['product_id']), fn ($q) => $q->where('p.id', $f['product_id']))
            ->select(['p.id as product_id', 'l.stone_code', 'p.name_fa as stone', 'i.id as purchase_id',
                'j.effective_on as purchase_on', 'l.purchase_weight_grams', 'l.weighbridge_weight_grams'])
            ->selectRaw("1 AS item_count, 'IRR' AS currency");
        if ($report === 'weight-differences') {
            $query->whereNotNull('l.weighbridge_weight_grams')
                ->when(isset($f['from']), fn ($q) => $q->where('j.effective_on', '>=', $f['from']))
                ->selectRaw('CAST(l.weighbridge_weight_grams AS SIGNED) - CAST(l.purchase_weight_grams AS SIGNED) AS difference_grams');

            return [$query, ['item_count', 'purchase_weight_grams', 'weighbridge_weight_grams', 'difference_grams'], [], ['product_id']];
        }

        $correction = DB::table('ac_waybill_lines as w')->join('ac_waybills as b', 'b.id', '=', 'w.waybill_id')
            ->join('ac_journals as c', 'c.id', '=', 'b.correction_journal_id')
            ->leftJoin('ac_journals as undo', 'undo.reverse_of_id', '=', 'c.id')
            ->whereColumn('w.purchase_line_id', 'l.id')->where('c.effective_on', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNull('undo.id')->orWhere('undo.effective_on', '>', $cutoff))
            ->selectRaw('COALESCE(SUM(w.cost_adjustment_irr), 0)');
        $query->whereNotExists(fn ($q) => $q->from('ac_sale_lines as sl')
            ->join('ac_sales_invoices as s', 's.id', '=', 'sl.invoice_id')
            ->join('ac_journals as sj', 'sj.id', '=', 's.journal_id')
            ->leftJoin('ac_journals as sr', 'sr.id', '=', 's.reversal_id')
            ->whereColumn('sl.product_id', 'p.id')->where('sj.effective_on', '<=', $cutoff)
            ->where(fn ($inner) => $inner->whereNull('sr.id')->orWhere('sr.effective_on', '>', $cutoff)))
            ->selectRaw('l.landed_irr + ('.$correction->toSql().') AS cost_irr', $correction->getBindings())
            ->selectRaw('COALESCE(l.weighbridge_weight_grams, l.purchase_weight_grams) AS stock_weight_grams');

        return [$query, ['item_count', 'purchase_weight_grams', 'weighbridge_weight_grams', 'stock_weight_grams', 'cost_irr'],
            ['currency'], ['product_id']];
    }
}
