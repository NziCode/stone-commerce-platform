<?php

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('posts expenses by every funding method and tracks settlements without repeating expense', function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs(stageUser(Role::Accountant));
    $party = (int) $this->postJson('/api/v1/parties', array_replace(partyInput(), ['roles' => ['supplier']]))->assertCreated()->json('id');
    $this->postJson('/api/v1/finance/periods', ['year' => 1405])->assertCreated();
    foreach (['cost' => 'expense', 'cash' => 'asset', 'bank' => 'asset', 'stock' => 'asset', 'ap' => 'liability', 'pc' => 'liability'] as $name => $type) {
        $ids[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type]);
    }
    foreach (['cash', 'bank'] as $kind) {
        $fund[$kind] = $this->postJson('/api/v1/finance/funds', ['name' => $kind, 'kind' => $kind, 'currency' => 'USD',
            'ledger_account_id' => $ids[$kind]])->assertCreated()->json('id');
    }
    $category = $this->postJson('/api/v1/expense-categories', ['label' => 'نمونه', 'parent_id' => 1, 'is_active' => true])->assertOk()->json('id');
    $this->postJson('/api/v1/expense-categories', ['label' => 'نمونه', 'parent_id' => $category, 'is_active' => true])->assertUnprocessable();
    $base = '/api/v1/expenses';
    $input = ['category_id' => $category, 'date' => '1405-01-01', 'currency_code' => 'USD', 'amount_minor' => '100',
        'rial_rate' => '50000', 'expense_account_id' => (string) $ids['cost'], 'description' => 'ساختگی'];
    $purchase = $this->postJson('/api/v1/purchase-invoices', [
        'supplier_id' => $party, 'date' => '1405-01-01', 'currency_code' => 'IRR', 'rial_rate' => '1',
        'inventory_account_id' => $ids['stock'], 'payable_account_id' => $ids['ap'], 'freight_account_id' => $ids['pc'],
        'lines' => [['name_fa' => 'نمونه', 'stone_code' => 'Expense-۱', 'purchase_weight_kg' => '1000',
            'price_per_ton_minor' => 1, 'freight_irr' => 0]],
    ])->assertCreated();
    $purchaseUrl = '/api/v1/purchase-invoices/'.$purchase->json('id');
    $this->postJson($purchaseUrl.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'expense-test-purchase'])->assertOk();
    $stone = $this->getJson($purchaseUrl)->assertOk()->json('lines.0.product_id');
    $input['product_id'] = $stone;
    $credit = ['payable_account_id' => $ids['ap'], 'party_id' => $party];
    foreach (['cash', 'bank', 'payable'] as $kind) {
        $post = $input + ['funding' => $kind] + ($kind === 'payable' ? $credit : ['fund_id' => $fund[$kind]]);
        $result = $this->postJson($base, $post, ['Idempotency-Key' => 'expense-test-'.$kind])->assertCreated();
        $posted[$kind] = $result->json('id');
        $this->postJson($base, $post, ['Idempotency-Key' => 'expense-test-'.$kind])->assertCreated()->assertExactJson($result->json());
        $journal = DB::table('ac_expenses')->where('id', $posted[$kind])->value('journal_id');
        $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $journal, 'account_id' => $ids['cost'], 'rial_minor' => 50000]);
        $this->assertDatabaseHas('ac_journal_lines', ['journal_id' => $journal, 'account_id' => $ids[$kind === 'payable' ? 'ap' : $kind], 'rial_minor' => -50000]);
    }
    $chequebook = $this->postJson('/api/v1/finance/chequebooks', ['cash_account_id' => $fund['bank'], 'label' => 'test',
        'first_number' => '1', 'last_number' => '10'])->assertCreated()->json('id');
    $cheque = $this->postJson('/api/v1/finance/cheques', ['direction' => 'issued', 'party_id' => $party, 'bank_name' => 'test',
        'chequebook_id' => $chequebook, 'cheque_number' => '4', 'issued_on' => '1405-01-01', 'date' => '1405-01-01', 'due_on' => '1405-01-02',
        'currency_code' => 'USD', 'amount_minor' => 100, 'party_account_id' => $ids['ap'], 'clearing_account_id' => $ids['pc'], 'rates' => ['USD' => '50000']],
        ['Idempotency-Key' => 'expense-cheque-fixture'])->assertCreated()->json('id');
    $paid = $this->postJson($base, $input + $credit + ['funding' => 'cheque', 'cheque_id' => $cheque],
        ['Idempotency-Key' => 'expense-cheque-post'])->assertCreated()->json('id');
    $this->getJson("$base/$paid")->assertJsonPath('outstanding_minor', '0');
    $this->postJson("/api/v1/finance/cheques/$cheque/transition", ['status' => 'bounced', 'date' => '1405-01-03'],
        ['Idempotency-Key' => 'expense-cheque-bounce'])->assertOk();
    $this->getJson("$base/$paid")->assertJsonPath('outstanding_minor', '100');
    $payment = $this->postJson('/api/v1/finance/movements', ['kind' => 'payment', 'fund_id' => $fund['bank'], 'date' => '1405-01-03',
        'offset_account_id' => $ids['ap'], 'party_id' => $party, 'amount_minor' => 100, 'rates' => ['USD' => '50000']])->assertCreated()->json('id');
    $payable = $posted['payable'];
    $before = DB::table('ac_journals')->count();
    $this->postJson("$base/$payable/settlements", ['kind' => 'fund', 'source_id' => $payment, 'amount_minor' => 60],
        ['Idempotency-Key' => 'expense-partial-payment'])->assertCreated();
    $this->postJson("$base/$payable/settlements", ['kind' => 'fund', 'source_id' => $payment, 'amount_minor' => 41],
        ['Idempotency-Key' => 'expense-over-payment'])->assertConflict();
    $this->assertDatabaseCount('ac_journals', $before);
    $this->getJson("$base/$payable")->assertJsonPath('outstanding_minor', '40');
    $this->patchJson("$base/$payable", $input)->assertMethodNotAllowed();
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
        if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'ac_journals')) {
            throw new RuntimeException('fixture rollback');
        }
    });
    try {
        $this->postJson($base, $input + $credit + ['funding' => 'payable'], ['Idempotency-Key' => 'expense-rollback'])->assertServerError();
    } finally {
        $armed = false;
    }
    $this->assertDatabaseCount('ac_expenses', 4);
    $this->patchJson("/api/v1/expense-categories/$category", ['label' => 'غیرفعال', 'is_active' => false, 'parent_id' => 1])->assertOk();
    $this->postJson($base, $input + $credit + ['funding' => 'payable'], ['Idempotency-Key' => 'expense-inactive'])->assertUnprocessable();
    $this->getJson($base.'?product_id='.$stone.'&from=1405-01-01&to=1405-01-01')->assertOk()->assertJsonPath('totals.0.total_minor', '400');
    $this->getJson($base.'?q=PENSE-۱')->assertOk()->assertJsonPath('page.total', 4)->assertJsonPath('totals.0.total_minor', '400');
    $this->getJson($base.'?q=missing')->assertJsonCount(0, 'totals');
    $this->getJson($base.'?stone_code=EXPENSE-1')->assertOk()->assertJsonPath('page.total', 4)
        ->assertJsonPath('page.data.0.stone_code', 'expense-1');
    $this->getJson("$base/$payable")->assertOk()->assertJsonPath('stone_code', 'expense-1');
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($base)->assertForbidden();
    $this->postJson($base, $input)->assertForbidden();
    $this->actingAs(stageUser(Role::Admin));
    $this->postJson("$base/$payable/reverse", ['date' => '1405-01-03'], ['Idempotency-Key' => 'expense-reverse-payable'])->assertConflict();
    $this->postJson("$base/$paid/reverse", ['date' => '1405-01-03'], ['Idempotency-Key' => 'expense-reverse-cheque'])->assertOk();
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
});
