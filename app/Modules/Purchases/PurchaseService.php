<?php

declare(strict_types=1);

namespace App\Modules\Purchases;

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\Money;
use App\Modules\Core\Domain\StoneCodeValidation;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Ledger\Ledger;
use App\Modules\Ledger\PayableCapacity;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PurchaseService
{
    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public function draft(int $actor, array $data, ?int $id = null, ?int $version = null): array
    {
        return $this->ledger->write(function () use ($actor, $data, $id, $version) {
            $lines = $data['lines'];
            unset($data['lines']);
            abort_unless(DB::table('ac_parties')->where('id', $data['supplier_id'])->where('is_active', true)
                ->whereNull('deleted_at')->exists() && DB::table('ac_party_roles')
                ->where('party_id', $data['supplier_id'])->where('role_code', 'supplier')->exists(), 422);
            $this->rate($data['currency_code'], $data['rial_rate']);
            $before = null;
            $linked = false;
            if ($id === null) {
                $id = DB::table('ac_purchase_invoices')->insertGetId($data + ['created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            } else {
                $before = $this->invoice($id);
                abort_unless($before->status === 'draft', 409);
                abort_unless((int) $before->version === $version, 412);
                DB::table('ac_purchase_invoices')->where('id', $id)->update($data + ['version' => $version + 1, 'updated_at' => now('UTC')]);
                $existing = DB::table('ac_purchase_lines')->where('invoice_id', $id);
                $linked = DB::table('ac_waybill_lines')->whereIn('purchase_line_id', (clone $existing)->select('id'))->exists();
                if ($linked) {
                    foreach ($data as $field => $value) {
                        abort_unless((string) $value === (string) $before->$field, 409);
                    }
                    $stored = $existing->orderBy('id')->get()->all();
                    abort_unless(count($stored) === count($lines), 409);
                    foreach (array_values($lines) as $index => $line) {
                        foreach (array_diff_key($line, ['stone_code' => null]) as $field => $value) {
                            abort_unless((string) $value === (string) $stored[$index]->$field, 409);
                        }
                        DB::table('ac_purchase_lines')->where('id', $stored[$index]->id)->update(['stone_code' => $line['stone_code']]);
                    }
                } else {
                    $existing->delete();
                }
            }
            if (! $linked) {
                DB::table('ac_purchase_lines')->insert(array_map(fn ($line) => ['invoice_id' => $id] + $line, $lines));
            }
            $this->audit->record($actor, 'purchase', $id, $before ? 'edit_draft' : 'create_draft',
                $before ? ['version' => $before->version] : null, ['line_count' => count($lines)]);

            return $this->detail($id);
        });
    }

    public function post(int $actor, string $key, int $id, int $version): array
    {
        return $this->command($actor, $key, ['post', $id, $version], function () use ($actor, $id, $version) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'draft', 409);
            abort_unless((int) $invoice->version === $version, 412);
            $lines = DB::table('ac_purchase_lines')->where('invoice_id', $id)->orderBy('id')->get()->all();
            $codes = [];
            foreach ($lines as $index => $line) {
                $field = "lines.$index.stone_code";
                if ($line->stone_code === null) {
                    throw StoneCodeValidation::withMessages([$field => 'برای ثبت قطعی، کد سنگ را در این ردیف وارد کنید.']);
                }
                if (isset($codes[$line->stone_code])) {
                    throw StoneCodeValidation::withMessages([$field => 'این کد سنگ در همین فاکتور تکرار شده است.']);
                }
                $codes[$line->stone_code] = true;
            }
            $rate = $this->rate($invoice->currency_code, $invoice->rial_rate);
            [$total,$costs] = PurchaseCost::calculate($lines, $rate);
            $this->account($invoice->inventory_account_id, 'asset');
            $this->account($invoice->payable_account_id, 'liability');
            $this->account($invoice->freight_account_id, 'liability');
            $journalLines = [Ledger::line($invoice->payable_account_id, $rate->currency, $total, false, $invoice->supplier_id)];
            foreach ($lines as $line) {
                $journalLines[] = Ledger::line($invoice->inventory_account_id, $rate->currency, $costs[$line->id]['supplier_minor'], true);
                if ($line->freight_irr > 0) {
                    $journalLines[] = Ledger::line($invoice->inventory_account_id, 'IRR', $line->freight_irr, true);
                    $journalLines[] = Ledger::line($invoice->freight_account_id, 'IRR', $line->freight_irr, false);
                }
            }
            $journal = $this->ledger->post($actor, $invoice->invoice_date, $journalLines, [$rate->currency => $rate->rialPerUnit], 'purchase', $id);
            foreach ($lines as $index => $line) {
                try {
                    $product = DB::table('products')->insertGetId([
                        'name_fa' => $line->name_fa, 'name_en' => $line->name_en, 'purchase_weight_grams' => $line->purchase_weight_grams,
                        'status' => 'unpublished', 'stone_code' => $line->stone_code,
                    ]);
                } catch (UniqueConstraintViolationException $error) {
                    $cause = $error->errorInfo[2] ?? '';
                    if (! str_contains($cause, 'products_stone_code_unique') && ! str_contains($cause, 'products.stone_code')) {
                        throw $error;
                    }
                    throw StoneCodeValidation::withMessages(["lines.$index.stone_code" => 'این کد قبلاً برای سنگ دیگری ثبت شده است.']);
                }
                DB::table('ac_purchase_lines')->where('id', $line->id)->update($costs[$line->id] + ['product_id' => $product]);
            }
            DB::table('ac_purchase_invoices')->where('id', $id)->update([
                'journal_id' => $journal, 'total_minor' => $total, 'status' => 'posted', 'version' => $version + 1, 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'purchase', $id, 'post', ['status' => 'draft'], ['journal_id' => $journal, 'total_minor' => $total]);

            return ['id' => $id, 'journal_id' => $journal, 'status' => 'posted'];
        });
    }

    public function weigh(int $actor, int $id, int $lineId, int $weight, int $version): array
    {
        return $this->ledger->write(function () use ($actor, $id, $lineId, $weight, $version) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            abort_unless((int) $invoice->version === $version, 412);
            $line = DB::table('ac_purchase_lines')->where('invoice_id', $id)->where('id', $lineId)->first();
            abort_unless($line, 404);
            abort_unless(DB::table('products')->where('id', $line->product_id)->whereIn('status', ['available', 'unpublished'])->exists(), 409);
            $changes = ['weighbridge_weight_grams' => $weight, 'weighed_by' => $actor, 'weighed_at' => now('UTC')];
            DB::table('ac_purchase_lines')->where('id', $lineId)->update($changes);
            DB::table('products')->where('id', $line->product_id)->update(['weighbridge_weight_grams' => $weight]);
            DB::table('ac_purchase_invoices')->where('id', $id)->increment('version', 1, ['updated_at' => now('UTC')]);
            $this->audit->record($actor, 'purchase_line', $lineId, 'weighbridge', ['weighbridge_weight_grams' => $line->weighbridge_weight_grams], $changes);

            return $this->detail($id);
        });
    }

    public function allocate(int $actor, string $key, int $id, string $kind, int $source, int $amount, ?string $rate = null): array
    {
        $identity = ['allocate', $id, $kind, $source, $amount];
        if ($rate !== null) {
            $identity[] = $rate;
        }

        return $this->command($actor, $key, $identity, function () use ($actor, $id, $kind, $source, $amount, $rate) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            $column = $kind === 'fund' ? 'fund_document_id' : 'cheque_id';
            if ($kind === 'fund') {
                $fund = DB::table('ac_fund_documents')->find($source);
                abort_unless($fund && $fund->kind === 'payment' && ! $this->reversed($fund->journal_id), 422);
                $journal = $fund->journal_id;
            } else {
                $cheque = DB::table('ac_cheques')->find($source);
                abort_unless($cheque && $cheque->direction === 'issued' && in_array($cheque->status, ['registered', 'collected'], true), 422);
                $journal = DB::table('ac_cheque_events')->where('cheque_id', $source)->where('event_no', 1)->value('journal_id');
            }
            $line = DB::table('ac_journal_lines')->where('journal_id', $journal)->where('account_id', $invoice->payable_account_id)
                ->where('party_id', $invoice->supplier_id)->where('debit_minor', '>', 0)->first();
            abort_unless($line, 422);
            $cross = $line->currency !== $invoice->currency_code;
            abort_unless($cross ? ($invoice->currency_code === 'EUR' && $line->currency === 'IRR' && $rate !== null) : $rate === null, 422);
            $before = $this->outstanding($invoice);
            abort_if(bccomp((string) $amount, $before) > 0, 409);
            $paid = $cross ? $this->rial($amount, $rate) : $amount;
            $used = PayableCapacity::used($column, $source);
            abort_if($paid < 1 || bccomp(bcadd($used, (string) $paid), (string) $line->debit_minor) > 0, 409);
            $book = $invoice->currency_code === 'EUR' ? $this->bookShare($invoice, $amount, $before) : null;
            $allocation = DB::table('ac_purchase_allocations')->insertGetId([
                'invoice_id' => $id, $column => $source, 'amount_minor' => $amount, 'source_minor' => $paid,
                'book_irr' => $book, 'payment_rate' => $rate, 'created_at' => now('UTC'),
            ]);
            if ($cross) {
                $bridge = (int) config('sales.fx_bridge_account_id');
                abort_if($bridge === (int) $invoice->payable_account_id || DB::table('ac_cash_accounts')->where('ledger_account_id', $bridge)->exists(), 422);
                $ap = $invoice->payable_account_id;
                $party = $invoice->supplier_id;
                $posting = [
                    Ledger::line($ap, 'EUR', $amount, true, $party), Ledger::line($bridge, 'EUR', $amount, false),
                    Ledger::line($bridge, 'IRR', $paid, true), Ledger::line($ap, 'IRR', $paid, false, $party),
                ];
                $round = $book - $this->rial($amount, $invoice->rial_rate);
                if ($round) {
                    $posting[] = Ledger::line($ap, 'IRR', abs($round), $round > 0, $party);
                    $posting[] = Ledger::line($bridge, 'IRR', abs($round), $round < 0);
                }
                $diff = $paid - $book;
                if ($diff) {
                    $fx = (int) config($diff > 0 ? 'sales.fx_loss_account_id' : 'sales.fx_gain_account_id');
                    abort_unless(DB::table('ac_accounts')->where('id', $fx)->where('type', $diff > 0 ? 'expense' : 'revenue')->exists(), 422);
                    $posting[] = Ledger::line($fx, 'IRR', abs($diff), $diff > 0);
                    $posting[] = Ledger::line($bridge, 'IRR', abs($diff), $diff < 0);
                }
                $date = max($invoice->invoice_date, DB::table('ac_journals')->where('id', $journal)->value('effective_on'));
                $fxJournal = $this->ledger->post($actor, $date, $posting, ['EUR' => $invoice->rial_rate], 'purchase_fx', $allocation);
                DB::table('ac_purchase_allocations')->where('id', $allocation)->update(['fx_journal_id' => $fxJournal]);
            }
            if (! $cross && $book !== null) {
                $beforeRial = $this->rial((int) $used, $line->rial_rate);
                $afterRial = $this->rial((int) bcadd($used, (string) $amount), $line->rial_rate);
                $diff = $afterRial - $beforeRial - $book;
                if ($diff) {
                    $fx = (int) config($diff > 0 ? 'sales.fx_loss_account_id' : 'sales.fx_gain_account_id');
                    abort_unless(DB::table('ac_accounts')->where('id', $fx)->where('type', $diff > 0 ? 'expense' : 'revenue')->exists(), 422);
                    $date = max($invoice->invoice_date, DB::table('ac_journals')->where('id', $journal)->value('effective_on'));
                    $fxJournal = $this->ledger->post($actor, $date, [
                        Ledger::line($invoice->payable_account_id, 'IRR', abs($diff), $diff < 0, $invoice->supplier_id),
                        Ledger::line($fx, 'IRR', abs($diff), $diff > 0),
                    ], [], 'purchase_fx', $allocation);
                    DB::table('ac_purchase_allocations')->where('id', $allocation)->update(['fx_journal_id' => $fxJournal]);
                }
            }
            $this->audit->record($actor, 'purchase', $id, 'allocate', null, ['allocation_id' => $allocation, 'amount_minor' => $amount, $column => $source]);

            return ['id' => $allocation, 'outstanding_minor' => $this->outstanding($invoice)];
        });
    }

    private function rial(int $amount, string $rate): int
    {
        try {
            return (new Money($amount, 'EUR'))->toRial($this->rate('EUR', $rate))->minor;
        } catch (\OverflowException $exception) {
            throw ValidationException::withMessages(['payment_rate' => $exception->getMessage()]);
        }
    }

    private function bookShare(object $invoice, int $amount, string $outstanding): int
    {
        $remaining = $this->rial($invoice->total_minor, $invoice->rial_rate);
        foreach ($this->allocations($invoice->id) as $row) {
            if ($row->effective) {
                $remaining -= $row->book_irr ?? $this->rial((int) $row->amount_minor, $invoice->rial_rate);
            }
        }
        abort_if($remaining < 0, 409);

        return (string) $amount === $outstanding ? $remaining : min($remaining, $this->rial($amount, $invoice->rial_rate));
    }

    public function reversePaymentAdjustments(int $actor, string $column, int $source, string $date): void
    {
        foreach (DB::table('ac_purchase_allocations')->where($column, $source)->whereNotNull('fx_journal_id')->pluck('fx_journal_id') as $journal) {
            if (! $this->reversed($journal)) {
                $this->ledger->reverse($actor, $journal, $date, 'purchase_fx');
            }
        }
    }

    public function reverse(int $actor, string $key, int $id, string $date): array
    {
        return $this->command($actor, $key, ['reverse', $id, $date], function () use ($actor, $id, $date) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted' && $this->outstanding($invoice) === (string) $invoice->total_minor, 409);
            abort_if(DB::table('ac_waybill_lines')->whereIn('active_purchase_line_id', DB::table('ac_purchase_lines')->where('invoice_id', $id)->select('id'))->exists(), 409);
            $products = DB::table('ac_purchase_lines')->where('invoice_id', $id)->pluck('product_id');
            abort_if(DB::table('products')->whereIn('id', $products)->where('status', '!=', 'unpublished')->exists(), 409);
            $journal = $this->ledger->reverse($actor, $invoice->journal_id, $date, 'purchase');
            DB::table('products')->whereIn('id', $products)->update(['status' => 'void', 'stone_code' => null]);
            DB::table('ac_purchase_invoices')->where('id', $id)->update(['status' => 'reversed', 'reversal_id' => $journal, 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'purchase', $id, 'reverse', ['status' => 'posted'], ['journal_id' => $journal, 'status' => 'reversed']);

            return ['id' => $id, 'journal_id' => $journal, 'status' => 'reversed'];
        });
    }

    public function detail(int $id): array
    {
        $invoice = $this->invoice($id);
        $rows = DB::table('ac_purchase_lines')->where('invoice_id', $id)->orderBy('id')->get();
        $expenses = DB::table('ac_expenses')->whereIn('product_id', $rows->pluck('product_id')->filter())
            ->whereNull('reversal_id')->orderBy('id')->get(['id', 'product_id', 'description', 'amount_minor', 'currency_code'])
            ->groupBy('product_id');
        $lines = $rows->map(static function ($line) use ($expenses) {
            $line->informational_expenses = $expenses->get($line->product_id, collect())->map(function ($expense) {
                $expense->amount_minor = (string) $expense->amount_minor;

                return $expense;
            })->all();
            $line->weight_difference_grams = $line->weighbridge_weight_grams === null ? null : $line->weighbridge_weight_grams - $line->purchase_weight_grams;
            foreach (['purchase_weight', 'weighbridge_weight', 'weight_difference'] as $weight) {
                $grams = $line->{$weight.'_grams'};
                $line->{$weight.'_kg'} = $grams === null ? null : bcdiv((string) $grams, '1000', 3);
            }
            foreach (['price_per_ton_minor', 'freight_irr', 'supplier_minor', 'landed_irr'] as $field) {
                if ($line->$field !== null) {
                    $line->$field = (string) $line->$field;
                }
            }

            return $line;
        });

        return array_replace((array) $invoice, [
            'total_minor' => $invoice->total_minor === null ? null : (string) $invoice->total_minor,
            'outstanding_minor' => $invoice->status === 'draft' ? null : $this->outstanding($invoice),
            'lines' => $lines, 'allocations' => $this->allocations($id),
        ]);
    }

    private function allocations(int $id): array
    {
        return DB::table('ac_purchase_allocations as a')
            ->leftJoin('ac_fund_documents as f', 'f.id', '=', 'a.fund_document_id')
            ->leftJoin('ac_cheques as c', 'c.id', '=', 'a.cheque_id')
            ->leftJoin('ac_journals as r', 'r.reverse_of_id', '=', 'f.journal_id')
            ->where('a.invoice_id', $id)->orderBy('a.id')
            ->get(['a.*', 'c.status as cheque_status', 'r.id as reversal_id'])->map(function ($row) {
                $row->amount_minor = (string) $row->amount_minor;
                $row->effective = $row->fund_document_id ? $row->reversal_id === null : in_array($row->cheque_status, ['registered', 'collected'], true);

                return $row;
            })->all();
    }

    private function outstanding(object $invoice): string
    {
        if ($invoice->status === 'reversed') {
            return '0';
        }
        $balance = (string) $invoice->total_minor;
        foreach ($this->allocations($invoice->id) as $row) {
            if ($row->effective) {
                $balance = bcsub($balance, $row->amount_minor, 0);
            }
        }

        return $balance;
    }

    private function reversed(int $journal): bool
    {
        return DB::table('ac_journals')->where('reverse_of_id', $journal)->exists();
    }

    private function invoice(int $id): object
    {
        $invoice = DB::table('ac_purchase_invoices')->find($id);
        abort_unless($invoice, 404);

        return $invoice;
    }

    private function rate(string $currency, string $rate): ExchangeRate
    {
        try {
            return new ExchangeRate($currency, $rate);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['rial_rate' => $exception->getMessage()]);
        }
    }

    private function account(int $id, string $type): void
    {
        abort_unless(DB::table('ac_accounts')->where('id', $id)->where('type', $type)->exists()
            && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $id)->exists(), 422);
    }

    private function command(int $actor, string $key, array $identity, Closure $operation): array
    {
        return $this->ledger->write(function () use ($actor, $key, $identity, $operation) {
            $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            $record = DB::table('ac_purchase_commands')->where('actor_id', $actor)->where('request_key', $key)->first();
            if ($record) {
                abort_unless(hash_equals($record->fingerprint, $hash), 409);

                return json_decode($record->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $result = $operation();
            DB::table('ac_purchase_commands')->insert(['actor_id' => $actor, 'request_key' => $key, 'fingerprint' => $hash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        });
    }
}
