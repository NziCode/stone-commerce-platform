<?php

declare(strict_types=1);

namespace App\Modules\Expenses;

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\StoneCode;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Ledger\Ledger;
use App\Modules\Ledger\LedgerController;
use App\Modules\Ledger\PayableCapacity;
use Closure;
use App\Modules\Lookup\SearchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExpenseController
{
    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public function categories(Request $r)
    {
        $this->allow($r, 'expenses.view');

        return ['rows' => DB::table('ac_expense_categories')->orderBy('id')->get()];
    }

    public function category(Request $r, ?int $id = null)
    {
        $actor = $this->allow($r, 'expenses.write');
        $data = $r->validate(['label' => 'required|string|max:150', 'parent_id' => 'nullable|integer|exists:ac_expense_categories,id', 'is_active' => 'required|boolean']);
        $data['parent_id'] ??= null;

        return $this->ledger->write(function () use ($id, $actor, $data) {
            $before = $id ? DB::table('ac_expense_categories')->find($id) : null;
            abort_if($id && ! $before, 404);
            if ($data['parent_id']) {
                $parent = DB::table('ac_expense_categories')->find($data['parent_id']);
                abort_unless($parent && $parent->parent_id === null && $parent->id != $id, 422);
                abort_if($id && DB::table('ac_expense_categories')->where('parent_id', $id)->exists(), 422);
            }
            if ($id) {
                DB::table('ac_expense_categories')->where('id', $id)->update($data);
            } else {
                $id = DB::table('ac_expense_categories')->insertGetId($data);
            }
            $this->audit->record($actor, 'expense_category', $id, 'save', $before ? (array) $before : null, $data);

            return ['id' => $id];
        });
    }

    public function index(Request $r)
    {
        $this->allow($r, 'expenses.view');
        $data = $r->validate(['from' => 'nullable|string', 'to' => 'nullable|string', 'category_id' => 'nullable|integer', 'product_id' => 'nullable|integer']);
        $code = StoneCode::filter($r);
        $q = DB::table('ac_expenses')->when($code !== null, fn ($query) => $query->whereIn('product_id',
            DB::table('ac_purchase_lines')->where('stone_code', $code)->select('product_id')));
        SearchController::filter($q, $r, 'expenses');
        $from = ! empty($data['from']) ? LedgerController::date($data['from']) : null;
        $to = ! empty($data['to']) ? LedgerController::date($data['to']) : null;
        abort_if($from && $to && $from > $to, 422);
        if ($from) {
            $q->where('document_date', '>=', $from);
        }
        if ($to) {
            $q->where('document_date', '<=', $to);
        }
        foreach (['category_id', 'product_id'] as $name) {
            if (isset($data[$name])) {
                $q->where($name, $data[$name]);
            }
        }
        $totals = (clone $q)->whereNull('reversal_id')->selectRaw('currency_code, SUM(amount_minor) AS total_minor')
            ->groupBy('currency_code')->get()->map(fn ($row) => ['currency_code' => $row->currency_code, 'total_minor' => (string) $row->total_minor]);

        $q->select('ac_expenses.*')->addSelect(['stone_code' => DB::table('ac_purchase_lines')
            ->whereColumn('product_id', 'ac_expenses.product_id')->select('stone_code')->limit(1), 'party_name' => DB::table('ac_parties')->select('name_fa')
            ->whereColumn('id', 'ac_expenses.party_id')]);

        return ['totals' => $totals, 'page' => $q->orderByDesc('id')->paginate(in_array($r->integer('per_page'), [25, 50, 100], true) ? $r->integer('per_page') : 30)->through(fn ($row) => $this->display($row))];
    }

    public function show(Request $r, int $id)
    {
        $this->allow($r, 'expenses.view');
        $row = $this->find($id);
        $row->stone_code = $row->product_id === null ? null : DB::table('ac_purchase_lines')->where('product_id', $row->product_id)->value('stone_code');

        return $this->display($row) + ['outstanding_minor' => $this->outstanding($row)];
    }

    public function post(Request $r)
    {
        $actor = $this->allow($r, 'expenses.write');
        $data = $r->validate([
            'date' => 'required|string', 'category_id' => 'required|integer|exists:ac_expense_categories,id',
            'expense_account_id' => 'required|integer|exists:ac_accounts,id',
            'funding' => 'required|in:cash,bank,cheque,payable',
            'fund_id' => 'required_if:funding,cash,bank|prohibited_unless:funding,cash,bank|integer|exists:ac_cash_accounts,id',
            'payable_account_id' => 'required_if:funding,cheque,payable|prohibited_unless:funding,cheque,payable|integer|exists:ac_accounts,id',
            'party_id' => 'required_if:funding,cheque,payable|nullable|integer|exists:ac_parties,id',
            'cheque_id' => 'required_if:funding,cheque|prohibited_unless:funding,cheque|integer|exists:ac_cheques,id',
            'product_id' => 'nullable|integer|exists:products,id', 'warehouse_reference' => 'nullable|string|max:100',
            'description' => 'required|string|max:500', 'currency_code' => 'required|in:IRR,USD,EUR',
            'amount_minor' => 'required|integer|min:1', 'rial_rate' => 'required|string|max:26',
        ]);
        $data['document_date'] = LedgerController::date($data['date']);
        unset($data['date']);
        $id = $this->command($r, $actor, ['post', $data], function () use ($actor, $data) {
            $category = DB::table('ac_expense_categories')->find($data['category_id']);
            abort_unless($category && $category->is_active && (! $category->parent_id ||
                DB::table('ac_expense_categories')->where('id', $category->parent_id)->where('is_active', true)->exists()), 422);
            abort_unless(DB::table('ac_accounts')->where('id', $data['expense_account_id'])->where('type', 'expense')->exists(), 422);
            $fund = isset($data['fund_id']) ? DB::table('ac_cash_accounts')->find($data['fund_id']) : null;
            if ($fund) {
                abort_unless($fund->kind === $data['funding'] && $fund->currency === $data['currency_code'], 422);
            } else {
                abort_unless(DB::table('ac_accounts')->where('id', $data['payable_account_id'])->where('type', 'liability')->exists(), 422);
            }
            $values = $data;
            unset($values['cheque_id']);
            $id = DB::table('ac_expenses')->insertGetId($values);
            $currency = $data['currency_code'];
            try {
                new ExchangeRate($currency, $data['rial_rate']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['rial_rate' => $exception->getMessage()]);
            }
            $amount = (int) $data['amount_minor'];
            $party = isset($data['party_id']) ? (int) $data['party_id'] : null;
            $journal = $this->ledger->post($actor, $data['document_date'], [
                Ledger::line((int) $data['expense_account_id'], $currency, $amount, true),
                Ledger::line((int) ($fund?->ledger_account_id ?? $data['payable_account_id']), $currency, $amount, false, $party),
            ], [$currency => $data['rial_rate']], 'expense', $id);
            DB::table('ac_expenses')->where('id', $id)->update(['journal_id' => $journal]);
            if (isset($data['cheque_id'])) {
                $this->attach($this->find($id), 'cheque', (int) $data['cheque_id'], $amount);
            }
            $this->audit->record($actor, 'expense', $id, 'post', null, ['journal_id' => $journal]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function settle(Request $r, int $id)
    {
        $actor = $this->allow($r, 'expenses.write');
        $data = $r->validate(['kind' => 'required|in:fund,cheque', 'source_id' => 'required|integer|min:1', 'amount_minor' => 'required|integer|min:1']);
        $allocation = $this->command($r, $actor, ['settle', $id, $data], function () use ($actor, $id, $data) {
            $allocation = $this->attach($this->find($id), $data['kind'], (int) $data['source_id'], (int) $data['amount_minor']);
            $this->audit->record($actor, 'expense', $id, 'settle', null, ['allocation_id' => $allocation]);

            return $allocation;
        });

        return response()->json(['id' => $allocation], 201);
    }

    public function reverse(Request $r, int $id)
    {
        $actor = $this->allow($r, 'ledger.reverse');
        $date = LedgerController::date($r->validate(['date' => 'required|string'])['date']);

        return ['id' => $this->command($r, $actor, ['reverse', $id, $date], function () use ($actor, $id, $date) {
            $row = $this->find($id);
            abort_if($row->reversal_id || ($row->payable_account_id && $this->outstanding($row) !== (string) $row->amount_minor), 409);
            $journal = $this->ledger->reverse($actor, $row->journal_id, $date, 'expense');
            DB::table('ac_expenses')->where('id', $id)->update(['reversal_id' => $journal]);
            $this->audit->record($actor, 'expense', $id, 'reverse', null, ['journal_id' => $journal]);

            return $journal;
        })];
    }

    private function attach(object $row, string $kind, int $source, int $amount): int
    {
        abort_unless($row->payable_account_id && ! $row->reversal_id, 409);
        $column = $kind === 'fund' ? 'fund_document_id' : 'cheque_id';
        if ($kind === 'fund') {
            $fund = DB::table('ac_fund_documents')->find($source);
            abort_unless($fund && $fund->kind === 'payment' && ! DB::table('ac_journals')->where('reverse_of_id', $fund->journal_id)->exists(), 422);
            $journal = $fund->journal_id;
        } else {
            $cheque = DB::table('ac_cheques')->find($source);
            abort_unless($cheque && $cheque->direction === 'issued' && in_array($cheque->status, ['registered', 'collected'], true), 422);
            $journal = DB::table('ac_cheque_events')->where('cheque_id', $source)->where('event_no', 1)->value('journal_id');
        }
        $line = DB::table('ac_journal_lines')->where('journal_id', $journal)->where('account_id', $row->payable_account_id)
            ->where('party_id', $row->party_id)->where('currency', $row->currency_code)->where('debit_minor', '>', 0)->first();
        abort_unless($line && bccomp($line->rial_rate, $row->rial_rate, 10) === 0, 422);
        $used = PayableCapacity::used($column, $source);
        abort_if(bccomp(bcadd($used, (string) $amount), (string) $line->debit_minor) > 0 || bccomp((string) $amount, $this->outstanding($row)) > 0, 409);

        return DB::table('ac_expense_settlements')->insertGetId(['expense_id' => $row->id, $column => $source, 'amount_minor' => $amount]);
    }

    private function outstanding(object $row): string
    {
        if (! $row->payable_account_id || $row->reversal_id) {
            return '0';
        }
        $allocated = DB::table('ac_expense_settlements as s')->leftJoin('ac_fund_documents as f', 'f.id', '=', 's.fund_document_id')
            ->leftJoin('ac_journals as r', 'r.reverse_of_id', '=', 'f.journal_id')
            ->leftJoin('ac_cheques as c', 'c.id', '=', 's.cheque_id')->where('s.expense_id', $row->id)
            ->where(fn ($q) => $q->where(fn ($p) => $p->whereNotNull('s.fund_document_id')->whereNull('r.id'))
                ->orWhereIn('c.status', ['registered', 'collected']))->sum('s.amount_minor');

        return bcsub((string) $row->amount_minor, (string) $allocated);
    }

    private function command(Request $r, int $actor, array $input, Closure $operation): int
    {
        $key = $r->header('Idempotency-Key', '');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/', $key), 422);

        return $this->ledger->write(function () use ($actor, $key, $input, $operation) {
            $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $record = DB::table('ac_expense_commands')->where('actor_id', $actor)->where('request_key', $key)->first();
            if ($record) {
                abort_unless(hash_equals($record->fingerprint, $hash), 409);

                return (int) $record->result_id;
            }
            $id = $operation();
            DB::table('ac_expense_commands')->insert(['actor_id' => $actor, 'request_key' => $key, 'fingerprint' => $hash, 'result_id' => $id]);

            return $id;
        });
    }

    private function allow(Request $r, string $permission): int
    {
        abort_unless($r->user()->permits($permission), 403);

        return $r->user()->id;
    }

    private function find(int $id): object
    {
        $row = DB::table('ac_expenses')->find($id);
        abort_unless($row, 404);

        return $row;
    }

    private function display(object $row): array
    {
        return array_replace((array) $row, ['amount_minor' => (string) $row->amount_minor, 'jalali_date' => JalaliDate::fromGregorian($row->document_date)]);
    }
}
