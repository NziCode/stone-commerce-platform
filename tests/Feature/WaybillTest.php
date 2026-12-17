<?php

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs(stageUser(Role::Accountant));
    $this->party = (int) $this->postJson('/api/v1/parties', array_replace(partyInput(), ['roles' => ['driver', 'supplier']]))->assertCreated()->json('id');
    $this->postJson('/api/v1/finance/periods', ['year' => 1405])->assertCreated();
    foreach (['stock' => 'asset', 'ap' => 'liability', 'freight' => 'liability', 'driver' => 'liability', 'bank' => 'asset', 'cash' => 'asset', 'eur' => 'asset',
        'pc' => 'liability', 'bridge' => 'asset', 'gain' => 'revenue', 'loss' => 'expense'] as $name => $type) {
        $this->accounts[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type]);
    }
    foreach (['bank' => 'IRR', 'cash' => 'IRR', 'eur' => 'EUR'] as $name => $currency) {
        $this->funds[$name] = $this->postJson('/api/v1/finance/funds', ['name' => $name, 'kind' => $name === 'cash' ? 'cash' : 'bank',
            'ledger_account_id' => $this->accounts[$name], 'currency' => $currency])->assertCreated()->json('id');
    }
    config(['sales.fx_gain_account_id' => $this->accounts['gain'], 'sales.fx_loss_account_id' => $this->accounts['loss'],
        'sales.fx_bridge_account_id' => $this->accounts['bridge']]);
    $this->purchaseInput = ['supplier_id' => $this->party, 'date' => '1405-01-02', 'currency_code' => 'EUR',
        'rial_rate' => '50000', 'inventory_account_id' => $this->accounts['stock'], 'payable_account_id' => $this->accounts['ap'],
        'freight_account_id' => $this->accounts['freight'], 'lines' => [
            ['name_fa' => 'fixture', 'stone_code' => 'fixture-4', 'purchase_weight_kg' => '1000', 'price_per_ton_minor' => 10000, 'freight_irr' => 100],
        ]];
    $draft = $this->postJson('/api/v1/purchase-invoices', $this->purchaseInput)->assertCreated();
    $this->purchase = '/api/v1/purchase-invoices/'.$draft->json('id');
    $this->line = $draft->json('lines.0.id');
});

function b10Payment($test, string $fund, int $account, int $amount): int
{
    return $test->postJson('/api/v1/finance/movements', ['kind' => 'payment', 'fund_id' => $test->funds[$fund], 'date' => '1405-01-04',
        'offset_account_id' => $account, 'party_id' => $test->party, 'amount_minor' => $amount,
        'rates' => $fund === 'eur' ? ['EUR' => '50000'] : []])->assertCreated()->json('id');
}

function b10Balanced(): void
{
    $issues = DB::table('ac_journal_lines')->groupBy('journal_id', 'currency')->select('journal_id', 'currency')
        ->havingRaw('SUM(debit_minor) <> SUM(credit_minor) OR SUM(rial_minor) <> 0')->get();
    expect($issues)->toHaveCount(0);
}

