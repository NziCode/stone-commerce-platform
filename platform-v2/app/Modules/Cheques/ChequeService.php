<?php

declare(strict_types=1);

namespace App\Modules\Cheques;

use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Ledger\Ledger;
use App\Modules\Purchases\PurchaseService;
use App\Modules\Sales\SaleService;
use Illuminate\Support\Facades\DB;

final class ChequeService
{
    private const RETURNS = ['bounced', 'returned', 'cancelled'];

    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public static function allowed(string $direction, string $from): array
    {
        return match ([$direction, $from]) {
            ['received', 'registered'] => ['deposited', 'collected', 'endorsed', ...self::RETURNS],
            ['received', 'deposited'], ['issued', 'registered'] => ['collected', ...self::RETURNS],
            default => [],
        };
    }

    public function book(int $actor, array $data): int
    {
        return $this->ledger->write(function () use ($actor, $data) {
            $fund = DB::table('ac_cash_accounts')->find($data['cash_account_id']);
            abort_unless($fund && $fund->kind === 'bank', 422);
            abort_if(bccomp($data['first_number'], $data['last_number']) > 0, 422);
            foreach (DB::table('ac_chequebooks')->where('cash_account_id', $fund->id)->get() as $book) {
                abort_if(bccomp($data['first_number'], $book->last_number) <= 0
                    && bccomp($data['last_number'], $book->first_number) >= 0, 409);
            }
            $id = DB::table('ac_chequebooks')->insertGetId($data);
            $this->audit->record($actor, 'chequebook', $id, 'create', null, ['fund_id' => $fund->id]);

            return $id;
        });
    }

    public function register(int $actor, string $key, array $data): array
    {
        return $this->command($actor, $key, 'register', $data, function () use ($actor, $data) {
            $received = $data['direction'] === 'received';
            $rates = $data['rates'] ?? [];
            $date = $data['date'];
            unset($data['date']);
            abort_if($data['due_on'] < $data['issued_on'] || $date < $data['issued_on'], 422);
            if (! $received) {
                $book = DB::table('ac_chequebooks')->find($data['chequebook_id'] ?? 0);
                abort_unless($book && bccomp($data['cheque_number'], $book->first_number) >= 0
                    && bccomp($data['cheque_number'], $book->last_number) <= 0, 422);
                $fund = DB::table('ac_cash_accounts')->find($book->cash_account_id);
                abort_unless($fund && $fund->currency === $data['currency_code'], 422);
                $data['issuer_fund_id'] = $fund->id;
            }
            $this->account((int) $data['party_account_id'], $received ? 'asset' : 'liability');
            $this->account((int) $data['clearing_account_id'], $received ? 'asset' : 'liability');
            if ($received) {
                $this->account((int) $data['deposit_account_id'], 'asset');
            }
            $data['cheque_number'] = ltrim($data['cheque_number'], '0') ?: '0';
            $id = DB::table('ac_cheques')->insertGetId(array_replace($data, ['rates' => json_encode($rates, JSON_THROW_ON_ERROR), 'status' => 'registered']));
            $cheque = DB::table('ac_cheques')->find($id);
            $lines = [$this->line($cheque, $cheque->party_account_id, ! $received, $cheque->party_id),
                $this->line($cheque, $cheque->clearing_account_id, $received)];

            return $this->event($actor, $cheque, $date, 'registered', $lines, $rates);
        });
    }

    public function change(int $actor, string $key, int $id, array $data): array
    {
        return $this->command($actor, $key, 'change:'.$id, $data, function () use ($actor, $id, $data) {
            $cheque = DB::table('ac_cheques')->find($id);
            abort_unless($cheque, 404);
            $status = $data['status'];
            abort_unless(in_array($status, self::allowed($cheque->direction, $cheque->status), true), 409);
            $latest = DB::table('ac_cheque_events')->where('cheque_id', $id)->orderByDesc('event_no')->first();
            abort_if($data['date'] < $latest->effective_on, 422);
            $received = $cheque->direction === 'received';
            $holding = $cheque->status === 'deposited' ? $cheque->deposit_account_id : $cheque->clearing_account_id;
            $fundId = $data['cash_account_id'] ?? ($received ? null : $cheque->issuer_fund_id);
            $endorsee = isset($data['endorsee_party_id']) ? (int) $data['endorsee_party_id'] : null;
            $endorsement = $status === 'endorsed' ? (int) $data['endorsee_account_id'] : null;
            if ($endorsement !== null) {
                $this->account($endorsement, 'liability');
            }
            $bank = null;
            if (in_array($status, ['deposited', 'collected'], true)) {
                $bank = DB::table('ac_cash_accounts')->find($fundId);
                abort_unless($bank && $bank->kind === 'bank' && $bank->currency === $cheque->currency_code, 422);
                abort_if(($cheque->status === 'deposited' && $fundId != $latest->cash_account_id)
                    || (! $received && $fundId != $cheque->issuer_fund_id), 422);
            }
            $lines = match ($status) {
                'deposited' => [$this->line($cheque, $cheque->deposit_account_id, true), $this->line($cheque, $holding, false)],
                'collected' => [$this->line($cheque, $bank->ledger_account_id, $received), $this->line($cheque, $holding, ! $received)],
                'endorsed' => [$this->line($cheque, $endorsement, true, $endorsee), $this->line($cheque, $holding, false)],
                default => [$this->line($cheque, $cheque->party_account_id, $received, $cheque->party_id), $this->line($cheque, $holding, ! $received)],
            };
            $result = $this->event($actor, $cheque, $data['date'], $status, $lines,
                json_decode($cheque->rates, true, flags: JSON_THROW_ON_ERROR), $bank?->id, $endorsee);
            if ($received && in_array($status, self::RETURNS, true)) {
                app(SaleService::class)->reverseSourceAdjustments($actor, 'cheque_id', $id, $data['date']);
            }
            if (! $received && in_array($status, self::RETURNS, true)) {
                app(PurchaseService::class)->reversePaymentAdjustments($actor, 'cheque_id', $id, $data['date']);
            }
            DB::table('ac_cheques')->where('id', $id)->update(['status' => $status]);

            return $result;
        });
    }

