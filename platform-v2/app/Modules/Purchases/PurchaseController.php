<?php

declare(strict_types=1);

namespace App\Modules\Purchases;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\StoneCode;
use App\Modules\Ledger\LedgerController;
use App\Modules\Lookup\SearchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PurchaseController
{
    private const WEIGHT = '/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,3})?\z/';

    public function __construct(private PurchaseService $purchases) {}

    public function index(Request $request)
    {
        $this->allow($request, 'purchases.view');
        $code = StoneCode::filter($request);
        $rows = DB::table('ac_purchase_invoices')->select('ac_purchase_invoices.*')->selectSub(
            DB::table('ac_parties')->select('name_fa')->whereColumn('id', 'ac_purchase_invoices.supplier_id'), 'supplier_name'
        )->when($code !== null, fn ($query) => $query->whereIn('id',
            DB::table('ac_purchase_lines')->where('stone_code', $code)->select('invoice_id')));
        SearchController::filter($rows, $request, 'purchases');
        $rows = $rows
            ->orderByDesc('id')->paginate(in_array($request->integer('per_page'), [25, 50, 100], true) ? $request->integer('per_page') : 30);

        return $rows->through(function ($invoice) {
            $invoice->jalali_date = JalaliDate::fromGregorian($invoice->invoice_date);
            if ($invoice->total_minor !== null) {
                $invoice->total_minor = (string) $invoice->total_minor;
            }

            return $invoice;
        });
    }

    public function show(Request $request, int $id)
    {
        $this->allow($request, 'purchases.view');

        $purchase = $this->purchases->detail($id);
        $purchase['supplier_name'] = DB::table('ac_parties')->where('id', $purchase['supplier_id'])->value('name_fa');

        return $this->versioned($purchase);
    }

    public function create(Request $request)
    {
        $actor = $this->allow($request, 'purchases.write');

        return $this->versioned($this->purchases->draft($actor, $this->input($request)), 201);
    }

    public function edit(Request $request, int $id)
    {
        $actor = $this->allow($request, 'purchases.write');

        return $this->versioned($this->purchases->draft($actor, $this->input($request), $id, $this->version($request)));
    }

    public function post(Request $request, int $id)
    {
        $actor = $this->allow($request, 'purchases.write');

        return $this->purchases->post($actor, $this->key($request), $id, $this->version($request));
    }

    public function weigh(Request $request, int $id, int $lineId)
    {
        $actor = $this->allow($request, 'purchases.write');
        $data = $request->validate(['weighbridgeWeightKg' => ['required', 'string', 'regex:'.self::WEIGHT]]);

        return $this->versioned($this->purchases->weigh($actor, $id, $lineId, $this->grams($data['weighbridgeWeightKg']), $this->version($request)));
    }

    public function allocate(Request $request, int $id)
    {
        $actor = $this->allow($request, 'purchases.write');
        $data = $request->validate(['kind' => 'required|in:fund,cheque', 'source_id' => 'required|integer|min:1', 'amount_minor' => 'required|integer|min:1', 'payment_rate' => 'nullable|string|max:26']);

        return response()->json($this->purchases->allocate($actor, $this->key($request), $id, $data['kind'], (int) $data['source_id'], (int) $data['amount_minor'], $data['payment_rate'] ?? null), 201);
    }

    public function reverse(Request $request, int $id)
    {
        $actor = $this->allow($request, 'ledger.reverse');
        $data = $request->validate(['date' => 'required|string']);

        return $this->purchases->reverse($actor, $this->key($request), $id, LedgerController::date($data['date']));
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:ac_parties,id', 'date' => 'required|string',
            'currency_code' => 'required|in:IRR,USD,EUR', 'rial_rate' => 'required|string|max:26',
            'inventory_account_id' => 'required|integer|exists:ac_accounts,id',
            'payable_account_id' => 'required|integer|different:inventory_account_id|exists:ac_accounts,id',
            'freight_account_id' => 'required|integer|different:inventory_account_id,payable_account_id|exists:ac_accounts,id',
            'lines' => 'required|array|min:1|max:50',
            'lines.*' => 'array:name_fa,name_en,purchase_weight_kg,price_per_ton_minor,freight_irr,stone_code',
            'lines.*.stone_code' => 'nullable|string|max:100',
            'lines.*.name_fa' => 'required|string|max:255', 'lines.*.name_en' => 'nullable|string|max:255',
            'lines.*.purchase_weight_kg' => ['required', 'string', 'regex:'.self::WEIGHT],
            'lines.*.price_per_ton_minor' => 'required|integer|min:1',
            'lines.*.freight_irr' => 'required|integer|min:0',
        ]);
        $data['invoice_date'] = LedgerController::date($data['date']);
        unset($data['date']);
        foreach ($data['lines'] as &$line) {
            $line['stone_code'] = StoneCode::normalize($line['stone_code'] ?? null);
            $line['name_en'] ??= null;
            $line['purchase_weight_grams'] = $this->grams($line['purchase_weight_kg']);
            unset($line['purchase_weight_kg']);
        }
        unset($line);

        return $data;
    }

    private function grams(string $kilograms): int
    {
        $grams = (int) bcmul($kilograms, '1000', 0);
        abort_unless($grams > 0, 422);

        return $grams;
    }

    private function versioned(array $data, int $status = 200)
    {
        $data['jalali_date'] = JalaliDate::fromGregorian($data['invoice_date']);

        return response()->json($data, $status)->setEtag((string) $data['version']);
    }

    private function version(Request $request): int
    {
        $raw = $request->header('If-Match', '');
        abort_if($raw === '', 428);
        abort_unless(preg_match('/\A"([1-9][0-9]{0,9})"\z/', $raw, $match), 422);

        return (int) $match[1];
    }

    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/', $key), 422);

        return $key;
    }

    private function allow(Request $request, string $permission): int
    {
        abort_unless($request->user()->permits($permission), 403);

        return $request->user()->id;
    }
}
