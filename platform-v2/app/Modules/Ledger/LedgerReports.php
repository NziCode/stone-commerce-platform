<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Core\Domain\JalaliDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LedgerReports
{
    public function __invoke(Request $request, string $report)
    {
        abort_unless($request->user()->permits('ledger.write'), 403);
        $filters = $request->validate([
            'from' => 'nullable|string', 'to' => 'nullable|string', 'currency' => 'nullable|in:IRR,USD,EUR',
            'party_id' => 'nullable|integer|exists:ac_parties,id', 'account_id' => 'nullable|integer|exists:ac_accounts,id',
            'fund_id' => 'required_if:report,bank|nullable|integer|exists:ac_cash_accounts,id', 'format' => 'nullable|in:excel',
        ]);
        $from = isset($filters['from']) ? LedgerController::date($filters['from']) : null;
        $to = isset($filters['to']) ? LedgerController::date($filters['to']) : null;
        abort_if($from && $to && $from > $to, 422);
        if ($report === 'bank') {
            $fund = DB::table('ac_cash_accounts')->find($filters['fund_id'] ?? 0);
            abort_unless($fund, 422);
            $filters['account_id'] = $fund->ledger_account_id;
            $filters['currency'] = $fund->currency;
        }
        $query = DB::table('ac_journal_lines as l')->join('ac_journals as j', 'l.journal_id', '=', 'j.id');
        foreach (['currency', 'party_id', 'account_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where('l.'.$field, $filters[$field]);
            }
        }
        if ($report === 'party') {
            $query->whereNotNull('l.party_id');
        }
        if ($from && $report !== 'bank') {
            $query->where('j.effective_on', '>=', $from);
        }
        if ($to) {
            $query->where('j.effective_on', '<=', $to);
        }
        $lines = $query->orderBy('j.effective_on')->orderBy('l.id')->get([
            'l.id', 'l.journal_id', 'l.account_id', 'l.party_id', 'l.currency', 'l.debit_minor', 'l.credit_minor',
            'l.rial_minor', 'l.usd_minor', 'j.effective_on', 'j.number',
        ]);
        $groups = $rows = [];
        $running = $opening = '0';
        foreach ($lines as $line) {
            $row = (array) $line;
            foreach (['debit_minor', 'credit_minor', 'rial_minor', 'usd_minor'] as $field) {
                if ($row[$field] !== null) {
                    $row[$field] = (string) $row[$field];
                }
            }
            $movement = bcsub((string) $line->debit_minor, (string) $line->credit_minor);
            if ($report === 'bank') {
                $running = bcadd($running, $movement);
                if ($from && $line->effective_on < $from) {
                    $opening = $running;

                    continue;
                }
                $row['balance_minor'] = $running;
            }
            if (in_array($report, ['trial', 'party'], true)) {
                $key = $report === 'trial' ? 'account_id' : 'party_id';
                $index = $row[$key].':'.$line->currency;
                $group = $groups[$index] ?? [$key => $row[$key], 'currency' => $line->currency,
                    'debit_minor' => '0', 'credit_minor' => '0', 'balance_minor' => '0', 'usd_minor' => '0', 'missing_usd' => 0];
                $group['debit_minor'] = bcadd($group['debit_minor'], (string) $line->debit_minor);
                $group['credit_minor'] = bcadd($group['credit_minor'], (string) $line->credit_minor);
                $group['balance_minor'] = bcadd($group['balance_minor'], $movement);
                $group['usd_minor'] = bcadd($group['usd_minor'], (string) ($line->usd_minor ?? 0));
                if ($line->usd_minor === null) {
                    $group['missing_usd']++;
                }
                $groups[$index] = $group;

                continue;
            }
            $row['jalali_date'] = JalaliDate::fromGregorian($line->effective_on);
            $rows[] = $row;
        }
        $rows = $groups ? array_values($groups) : $rows;
        if (($filters['format'] ?? null) === 'excel') {
            return Workbook::download($report, $rows ? [array_keys($rows[0]), ...$rows] : []);
        }

        $result = ['rows' => $rows, 'opening_minor' => $opening, 'closing_minor' => $running];
        if ($report === 'trial') {
            $result['account_labels'] = DB::table('ac_accounts')
                ->whereIntegerInRaw('id', array_column($rows, 'account_id'))
                ->get(['id', 'code', 'name_fa'])
                ->mapWithKeys(fn ($account) => [$account->id => $account->code.' · '.$account->name_fa]);
        } elseif ($report === 'party') {
            $result['party_labels'] = DB::table('ac_parties')
                ->whereIntegerInRaw('id', array_column($rows, 'party_id'))->pluck('name_fa', 'id');
        }

        return $result;
    }
}
