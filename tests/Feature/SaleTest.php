<?php

use App\Modules\Core\Domain\Role;
use App\Modules\Sales\SiteReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class SaleBalanceTestCase extends TestCase
{
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $bad = DB::table('ac_journal_lines')->groupBy('journal_id', 'currency')->select('journal_id', 'currency')
            ->havingRaw('SUM(debit_minor) <> SUM(credit_minor) OR SUM(rial_minor) <> 0')->get();
        $this->assertCount(0, $bad, "Unbalanced journal after $method $uri");

        return $response;
    }
}

uses(SaleBalanceTestCase::class, RefreshDatabase::class);

it('quotes, discounts, posts and reverses the weighed purchase without duplicate effects', function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs($accountant ??= stageUser(Role::Accountant));
    $party = (int) $this->postJson('/api/v1/parties', array_replace(partyInput(), ['roles' => ['supplier', 'customer']]))->assertCreated()->json('id');
    $this->postJson('/api/v1/finance/periods', ['year' => 1405])->assertCreated();
    foreach (['stock' => 'asset', 'payable' => 'liability', 'freight' => 'liability', 'ar' => 'asset', 'income' => 'revenue', 'cogs' => 'expense'] as $name => $type) {
        $accounts[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type]);
    }
    $purchase = $this->postJson('/api/v1/purchase-invoices', [
        'supplier_id' => $party, 'date' => '1405-01-01', 'currency_code' => 'IRR', 'rial_rate' => '1',
        'inventory_account_id' => $accounts['stock'], 'payable_account_id' => $accounts['payable'],
        'freight_account_id' => $accounts['freight'], 'lines' => [
            ['name_fa' => 'سنگ الف', 'stone_code' => 'fixture-1', 'purchase_weight_kg' => '2000', 'price_per_ton_minor' => 1000000, 'freight_irr' => 300000],
            ['name_fa' => 'سنگ ب', 'stone_code' => 'fixture-2', 'purchase_weight_kg' => '1000', 'price_per_ton_minor' => 1000000, 'freight_irr' => 0],
            ['name_fa' => 'سنگ پ', 'stone_code' => 'fixture-3', 'purchase_weight_kg' => '1000', 'price_per_ton_minor' => 1000000, 'freight_irr' => 0],
        ],
    ])->assertCreated();
    $purchaseUrl = '/api/v1/purchase-invoices/'.$purchase->json('id');
    $this->postJson($purchaseUrl.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'sale-test-purchase'])->assertOk();
    $detail = $this->getJson($purchaseUrl)->assertOk();
    $stone = $detail->json('lines.0.product_id');
    $weighUrl = $purchaseUrl.'/lines/'.$detail->json('lines.0.id').'/weighbridge';
    $sale = [
        'kind' => 'proforma', 'buyer_id' => $party, 'date' => '1405-01-02', 'currency_code' => 'USD', 'rate_type' => 'floating', 'rial_rate' => '50000',
        'discount_minor' => 11, 'inventory_account_id' => $accounts['stock'], 'receivable_account_id' => $accounts['ar'],
        'cost_account_id' => $accounts['cogs'], 'revenue_account_id' => $accounts['income'],
        'lines' => [['product_id' => $stone, 'price_per_ton_minor' => 3007, 'discount_minor' => 3]],
    ];
    $sales = '/api/v1/sales-invoices';
    $header = ['Idempotency-Key' => 'sale-test-proforma'];
    $this->postJson($sales, $sale, $header)->assertConflict();
    $this->patchJson($weighUrl, ['weighbridgeWeightKg' => '2000.000'], ['If-Match' => '"2"'])->assertOk();
    foreach ([1, 2] as $index) {
        $this->patchJson($purchaseUrl.'/lines/'.$detail->json("lines.$index.id").'/weighbridge',
            ['weighbridgeWeightKg' => '1000'], ['If-Match' => '"'.(3 + $index - 1).'"'])->assertOk();
    }
    $multi = array_replace($sale, ['discount_minor' => 7, 'lines' => [
        ['product_id' => $stone, 'price_per_ton_minor' => 50, 'discount_minor' => 0],
        ['product_id' => $detail->json('lines.1.product_id'), 'price_per_ton_minor' => 200, 'discount_minor' => 0],
        ['product_id' => $detail->json('lines.2.product_id'), 'price_per_ton_minor' => 300, 'discount_minor' => 0],
    ]]);
    $multiQuote = $this->postJson($sales, $multi, ['Idempotency-Key' => 'sale-multi-discount'])->assertCreated()
        ->assertJsonPath('net_minor', '593')->json('lines');
    expect(array_column($multiQuote, 'invoice_share_minor'))->toBe(['1', '2', '4']);
    $quote = $this->postJson($sales, $sale, $header)->assertCreated()->assertJsonPath('proforma_number', 2)
        ->assertJsonPath('net_minor', '6000')->assertJsonPath('lines.0.invoice_share_minor', '11')
        ->assertJsonPath('lines.0.profit_irr', '700000');
    $this->postJson($sales, $sale, $header)->assertCreated()->assertExactJson($quote->json());
    $this->assertDatabaseCount('ac_journals', 1);
    $url = $sales.'/'.$quote->json('id');
    $this->getJson($url)->assertOk()->assertJsonPath('lines.0.stone_code', 'fixture-1');
    $this->getJson($sales.'?'.http_build_query(['stone_code' => 'FIXTURE-۱']))->assertOk()->assertJsonPath('total', 2);
    $this->postJson($url.'/post', [], ['Idempotency-Key' => 'sale-test-convert'])->assertOk()->assertJsonPath('invoice_number', 1);
    $this->assertDatabaseHas('products', ['id' => $stone, 'status' => 'sold']);
    $this->patchJson($weighUrl, ['weighbridgeWeightKg' => '1990.000'], ['If-Match' => '"5"'])->assertConflict();
    $this->postJson($sales, array_replace($sale, ['kind' => 'invoice']), ['Idempotency-Key' => 'sale-test-duplicate'])->assertConflict();
    $this->assertDatabaseCount('ac_journals', 2);
    $this->postJson($url.'/reverse', ['date' => '1405-01-03'], ['Idempotency-Key' => 'sale-test-reverse'])->assertForbidden();
    $bank = DB::table('ac_accounts')->insertGetId(['code' => 'bank', 'name_fa' => 'bank', 'name_en' => 'bank', 'type' => 'asset']);
    $fund = $this->postJson('/api/v1/finance/funds', ['name' => 'Fixture', 'kind' => 'bank',
        'ledger_account_id' => $bank, 'currency' => 'USD'])->assertCreated()->json('id');
    $receipt = $this->postJson('/api/v1/finance/movements', ['kind' => 'receipt', 'fund_id' => $fund, 'date' => '1405-01-03',
        'offset_account_id' => $accounts['ar'], 'party_id' => $party, 'amount_minor' => 4000, 'rates' => ['USD' => '50000']])->assertCreated()->json('id');
    $alloc = $this->postJson($url.'/allocations', ['kind' => 'fund', 'source_id' => $receipt, 'amount_minor' => 4000],
        ['Idempotency-Key' => 'sale-test-allocate'])->assertCreated()->assertJsonPath('outstanding_minor', '2000')->json('id');
    $this->postJson($url.'/allocations', ['kind' => 'fund', 'source_id' => $receipt, 'amount_minor' => 1],
        ['Idempotency-Key' => 'sale-test-extra'])->assertConflict();
    $gain = DB::table('ac_accounts')->insertGetId(['code' => 'gain', 'name_fa' => 'gain', 'name_en' => 'gain', 'type' => 'revenue']);
    $bridge = DB::table('ac_accounts')->insertGetId(['code' => 'bridge', 'name_fa' => 'bridge', 'name_en' => 'bridge', 'type' => 'asset']);
    $settlement = DB::table('ac_accounts')->insertGetId(['code' => 'gateway', 'name_fa' => 'gateway', 'name_en' => 'gateway', 'type' => 'asset']);
    config(['sales.fx_gain_account_id' => $gain, 'sales.fx_bridge_account_id' => $bridge,
        'sales.gateway_settlement_account_id' => $settlement, 'sales.customer_advance_account_id' => $accounts['freight']]);
    $receipt2 = $this->postJson('/api/v1/finance/movements', ['kind' => 'receipt', 'fund_id' => $fund, 'date' => '1405-01-03',
        'offset_account_id' => $accounts['ar'], 'party_id' => $party, 'amount_minor' => 1000, 'rates' => ['USD' => '55000']])->assertCreated()->json('id');
    $floating = $this->postJson($url.'/allocations', ['kind' => 'fund', 'source_id' => $receipt2, 'amount_minor' => 1000],
        ['Idempotency-Key' => 'sale-test-floating'])->assertCreated()->assertJsonPath('outstanding_minor', '1000')->json('id');
    $adjustment = DB::table('ac_sale_allocations')->where('id', $floating)->value('adjustment_journal_id');
    $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $adjustment, 'account_id' => $gain, 'rial_minor' => -50000]);
    $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $adjustment, 'account_id' => $accounts['ar'], 'rial_minor' => 50000]);
    $shared = $this->postJson('/api/v1/finance/movements', ['kind' => 'receipt', 'fund_id' => $fund, 'date' => '1405-01-03',
        'offset_account_id' => $accounts['ar'], 'party_id' => $party, 'amount_minor' => 600, 'rates' => ['USD' => '55000']])->assertCreated()->json('id');
    $adjustments = [];
    foreach ([200, 400] as $part) {
        $allocated = $this->postJson($url.'/allocations', ['kind' => 'fund', 'source_id' => $shared, 'amount_minor' => $part],
            ['Idempotency-Key' => 'shared-receipt-'.$part])->assertCreated()->json('id');
        $adjustments[] = DB::table('ac_sale_allocations')->where('id', $allocated)->value('adjustment_journal_id');
    }
    $this->getJson($url)->assertJsonPath('outstanding_minor', '400');
    $this->actingAs($admin ??= stageUser(Role::Admin));
    $sharedJournal = DB::table('ac_fund_documents')->where('id', $shared)->value('journal_id');
    $this->postJson('/api/v1/finance/journals/'.$sharedJournal.'/reverse', ['date' => '1405-01-04'])->assertCreated();
    foreach ($adjustments as $journal) {
        $this->assertDatabaseHas('ac_journals', ['reverse_of_id' => $journal]);
    }
    $this->getJson($url)->assertJsonPath('outstanding_minor', '1000');
    $this->actingAs($accountant ??= stageUser(Role::Accountant));
    $service = app(SiteReceiptService::class);
    $actor = (int) auth()->id();
    $advance = $service->recordVerified($actor, 'TEST-REF-001', 'TEST-RES', $party, 550000, '2026-03-23');
    expect($service->recordVerified($actor, 'TEST-REF-001', 'TEST-RES', $party, 550000, '2026-03-23'))->toBe($advance);
    $this->assertDatabaseCount('ac_gateway_advances', 1);
    $match = $this->postJson($url.'/advances', ['source_id' => $advance, 'amount_minor' => 1000, 'rial_rate' => '55000', 'date' => '1405-01-03'],
        ['Idempotency-Key' => 'sale-test-advance'])->assertCreated()->assertJsonPath('outstanding_minor', '0')->json('id');
    $this->postJson($url.'/allocations/'.$match.'/remove', ['date' => '1405-01-03'],
        ['Idempotency-Key' => 'sale-test-advance-remove'])->assertOk()->assertJsonPath('outstanding_minor', '1000');
    $this->postJson($url.'/allocations/'.$floating.'/remove', ['date' => '1405-01-03'],
        ['Idempotency-Key' => 'sale-test-floating-remove'])->assertOk()->assertJsonPath('outstanding_minor', '2000');
    $this->assertDatabaseHas('ac_journals', ['reverse_of_id' => $adjustment]);
    foreach (['rc', 'dc'] as $name) {
        $accounts[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => 'asset']);
    }
    $cheque = $this->postJson('/api/v1/finance/cheques', [
        'direction' => 'received', 'party_id' => $party, 'bank_name' => 'Fixture', 'cheque_number' => '19',
        'issued_on' => '1405-01-03', 'due_on' => '1405-01-04', 'date' => '1405-01-03',
        'currency_code' => 'USD', 'amount_minor' => 1000, 'party_account_id' => $accounts['ar'],
        'clearing_account_id' => $accounts['rc'], 'deposit_account_id' => $accounts['dc'], 'rates' => ['USD' => '55000'],
    ], ['Idempotency-Key' => 'sale-test-cheque'])->assertCreated()->json('id');
    $chequeAllocation = $this->postJson($url.'/allocations', ['kind' => 'cheque', 'source_id' => $cheque, 'amount_minor' => 1000],
        ['Idempotency-Key' => 'sale-test-cheque-allocation'])->assertCreated()->assertJsonPath('outstanding_minor', '1000')->json('id');
    $chequeAdjustment = DB::table('ac_sale_allocations')->where('id', $chequeAllocation)->value('adjustment_journal_id');
    $this->postJson('/api/v1/finance/cheques/'.$cheque.'/transition', ['status' => 'bounced', 'date' => '1405-01-05'],
        ['Idempotency-Key' => 'sale-test-cheque-bounce'])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('outstanding_minor', '2000');
    $this->assertDatabaseHas('ac_journals', ['reverse_of_id' => $chequeAdjustment]);
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($url)->assertForbidden();
    $this->postJson($sales, $sale, $header)->assertForbidden();
    $this->actingAs($admin ??= stageUser(Role::Admin));
    $this->postJson($url.'/reverse', ['date' => '1405-01-03'], ['Idempotency-Key' => 'sale-test-reverse'])->assertConflict();
    $this->postJson($url.'/allocations/'.$alloc.'/remove', [], ['Idempotency-Key' => 'sale-test-remove'])
        ->assertOk()->assertJsonPath('outstanding_minor', '6000');
    $this->postJson($url.'/reverse', ['date' => '1405-01-03'], ['Idempotency-Key' => 'sale-test-reverse'])->assertOk();
    $this->assertDatabaseHas('products', ['id' => $stone, 'status' => 'available']);
    foreach (['fixed', 'floating'] as $type) {
        $invoiceInput = array_replace($sale, ['kind' => 'invoice', 'rate_type' => $type, 'discount_minor' => 0,
            'lines' => [['product_id' => $stone, 'price_per_ton_minor' => 5000, 'discount_minor' => 0]]]);
        $invoiceId = $this->postJson($sales, $invoiceInput, ['Idempotency-Key' => 'd11-invoice-'.$type])
            ->assertCreated()->assertJsonPath('net_minor', '10000')->json('id');
        $rate = $type === 'fixed' ? '50000' : '55000';
        $receipt = $this->postJson('/api/v1/finance/movements', ['kind' => 'receipt', 'fund_id' => $fund, 'date' => '1405-01-03',
            'offset_account_id' => $accounts['ar'], 'party_id' => $party, 'amount_minor' => 4000, 'rates' => ['USD' => $rate]])
            ->assertCreated()->json('id');
        $journal = DB::table('ac_fund_documents')->where('id', $receipt)->value('journal_id');
        $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $journal, 'account_id' => $bank,
            'rial_minor' => $type === 'fixed' ? 2000000 : 2200000]);
        $allocation = $this->postJson("$sales/$invoiceId/allocations",
            ['kind' => 'fund', 'source_id' => $receipt, 'amount_minor' => 4000], ['Idempotency-Key' => 'd11-alloc-'.$type])
            ->assertCreated()->assertJsonPath('outstanding_minor', '6000')->json('id');
        $fx = DB::table('ac_sale_allocations')->where('id', $allocation)->value('adjustment_journal_id');
        if ($type === 'fixed') {
            expect($fx)->toBeNull();
        } else {
            $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $fx, 'account_id' => $gain, 'rial_minor' => -200000]);
            $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $fx, 'account_id' => $accounts['ar'], 'rial_minor' => 200000]);
        }
        $this->postJson("$sales/$invoiceId/allocations/$allocation/remove", ['date' => '1405-01-03'],
            ['Idempotency-Key' => 'd11-remove-'.$type])->assertOk();
        $this->postJson("$sales/$invoiceId/reverse", ['date' => '1405-01-03'], ['Idempotency-Key' => 'd11-reverse-'.$type])->assertOk();
    }
    $tiny = array_replace($sale, ['kind' => 'invoice', 'rial_rate' => '50', 'rate_type' => 'fixed', 'discount_minor' => 0,
        'lines' => [['product_id' => $stone, 'price_per_ton_minor' => 2, 'discount_minor' => 1]]]);
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'ac_journals')) {
            throw new RuntimeException('fixture failure after product update');
        }
    });
    try {
        $this->postJson($sales, $tiny, ['Idempotency-Key' => 'sale-rounding-fixture'])->assertServerError();
    } finally {
        $armed = false;
    }
    $this->assertDatabaseHas('products', ['id' => $stone, 'status' => 'available']);
    $tinyId = $this->postJson($sales, $tiny, ['Idempotency-Key' => 'sale-rounding-fixture'])
        ->assertCreated()->assertJsonPath('net_minor', '3')->json('id');
    for ($i = 1; $i <= 3; $i++) {
        $receiptId = $this->postJson('/api/v1/finance/movements', ['kind' => 'receipt', 'fund_id' => $fund, 'date' => '1405-01-03',
            'offset_account_id' => $accounts['ar'], 'party_id' => $party, 'amount_minor' => 1, 'rates' => ['USD' => '50']])->assertCreated()->json('id');
        $this->postJson("$sales/$tinyId/allocations", ['kind' => 'fund', 'source_id' => $receiptId, 'amount_minor' => 1],
            ['Idempotency-Key' => 'sale-rounding-receipt-'.$i])->assertCreated()->assertJsonPath('outstanding_minor', (string) (3 - $i));
    }
    expect((int) DB::table('ac_sale_allocations')->where('invoice_id', $tinyId)->sum('book_irr'))->toBe(2);
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
});
