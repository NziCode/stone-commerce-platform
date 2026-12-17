<?php

use App\Modules\Core\Domain\Role;
use App\Modules\Ledger\Workbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function reportAccount(string $name, string $type): int
{
    return DB::table('ac_accounts')->insertGetId([
        'code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type,
    ]);
}

it('reconciles all B11 reports across the fiscal boundary and exports the same authorized statement', function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs(stageUser(Role::Accountant));
    $finance = '/api/v1/finance';
    $reports = '/api/v1/reports';
    foreach ([1404, 1405] as $year) {
        $this->postJson($finance.'/periods', ['year' => $year])->assertCreated();
    }
    foreach (['buyer' => ['customer'], 'seller' => ['supplier'], 'driver' => ['driver']] as $name => $roles) {
        $party[$name] = (int) $this->postJson('/api/v1/parties', array_replace(partyInput(), [
            'partyCode' => 'fixture-'.$name, 'nameFa' => 'نمونه '.$name, 'roles' => $roles, 'siteCustomerId' => null,
        ]))->assertCreated()->json('id');
    }
    foreach (['ar' => 'asset', 'stock' => 'asset', 'cash' => 'asset', 'checks' => 'asset', 'deposit' => 'asset',
        'ap' => 'liability', 'freight' => 'liability', 'driver' => 'liability', 'sales' => 'revenue',
        'cogs' => 'expense', 'expense' => 'expense', 'equity' => 'equity'] as $name => $type) {
        $a[$name] = reportAccount($name, $type);
    }
    $cash = $this->postJson($finance.'/funds', ['name' => 'صندوق آزمایشی', 'kind' => 'cash', 'currency' => 'IRR',
        'ledger_account_id' => $a['cash']])->assertCreated()->json('id');
    foreach ([['ar', 'USD', 100, ['party_id' => $party['buyer'], 'rates' => ['USD' => '50000']]],
        ['cash', 'IRR', 100000, []]] as [$account, $currency, $amount, $extra]) {
        $this->postJson($finance.'/openings', $extra + ['account_id' => $a[$account], 'offset_account_id' => $a['equity'],
            'side' => 'debit', 'date' => '1404-12-29', 'currency' => $currency, 'amount_minor' => $amount])->assertCreated();
    }

    $purchaseInput = ['supplier_id' => $party['seller'], 'date' => '1405-01-01', 'currency_code' => 'IRR', 'rial_rate' => '1',
        'inventory_account_id' => $a['stock'], 'payable_account_id' => $a['ap'], 'freight_account_id' => $a['freight'], 'lines' => []];
    foreach (['abc-1', 'abc-2'] as $code) {
        $purchaseInput['lines'][] = ['name_fa' => 'سنگ نمونه', 'stone_code' => $code, 'purchase_weight_kg' => '1000',
            'price_per_ton_minor' => 1000, 'freight_irr' => 100];
    }
    $draft = $this->postJson('/api/v1/purchase-invoices', $purchaseInput)->assertCreated();
    $this->postJson('/api/v1/purchase-invoices', $purchaseInput)->assertCreated();
    $purchase = '/api/v1/purchase-invoices/'.$draft->json('id');
    $this->postJson($purchase.'/post', [], ['If-Match' => '"1"', 'Idempotency-Key' => 'report-purchase'])->assertOk();
    $line = $draft->json('lines.0.id');
    $stones = $this->patchJson("$purchase/lines/$line/weighbridge", ['weighbridgeWeightKg' => '900'], ['If-Match' => '"2"'])->assertOk()->json('lines');
    $stone = $stones[0]['product_id'];
    $this->postJson('/api/v1/waybills', ['number' => 'REPORT-1', 'date' => '1405-01-02', 'driver_id' => $party['driver'],
        'plate' => 'fixture', 'origin' => 'A', 'destination' => 'B', 'payable_account_id' => $a['driver'],
        'advance_irr' => 20, 'advance_fund_id' => $cash, 'lines' => [
            ['purchase_line_id' => $line, 'weight_grams' => 1000000, 'freight_irr' => 100],
        ]], ['Idempotency-Key' => 'report-waybill'])->assertCreated();
    $saleInput = ['kind' => 'invoice', 'buyer_id' => $party['buyer'], 'date' => '1405-01-03', 'currency_code' => 'IRR',
        'rate_type' => 'fixed', 'rial_rate' => '1', 'discount_minor' => 0, 'inventory_account_id' => $a['stock'],
        'receivable_account_id' => $a['ar'], 'revenue_account_id' => $a['sales'], 'cost_account_id' => $a['cogs'],
        'lines' => [['product_id' => $stone, 'price_per_ton_minor' => 4000, 'discount_minor' => 0]]];
    $this->postJson('/api/v1/sales-invoices', array_replace($saleInput, ['kind' => 'proforma']),
        ['Idempotency-Key' => 'report-proforma'])->assertCreated();
    $sale = $this->postJson('/api/v1/sales-invoices', $saleInput, ['Idempotency-Key' => 'report-sale'])->assertCreated()->json('id');
    $expense = $this->postJson('/api/v1/expenses', ['date' => '1405-01-04', 'category_id' => 1,
        'expense_account_id' => $a['expense'], 'funding' => 'cash', 'fund_id' => $cash, 'product_id' => $stone,
        'description' => 'هزینه آزمایشی', 'currency_code' => 'IRR', 'amount_minor' => 50, 'rial_rate' => '1'],
        ['Idempotency-Key' => 'report-expense'])->assertCreated()->json('id');
    $this->postJson($finance.'/cheques', ['direction' => 'received', 'party_id' => $party['buyer'], 'cheque_number' => '1',
        'bank_name' => 'بانک آزمایشی', 'issued_on' => '1405-01-03', 'date' => '1405-01-03', 'due_on' => '1405-02-03',
        'currency_code' => 'USD', 'amount_minor' => 10, 'party_account_id' => $a['ar'],
        'clearing_account_id' => $a['checks'], 'deposit_account_id' => $a['deposit'], 'rates' => ['USD' => '50000']],
        ['Idempotency-Key' => 'report-cheque'])->assertCreated();

    $trial = collect($this->getJson($finance.'/reports/trial?to=1405-01-10')->assertOk()->json('rows'));
    foreach ($trial->groupBy('currency') as $group) {
        expect($group->sum('balance_minor'))->toBe(0);
    }
    $report = fn ($name, $query = []) => $this->getJson("$reports/$name?".http_build_query($query + ['to' => '1405-01-10']))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $this->actingAs(stageUser(Role::Admin));
    $this->postJson("/api/v1/sales-invoices/$sale/reverse", ['date' => '1405-02-01'], ['Idempotency-Key' => 'report-undo-sale'])->assertOk();
    $this->postJson("/api/v1/expenses/$expense/reverse", ['date' => '1405-02-01'], ['Idempotency-Key' => 'report-undo-expense'])->assertOk();
    $this->actingAs(stageUser(Role::Viewer));

    $statement = '/api/v1/party-statements/'.$party['buyer'];
    $filter = '?'.http_build_query(['from' => '۱۴۰۵-۰۱-۰۱', 'to' => '1405-01-10']);
    $this->getJson($statement.$filter)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('totals.0.closing_minor', '3600')->assertJsonPath('totals.1.opening_minor', '100')
        ->assertJsonPath('totals.1.credit_minor', '10')->assertJsonPath('totals.1.closing_minor', '90')
        ->assertJsonPath('page.data.1.balance_minor', '90');
    $this->getJson($statement.'?from=1405-02-01&to=1405-02-01&currency=IRR')->assertOk()
        ->assertJsonPath('totals.0.opening_minor', '3600')->assertJsonPath('totals.0.closing_minor', '0')
        ->assertJsonPath('page.data.0.source_type', 'reversal');
    $this->getJson($statement.'?from=1405-02-01&to=1405-01-01')->assertUnprocessable();
    $print = $this->get($statement.$filter.'&format=print')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('ذخیره به‌صورت PDF')->assertSee('مانده')->assertSee('۳٬۶۰۰')->assertSee('۰٫۹۰')->assertSee('۱۴۰۵/۰۱/۰۱');
    expect(substr_count($print->getContent(), '<tbody>'))->toBe(2);
    $excel = $this->get($statement.$filter.'&format=excel&page=2')->assertOk()->assertHeader('Content-Type', 'application/vnd.ms-excel');
    $sheet = Workbook::rows($excel->getContent());
    expect($sheet[5])->toBe(['USD', '100', '0', '10', '90'])
        ->and($sheet[8][0])->toBe('1405-01-03')->and($sheet[8][7])->toBe('90');
    $this->getJson('/api/v1/party-statements/parties?q=buyer')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonMissingPath('data.0.phone');
    $this->getJson('/api/v1/party-statements/balances?side=credit&to=1405-01-10')->assertOk()
        ->assertJsonPath('totals.0.balance_minor', '-2080')->assertJsonPath('page.total', 2);
    $this->getJson('/api/v1/party-statements/balances?side=debit&to=1405-01-10')->assertOk()
        ->assertJsonPath('totals.0.balance_minor', '3600')->assertJsonPath('totals.1.balance_minor', '90');
    $this->get('/api/v1/party-statements/balances?side=credit&to=1405-01-10&format=excel')->assertOk();

    $report('liquidity')->assertJsonPath('totals.0.balance_minor', $trial->firstWhere('account_id', $a['cash'])['balance_minor']);
    $report('cash-flow', ['from' => '1405-01-01'])->assertJsonPath('totals.0.credit_minor', '70')
        ->assertJsonPath('totals.0.balance_minor', '-70');
    $report('payables')->assertJsonPath('totals.0.balance_minor', '2180');
    $report('receivables')->assertJsonPath('totals.0.balance_minor', '3600')->assertJsonPath('totals.1.balance_minor', '90');
    $report('upcoming-cheques', ['from' => '1405-02-03', 'to' => '1405-02-03'])
        ->assertJsonPath('totals.0.amount_minor', '10')->assertJsonPath('page.data.0.due_on', '1405-02-03');
    $report('profit-monthly')->assertJsonPath('page.data.0.period', '1405-01')
        ->assertJsonPath('totals.0.revenue_irr', '3600')->assertJsonPath('totals.0.cost_irr', '1150')->assertJsonPath('totals.0.profit_irr', '2450');
    $report('profit-yearly', ['to' => '1405-02-01'])->assertJsonPath('page.data.0.period', '1405')
        ->assertJsonPath('totals.0.profit_irr', '0');
    $report('profit-stone')->assertJsonPath('page.data.0.stone_code', 'abc-1')
        ->assertJsonPath('totals.0.profit_irr', '2500')->assertJsonPath('totals.0.expense_irr', '50');
    $report('profit-stone', ['to' => '1405-02-01'])->assertJsonPath('totals.0.profit_irr', '0')
        ->assertJsonPath('totals.0.expense_irr', '0');
    $report('inventory')->assertJsonPath('totals.0.cost_irr', $trial->firstWhere('account_id', $a['stock'])['balance_minor'])
        ->assertJsonPath('page.total', 1)->assertJsonPath('page.data.0.stone_code', 'abc-2');
    $report('inventory', ['to' => '1405-02-01'])->assertJsonPath('totals.0.cost_irr', '2200')->assertJsonPath('page.total', 2);
    $report('weight-differences')->assertJsonPath('totals.0.difference_grams', '-100000')->assertJsonPath('page.total', 1);
    foreach (['purchase-invoices', 'sales-invoices', 'expenses', 'finance/reports/trial', 'finance/cheques', 'waybills'] as $path) {
        $this->getJson('/api/v1/'.$path)->assertForbidden();
    }
});

