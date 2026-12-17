<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Modules\Core\Domain\ExchangeRate;
use App\Modules\Core\Domain\Money;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Ledger\Ledger;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaleService
{
    public function __construct(private Ledger $ledger, private AuditTrail $audit) {}

    public function issue(int $actor, string $key, array $data, bool $proforma): array
    {
        return $this->command($actor, $key, [$proforma, $data], function () use ($actor, $data, $proforma) {
            $input = $data['lines'];
            unset($data['lines']);
            abort_unless(DB::table('ac_parties')->where('id', $data['buyer_id'])->where('is_active', true)->whereNull('deleted_at')->exists()
                && DB::table('ac_party_roles')->where('party_id', $data['buyer_id'])->where('role_code', 'customer')->exists(), 422);
            $lines = $this->quote($data, $input);
            $id = DB::table('ac_sales_invoices')->insertGetId($data + [
                'status' => 'proforma', 'proforma_number' => $proforma ? $this->number('proforma') : null,
                'net_minor' => $this->integer(array_reduce($lines, fn ($sum, $line) => bcadd($sum, (string) $line['net_minor']), '0')),
            ]);
            DB::table('ac_sale_lines')->insert(array_map(fn ($line) => $line + ['invoice_id' => $id], $lines));
            if (! $proforma) {
                return $this->post($actor, $id);
            }
            $this->audit->record($actor, 'sale', $id, 'proforma', null, ['status' => 'proforma']);

            return $this->detail($id);
        });
    }

    public function convert(int $actor, string $key, int $id): array
    {
        return $this->command($actor, $key, ['convert', $id], fn () => $this->post($actor, $id));
    }

    private function quote(array $data, array $input): array
    {
        try {
            $rate = new ExchangeRate($data['currency_code'], $data['rial_rate']);
            $rows = [];
            $subtotal = '0';
            foreach ($input as $line) {
                $product = $this->eligible((int) $line['product_id']);
                $gross = bcadd(bcdiv(bcmul((string) $product->weighbridge_weight_grams, (string) $line['price_per_ton_minor']), '1000000', 6), '0.5', 0);
                $base = bcsub($gross, (string) $line['discount_minor']);
                abort_unless(bccomp($base, '0') > 0, 422);
                $rows[] = array_replace($line, ['base' => $base, 'weight_grams' => $product->weighbridge_weight_grams, 'landed_irr' => $product->landed_irr]);
                $subtotal = bcadd($subtotal, $base);
            }
            $discount = (string) $data['discount_minor'];
            abort_unless(bccomp($discount, $subtotal) < 0, 422);
            $cumulative = $netTotal = '0';
            $lastShare = '0';
            $lastRial = 0;
            foreach ($rows as &$row) {
                $cumulative = bcadd($cumulative, $row['base']);
                $share = bcdiv(bcmul($cumulative, $discount), $subtotal, 0);
                $row['invoice_share_minor'] = $this->integer(bcsub($share, $lastShare));
                $lastShare = $share;
                $row['net_minor'] = $this->integer(bcsub($row['base'], (string) $row['invoice_share_minor']));
                $netTotal = bcadd($netTotal, (string) $row['net_minor']);
                $rial = (new Money($this->integer($netTotal), $rate->currency))->toRial($rate)->minor;
                $row['profit_irr'] = $rial - $lastRial - $row['landed_irr'];
                $lastRial = $rial;
                unset($row['base']);
            }
            unset($row);

            return $rows;
        } catch (\InvalidArgumentException|\OverflowException $error) {
            throw ValidationException::withMessages(['lines' => $error->getMessage()]);
        }
    }

    private function post(int $actor, int $id): array
    {
        $invoice = $this->invoice($id);
        abort_unless($invoice->status === 'proforma', 409);
        foreach (['receivable_account_id' => 'asset', 'revenue_account_id' => 'revenue', 'cost_account_id' => 'expense', 'inventory_account_id' => 'asset'] as $field => $type) {
            abort_unless(DB::table('ac_accounts')->where('id', $invoice->$field)->where('type', $type)->exists()
                && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $invoice->$field)->exists(), 422);
        }
        $lines = DB::table('ac_sale_lines')->where('invoice_id', $id)->orderBy('product_id')->get();
        $amount = $invoice->net_minor;
        $currency = $invoice->currency_code;
        $posting = [
            Ledger::line($invoice->receivable_account_id, $currency, $amount, true, $invoice->buyer_id),
            Ledger::line($invoice->revenue_account_id, $currency, $amount, false),
        ];
        foreach ($lines as $line) {
            $product = $this->eligible($line->product_id);
            abort_unless($product->weighbridge_weight_grams == $line->weight_grams
                && $product->landed_irr == $line->landed_irr && $product->inventory_account_id == $invoice->inventory_account_id, 409);
            if ($line->landed_irr > 0) {
                $posting[] = Ledger::line($invoice->cost_account_id, 'IRR', $line->landed_irr, true);
                $posting[] = Ledger::line($invoice->inventory_account_id, 'IRR', $line->landed_irr, false);
            }
            DB::table('products')->where('id', $line->product_id)->update(['status' => 'sold']);
            DB::table('ac_sale_lines')->where('id', $line->id)->update(['active_product_id' => $line->product_id]);
        }
        $journal = $this->ledger->post($actor, $invoice->invoice_date, $posting, [$currency => $invoice->rial_rate], 'sale', $id);
        DB::table('ac_sales_invoices')->where('id', $id)->update(['status' => 'posted', 'invoice_number' => $this->number('sale_invoice'), 'journal_id' => $journal]);
        $this->audit->record($actor, 'sale', $id, 'post', ['status' => 'proforma'], ['journal_id' => $journal]);

        return $this->detail($id);
    }

    public function reverse(int $actor, string $key, int $id, string $date): array
    {
        return $this->command($actor, $key, ['reverse', $id, $date], function () use ($actor, $id, $date) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            abort_unless($this->outstanding($invoice) === (string) $invoice->net_minor, 409);
            $journal = $this->ledger->reverse($actor, $invoice->journal_id, $date, 'sale');
            $lines = DB::table('ac_sale_lines')->where('invoice_id', $id);
            DB::table('products')->whereIn('id', $lines->pluck('product_id'))->update(['status' => 'available']);
            $lines->update(['active_product_id' => null]);
            DB::table('ac_sales_invoices')->where('id', $id)->update(['status' => 'reversed', 'reversal_id' => $journal]);
            $this->audit->record($actor, 'sale', $id, 'reverse', ['status' => 'posted'], ['journal_id' => $journal]);

            return $this->detail($id);
        });
    }

    public function allocate(int $actor, string $key, int $id, array $data): array
    {
        return $this->command($actor, $key, ['allocate', $id, $data], function () use ($actor, $id, $data) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            $source = (int) $data['source_id'];
            $amount = (int) $data['amount_minor'];
            $column = $data['kind'] === 'fund' ? 'fund_document_id' : 'cheque_id';
            if ($column === 'fund_document_id') {
                $fund = DB::table('ac_fund_documents')->find($source);
                abort_unless($fund && $fund->kind === 'receipt'
                    && ! DB::table('ac_journals')->where('reverse_of_id', $fund->journal_id)->exists(), 422);
                $effective = DB::table('ac_journals')->where('id', $fund->journal_id)->value('effective_on');
                $line = DB::table('ac_journal_lines')->where('journal_id', $fund->journal_id)
                    ->where('account_id', $invoice->receivable_account_id)->where('party_id', $invoice->buyer_id)
                    ->where('currency', $invoice->currency_code)->where('credit_minor', '>', 0)->first();
                abort_unless($line, 422);
            } else {
                $cheque = DB::table('ac_cheques')->find($source);
                abort_unless($cheque && $cheque->direction === 'received'
                    && in_array($cheque->status, ['registered', 'deposited', 'collected'], true)
                    && $cheque->party_id == $invoice->buyer_id && $cheque->party_account_id == $invoice->receivable_account_id
                    && $cheque->currency_code === $invoice->currency_code, 422);
                $event = DB::table('ac_cheque_events')->where('cheque_id', $source)->where('event_no', 1)->first();
                $effective = $event->effective_on;
                $line = DB::table('ac_journal_lines')->where('journal_id', $event->journal_id)
                    ->where('account_id', $invoice->receivable_account_id)->where('party_id', $invoice->buyer_id)
                    ->where('credit_minor', '>', 0)->first();
                abort_unless($line, 422);
            }
            if ($invoice->rate_type === 'fixed') {
                abort_unless(bccomp($line->rial_rate, $invoice->rial_rate, 10) === 0, 422);
            }
            $used = (string) DB::table('ac_sale_allocations')->where($column, $source)->whereNull('removed_at')->sum('amount_minor');
            abort_if(bccomp(bcadd($used, (string) $amount), (string) $line->credit_minor) > 0
                || bccomp((string) $amount, $this->outstanding($invoice)) > 0, 409);
            $currency = $invoice->currency_code;
            $invoiceRial = $this->bookShare($invoice, $amount);
            $receiptRate = new ExchangeRate($currency, $line->rial_rate);
            $allocatedRial = (int) DB::table('ac_sale_allocations')->where($column, $source)
                ->whereNull('removed_at')->sum('receipt_irr');
            $receiptRemaining = abs((int) $line->rial_minor) - $allocatedRial;
            $receiptRial = bccomp(bcadd($used, (string) $amount), (string) $line->credit_minor) === 0
                ? $receiptRemaining : min($receiptRemaining, (new Money($amount, $currency))->toRial($receiptRate)->minor);
            $allocation = DB::table('ac_sale_allocations')->insertGetId([
                'invoice_id' => $id, $column => $source, 'amount_minor' => $amount, 'book_irr' => $invoiceRial, 'receipt_irr' => $receiptRial,
            ]);
            if ($invoiceRial !== $receiptRial) {
                $difference = $receiptRial - $invoiceRial;
                $gain = $difference > 0;
                $exchange = (int) config($gain ? 'sales.fx_gain_account_id' : 'sales.fx_loss_account_id');
                abort_unless(DB::table('ac_accounts')->where('id', $exchange)->where('type', $gain ? 'revenue' : 'expense')->exists(), 422);
                $journal = $this->ledger->post($actor, max($effective, $invoice->invoice_date), [
                    Ledger::line($invoice->receivable_account_id, 'IRR', abs($difference), $gain, $invoice->buyer_id),
                    Ledger::line($exchange, 'IRR', abs($difference), ! $gain),
                ], [], 'sale_fx', $allocation);
                DB::table('ac_sale_allocations')->where('id', $allocation)->update(['adjustment_journal_id' => $journal]);
            }
            $this->audit->record($actor, 'sale', $id, 'allocate', null, ['allocation_id' => $allocation, 'amount_minor' => $amount]);

            return ['id' => $allocation, 'outstanding_minor' => $this->outstanding($invoice)];
        });
    }

    public function matchAdvance(int $actor, string $key, int $id, array $data): array
    {
        return $this->command($actor, $key, ['advance', $id, $data], function () use ($actor, $id, $data) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            $advance = DB::table('ac_gateway_advances')->find($data['source_id']);
            abort_unless($advance && $advance->buyer_id == $invoice->buyer_id, 422);
            abort_unless($data['date'] >= max($invoice->invoice_date, $advance->effective_on), 422);
            $amount = (int) $data['amount_minor'];
            $outstanding = $this->outstanding($invoice);
            abort_if(bccomp((string) $amount, $outstanding) > 0, 409);
            $currency = $invoice->currency_code;
            try {
                $manual = new ExchangeRate($currency, $data['rial_rate']);
                $invoiceRate = new ExchangeRate($currency, $invoice->rial_rate);
                $consumed = (new Money($amount, $currency))->toRial($manual)->minor;
                $book = $this->bookShare($invoice, $amount);
            } catch (\InvalidArgumentException|\OverflowException $error) {
                throw ValidationException::withMessages(['rial_rate' => $error->getMessage()]);
            }
            $used = (string) DB::table('ac_sale_allocations')->where('gateway_advance_id', $advance->id)
                ->whereNull('removed_at')->sum('advance_irr');
            abort_if($consumed < 1 || bccomp(bcadd($used, (string) $consumed), (string) $advance->amount_irr) > 0, 409);

            $advanceAccount = DB::table('ac_journal_lines')->where('journal_id', $advance->journal_id)
                ->where('credit_minor', '>', 0)->value('account_id');
            abort_unless($advanceAccount, 422);
            $lines = [Ledger::line($advanceAccount, 'IRR', $consumed, true, $invoice->buyer_id),
                Ledger::line($invoice->receivable_account_id, $currency, $amount, false, $invoice->buyer_id)];
            if ($currency !== 'IRR') {
                $bridge = (int) config('sales.fx_bridge_account_id');
                abort_if(in_array($bridge, [(int) $advanceAccount, (int) $invoice->receivable_account_id, (int) config('sales.gateway_settlement_account_id')], true)
                    || DB::table('ac_cash_accounts')->where('ledger_account_id', $bridge)->exists(), 422);
                $lines[] = Ledger::line($bridge, $currency, $amount, true);
                $lines[] = Ledger::line($bridge, 'IRR', $consumed, false);
                // Adjust AR and the bridge from standalone rounded book value to the installment share.
                $rounding = (new Money($amount, $currency))->toRial($invoiceRate)->minor - $book;
                if ($rounding !== 0) {
                    $lines[] = Ledger::line($invoice->receivable_account_id, 'IRR', abs($rounding), $rounding > 0, $invoice->buyer_id);
                    $lines[] = Ledger::line($bridge, 'IRR', abs($rounding), $rounding < 0);
                }
                $difference = $consumed - $book;
                if ($difference !== 0) {
                    $gain = $difference > 0;
                    $fx = (int) config($gain ? 'sales.fx_gain_account_id' : 'sales.fx_loss_account_id');
                    abort_unless(DB::table('ac_accounts')->where('id', $fx)->where('type', $gain ? 'revenue' : 'expense')->exists(), 422);
                    $lines[] = Ledger::line($bridge, 'IRR', abs($difference), $gain);
                    $lines[] = Ledger::line($fx, 'IRR', abs($difference), ! $gain);
                }
            }
            $allocation = DB::table('ac_sale_allocations')->insertGetId([
                'invoice_id' => $id, 'gateway_advance_id' => $advance->id, 'advance_irr' => $consumed, 'amount_minor' => $amount, 'book_irr' => $book,
            ]);
            $journal = $this->ledger->post($actor, $data['date'], $lines, [$currency => $invoice->rial_rate], 'sale_fx', $allocation);
            DB::table('ac_sale_allocations')->where('id', $allocation)->update(['adjustment_journal_id' => $journal]);
            $this->audit->record($actor, 'sale', $id, 'match_advance', null, ['allocation_id' => $allocation, 'journal_id' => $journal, 'manual_rate' => $manual->rialPerUnit]);

            return ['id' => $allocation, 'outstanding_minor' => $this->outstanding($invoice)];
        });
    }

    public function unallocate(int $actor, string $key, int $id, int $allocation, ?string $date = null): array
    {
        return $this->command($actor, $key, ['unallocate', $id, $allocation, $date], function () use ($actor, $id, $allocation, $date) {
            $invoice = $this->invoice($id);
            abort_unless($invoice->status === 'posted', 409);
            $row = DB::table('ac_sale_allocations')->where('id', $allocation)->where('invoice_id', $id)->first();
            abort_unless($row, 404);
            abort_if($row->removed_at !== null, 409);
            if ($row->adjustment_journal_id) {
                abort_unless($date !== null, 422);
                $this->reverseAdjustment($actor, $row->adjustment_journal_id, $date);
            }
            DB::table('ac_sale_allocations')->where('id', $allocation)->update(['removed_at' => now('UTC')]);
            $this->audit->record($actor, 'sale', $id, 'unallocate', ['allocation_id' => $allocation], null);

            return ['id' => $allocation, 'outstanding_minor' => $this->outstanding($invoice)];
        });
    }

    public function reverseSourceAdjustments(int $actor, string $column, int $source, string $date): void
    {
        foreach (DB::table('ac_sale_allocations')->where($column, $source)->whereNull('removed_at')
            ->whereNotNull('adjustment_journal_id')->pluck('adjustment_journal_id') as $journal) {
            $this->reverseAdjustment($actor, $journal, $date);
        }
    }

    private function reverseAdjustment(int $actor, int $journal, string $date): void
    {
        if (! DB::table('ac_journals')->where('reverse_of_id', $journal)->exists()) {
            $this->ledger->reverse($actor, $journal, $date, 'sale_fx');
        }
    }

    private function allocations(int $id): array
    {
        return DB::table('ac_sale_allocations as a')
            ->leftJoin('ac_fund_documents as f', 'f.id', '=', 'a.fund_document_id')
            ->leftJoin('ac_journals as r', 'r.reverse_of_id', '=', 'f.journal_id')
            ->leftJoin('ac_cheques as c', 'c.id', '=', 'a.cheque_id')->where('a.invoice_id', $id)
            ->orderBy('a.id')->get(['a.*', 'r.id as reversal_id', 'c.status as cheque_status'])->map(function ($row) {
                $row->amount_minor = (string) $row->amount_minor;
                $row->effective = $row->removed_at === null && ($row->gateway_advance_id !== null || ($row->fund_document_id !== null
                    ? $row->reversal_id === null : in_array($row->cheque_status, ['registered', 'deposited', 'collected'], true)));

                return $row;
            })->all();
    }

    private function bookShare(object $invoice, int $amount): int
    {
        $rate = new ExchangeRate($invoice->currency_code, $invoice->rial_rate);
        $total = (new Money((int) $invoice->net_minor, $rate->currency))->toRial($rate)->minor;
        $allocated = 0;
        foreach ($this->allocations($invoice->id) as $row) {
            if ($row->effective) {
                $allocated += $row->book_irr;
            }
        }
        $remaining = $total - $allocated;

        return bccomp((string) $amount, $this->outstanding($invoice)) === 0
            ? $remaining : min($remaining, (new Money($amount, $rate->currency))->toRial($rate)->minor);
    }

    private function outstanding(object $invoice): string
    {
        if ($invoice->status === 'reversed') {
            return '0';
        }
        $balance = (string) $invoice->net_minor;
        foreach ($this->allocations($invoice->id) as $row) {
            if ($row->effective) {
                $balance = bcsub($balance, $row->amount_minor);
            }
        }

        return $balance;
    }

    private function eligible(int $id): object
    {
        $product = DB::table('products as p')->join('ac_purchase_lines as l', 'l.product_id', '=', 'p.id')
            ->join('ac_purchase_invoices as i', 'i.id', '=', 'l.invoice_id')
            ->leftJoin('ac_waybill_lines as w', 'w.active_purchase_line_id', '=', 'l.id')
            ->where('p.id', $id)->whereIn('p.status', ['available', 'unpublished'])->where('i.status', 'posted')
            ->where('p.weighbridge_weight_grams', '>', 0)
            ->selectRaw('p.weighbridge_weight_grams, l.landed_irr + COALESCE(w.cost_adjustment_irr,0) AS landed_irr, i.inventory_account_id')->first();
        abort_unless($product, 409);

        $product->landed_irr = (int) $product->landed_irr;

        return $product;
    }

    private function invoice(int $id): object
    {
        $invoice = DB::table('ac_sales_invoices')->find($id);
        abort_unless($invoice, 404);

        return $invoice;
    }

    public function detail(int $id): array
    {
        $invoice = (array) $this->invoice($id);
        $invoice['net_minor'] = (string) $invoice['net_minor'];
        $invoice['outstanding_minor'] = $this->outstanding((object) $invoice);
        $invoice['allocations'] = $this->allocations($id);
        $invoice['lines'] = DB::table('ac_sale_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('ac_purchase_lines as purchase', 'purchase.product_id', '=', 'p.id')
            ->where('l.invoice_id', $id)->orderBy('l.id')->get(['l.*', 'p.name_fa', 'p.name_en', 'purchase.stone_code'])->map(function ($line) {
                foreach (['price_per_ton_minor', 'discount_minor', 'invoice_share_minor', 'net_minor', 'landed_irr', 'profit_irr'] as $name) {
                    $line->$name = (string) $line->$name;
                }

                return $line;
            })->all();

        return $invoice;
    }

    private function number(string $sequence): int
    {
        $query = DB::table('ac_finance_sequences');
        $query->insertOrIgnore(['name' => $sequence, 'value' => 0]);
        $query->where('name', $sequence)->increment('value');

        return (int) $query->where('name', $sequence)->value('value');
    }

    private function integer(string $amount): int
    {
        if (bccomp($amount, (string) PHP_INT_MAX) > 0) {
            throw new \OverflowException('Amount too large.');
        }

        return (int) $amount;
    }

    private function command(int $actor, string $key, array $identity, Closure $operation): array
    {
        return $this->ledger->write(function () use ($actor, $key, $identity, $operation) {
            $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            $record = DB::table('ac_sale_commands')->where('actor_id', $actor)->where('request_key', $key)->first();
            if ($record) {
                abort_unless(hash_equals($record->fingerprint, $hash), 409);

                return json_decode($record->result, true, flags: JSON_THROW_ON_ERROR);
            }
            $result = $operation();
            DB::table('ac_sale_commands')->insert(['actor_id' => $actor, 'request_key' => $key, 'fingerprint' => $hash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        });
    }
}
