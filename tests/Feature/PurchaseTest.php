<?php

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs(stageUser(Role::Accountant));
    $this->supplier = (int) $this->postJson('/api/v1/parties', array_replace(partyInput(), ['roles' => ['supplier']]))->assertCreated()->json('id');
    $this->postJson('/api/v1/finance/periods', ['year' => 1405])->assertCreated();
    foreach (['stock' => 'asset', 'payable' => 'liability', 'freight' => 'liability', 'bank' => 'asset', 'cash' => 'asset', 'cheques' => 'liability'] as $name => $type) {
        $this->accounts[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type]);
    }
    $this->url = '/api/v1/purchase-invoices';
});

function purchaseData($test): array
{
    return ['supplier_id' => $test->supplier, 'date' => '1405-01-01', 'currency_code' => 'IRR', 'rial_rate' => '1',
        'inventory_account_id' => $test->accounts['stock'], 'payable_account_id' => $test->accounts['payable'],
        'freight_account_id' => $test->accounts['freight'], 'lines' => [
            ['name_fa' => 'سنگ الف', 'stone_code' => 'fixture-1', 'purchase_weight_kg' => '2000', 'price_per_ton_minor' => 1000000, 'freight_irr' => 300000],
            ['name_fa' => 'سنگ ب', 'stone_code' => 'fixture-2', 'purchase_weight_kg' => '3000', 'price_per_ton_minor' => 800000, 'freight_irr' => 200000],
        ]];
}

function postedPurchase($test): string
{
    $draft = $test->postJson($test->url, purchaseData($test))->assertCreated();
    $url = $test->url.'/'.$draft->json('id');
    $test->postJson($url.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'purchase-post-1'])->assertOk();

    return $url;
}

it('requires a manual normalized stone code at posting and rejects duplicates atomically', function () {
    $accountant = auth()->user();
    $data = purchaseData($this);
    $data['lines'][0]['stone_code'] = '   ';
    $first = $this->postJson($this->url, $data)->assertCreated()->assertJsonPath('lines.0.stone_code', null)->json('id');
    $post = fn ($id, $version) => $this->postJson("$this->url/$id/post", [], [
        'If-Match' => '"'.$version.'"', 'Idempotency-Key' => 'stone-post-'.$id.'-'.$version,
    ]);
    $post($first, 1)->assertUnprocessable()->assertJsonPath('errors.0.field', 'lines.0.stone_code');
    $data['lines'][0]['stone_code'] = '  Ab-۱۲٣  ';
    $data['lines'][1]['stone_code'] = 'aB-١۲3';
    $this->patchJson("$this->url/$first", $data, ['If-Match' => '"1"'])->assertOk()
        ->assertJsonPath('lines.0.stone_code', 'ab-123');
    $post($first, 2)->assertUnprocessable()->assertJsonPath('errors.0.field', 'lines.1.stone_code')
        ->assertJsonPath('errors.0.message', 'این کد سنگ در همین فاکتور تکرار شده است.');
    $this->assertDatabaseCount('ac_journals', 0);

    $data['lines'] = [$data['lines'][0]];
    $second = $this->postJson($this->url, $data)->assertCreated()->json('id');
    $post($second, 1)->assertOk();
    $data['lines'][] = array_replace($data['lines'][0], ['stone_code' => 'free-001']);
    $data['lines'] = array_reverse($data['lines']);
    $third = $this->postJson($this->url, $data)->assertCreated()->json('id');
    $post($third, 1)->assertUnprocessable()->assertJsonPath('errors.0.field', 'lines.1.stone_code')
        ->assertJsonPath('errors.0.message', 'این کد قبلاً برای سنگ دیگری ثبت شده است.');
    $this->assertDatabaseCount('ac_journals', 1);
    $this->assertDatabaseCount('products', 1);
    $product = DB::table('products')->where('stone_code', 'ab-123')->value('id');
    $this->getJson($this->url.'?'.http_build_query(['stone_code' => 'AB-۱۲۳']))->assertOk()->assertJsonPath('total', 3);
    $this->patchJson("$this->url/$second", $data, ['If-Match' => '"2"'])->assertConflict();

    $this->actingAs(stageUser(Role::Admin));
    $this->postJson("$this->url/$second/reverse", ['date' => '1405-01-02'], ['Idempotency-Key' => 'stone-reverse'])->assertOk();
    $this->assertDatabaseHas('products', ['id' => $product, 'status' => 'void', 'stone_code' => null]);
    $this->actingAs($accountant);
    $this->getJson("$this->url/$second")->assertOk()->assertJsonPath('lines.0.stone_code', 'ab-123');
    $post($third, 1)->assertOk();
    expect(DB::table('products')->where('stone_code', 'ab-123')->value('id'))->not->toBe($product);
});

