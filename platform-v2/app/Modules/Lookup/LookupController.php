<?php

declare(strict_types=1);

namespace App\Modules\Lookup;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Presentation\AccountingDisplay;
use App\Modules\Core\Domain\StoneCode;
use App\Modules\Purchases\PurchaseService;
use App\Modules\Sales\SaleService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LookupController
{
    private const PERMISSIONS = [
        'party' => 'ledger.write', 'account' => 'ledger.write', 'fund' => 'ledger.write', 'period' => 'ledger.write',
        'journal-reverse' => 'ledger.reverse', 'cheque' => 'cheques.write', 'cheque-reverse' => 'ledger.reverse',
        'book' => 'cheques.write', 'category' => 'expenses.view', 'stone' => 'expenses.view', 'sale-stone' => 'sales.write',
        'purchase-line' => 'waybills.manage', 'correction-line' => 'ledger.reverse', 'waybill-reverse' => 'ledger.reverse',
        'statement-party' => 'statements.view', 'report-account' => 'reports.view', 'report-stone' => 'reports.view',
        'purchase-source' => 'purchases.write', 'sale-source' => 'sales.write', 'expense-source' => 'expenses.write',
        'advance-source' => 'sales.write', 'waybill-source' => 'waybills.manage', 'expense-cheque' => 'expenses.write',
        'purchase' => 'purchases.view', 'sale' => 'sales.view',
    ];

    private const ROLES = ['supplier' => 'فروشنده', 'customer' => 'خریدار', 'driver' => 'راننده', 'owner' => 'مالک'];

    public function __invoke(Request $request, string $kind, SourceLookup $sources)
    {
        $permission = self::PERMISSIONS[$kind] ?? null;
        abort_unless($permission, 404);
        abort_unless($request->user()->permits($permission), 403);
        $f = $request->validate([
            'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:100000',
            'type' => 'nullable|in:asset,liability,equity,revenue,expense', 'role' => 'nullable|in:supplier,customer,driver,owner',
            'currency' => 'nullable|in:IRR,EUR,USD', 'fund_kind' => 'nullable|in:cash,bank',
            'parent' => 'nullable|integer|min:1', 'party' => 'nullable|integer|min:1', 'account' => 'nullable|integer|min:1',
            'exclude' => 'nullable|integer|min:1', 'leaf' => 'nullable|boolean', 'active' => 'nullable|boolean',
            'no_fund' => 'nullable|boolean', 'root' => 'nullable|boolean', 'source' => 'nullable|in:fund,cheque,advance',
            'status' => 'nullable|in:collected,deposited,returned,cancelled,endorsed,bounced',
            'rate' => 'nullable|string|max:26',
            'selected' => 'nullable|integer|min:1',
            'excluded' => 'nullable|array|max:200', 'excluded.*' => 'integer|min:1',
            'exclude_also' => 'nullable|integer|min:1',
        ]);

        [$query, $search] = match ($kind) {
            'party', 'statement-party' => $this->parties($kind, $f),
            'account', 'report-account' => $this->accounts($kind, $f),
            'fund' => [DB::table('ac_cash_accounts as t')->select('t.id', 't.name as label', 't.currency', 't.kind as fund_kind')
                ->when(isset($f['currency']), fn ($q) => $q->where('t.currency', $f['currency']))
                ->when(isset($f['parent']), fn ($q) => $q->where('t.currency', DB::table('ac_cash_accounts')->where('id', $f['parent'])->select('currency')))
                ->when(isset($f['fund_kind']), fn ($q) => $q->where('t.kind', $f['fund_kind'])), ['t.name']],
            'period' => [DB::table('ac_fiscal_periods as t')->whereNull('t.closed_at')->select('t.id', 't.jalali_year as label'), ['t.jalali_year']],
            'category' => [DB::table('ac_expense_categories as t')->select('t.id', 't.label')
                ->when(! empty($f['active']), fn ($q) => $q->where('t.is_active', true)
                    ->whereNotExists(fn ($p) => $p->from('ac_expense_categories as parent')->whereColumn('parent.id', 't.parent_id')->where('parent.is_active', false)))
                ->when(! empty($f['root']), fn ($q) => $q->whereNull('t.parent_id')), ['t.label']],
            'stone', 'sale-stone', 'report-stone' => $this->stones($kind, $f),
            'purchase-line', 'correction-line' => $this->purchaseLines($kind, $f),
            'book' => [DB::table('ac_chequebooks as t')->join('ac_cash_accounts as f', 'f.id', '=', 't.cash_account_id')
                ->select('t.id', 't.label', 'f.name as party', 'f.currency', 't.first_number', 't.last_number')
                ->when(isset($f['currency']), fn ($q) => $q->where('f.currency', $f['currency'])), ['t.label', 'f.name']],
            'cheque', 'cheque-reverse' => $this->cheques($kind, $f),
            'journal-reverse' => [DB::table('ac_journals as t')->select('t.id', 't.memo as label', 't.number', 't.effective_on as date', 't.source_type')
                ->whereIn('t.source_type', ['journal', 'receipt', 'payment', 'transfer'])
                ->whereNotExists(fn ($q) => $q->from('ac_journals as r')->whereColumn('r.reverse_of_id', 't.id')), ['t.number', 't.memo']],
            'waybill-reverse' => $sources->reversibleWaybills(),
            'purchase', 'sale' => $sources->invoices($kind, $f),
            default => $sources->query($kind, $f),
        };

        $excluded = array_filter([$f['exclude'] ?? null, $f['exclude_also'] ?? null, ...($f['excluded'] ?? [])]);
        if ($excluded) {
            $query->whereNotIn('t.id', $excluded);
        }
        if (isset($f['selected'])) {
            $query->where('t.id', $f['selected']);
        }
        if (isset($f['q'])) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], StoneCode::normalize($f['q']) ?? '').'%';
            $query->where(function (Builder $where) use ($search, $like): void {
                foreach ($search as $column) {
                    $where->orWhereRaw("LOWER(COALESCE($column, '')) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }
        $rows = $query->orderByDesc('t.id')->simplePaginate(15);
        $items = $rows->getCollection()->map(fn ($row) => $this->display($row, $kind));

        return ['items' => $items, 'has_more' => $rows->hasMorePages()];
    }

    private function parties(string $kind, array $f): array
    {
        $query = DB::table('ac_parties as t')->select('t.id', 't.name_fa as label', 't.party_code as code');
        if ($kind === 'party' && (! empty($f['active']) || isset($f['role']))) {
            $query->whereNull('t.deleted_at')->where('t.is_active', true);
        }
        if (isset($f['role'])) {
            $query->whereExists(fn ($r) => $r->from('ac_party_roles as r')->whereColumn('r.party_id', 't.id')->where('r.role_code', $f['role']));
        }

        return [$query, ['t.name_fa', 't.name_en', 't.party_code']];
    }

    private function accounts(string $kind, array $f): array
    {
        $query = DB::table('ac_accounts as t')->select('t.id', 't.name_fa as label', 't.code');
        if ($kind === 'account' && ! empty($f['active'])) {
            $query->where('t.active', true);
        }
        if (! empty($f['leaf'])) {
            $query->whereNotExists(fn ($q) => $q->from('ac_accounts as a')->whereColumn('a.parent_id', 't.id'));
        }
        if (! empty($f['no_fund'])) {
            $query->whereNotExists(fn ($q) => $q->from('ac_cash_accounts as a')->whereColumn('a.ledger_account_id', 't.id'));
        }
        if (isset($f['type'])) {
            $query->where('t.type', $f['type']);
        }

        return [$query, ['t.name_fa', 't.name_en', 't.code']];
    }

    private function stones(string $kind, array $f): array
    {
        $query = DB::table('products as t')->leftJoin('ac_purchase_lines as l', 'l.product_id', '=', 't.id')
            ->select('t.id', 't.name_fa as label', 'l.stone_code as code');
        if ($kind === 'sale-stone') {
            $query->join('ac_purchase_invoices as i', 'i.id', '=', 'l.invoice_id')
                ->where('i.status', 'posted')->whereIn('t.status', ['available', 'unpublished'])->where('t.weighbridge_weight_grams', '>', 0)
                ->when(isset($f['account']), fn ($q) => $q->where('i.inventory_account_id', $f['account']));
        }

        return [$query, ['l.stone_code', 't.name_fa', 't.name_en']];
    }

    private function purchaseLines(string $kind, array $f): array
    {
        $query = DB::table('ac_purchase_lines as t')->join('ac_purchase_invoices as i', 'i.id', '=', 't.invoice_id')
            ->join('ac_parties as p', 'p.id', '=', 'i.supplier_id')
            ->select('t.id', 't.name_fa as label', 't.stone_code as code', 'i.invoice_date as date', 'p.name_fa as party', 't.freight_irr as amount')
            ->whereNotExists(fn ($q) => $q->from('ac_waybill_lines as w')->whereColumn('w.active_purchase_line_id', 't.id'))
            ->when(isset($f['account']), fn ($q) => $q->where('i.freight_account_id', '!=', $f['account']));
        if ($kind === 'correction-line') {
            $query->where('i.status', 'posted')->whereIn('t.product_id', DB::table('products')->whereIn('status', ['available', 'unpublished'])->select('id'));
        } else {
            $query->whereIn('i.status', ['draft', 'posted'])->where('t.freight_irr', '>', 0);
        }

        return [$query, ['t.name_fa', 't.stone_code', 'p.name_fa']];
    }

    private function cheques(string $kind, array $f): array
    {
        $query = DB::table('ac_cheques as t')->join('ac_parties as p', 'p.id', '=', 't.party_id')
            ->select('t.id', 't.cheque_number as number', 't.bank_name as label', 'p.name_fa as party',
                't.due_on as date', 't.amount_minor as amount', 't.currency_code as currency');
        if ($kind === 'cheque-reverse') {
            $query->where('t.status', 'collected');
        } else {
            $query->whereIn('t.status', ['registered', 'deposited']);
            if (in_array($f['status'] ?? null, ['deposited', 'endorsed'], true)) {
                $query->where('t.direction', 'received')->where('t.status', 'registered');
            }
        }

        return [$query, ['t.cheque_number', 't.bank_name', 'p.name_fa']];
    }

    private function display(object $row, string $kind): array
    {
        if ($kind === 'purchase' || $kind === 'sale') {
            $detail = $kind === 'purchase' ? app(PurchaseService::class)->detail($row->id) : app(SaleService::class)->detail($row->id);
            $row->amount = $detail['outstanding_minor'];
            $row->label = match ($row->status) {
                'posted' => 'ثبت‌شده', 'reversed' => 'معکوس‌شده', 'proforma' => 'پیش‌فاکتور', default => 'پیش‌نویس',
            };
        }
        $parts = [$row->code ?? null, $row->label ?? null, $row->number ?? null,
            isset($row->date) ? AccountingDisplay::date(JalaliDate::fromGregorian($row->date)) : null, $row->party ?? null];
        if (in_array($kind, ['party', 'statement-party'], true)) {
            $roles = DB::table('ac_party_roles')->where('party_id', $row->id)->orderBy('role_code')->pluck('role_code')
                ->map(fn ($role) => self::ROLES[$role] ?? null)->filter()->implode('، ');
            $parts[] = $roles;
        }
        if (isset($row->amount)) {
            $currency = $row->currency ?? 'IRR';
            $parts[] = AccountingDisplay::money((string) $row->amount, $currency).' '.AccountingDisplay::CURRENCIES[$currency];
        }
        if (isset($row->first_number)) {
            $parts[] = $row->first_number.' تا '.$row->last_number;
        }
        if (isset($row->fund_kind)) {
            $parts[] = ($row->fund_kind === 'bank' ? 'بانک' : 'صندوق').' · '.AccountingDisplay::CURRENCIES[$row->currency];
        }

        return ['id' => (string) $row->id, 'label' => implode(' · ', array_filter($parts, fn ($v) => $v !== null && $v !== ''))]
            + (isset($row->fund_kind) ? ['currency' => $row->currency] : []);
    }
}
