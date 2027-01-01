<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\StoneCode;
use App\Modules\Ledger\LedgerController;
use App\Modules\Lookup\SearchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SaleController
{
    public function __construct(private SaleService $sales) {}

    public function index(Request $request)
    {
        $this->allow($request, 'sales.view');

        $code = StoneCode::filter($request);
        $rows = DB::table('ac_sales_invoices')->select('ac_sales_invoices.*')->selectSub(
            DB::table('ac_parties')->select('name_fa')->whereColumn('id', 'ac_sales_invoices.buyer_id'), 'buyer_name'
        )->when($code !== null, fn ($query) => $query->whereIn('id',
            DB::table('ac_sale_lines as l')->join('ac_purchase_lines as p', 'p.product_id', '=', 'l.product_id')
                ->where('p.stone_code', $code)->select('l.invoice_id')));
        SearchController::filter($rows, $request, 'sales');
        $status = $request->validate(['status' => 'nullable|in:posted,proforma,reversed'])['status'] ?? null;
        $rows->when($status, fn ($q) => $q->where('status', $status));
        return $rows
            ->orderByDesc('id')->paginate(in_array($request->integer('per_page'), [25, 50, 100], true) ? $request->integer('per_page') : 30)->through(function ($row) {
            $row->net_minor = (string) $row->net_minor;
            $row->jalali_date = JalaliDate::fromGregorian($row->invoice_date);

            return $row;
        });
    }

    public function show(Request $request, int $id)
    {
        $this->allow($request, 'sales.view');
        $sale = $this->sales->detail($id);
        $sale['jalali_date'] = JalaliDate::fromGregorian($sale['invoice_date']);
        $sale['buyer'] = DB::table('ac_parties')->where('id', $sale['buyer_id'])->first(['name_fa', 'name_en']);

        return $sale;
    }

    public function create(Request $request)
    {
        $actor = $this->allow($request, 'sales.write');
        $data = $request->validate([
            'kind' => 'required|in:proforma,invoice', 'buyer_id' => 'required|integer|exists:ac_parties,id',
            'date' => 'required|string', 'currency_code' => 'required|in:USD,EUR,IRR',
            'rate_type' => 'required|in:fixed,floating', 'rial_rate' => 'required|string|max:26',
            'discount_minor' => 'required|integer|min:0',
            'receivable_account_id' => 'required|integer|different:inventory_account_id|exists:ac_accounts,id',
            'revenue_account_id' => 'required|integer|exists:ac_accounts,id',
            'cost_account_id' => 'required|integer|exists:ac_accounts,id',
            'inventory_account_id' => 'required|integer|exists:ac_accounts,id',
            'lines' => 'required|array|min:1|max:50',
            'lines.*' => 'array:product_id,price_per_ton_minor,discount_minor',
            'lines.*.product_id' => 'required|integer|min:1|distinct',
            'lines.*.price_per_ton_minor' => 'required|integer|min:1',
            'lines.*.discount_minor' => 'required|integer|min:0',
        ]);
        $proforma = $data['kind'] === 'proforma';
        $data['invoice_date'] = LedgerController::date($data['date']);
        unset($data['kind'],$data['date']);

        return response()->json($this->sales->issue($actor, $this->key($request), $data, $proforma), 201);
    }

    public function convert(Request $request, int $id)
    {
        return $this->sales->convert($this->allow($request, 'sales.write'), $this->key($request), $id);
    }

    public function reverse(Request $request, int $id)
    {
        $actor = $this->allow($request, 'ledger.reverse');

        return $this->sales->reverse($actor, $this->key($request), $id,
            LedgerController::date($request->validate(['date' => 'required|string'])['date']));
    }

    public function allocate(Request $request, int $id)
    {
        $actor = $this->allow($request, 'sales.write');
        $data = $request->validate([
            'kind' => 'required|in:fund,cheque', 'source_id' => 'required|integer|min:1', 'amount_minor' => 'required|integer|min:1',
        ]);

        return response()->json($this->sales->allocate($actor, $this->key($request), $id, $data), 201);
    }

    public function matchAdvance(Request $request, int $id)
    {
        $actor = $this->allow($request, 'sales.write');
        $data = $request->validate(['source_id' => 'required|integer|min:1', 'amount_minor' => 'required|integer|min:1',
            'rial_rate' => 'required|string|max:26', 'date' => 'required|string']);
        $data['date'] = LedgerController::date($data['date']);

        return response()->json($this->sales->matchAdvance($actor, $this->key($request), $id, $data), 201);
    }

    public function unallocate(Request $request, int $id, int $allocation)
    {
        $data = $request->validate(['date' => 'sometimes|required|string']);
        $date = isset($data['date']) ? LedgerController::date($data['date']) : null;

        return $this->sales->unallocate($this->allow($request, 'sales.write'), $this->key($request), $id, $allocation, $date);
    }

    private function allow(Request $request, string $permission): int
    {
        abort_unless($request->user()->permits($permission), 403);

        return $request->user()->id;
    }

    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/', $key), 422);

        return $key;
    }
}
