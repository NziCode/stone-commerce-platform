<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\Money;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Core\Infrastructure\PostingTransaction;
use App\Modules\Purchases\PurchaseService;
use App\Modules\Sales\SaleService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Ledger
{
    public function __construct(private PostingTransaction $transaction, private AuditTrail $audit) {}

    public function write(Closure $operation): mixed
    {
        return $this->transaction->run(function () use ($operation) {
            // Acquire the same write lock before reading periods, numbering or money state.
            DB::table('ac_finance_sequences')->where('name', 'write_lock')->update(['value' => DB::raw('value')]);

            return $operation();
        });
    }

    public function post(int $actor, string $date, array $lines, array $rates, string $source, ?int $sourceId = null, ?int $reverseOf = null, ?string $memo = null): int
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Ledger posting requires the financial transaction.');
        }
        $period = DB::table('ac_fiscal_periods')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->first();
        abort_unless($period && $period->closed_at === null, 409);
        $raw = $this->amounts($lines, $rates, $reverseOf !== null);
        DB::table('ac_finance_sequences')->insertOrIgnore(['name' => $source, 'value' => 0]);
        DB::table('ac_finance_sequences')->where('name', $source)->increment('value');
        $number = DB::table('ac_finance_sequences')->where('name', $source)->value('value');
        $id = DB::table('ac_journals')->insertGetId([
            'period_id' => $period->id, 'sequence' => $source, 'number' => $number, 'effective_on' => $date,
            'source_type' => $source, 'source_id' => $sourceId, 'reverse_of_id' => $reverseOf,
            'posted_by' => $actor, 'posted_at' => now('UTC'), 'memo' => $memo,
        ]);
        DB::table('ac_journal_lines')->insert(array_map(fn (array $line) => ['journal_id' => $id] + $line, $raw));
        $this->audit->record($actor, 'journal', $id, $reverseOf ? 'reverse' : 'post', null, ['source' => $source, 'number' => $number, 'lines' => $raw]);

        return $id;
    }

    public function reverse(int $actor, int $id, string $date, ?string $moduleCorrection = null): int
    {
        return $this->write(function () use ($actor, $id, $date, $moduleCorrection) {
            $original = DB::table('ac_journals')->find($id);
            abort_unless($original, 404);
            abort_if($original->reverse_of_id || $date < $original->effective_on
                || DB::table('ac_journals')->where('reverse_of_id', $id)->exists(), 409);
            // Module workflows must reverse their business state together with the journal.
            abort_unless(in_array($original->source_type, ['journal', 'receipt', 'payment', 'transfer'], true)
                || (in_array($moduleCorrection, ['cheque', 'purchase', 'sale', 'sale_fx', 'expense', 'purchase_fx', 'waybill', 'driver_advance'], true) && $original->source_type === $moduleCorrection), 409);
            $lines = DB::table('ac_journal_lines')->where('journal_id', $id)->orderBy('id')->get()->map(fn ($line) => [
                'account_id' => $line->account_id, 'party_id' => $line->party_id, 'currency' => $line->currency,
                'debit_minor' => (int) $line->credit_minor, 'credit_minor' => (int) $line->debit_minor,
                'rial_minor' => -(int) $line->rial_minor, 'usd_minor' => $line->usd_minor === null ? null : -(int) $line->usd_minor,
                'rial_rate' => $line->rial_rate,
            ])->all();

            $reversal = $this->post($actor, $date, $lines, [], 'reversal', $id, $id);
            if ($original->source_type === 'receipt') {
                $fund = DB::table('ac_fund_documents')->where('journal_id', $id)->value('id');
                if ($fund) {
                    app(SaleService::class)->reverseSourceAdjustments($actor, 'fund_document_id', (int) $fund, $date);
                }
            }

            if ($original->source_type === 'payment') {
                $fund = DB::table('ac_fund_documents')->where('journal_id', $id)->value('id');
                if ($fund) {
                    app(PurchaseService::class)->reversePaymentAdjustments($actor, 'fund_document_id', (int) $fund, $date);
                }
            }

            if ($original->source_type === 'payment' && isset($fund)) {
                $matches = DB::table('ac_waybill_settlements')->where('fund_document_id', $fund)->pluck('id');
                $advances = DB::table('ac_journals')->where('source_type', 'driver_advance')->whereIn('source_id', $matches)->pluck('id');
                foreach ($advances as $advance) {
                    $this->reverse($actor, $advance, $date, 'driver_advance');
                }
            }

            return $reversal;
        });
    }

    private function amounts(array $lines, array $rates, bool $isReversal): array
    {
        $totals = $result = [];
        foreach ($lines as $line) {
            $account = DB::table('ac_accounts')->find($line['account_id']);
            $fundCurrency = DB::table('ac_cash_accounts')->where('ledger_account_id', $line['account_id'])->value('currency');
            $party = $line['party_id'] ?? null;
            $currency = $line['currency'];
            $debit = $line['debit_minor'];
            $credit = $line['credit_minor'];
            if (($fundCurrency !== null && $fundCurrency !== $currency) || ! $account || (! $isReversal && (! $account->active || DB::table('ac_accounts')->where('parent_id', $account->id)->exists())) ||
                ($party !== null && ! DB::table('ac_parties')->where('id', $party)->exists()) ||
                ! is_int($debit) || ! is_int($credit) || min($debit, $credit) !== 0 || max($debit, $credit) <= 0 ||
                ! in_array($currency, ['IRR', 'USD', 'EUR'], true)) {
                throw ValidationException::withMessages(['lines' => 'Invalid posting line.']);
            }
            $side = $debit ? 'debit' : 'credit';
            $amount = $debit ?: $credit;
            $prior = $totals[$currency][$side] ?? 0;
            if ($amount > PHP_INT_MAX - $prior) {
                throw ValidationException::withMessages(['lines' => 'Amount overflow.']);
            }
            $total = $totals[$currency][$side] = $prior + $amount;
            $rate = $isReversal ? $line['rial_rate'] : ($currency === 'IRR' ? '1' : ($rates[$currency] ?? ''));
            try {
                $fx = new ExchangeRate($currency, $rate);
                $rial = $isReversal ? $line['rial_minor'] : (new Money($total, $currency))->toRial($fx)->minor - (new Money($prior, $currency))->toRial($fx)->minor;
                $usd = $isReversal ? $line['usd_minor'] : $this->usd($currency, $amount, $rial, $rates);
            } catch (\InvalidArgumentException|\OverflowException $error) {
                throw ValidationException::withMessages(['rates' => $error->getMessage()]);
            }
            $sign = $debit ? 1 : -1;
            $result[] = ['account_id' => $account->id, 'party_id' => $party, 'currency' => $currency,
                'debit_minor' => $debit, 'credit_minor' => $credit, 'rial_rate' => $rate,
                'rial_minor' => $isReversal ? $rial : $sign * $rial,
                'usd_minor' => $usd === null ? null : ($isReversal ? $usd : $sign * $usd)];
        }
        foreach ($totals as $sides) {
            if (($sides['debit'] ?? 0) !== ($sides['credit'] ?? 0)) {
                throw ValidationException::withMessages(['lines' => 'Entry must balance in each currency.']);
            }
        }
        if (count($result) < 2) {
            throw ValidationException::withMessages(['lines' => 'At least two lines required.']);
        }

        return $result;
    }

    private function usd(string $currency, int $amount, int $rial, array $rates): ?int
    {
        if ($currency === 'USD') {
            return $amount;
        }
        if (! isset($rates['USD'])) {
            return null;
        }
        $rate = new ExchangeRate('USD', $rates['USD']);
        $minor = bcadd(bcdiv(bcmul((string) $rial, '100', 0), $rate->rialPerUnit, 12), '0.5', 0);
        if (bccomp($minor, (string) PHP_INT_MAX, 0) > 0) {
            throw new \OverflowException('USD equivalent overflow.');
        }

        return (int) $minor;
    }

    public static function line(int $account, string $currency, int $amount, bool $debit, ?int $party = null): array
    {
        return ['account_id' => $account, 'party_id' => $party, 'currency' => $currency,
            'debit_minor' => $debit ? $amount : 0, 'credit_minor' => $debit ? 0 : $amount];
    }
}
