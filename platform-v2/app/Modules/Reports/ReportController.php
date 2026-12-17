<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Ledger\LedgerController;
use App\Modules\Ledger\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReportController
{
    private const STATEMENT_COLUMNS = [
        'date' => 'تاریخ شمسی', 'journal_id' => 'شناسه سند', 'number' => 'شماره سند', 'account' => 'حساب',
        'currency' => 'ارز', 'debit_minor' => 'بدهکار', 'credit_minor' => 'بستانکار', 'balance_minor' => 'مانده',
    ];

    private const BALANCE_COLUMNS = [
        'party_id' => 'شناسه طرف', 'party' => 'طرف‌حساب', 'currency' => 'ارز', 'balance_minor' => 'مانده',
    ];

    private const STATEMENT_TOTALS = [
        'currency' => 'ارز', 'opening_minor' => 'آغاز', 'debit_minor' => 'گردش بدهکار',
        'credit_minor' => 'گردش بستانکار', 'closing_minor' => 'پایان',
    ];

    public function __construct(private StatementQuery $statements, private FinanceReportQuery $reports) {}

    public function parties(Request $request)
    {
        $this->allow($request, 'statements.view');
        $search = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? null;

        return DB::table('ac_parties')->select('id', 'name_fa')
            ->when($search !== null, fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name_fa', 'like', '%'.$search.'%')
                ->when(ctype_digit($search), fn ($lookup) => $lookup->orWhere('id', $search))))
            ->orderBy('name_fa')->orderBy('id')->paginate(30);
    }

    public function statement(Request $request, int $partyId)
    {
        $this->allow($request, 'statements.view');
        $filters = $this->filters($request, ['format' => 'nullable|in:excel,print']);
        $party = DB::table('ac_parties')->find($partyId, ['id', 'name_fa']);
        abort_unless($party, 404);

        return DB::transaction(function () use ($filters, $partyId, $party) {
            $totals = $this->statements->totals($partyId, $filters);
            $query = $this->statements->movements($partyId, $filters);
            if (! isset($filters['format'])) {
                return ['party' => $party, 'totals' => $totals,
                    'page' => $query->paginate(30)->through($this->statements->present(...))];
            }

            return $this->export('party-statement', 'صورتحساب '.$party->name_fa, $filters, $totals,
                self::STATEMENT_TOTALS, self::STATEMENT_COLUMNS, $query->cursor()->map($this->statements->present(...)));
        });
    }

    public function balances(Request $request)
    {
        $this->allow($request, 'statements.view');
        $filters = $this->filters($request, ['side' => 'nullable|in:debit,credit', 'format' => 'nullable|in:excel,print']);

        return DB::transaction(function () use ($filters) {
            $query = $this->statements->balances($filters);
            if (! isset($filters['format'])) {
                return $this->reports->table($query, ['balance_minor'], ['currency'], ['currency', 'party_id']);
            }
            $totals = DB::query()->fromSub(clone $query, 'party_balance')->groupBy('currency')->orderBy('currency')
                ->select('currency')->selectRaw('SUM(balance_minor) AS balance_minor')->get()
                ->map(fn ($row) => FinanceReportQuery::exact($row, ['balance_minor']))->all();
            $title = match ($filters['side'] ?? null) {
                'debit' => 'فهرست بدهکاران',
                'credit' => 'فهرست بستانکاران',
                default => 'مانده بدهکاران و بستانکاران',
            };

            return $this->export('party-balances', $title, $filters, $totals,
                ['currency' => 'ارز', 'balance_minor' => 'مانده'], self::BALANCE_COLUMNS,
                $query->orderBy('currency')->orderBy('party_id')->cursor()
                    ->map(fn ($row) => FinanceReportQuery::exact($row, ['balance_minor'])));
        });
    }

    public function report(Request $request, string $report)
    {
        $this->allow($request, 'reports.view');
        $extra = match ($report) {
            'liquidity', 'cash-flow', 'receivables', 'payables' => ['account_id' => 'nullable|integer|exists:ac_accounts,id'],
            'upcoming-cheques' => ['direction' => 'nullable|in:issued,received'],
            'profit-stone', 'inventory', 'weight-differences' => ['product_id' => 'nullable|integer|exists:products,id'],
            default => [],
        };
        $filters = $this->filters($request, $extra);
        if (in_array($report, ['profit-monthly', 'profit-yearly', 'profit-stone', 'inventory', 'weight-differences'], true)) {
            abort_if(isset($filters['currency']) && $filters['currency'] !== 'IRR', 422);
            unset($filters['currency']);
        }

        return DB::transaction(fn () => $this->reports->run($report, $filters));
    }

    private function export(string $file, string $title, array $filters, array $totals, array $totalColumns, array $columns, iterable $rows)
    {
        $metadata = [
            'از' => isset($filters['from']) ? JalaliDate::fromGregorian($filters['from']) : 'ابتدا',
            'تا' => isset($filters['to']) ? JalaliDate::fromGregorian($filters['to']) : 'تمام ثبت‌ها',
            'ارز' => $filters['currency'] ?? 'همه',
        ];
        if ($filters['format'] === 'excel') {
            $line = fn ($row, $keys) => array_map(fn ($key) => $row[$key] ?? '', array_keys($keys));
            $workbookRows = [[$title], array_keys($metadata), array_values($metadata), $totalColumns];
            foreach ($totals as $row) {
                $workbookRows[] = $line($row, $totalColumns);
            }
            $workbookRows[] = $columns;
            foreach ($rows as $row) {
                $workbookRows[] = $line($row, $columns);
            }

            return Workbook::download($file, $workbookRows);
        }

        return response()->view('finance-print', [
            'title' => $title, 'metadata' => $metadata, 'totals' => $totals,
            'totalColumns' => $totalColumns, 'columns' => $columns, 'rows' => iterator_to_array($rows, false),
        ])->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    }

    private function filters(Request $request, array $extra): array
    {
        $filters = $request->validate($extra + [
            'from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10',
            'currency' => 'nullable|in:IRR,USD,EUR', 'page' => 'nullable|integer|min:1|max:100000',
        ]);
        foreach (['from', 'to'] as $date) {
            if (isset($filters[$date])) {
                $filters[$date] = LedgerController::date($filters[$date]);
            }
        }
        abort_if(isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to'], 422);

        return $filters;
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user()->permits($permission), 403);
    }
}