it('settles EUR using EUR and IRR and reverses the exact IRR exchange adjustments', function (string $irrFund) {
    $this->postJson($this->purchase.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'b10-purchase'])->assertOk();
    $allocate = fn ($key, $kind, $id, $amount, $rate = null) => $this->postJson($this->purchase.'/allocations',
        ['kind' => $kind, 'source_id' => $id, 'amount_minor' => $amount, 'payment_rate' => $rate], ['Idempotency-Key' => $key]);
    $eur = b10Payment($this, 'eur', $this->accounts['ap'], 4000);
    $allocate('b10-eur-part', 'fund', $eur, 4000)->assertCreated()->assertJsonPath('outstanding_minor', '6000');
    $irr = b10Payment($this, $irrFund, $this->accounts['ap'], 1650000);
    $first = $allocate('b10-irr-part', 'fund', $irr, 3000, '55000')->assertCreated()->assertJsonPath('outstanding_minor', '3000')->json('id');
    $allocate('b10-irr-part', 'fund', $irr, 3000, '55000')->assertCreated()->assertJsonPath('id', $first);
    $journal = DB::table('ac_purchase_allocations')->where('id', $first)->value('fx_journal_id');
    $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $journal, 'account_id' => $this->accounts['loss'], 'rial_minor' => 150000]);
    $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $journal, 'account_id' => $this->accounts['ap'], 'currency' => 'EUR', 'debit_minor' => 3000, 'rial_minor' => 1500000]);
    $book = $this->postJson('/api/v1/finance/chequebooks', ['cash_account_id' => $this->funds['bank'], 'label' => 'test',
        'first_number' => '1', 'last_number' => '10'])->assertCreated()->json('id');
    $cheque = $this->postJson('/api/v1/finance/cheques', ['direction' => 'issued', 'party_id' => $this->party, 'bank_name' => 'fixture',
        'chequebook_id' => $book, 'cheque_number' => '4', 'issued_on' => '1405-01-04', 'date' => '1405-01-04', 'due_on' => '1405-01-05',
        'currency_code' => 'IRR', 'amount_minor' => 1650000, 'party_account_id' => $this->accounts['ap'], 'clearing_account_id' => $this->accounts['pc']],
        ['Idempotency-Key' => 'b10-irr-cheque'])->assertCreated()->json('id');
    $last = $allocate('b10-irr-cheque-alloc', 'cheque', $cheque, 3000, '55000')->assertCreated()->assertJsonPath('outstanding_minor', '0')->json('id');
    expect((int) DB::table('ac_journal_lines')->where('account_id', $this->accounts['ap'])->sum('rial_minor'))->toBe(0);
    b10Balanced();
    $chequeJournal = DB::table('ac_purchase_allocations')->where('id', $last)->value('fx_journal_id');
    $this->postJson("/api/v1/finance/cheques/$cheque/transition", ['status' => 'bounced', 'date' => '1405-01-05'], ['Idempotency-Key' => 'b10-cheque-bounce'])->assertOk();
    $this->assertDatabaseHas('ac_journals', ['reverse_of_id' => $chequeJournal]);
    $this->getJson($this->purchase)->assertJsonPath('outstanding_minor', '3000');
    $this->actingAs(stageUser(Role::Admin));
    $paymentJournal = DB::table('ac_fund_documents')->where('id', $irr)->value('journal_id');
    $this->postJson("/api/v1/finance/journals/$paymentJournal/reverse", ['date' => '1405-01-05'])->assertCreated();
    $this->assertDatabaseHas('ac_journals', ['reverse_of_id' => $journal]);
    $this->getJson($this->purchase)->assertJsonPath('outstanding_minor', '6000');
    b10Balanced();
})->with(['cash', 'bank']);