    public function reverseSettlement(int $actor, string $key, int $id, string $date, string $bankReference): array
    {
        return $this->command($actor, $key, 'reverse-settlement:'.$id, [$date, $bankReference], function () use ($actor, $id, $date, $bankReference) {
            $cheque = DB::table('ac_cheques')->find($id);
            abort_unless($cheque, 404);
            abort_unless($cheque->status === 'collected', 409);
            $last = DB::table('ac_cheque_events')->where('cheque_id', $id)->orderByDesc('event_no')->first();
            abort_unless($last && $last->to_status === 'collected' && in_array($last->from_status, ['registered', 'deposited'], true), 409);
            $journal = $this->ledger->reverse($actor, $last->journal_id, $date, 'cheque');
            $no = $last->event_no + 1;
            DB::table('ac_cheque_events')->insert([
                'cheque_id' => $id, 'event_no' => $no, 'from_status' => 'collected', 'to_status' => $last->from_status,
                'cash_account_id' => $last->cash_account_id, 'journal_id' => $journal, 'actor_id' => $actor, 'effective_on' => $date,
                'occurred_at' => now('UTC'),
            ]);
            DB::table('ac_cheques')->where('id', $id)->update(['status' => $last->from_status]);
            $this->audit->record($actor, 'cheque', $id, 'reverse_settlement', ['status' => 'collected'], [
                'status' => $last->from_status, 'journal_id' => $journal, 'bank_reference' => $bankReference,
            ]);

            return ['id' => $id, 'status' => $last->from_status, 'journal_id' => $journal, 'event_no' => $no];
        });
    }

    private function account(int $id, string $type): void
    {
        $account = DB::table('ac_accounts')->find($id);
        abort_unless($account && $account->type === $type
            && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $id)->exists(), 422);
    }

    private function line(object $cheque, int $account, bool $debit, ?int $party = null): array
    {
        return Ledger::line($account, $cheque->currency_code, $cheque->amount_minor, $debit, $party);
    }

    private function event(int $actor, object $cheque, string $date, string $status, array $lines, array $rates, ?int $fund = null, ?int $endorsee = null): array
    {
        $journal = $this->ledger->post($actor, $date, $lines, $rates, 'cheque', $cheque->id);
        $no = (int) DB::table('ac_cheque_events')->where('cheque_id', $cheque->id)->max('event_no') + 1;
        DB::table('ac_cheque_events')->insert([
            'cheque_id' => $cheque->id, 'event_no' => $no, 'from_status' => $no === 1 ? null : $cheque->status,
            'to_status' => $status, 'cash_account_id' => $fund, 'endorsee_party_id' => $endorsee, 'journal_id' => $journal,
            'actor_id' => $actor, 'effective_on' => $date, 'occurred_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'cheque', $cheque->id, $status, $no === 1 ? null : ['status' => $cheque->status], ['journal_id' => $journal, 'status' => $status]);

        return ['id' => $cheque->id, 'status' => $status, 'journal_id' => $journal, 'event_no' => $no];
    }

    private function command(int $actor, string $key, string $operation, array $input, \Closure $perform): array
    {
        return $this->ledger->write(function () use ($actor, $key, $operation, $input, $perform) {
            ksort($input);
            if (isset($input['rates'])) {
                ksort($input['rates']);
            }
            $hash = hash('sha256', json_encode([$operation, $input], JSON_THROW_ON_ERROR));
            $query = DB::table('ac_cheque_commands')->where('actor_id', $actor)->where('request_key', $key);
            if ($previous = $query->first()) {
                abort_unless(hash_equals($previous->fingerprint, $hash), 409);

                return json_decode($previous->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $result = $perform();
            DB::table('ac_cheque_commands')->insert(['actor_id' => $actor, 'request_key' => $key, 'fingerprint' => $hash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        });
    }
}
