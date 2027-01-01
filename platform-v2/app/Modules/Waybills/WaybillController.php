<?php

declare(strict_types=1);

namespace App\Modules\Waybills;

use App\Modules\Core\Domain\StoneCode;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Ledger\Ledger;
use App\Modules\Ledger\LedgerController;
use App\Modules\Ledger\PayableCapacity;
use Closure;
use App\Modules\Lookup\SearchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WaybillController
{
    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public function register(Request $request)
    {
        $actor = $this->allow($request);

        return $this->registerBill($request, $actor, false);
    }

    public function approvedRegistration(Request $request)
    {
        abort_unless($request->user()->permits('ledger.reverse'), 403);

        return $this->registerBill($request, $request->user()->id, true);
    }

    private function registerBill(Request $request, int $actor, bool $approved)
    {
        $data = $request->validate([
            'number' => 'required|string|max:50', 'date' => 'required|string', 'driver_id' => 'required|integer|exists:ac_parties,id',
            'plate' => 'required|string|max:32', 'origin' => 'required|string|max:150', 'destination' => 'required|string|max:150',
            'notes' => 'nullable|string|max:500', 'payable_account_id' => 'required|integer|exists:ac_accounts,id',
            'advance_irr' => 'required|integer|min:0', 'advance_fund_id' => 'nullable|integer|exists:ac_cash_accounts,id',
            'lines' => 'required|array|min:1|max:50', 'lines.*' => 'array:purchase_line_id,weight_grams,freight_irr,freight_per_ton_irr',
            'lines.*.purchase_line_id' => 'required|integer|distinct|exists:ac_purchase_lines,id',
            'lines.*.weight_grams' => 'required|integer|min:1|max:999999999999999',
            'lines.*.freight_irr' => 'required_without:lines.*.freight_per_ton_irr|prohibits:lines.*.freight_per_ton_irr|integer|min:1',
            'lines.*.freight_per_ton_irr' => 'required_without:lines.*.freight_irr|integer|min:1',
        ]);
        $data['transport_on'] = LedgerController::date($data['date']);
        unset($data['date']);
        $id = $this->command($request, $actor, ['register', $data, $approved], function () use ($data, $actor, $approved) {
            abort_unless(DB::table('ac_parties')->where('id', $data['driver_id'])->where('is_active', true)->whereNull('deleted_at')->exists()
                && DB::table('ac_party_roles')->where('party_id', $data['driver_id'])->where('role_code', 'driver')->exists(), 422);
            abort_unless(DB::table('ac_accounts')->where('id', $data['payable_account_id'])->where('type', 'liability')->exists(), 422);
            $rows = $posting = $correction = [];
            $total = '0';
            $input = collect($data['lines'])->sortBy('purchase_line_id');
            foreach ($input as $line) {
                $line['freight_irr'] ??= bcadd(bcdiv(bcmul((string) $line['weight_grams'], (string) $line['freight_per_ton_irr']), '1000000', 6), '0.5', 0);
                $total = bcadd($total, (string) $line['freight_irr']);
                abort_unless(bccomp($total, (string) PHP_INT_MAX) <= 0 && bccomp((string) $line['freight_irr'], '0') > 0, 422);
                $purchase = DB::table('ac_purchase_lines as l')->join('ac_purchase_invoices as i', 'i.id', '=', 'l.invoice_id')
                    ->where('l.id', $line['purchase_line_id'])->first(['l.freight_irr', 'l.landed_irr', 'l.product_id', 'i.status', 'i.invoice_date', 'i.freight_account_id', 'i.inventory_account_id']);
                abort_unless($purchase && in_array($purchase->status, ['draft', 'posted'], true), 409);
                $difference = (int) $line['freight_irr'] - $purchase->freight_irr;
                if ($difference) {
                    abort_unless($approved && $purchase->status === 'posted' && $data['transport_on'] >= $purchase->invoice_date
                        && DB::table('products')->where('id', $purchase->product_id)->whereIn('status', ['available', 'unpublished'])->exists()
                        && bccomp(bcadd((string) $purchase->landed_irr, (string) $difference), (string) PHP_INT_MAX) <= 0, 409);
                    $correction[] = Ledger::line($purchase->inventory_account_id, 'IRR', abs($difference), $difference > 0);
                    $correction[] = Ledger::line($purchase->freight_account_id, 'IRR', abs($difference), $difference < 0);
                    $line['cost_adjustment_irr'] = $difference;
                }
                abort_if($purchase->freight_account_id == $data['payable_account_id'], 422);
                $posting[] = Ledger::line($purchase->freight_account_id, 'IRR', (int) $line['freight_irr'], true);
                $rows[] = $line + ['active_purchase_line_id' => $line['purchase_line_id']];
            }
            $advance = (int) $data['advance_irr'];
            abort_if(bccomp((string) $advance, $total) > 0, 409);
            $posting[] = Ledger::line((int) $data['payable_account_id'], 'IRR', (int) $total, false, (int) $data['driver_id']);
            if ($advance) {
                $fund = DB::table('ac_cash_accounts')->find($data['advance_fund_id'] ?? 0);
                abort_unless($fund && $fund->currency === 'IRR', 422);
                $posting[] = Ledger::line((int) $data['payable_account_id'], 'IRR', $advance, true, (int) $data['driver_id']);
                $posting[] = Ledger::line($fund->ledger_account_id, 'IRR', $advance, false);
            } else {
                abort_if(isset($data['advance_fund_id']), 422);
            }
            unset($data['lines']);
            $id = DB::table('ac_waybills')->insertGetId($data + ['freight_irr' => $total]);
            foreach ($rows as $line) {
                DB::table('ac_waybill_lines')->insert($line + ['waybill_id' => $id]);
            }
            $journal = $this->ledger->post($actor, $data['transport_on'], $posting, [], 'waybill', $id);
            DB::table('ac_waybills')->where('id', $id)->update(['journal_id' => $journal]);
            if ($correction) {
                $linked = $this->ledger->post($actor, $data['transport_on'], $correction, [], 'waybill', $id);
                DB::table('ac_waybills')->where('id', $id)->update(['correction_journal_id' => $linked]);
                $this->audit->record($actor, 'waybill', $id, 'approve_freight_correction', null, ['journal_id' => $linked]);
            }
            $this->audit->record($actor, 'waybill', $id, 'register', null, ['journal_id' => $journal]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function index(Request $request)
    {
        $this->allow($request);
        $query = DB::table('ac_waybills');
        SearchController::filter($query, $request, 'waybills');
        $code = StoneCode::filter($request);
        if ($code !== null) {
            $query->whereIn('id', DB::table('ac_waybill_lines as w')->join('ac_purchase_lines as p', 'p.id', '=', 'w.purchase_line_id')
                ->where('p.stone_code', $code)->select('w.waybill_id'));
        }
        $data = $request->validate(['driver_id' => 'nullable|integer|min:1', 'unpaid' => 'nullable|boolean']);
        if (isset($data['driver_id'])) {
            $query->where('driver_id', (int) $data['driver_id']);
        }
        $rows = $query->orderByDesc('id')->get()->map(fn ($row) => $this->summary($row));
        if (! empty($data['unpaid'])) {
            $rows = $rows->filter(fn ($row) => bccomp($row['outstanding_irr'], '0') > 0)->values();
        }

        $names = DB::table('ac_parties')->whereIn('id', $rows->pluck('driver_id')->unique())->pluck('name_fa', 'id');
        $rows = $rows->map(fn ($row) => $row + ['driver_name' => $names[$row['driver_id']] ?? null]);
        $driver = isset($data['driver_id']) ? DB::table('ac_parties')->find($data['driver_id'], ['id', 'name_fa', 'name_en']) : null;
        $advances = [];
        if ($driver && config('waybills.driver_advance_account_id')) {
            $advances = DB::table('ac_journal_lines as l')->join('ac_journals as j', 'j.id', '=', 'l.journal_id')
                ->where('l.account_id', (int) config('waybills.driver_advance_account_id'))->where('l.party_id', $driver->id)
                ->where('l.currency', 'IRR')->orderBy('j.effective_on')->orderBy('l.id')
                ->get(['j.id as journal_id', 'j.source_type', 'j.effective_on', 'l.rial_minor'])->map(fn ($line) => [
                    'journal_id' => $line->journal_id, 'source_type' => $line->source_type,
                    'jalali_date' => JalaliDate::fromGregorian($line->effective_on), 'amount_irr' => (string) $line->rial_minor,
                ])->all();
        }

        return ['rows' => $rows, 'driver' => $driver, 'advance_movements' => $advances,
            'advance_balance_irr' => array_reduce($advances, fn ($sum, $row) => bcadd($sum, $row['amount_irr']), '0'),
            'drivers' => $rows->groupBy('driver_id')->map(fn ($group, $driver) => [
                'driver_id' => $driver, 'driver_name' => $group->first()['driver_name'], 'outstanding_irr' => $group->reduce(fn ($sum, $row) => bcadd($sum, $row['outstanding_irr']), '0'),
            ])->values()];
    }

    public function show(Request $request, int $id)
    {
        $this->allow($request);
        $row = $this->find($id);

        return $this->summary($row) + [
            'driver_name' => DB::table('ac_parties')->where('id', $row->driver_id)->value('name_fa'),
            'lines' => DB::table('ac_waybill_lines as w')->join('ac_purchase_lines as p', 'p.id', '=', 'w.purchase_line_id')
                ->where('w.waybill_id', $id)->get(['w.*', 'p.name_fa', 'p.product_id', 'p.stone_code']),
            'settlements' => $this->settlements($id),
        ];
    }

    public function advance(Request $request)
    {
        $actor = $this->allow($request);
        $data = $request->validate(['driver_id' => 'required|integer|exists:ac_parties,id', 'fund_id' => 'required|integer|exists:ac_cash_accounts,id',
            'date' => 'required|string', 'amount_irr' => 'required|integer|min:1']);
        $data['date'] = LedgerController::date($data['date']);
        $id = $this->command($request, $actor, ['advance', $data], function () use ($data, $actor) {
            $fund = DB::table('ac_cash_accounts')->find($data['fund_id']);
            $account = $this->advanceAccount();
            $driver = (int) $data['driver_id'];
            abort_unless($fund && $fund->currency === 'IRR' && DB::table('ac_party_roles')
                ->where('party_id', $driver)->where('role_code', 'driver')->exists(), 422);
            $amount = (int) $data['amount_irr'];
            $journal = $this->ledger->post($actor, $data['date'], [
                Ledger::line($account, 'IRR', $amount, true, $driver),
                Ledger::line($fund->ledger_account_id, 'IRR', $amount, false),
            ], [], 'payment');
            $id = DB::table('ac_fund_documents')->insertGetId(['kind' => 'payment', 'journal_id' => $journal]);
            $this->audit->record($actor, 'driver_advance', $id, 'post', null, ['journal_id' => $journal]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    private function advanceAccount(): int
    {
        $account = (int) config('waybills.driver_advance_account_id');
        abort_unless(DB::table('ac_accounts')->where('id', $account)->where('type', 'asset')->exists()
            && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $account)->exists(), 422);

        return $account;
    }

    public function settle(Request $request, int $id)
    {
        $actor = $this->allow($request);
        $data = $request->validate(['kind' => 'required|in:fund,cheque,advance', 'source_id' => 'required|integer|min:1', 'amount_irr' => 'required|integer|min:1', 'date' => 'required_if:kind,advance|nullable|string']);
        $settlement = $this->command($request, $actor, ['settle', $id, $data], function () use ($actor, $id, $data) {
            $bill = $this->find($id);
            $amount = $data['amount_irr'];
            abort_if($bill->reversal_id || bccomp((string) $amount, $this->balance($bill)) > 0, 409);
            $source = (int) $data['source_id'];
            $column = $data['kind'] === 'cheque' ? 'cheque_id' : 'fund_document_id';
            if ($column === 'fund_document_id') {
                $doc = DB::table('ac_fund_documents')->find($source);
                abort_unless($doc && $doc->kind === 'payment' && ! DB::table('ac_journals')->where('reverse_of_id', $doc->journal_id)->exists(), 422);
                $journal = $doc->journal_id;
            } else {
                $doc = DB::table('ac_cheques')->find($source);
                abort_unless($doc && $doc->direction === 'issued' && in_array($doc->status, ['registered', 'collected'], true), 422);
                $journal = DB::table('ac_cheque_events')->where('cheque_id', $source)->where('event_no', 1)->value('journal_id');
            }
            $account = $data['kind'] === 'advance' ? $this->advanceAccount() : $bill->payable_account_id;
            $capacity = DB::table('ac_journal_lines')->where('journal_id', $journal)->where('account_id', $account)
                ->where('party_id', $bill->driver_id)->where('currency', 'IRR')->where('debit_minor', '>', 0)->value('debit_minor');
            abort_unless($capacity, 422);
            abort_if(bccomp(bcadd(PayableCapacity::used($column, $source), (string) $amount), (string) $capacity) > 0, 409);
            $settlement = DB::table('ac_waybill_settlements')->insertGetId(['waybill_id' => $id, $column => $source, 'amount_minor' => $amount]);
            if ($data['kind'] === 'advance') {
                $date = LedgerController::date($data['date']);
                abort_unless($date >= max($bill->transport_on, DB::table('ac_journals')->where('id', $journal)->value('effective_on')), 422);
                $this->ledger->post($actor, $date, [
                    Ledger::line($bill->payable_account_id, 'IRR', (int) $amount, true, $bill->driver_id),
                    Ledger::line($account, 'IRR', (int) $amount, false, $bill->driver_id),
                ], [], 'driver_advance', $settlement);
            }
            $this->audit->record($actor, 'waybill', $id, 'settle', null, ['settlement_id' => $settlement]);

            return $settlement;
        });

        return response()->json(['id' => $settlement], 201);
    }

    public function reverse(Request $request, int $id)
    {
        abort_unless($request->user()->permits('ledger.reverse'), 403);
        $actor = $request->user()->id;
        $date = LedgerController::date($request->validate(['date' => 'required|string'])['date']);

        return ['id' => $this->command($request, $actor, ['reverse', $id, $date], function () use ($actor, $id, $date) {
            $bill = $this->find($id);
            abort_if($bill->reversal_id || $this->balance($bill) !== bcsub((string) $bill->freight_irr, (string) $bill->advance_irr), 409);
            if ($bill->correction_journal_id) {
                $products = DB::table('ac_waybill_lines as w')->join('ac_purchase_lines as p', 'p.id', '=', 'w.purchase_line_id')
                    ->where('w.waybill_id', $id)->where('w.cost_adjustment_irr', '!=', 0)->pluck('p.product_id');
                abort_if(DB::table('products')->whereIn('id', $products)->whereNotIn('status', ['available', 'unpublished'])->exists(), 409);
                $this->ledger->reverse($actor, $bill->correction_journal_id, $date, 'waybill');
            }
            $journal = $this->ledger->reverse($actor, $bill->journal_id, $date, 'waybill');
            DB::table('ac_waybill_lines')->where('waybill_id', $id)->update(['active_purchase_line_id' => null]);
            DB::table('ac_waybills')->where('id', $id)->update(['reversal_id' => $journal]);
            $this->audit->record($actor, 'waybill', $id, 'reverse', null, ['journal_id' => $journal]);

            return $journal;
        })];
    }

    private function settlements(int $id): array
    {
        return DB::table('ac_waybill_settlements as s')->leftJoin('ac_fund_documents as f', 'f.id', '=', 's.fund_document_id')
            ->leftJoin('ac_journals as r', 'r.reverse_of_id', '=', 'f.journal_id')->leftJoin('ac_cheques as c', 'c.id', '=', 's.cheque_id')
            ->where('s.waybill_id', $id)->orderBy('s.id')->get(['s.*', 'c.status', 'r.id as reversal_id'])->map(function ($row) {
                $row->amount_minor = (string) $row->amount_minor;
                $row->effective = $row->fund_document_id ? $row->reversal_id === null : in_array($row->status, ['registered', 'collected'], true);

                return $row;
            })->all();
    }

    private function balance(object $bill): string
    {
        if ($bill->reversal_id) {
            return '0';
        }
        $balance = bcsub((string) $bill->freight_irr, (string) $bill->advance_irr);
        foreach ($this->settlements($bill->id) as $row) {
            if ($row->effective) {
                $balance = bcsub($balance, $row->amount_minor);
            }
        }

        return $balance;
    }

    private function summary(object $bill): array
    {
        $balance = $this->balance($bill);

        return array_replace((array) $bill, ['transport_jalali' => JalaliDate::fromGregorian($bill->transport_on),
            'freight_irr' => (string) $bill->freight_irr, 'advance_irr' => (string) $bill->advance_irr,
            'outstanding_irr' => $balance, 'settled_irr' => $bill->reversal_id ? '0' : bcsub(bcsub((string) $bill->freight_irr, (string) $bill->advance_irr), $balance)]);
    }

    private function find(int $id): object
    {
        $bill = DB::table('ac_waybills')->find($id);
        abort_unless($bill, 404);

        return $bill;
    }

    private function allow(Request $request): int
    {
        abort_unless($request->user()->permits('waybills.manage'), 403);

        return $request->user()->id;
    }

    private function command(Request $request, int $actor, array $identity, Closure $operation): int
    {
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/', $key), 422);

        return $this->ledger->write(function () use ($actor, $key, $identity, $operation) {
            $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            $saved = DB::table('ac_waybill_commands')->where('actor_id', $actor)->where('request_key', $key)->first();
            if ($saved) {
                abort_unless(hash_equals($saved->fingerprint, $hash), 409);

                return (int) $saved->result_id;
            }
            $id = $operation();
            DB::table('ac_waybill_commands')->insert(['actor_id' => $actor, 'request_key' => $key, 'fingerprint' => $hash, 'result_id' => $id]);

            return $id;
        });
    }
}