it('posts the D11 example once, preserves invoices, records precise weighbridge and reverses as admin', function () {
    $draft = $this->postJson($this->url, purchaseData($this))->assertCreated()->assertHeader('ETag', '"1"');
    $this->assertDatabaseCount('products', 0);
    $this->assertDatabaseCount('ac_journals', 0);
    $url = $this->url.'/'.$draft->json('id');
    $this->patchJson($url, purchaseData($this), ['If-Match' => '"1"'])->assertOk()->assertHeader('ETag', '"2"');
    $headers = ['If-Match' => '"2"', 'Idempotency-Key' => 'purchase-post-1'];
    $result = $this->postJson($url.'/post', [], $headers)->assertOk()->json();
    $this->postJson($url.'/post', [], $headers)->assertOk()->assertExactJson($result);
    $this->postJson($url.'/post', [], array_replace($headers, ['Idempotency-Key' => 'purchase-post-2']))->assertConflict();
    $this->assertDatabaseCount('products', 2);
    $this->assertDatabaseCount('ac_journals', 1);
    $this->assertDatabaseHas('ac_journal_lines', ['account_id' => $this->accounts['payable'], 'credit_minor' => 4400000, 'party_id' => $this->supplier]);
    expect((int) DB::table('ac_journal_lines')->where('account_id', $this->accounts['stock'])->sum('debit_minor'))->toBe(4900000);
    $detail = $this->getJson($url)->assertJsonPath('lines.0.landed_irr', '2300000')->assertJsonPath('lines.1.landed_irr', '2600000');
    $line = $detail->json('lines.0.id');
    $product = $detail->json('lines.0.product_id');
    $this->patchJson($url.'/lines/'.$line.'/weighbridge', ['weighbridgeWeightKg' => '1995.125'], ['If-Match' => '"3"'])
        ->assertOk()->assertJsonPath('lines.0.weight_difference_kg', '-4.875')->assertJsonPath('lines.0.landed_irr', '2300000');
    $this->assertDatabaseHas('products', ['id' => $product, 'weighbridge_weight_grams' => 1995125, 'status' => 'unpublished']);
    $this->assertDatabaseHas('ac_posting_audits', ['target_type' => 'purchase_line', 'target_id' => $line, 'action' => 'weighbridge']);
    $this->patchJson($url, purchaseData($this), ['If-Match' => '"4"'])->assertConflict();
    $this->postJson($url.'/reverse', ['date' => '1405-01-02'], ['Idempotency-Key' => 'reverse-001'])->assertForbidden();
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($url)->assertForbidden();
    $this->postJson($this->url, purchaseData($this))->assertForbidden();
    $this->actingAs(stageUser(Role::Admin));
    $this->postJson($url.'/reverse', ['date' => '1405-01-02'], ['Idempotency-Key' => 'reverse-001'])->assertOk()->assertJsonPath('status', 'reversed');
    $this->assertDatabaseHas('products', ['id' => $product, 'status' => 'void']);
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
});

it('rounds mixed purchase and freight without losing the IRR balance', function () {
    $entry = array_replace(purchaseData($this), ['currency_code' => 'USD', 'rial_rate' => '50', 'lines' => array_fill(0, 2,
        ['name_fa' => 'نمونه', 'purchase_weight_kg' => '1000.000', 'price_per_ton_minor' => 1, 'freight_irr' => 7])]);
    foreach ($entry['lines'] as $index => &$line) {
        $line['stone_code'] = 'rounding-'.$index;
    }
    unset($line);
    $draft = $this->postJson($this->url, $entry)->assertCreated();
    $url = $this->url.'/'.$draft->json('id');
    $this->postJson($url.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'purchase-post-1'])->assertOk();
    $this->getJson($url)->assertJsonPath('total_minor', '2')->assertJsonPath('lines.0.landed_irr', '8')->assertJsonPath('lines.1.landed_irr', '7');
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
});