it('posts clearing once regardless of order and restores balances after correction', function (bool $first) {
    $post = fn ($etag = '"1"') => $this->postJson($this->purchase.'/post', [], ['If-Match' => $etag, 'Idempotency-Key' => 'b10-purchase'])->assertOk();
    $data = ['number' => 'WR-1', 'date' => '1405-01-02', 'driver_id' => $this->party, 'plate' => 'fixture', 'origin' => 'A', 'destination' => 'B',
        'payable_account_id' => $this->accounts['driver'], 'advance_irr' => 20, 'advance_fund_id' => $this->funds['bank'], 'lines' => [
            ['purchase_line_id' => $this->line, 'weight_grams' => 1000000, 'freight_per_ton_irr' => 100],
        ]];
    $advanceAccount = DB::table('ac_accounts')->insertGetId(['code' => 'advance', 'name_fa' => 'fixture', 'name_en' => 'fixture', 'type' => 'asset']);
    config(['waybills.driver_advance_account_id' => $advanceAccount]);
    $advanceId = $this->postJson('/api/v1/waybills/advances', ['date' => '1405-01-01', 'driver_id' => $this->party,
        'fund_id' => $this->funds['bank'], 'amount_irr' => 10], ['Idempotency-Key' => 'b10-driver-advance'])->assertCreated()->json('id');
    if (! $first) {
        $post();
    }
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'ac_journals')) {
            throw new RuntimeException('fixture failure after waybill and line writes');
        }
    });
    try {
        $this->postJson('/api/v1/waybills', $data, ['Idempotency-Key' => 'b10-waybill'])->assertServerError();
    } finally {
        $armed = false;
    }
    $this->assertDatabaseCount('ac_waybills', 0);
    $this->assertDatabaseCount('ac_waybill_lines', 0);
    $response = $this->postJson('/api/v1/waybills', $data, ['Idempotency-Key' => 'b10-waybill'])->assertCreated();
    $this->postJson('/api/v1/waybills', $data, ['Idempotency-Key' => 'b10-waybill'])->assertCreated()->assertExactJson($response->json());
    if ($first) {
        $input = $this->purchaseInput;
        $input['lines'][0]['stone_code'] = 'FIXTURE-۴';
        $this->patchJson($this->purchase, $input, ['If-Match' => '"1"'])->assertOk()
            ->assertJsonPath('lines.0.id', $this->line)->assertJsonPath('lines.0.stone_code', 'fixture-4');
        $post('"2"');
    }
    expect((int) DB::table('ac_journal_lines')->where('account_id', $this->accounts['freight'])->sum('rial_minor'))->toBe(0);
    $id = $response->json('id');
    $this->getJson("/api/v1/waybills/$id")->assertJsonPath('outstanding_irr', '80')->assertJsonPath('lines.0.freight_irr', 100)
        ->assertJsonPath('lines.0.stone_code', 'fixture-4');
    $this->getJson('/api/v1/waybills?'.http_build_query(['stone_code' => 'FIXTURE-۴']))->assertOk()->assertJsonCount(1, 'rows');
    $this->postJson("/api/v1/waybills/$id/settlements", ['kind' => 'advance', 'source_id' => $advanceId, 'amount_irr' => 10, 'date' => '1405-01-03'],
        ['Idempotency-Key' => 'b10-apply-driver-advance'])->assertCreated();
    $this->getJson("/api/v1/waybills/$id")->assertJsonPath('outstanding_irr', '70');
    expect((int) DB::table('ac_journal_lines')->where('account_id', $advanceAccount)->sum('rial_minor'))->toBe(0);
    $pay = b10Payment($this, 'bank', $this->accounts['driver'], 70);
    $settle = fn ($key, $amount) => $this->postJson("/api/v1/waybills/$id/settlements", ['kind' => 'fund', 'source_id' => $pay, 'amount_irr' => $amount], ['Idempotency-Key' => $key]);
    $settle('b10-pay-driver', 70)->assertCreated();
    $settle('b10-over-driver', 1)->assertConflict();
    $this->getJson('/api/v1/waybills?unpaid=1')->assertJsonCount(0, 'rows');
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson('/api/v1/waybills')->assertForbidden();
    $this->actingAs(stageUser(Role::Admin));
    $this->postJson("/api/v1/waybills/$id/reverse", ['date' => '1405-01-05'], ['Idempotency-Key' => 'b10-reverse-waybill'])->assertConflict();
    $journal = DB::table('ac_fund_documents')->where('id', $pay)->value('journal_id');
    $this->postJson("/api/v1/finance/journals/$journal/reverse", ['date' => '1405-01-05'])->assertCreated();
    $advanceJournal = DB::table('ac_fund_documents')->where('id', $advanceId)->value('journal_id');
    $this->postJson("/api/v1/finance/journals/$advanceJournal/reverse", ['date' => '1405-01-05'])->assertCreated();
    $this->postJson("/api/v1/waybills/$id/reverse", ['date' => '1405-01-05'], ['Idempotency-Key' => 'b10-reverse-waybill'])->assertOk();
    $data['number'] = 'WR-2';
    $data['lines'][0]['freight_per_ton_irr'] = 120;
    $this->postJson('/api/v1/waybills/approved-correction', $data, ['Idempotency-Key' => 'b10-correct-waybill'])->assertCreated();
    $this->assertDatabaseHas('ac_waybill_lines', ['active_purchase_line_id' => $this->line, 'cost_adjustment_irr' => 20]);
    expect((int) DB::table('ac_journal_lines')->where('account_id', $this->accounts['freight'])->sum('rial_minor'))->toBe(0);
    b10Balanced();
})->with([true, false]);
