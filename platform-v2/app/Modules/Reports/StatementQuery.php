<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Core\Domain\JalaliDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class StatementQuery
{
    public function movements(int $party, array $filters): Builder
    {
        $ledger = DB::table('ac_journal_lines as l')->join('ac_journals as j', 'j.id', '=', 'l.journal_id')
            ->join('ac_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.party_id', $party)
            ->when(isset($filters['currency']), fn ($q) => $q->where('l.currency', $filters['currency']))
            ->when(isset($filters['to']), fn ($q) => $q->where('j.effective_on', '<=', $filters['to']))
            ->select(['l.id', 'l.currency', 'l.debit_minor', 'l.credit_minor', 'a.name_fa as account',
                'j.id as journal_id', 'j.number', 'j.effective_on', 'j.source_type', 'j.reverse_of_id'])
            ->selectRaw('SUM(l.debit_minor - l.credit_minor) OVER (PARTITION BY l.currency ORDER BY j.effective_on, l.id ROWS UNBOUNDED PRECEDING) AS balance_minor');

        return DB::query()->fromSub($ledger, 'movement')
            ->when(isset($filters['from']), fn ($q) => $q->where('effective_on', '>=', $filters['from']))
            ->orderBy('effective_on')->orderBy('id');
    }

    public function totals(int $party, array $filters): array
    {
        $from = $filters['from'] ?? '0001-01-01';

        return DB::table('ac_journal_lines as l')->join('ac_journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.party_id', $party)
            ->when(isset($filters['currency']), fn ($q) => $q->where('l.currency', $filters['currency']))
            ->when(isset($filters['to']), fn ($q) => $q->where('j.effective_on', '<=', $filters['to']))
            ->groupBy('l.currency')->orderBy('l.currency')->select('l.currency')
            ->selectRaw('SUM(CASE WHEN j.effective_on < ? THEN l.debit_minor - l.credit_minor ELSE 0 END) AS opening_minor', [$from])
            ->selectRaw('SUM(CASE WHEN j.effective_on >= ? THEN l.debit_minor ELSE 0 END) AS debit_minor', [$from])
            ->selectRaw('SUM(CASE WHEN j.effective_on >= ? THEN l.credit_minor ELSE 0 END) AS credit_minor', [$from])
            ->selectRaw('SUM(l.debit_minor - l.credit_minor) AS closing_minor')->get()
            ->map(fn ($row) => FinanceReportQuery::exact($row, ['opening_minor', 'debit_minor', 'credit_minor', 'closing_minor']))->all();
    }

    public function balances(array $filters): Builder
    {
        $balances = DB::table('ac_journal_lines as l')->join('ac_journals as j', 'j.id', '=', 'l.journal_id')
            ->join('ac_parties as p', 'p.id', '=', 'l.party_id')
            ->when(isset($filters['to']), fn ($q) => $q->where('j.effective_on', '<=', $filters['to']))
            ->when(isset($filters['currency']), fn ($q) => $q->where('l.currency', $filters['currency']))
            ->groupBy('p.id', 'p.name_fa', 'l.currency')
            ->select(['p.id as party_id', 'p.name_fa as party', 'l.currency'])
            ->selectRaw('SUM(l.debit_minor - l.credit_minor) AS balance_minor');

        $query = DB::query()->fromSub($balances, 'party_balance');
        return match ($filters['side'] ?? null) {
            'debit' => $query->where('balance_minor', '>', 0),
            'credit' => $query->where('balance_minor', '<', 0),
            default => $query->where('balance_minor', '!=', 0),
        };
    }

    public function present(object $row): array
    {
        return ['date' => JalaliDate::fromGregorian($row->effective_on)] +
            FinanceReportQuery::exact($row, ['debit_minor', 'credit_minor', 'balance_minor']);
    }
}
