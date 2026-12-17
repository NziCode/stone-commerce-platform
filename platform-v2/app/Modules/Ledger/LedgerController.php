<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Infrastructure\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LedgerController
{
    private const CURRENCIES = 'in:IRR,USD,EUR';

    private const ACCOUNT = ['code' => 'required|string|max:32', 'name_fa' => 'required|string|max:255',
        'name_en' => 'required|string|max:255', 'type' => 'required|in:asset,liability,equity,revenue,expense',
        'parent_id' => 'nullable|integer|exists:ac_accounts,id', 'active' => 'boolean'];

    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public function reference(Request $r)
    {
        $this->allow($r, 'ledger.write');

        return ['accounts' => DB::table('ac_accounts')->orderBy('code')->get(),
            'periods' => DB::table('ac_fiscal_periods')->orderBy('starts_on')->get(),
            'funds' => DB::table('ac_cash_accounts')->orderBy('name')->get()];
    }

    public function account(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $data = $r->validate(self::ACCOUNT);

        return $this->ledger->write(fn () => $this->created('ac_accounts', $actor, $data));
    }

    public function period(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $year = (int) $r->validate(['year' => 'required|integer|min:1300|max:1500'])['year'];

        return $this->ledger->write(fn () => $this->created('ac_fiscal_periods', $actor, [
            'jalali_year' => $year, 'starts_on' => JalaliDate::toGregorian("$year-01-01"),
            'ends_on' => (new \DateTimeImmutable(JalaliDate::toGregorian(($year + 1).'-01-01')))->modify('-1 day')->format('Y-m-d'),
        ]));
    }

    public function close(Request $r, int $id)
    {
        $actor = $this->allow($r, 'ledger.write');

        return $this->ledger->write(function () use ($id, $actor) {
            $period = DB::table('ac_fiscal_periods')->find($id);
            abort_unless($period, 404);
            abort_if($period->closed_at !== null, 409);
            $closed = ['closed_by' => $actor, 'closed_at' => now('UTC')];
            DB::table('ac_fiscal_periods')->where('id', $id)->update($closed);
            $this->audit->record($actor, 'ac_fiscal_periods', $id, 'close', null, $closed);

            return response()->noContent();
        });
    }

    public function journal(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $data = $r->validate([
            'date' => 'required|string', 'memo' => 'nullable|string|max:500', 'rates' => 'sometimes|array:USD,EUR',
            'rates.*' => 'required|string', 'lines' => 'required|array|min:2|max:200',
            'lines.*.account_id' => 'required|integer', 'lines.*.party_id' => 'nullable|integer',
            'lines.*.currency' => 'required|'.self::CURRENCIES, 'lines.*.debit_minor' => 'required|integer|min:0',
            'lines.*.credit_minor' => 'required|integer|min:0',
        ]);
        $lines = array_map(fn ($line) => array_replace($line, [
            'debit_minor' => (int) $line['debit_minor'], 'credit_minor' => (int) $line['credit_minor'],
        ]), $data['lines']);

        return $this->ledger->write(fn () => $this->id($this->ledger->post(
            $actor, self::date($data['date']), $lines, $data['rates'] ?? [], 'journal', memo: $data['memo'] ?? null
        )));
    }

    public function reverse(Request $r, int $id)
    {
        $actor = $this->allow($r, 'ledger.reverse');

        return $this->id($this->ledger->reverse($actor, $id, self::date($r->validate(['date' => 'required|string'])['date'])));
    }

    public function opening(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $data = $r->validate($this->amountRules() + [
            'account_id' => 'required|integer', 'offset_account_id' => 'required|integer|different:account_id',
            'party_id' => 'nullable|integer', 'side' => 'required|in:debit,credit',
            'currency' => 'required|'.self::CURRENCIES,
        ]);

        return $this->ledger->write(function () use ($actor, $data) {
            $date = self::date($data['date']);
            $year = substr(JalaliDate::fromGregorian($date), 0, 4);
            $key = implode(':', [$year, $data['account_id'], $data['party_id'] ?? 0, $data['currency']]);
            $amount = (int) $data['amount_minor'];
            $party = isset($data['party_id']) ? (int) $data['party_id'] : null;
            $lines = [
                Ledger::line((int) $data['account_id'], $data['currency'], $amount, $data['side'] === 'debit', $party),
                Ledger::line((int) $data['offset_account_id'], $data['currency'], $amount, $data['side'] === 'credit'),
            ];
            $id = $this->ledger->post($actor, $date, $lines, $data['rates'] ?? [], 'opening');
            DB::table('ac_ledger_openings')->insert(['identity' => $key, 'journal_id' => $id]);

            return $this->id($id);
        });
    }

    public function fund(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $data = $r->validate(['name' => 'required|string|max:255', 'kind' => 'required|in:bank,cash',
            'ledger_account_id' => 'required|integer|exists:ac_accounts,id', 'currency' => 'required|'.self::CURRENCIES]);

        return $this->ledger->write(function () use ($actor, $data) {
            $account = DB::table('ac_accounts')->find($data['ledger_account_id']);
            abort_unless($account->type === 'asset' && $account->active
                && ! DB::table('ac_accounts')->where('parent_id', $account->id)->exists()
                && ! DB::table('ac_journal_lines')->where('account_id', $account->id)->where('currency', '!=', $data['currency'])->exists(), 422);

            return $this->created('ac_cash_accounts', $actor, $data);
        });
    }

    public function movement(Request $r)
    {
        $actor = $this->allow($r, 'ledger.write');
        $data = $r->validate($this->amountRules() + [
            'kind' => 'required|in:receipt,payment,transfer', 'fund_id' => 'required|integer|exists:ac_cash_accounts,id',
            'destination_id' => 'required_if:kind,transfer|prohibited_unless:kind,transfer|integer|different:fund_id|exists:ac_cash_accounts,id',
            'offset_account_id' => 'required_unless:kind,transfer|prohibited_if:kind,transfer|integer',
            'party_id' => 'nullable|integer|prohibited_if:kind,transfer',
        ]);

        return $this->ledger->write(function () use ($actor, $data) {
            $fund = DB::table('ac_cash_accounts')->find($data['fund_id']);
            $offset = $data['offset_account_id'] ?? null;
            if ($data['kind'] === 'transfer') {
                $destination = DB::table('ac_cash_accounts')->find($data['destination_id']);
                abort_unless($destination->currency === $fund->currency, 422);
                $offset = $destination->ledger_account_id;
            } else {
                abort_if(DB::table('ac_cash_accounts')->where('ledger_account_id', $offset)->exists(), 422);
            }
            $receipt = $data['kind'] === 'receipt';
            $amount = (int) $data['amount_minor'];
            $party = isset($data['party_id']) ? (int) $data['party_id'] : null;
            $lines = [Ledger::line($fund->ledger_account_id, $fund->currency, $amount, $receipt),
                Ledger::line((int) $offset, $fund->currency, $amount, ! $receipt, $party)];
            $id = $this->ledger->post($actor, self::date($data['date']), $lines, $data['rates'] ?? [], $data['kind']);

            return $this->created('ac_fund_documents', $actor, ['kind' => $data['kind'], 'journal_id' => $id]);
        });
    }

    private function amountRules(): array
    {
        return ['date' => 'required|string', 'amount_minor' => 'required|integer|min:1',
            'rates' => 'sometimes|array:USD,EUR', 'rates.*' => 'required|string'];
    }

    private function created(string $table, int $actor, array $data)
    {
        if ($table === 'ac_accounts' && isset($data['parent_id'])) {
            $parent = DB::table('ac_accounts')->find($data['parent_id']);
            abort_unless($parent && $parent->active && $parent->type === $data['type']
                && ! DB::table('ac_journal_lines')->where('account_id', $parent->id)->exists()
                && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $parent->id)->exists(), 422);
        }
        $id = DB::table($table)->insertGetId($data);
        $this->audit->record($actor, $table, $id, 'create', null, $data);

        return $this->id($id);
    }

    private function id(int $id)
    {
        return response()->json(['id' => $id], 201);
    }

    private function allow(Request $r, string $permission): int
    {
        abort_unless($r->user()->permits($permission), 403);

        return $r->user()->id;
    }

    public static function date(string $jalali): string
    {
        try {
            return JalaliDate::toGregorian($jalali);
        } catch (\InvalidArgumentException $error) {
            throw ValidationException::withMessages(['date' => $error->getMessage()]);
        }
    }
}