it('rolls back products, posting and audit after failure mid-post', function () {
    $draft = $this->postJson($this->url, purchaseData($this))->assertCreated();
    $count = DB::table('ac_posting_audits')->count();
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'products')) {
            throw new RuntimeException('fixture failure after journal posting');
        }
    });
    try {
        $this->postJson($this->url.'/'.$draft->json('id').'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'purchase-post-1'])->assertServerError();
    } finally {
        $armed = false;
    }
    $this->assertDatabaseCount('products', 0);
    $this->assertDatabaseCount('ac_journals', 0);
    $this->assertDatabaseCount('ac_posting_audits', $count);
    $this->assertDatabaseHas('ac_purchase_invoices', ['id' => $draft->json('id'), 'status' => 'draft']);
});

it('allocates cash, bank transfer payment and issued cheque once and restores balance after bounce', function () {
    $url = postedPurchase($this);
    $allocate = fn ($key, $kind, $id, $amount) => $this->postJson($url.'/allocations',
        ['kind' => $kind, 'source_id' => $id, 'amount_minor' => $amount], ['Idempotency-Key' => $key]);
    foreach (['cash', 'bank'] as $kind) {
        $fund = $this->postJson('/api/v1/finance/funds', ['name' => $kind, 'kind' => $kind,
            'ledger_account_id' => $this->accounts[$kind], 'currency' => 'IRR'])->assertCreated()->json('id');
        $payment = $this->postJson('/api/v1/finance/movements', ['kind' => 'payment', 'fund_id' => $fund, 'date' => '1405-01-02',
            'offset_account_id' => $this->accounts['payable'], 'party_id' => $this->supplier, 'amount_minor' => 1000000])->assertCreated()->json('id');
        $lookup = '/api/v1/lookups/purchase-source?source=fund&parent='.basename($url);
        $this->getJson($lookup)->assertOk()->assertJsonPath('items.0.id', (string) $payment);
        $allocate('payment-'.$kind, 'fund', $payment, 1000000)->assertCreated();
        $this->getJson($lookup)->assertOk()->assertJsonCount(0, 'items');
        $allocate('payment-extra-'.$kind, 'fund', $payment, 1)->assertConflict();
    }
    $book = $this->postJson('/api/v1/finance/chequebooks', ['cash_account_id' => $fund, 'label' => 'Fixture', 'first_number' => '1', 'last_number' => '10'])->assertCreated()->json('id');
    $cheque = $this->postJson('/api/v1/finance/cheques', ['direction' => 'issued', 'party_id' => $this->supplier,
        'chequebook_id' => $book, 'cheque_number' => '1', 'bank_name' => 'Fixture', 'issued_on' => '1405-01-02', 'due_on' => '1405-01-04', 'date' => '1405-01-02',
        'currency_code' => 'IRR', 'amount_minor' => 3000000, 'party_account_id' => $this->accounts['payable'], 'clearing_account_id' => $this->accounts['cheques']],
        ['Idempotency-Key' => 'fixture-cheque'])->assertCreated()->json('id');
    $count = DB::table('ac_journals')->count();
    $allocate('too-much', 'cheque', $cheque, 2400001)->assertConflict();
    $allocate('cheque-paid', 'cheque', $cheque, 2000000)->assertCreated()->assertJsonPath('outstanding_minor', '400000');
    $allocate('cheque-paid', 'cheque', $cheque, 2000000)->assertCreated()->assertJsonPath('outstanding_minor', '400000');
    $this->assertDatabaseCount('ac_journals', $count);
    $this->postJson("/api/v1/finance/cheques/$cheque/transition", ['status' => 'bounced', 'date' => '1405-01-05'],
        ['Idempotency-Key' => 'fixture-bounce'])->assertOk();
    $this->getJson($url)->assertJsonPath('outstanding_minor', '2400000')->assertJsonPath('allocations.2.effective', false);
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
});