it('keeps global totals and deterministic running balances with 100 parties and 3000 journal lines', function () {
    $actor = stageUser(Role::Viewer);
    $receivable = reportAccount('volume-ar', 'asset');
    $offset = reportAccount('volume-offset', 'equity');
    $period = DB::table('ac_fiscal_periods')->insertGetId([
        'jalali_year' => 1405, 'starts_on' => '2026-03-21', 'ends_on' => '2027-03-20',
    ]);
    $parties = [];
    for ($i = 1; $i <= 100; $i++) {
        $parties[] = ['party_code' => 'V-'.$i, 'name_fa' => 'نمونه '.$i];
    }
    DB::table('ac_parties')->insert($parties);
    $ids = DB::table('ac_parties')->orderBy('id')->pluck('id')->all();
    for ($batch = 0; $batch < 15; $batch++) {
        $documents = [];
        for ($i = 1; $i <= 100; $i++) {
            $documents[] = ['number' => $batch * 100 + $i, 'period_id' => $period, 'sequence' => 'volume',
                'source_type' => 'journal', 'effective_on' => '2026-03-21', 'posted_by' => $actor->id, 'posted_at' => now()];
        }
        DB::table('ac_journals')->insert($documents);
        $lines = [];
        $journals = DB::table('ac_journals')->whereBetween('number', [$batch * 100 + 1, $batch * 100 + 100])->orderBy('number')->pluck('id');
        foreach ($journals as $index => $id) {
            $line = ['journal_id' => $id, 'currency' => 'IRR', 'rial_rate' => '1'];
            $lines[] = $line + ['account_id' => $receivable, 'party_id' => $ids[$index], 'debit_minor' => 1, 'credit_minor' => 0, 'rial_minor' => 1];
            $lines[] = $line + ['account_id' => $offset, 'party_id' => null, 'debit_minor' => 0, 'credit_minor' => 1, 'rial_minor' => -1];
        }
        DB::table('ac_journal_lines')->insert($lines);
    }
    $this->assertDatabaseCount('ac_journal_lines', 3000);
    $this->actingAs($actor);
    $measurements = [];
    foreach ([1, 4] as $page) {
        $start = hrtime(true);
        $this->getJson("/api/v1/party-statements/balances?side=debit&page=$page")->assertOk()
            ->assertJsonPath('totals.0.balance_minor', '1500')->assertJsonPath('page.total', 100)
            ->assertJsonPath('page.data.0.party_id', $ids[($page - 1) * 30]);
        $measurements["balances_page_$page"] = round((hrtime(true) - $start) / 1000000, 1);
    }
    $start = hrtime(true);
    $this->getJson('/api/v1/party-statements/'.$ids[0])->assertOk()
        ->assertJsonPath('totals.0.closing_minor', '15')->assertJsonPath('page.data.14.balance_minor', '15');
    $measurements['party_statement'] = round((hrtime(true) - $start) / 1000000, 1);
    $start = hrtime(true);
    $this->getJson('/api/v1/reports/receivables?page=4')->assertOk()
        ->assertJsonPath('totals.0.balance_minor', '1500')->assertJsonPath('page.total', 100);
    $measurements['receivables_page_4'] = round((hrtime(true) - $start) / 1000000, 1);
    fwrite(STDOUT, "\nB11 volume ".DB::connection()->getDriverName().' milliseconds '.json_encode($measurements, JSON_THROW_ON_ERROR)."\n");
});
