<?php

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->finance = '/api/v1/finance/';
});

it('posts balanced currency lines and locks periods and reverses in an open year', function () {
    $this->actingAs(stageUser(Role::Accountant));
    $period = $this->postJson($this->finance.'periods', ['year' => 1405])->assertCreated()->json('id');
    $account = fn ($code) => $this->postJson($this->finance.'accounts', [
        'code' => $code, 'name_fa' => 'آزمایشی', 'name_en' => 'Synthetic', 'type' => 'asset',
    ])->assertCreated()->json('id');
    [$a, $b] = [$account('1'), $account('2')];
    $line = fn ($id, $currency, $dr, $cr) => ['account_id' => $id, 'currency' => $currency, 'debit_minor' => $dr, 'credit_minor' => $cr];
    $entry = ['date' => '1405-01-01', 'rates' => ['USD' => '50'], 'lines' => [
        $line($a, 'USD', 1, 0), $line($a, 'USD', 1, 0), $line($b, 'USD', 0, 2),
        $line($a, 'IRR', 3, 0), $line($b, 'IRR', 0, 3),
    ]];
    $id = $this->postJson($this->finance.'journals', $entry)->assertCreated()->json('id');
    expect((int) DB::table('ac_journal_lines')->sum('rial_minor'))->toBe(0);
    $this->assertDatabaseHas('ac_journals', ['id' => $id, 'number' => 1, 'effective_on' => '2026-03-21']);
    $this->assertDatabaseHas('ac_posting_audits', ['target_id' => $id, 'target_type' => 'journal', 'action' => 'post']);
    $bad = $entry;
    $bad['lines'][2]['credit_minor'] = 1;
    $this->postJson($this->finance.'journals', $bad)->assertUnprocessable();
    $this->getJson($this->finance.'reports/ledger?currency=USD&from=1405-01-01')->assertJsonCount(3, 'rows');
    $this->getJson($this->finance.'reports/trial?currency=USD')->assertJsonPath('rows.0.debit_minor', '2')->assertJsonPath('rows.1.credit_minor', '2');
    $this->postJson($this->finance."journals/$id/reverse", ['date' => '1405-01-02'])->assertForbidden();
    $this->postJson($this->finance."periods/$period/close")->assertNoContent();
    $this->postJson($this->finance.'journals', $entry)->assertConflict();
    $this->actingAs(stageUser(Role::Admin));
    $this->postJson($this->finance."journals/$id/reverse", ['date' => '1405-01-02'])->assertConflict();
    $this->postJson($this->finance.'periods', ['year' => 1406])->assertCreated();
    $this->postJson($this->finance."journals/$id/reverse", ['date' => '1406-01-01'])->assertCreated();
    $this->postJson($this->finance."journals/$id/reverse", ['date' => '1406-01-01'])->assertConflict();
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($this->finance.'reports/trial')->assertForbidden();
    $this->postJson($this->finance.'journals', $entry)->assertForbidden();
});

it('posts openings and bank receipts payments and transfers without duplicate openings', function () {
    $this->actingAs(stageUser(Role::Accountant));
    $this->postJson($this->finance.'periods', ['year' => 1405])->assertCreated();
    foreach (['bank', 'cash', 'offset'] as $name) {
        $ids[$name] = $this->postJson($this->finance.'accounts', ['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => 'asset'])->assertCreated()->json('id');
    }
    foreach (['bank', 'cash'] as $name) {
        $funds[$name] = $this->postJson($this->finance.'funds', ['name' => $name, 'kind' => $name, 'ledger_account_id' => $ids[$name], 'currency' => 'IRR'])->assertCreated()->json('id');
    }
    $opening = ['account_id' => (string) $ids['bank'], 'offset_account_id' => (string) $ids['offset'], 'side' => 'debit', 'currency' => 'IRR', 'date' => '1405-01-01', 'amount_minor' => '100'];
    $this->postJson($this->finance.'openings', $opening)->assertCreated();
    $this->postJson($this->finance.'openings', $opening)->assertConflict();
    foreach (['receipt' => 50, 'payment' => 10, 'transfer' => 20] as $kind => $amount) {
        $target = $kind === 'transfer' ? ['destination_id' => $funds['cash']] : ['offset_account_id' => $ids['offset']];
        $this->postJson($this->finance.'movements', $target + ['kind' => $kind, 'fund_id' => $funds['bank'], 'date' => '1405-01-02', 'amount_minor' => (string) $amount])->assertCreated();
    }
    $this->getJson($this->finance.'reports/bank?fund_id='.$funds['bank'].'&from=1405-01-02')->assertJsonPath('opening_minor', '100')->assertJsonPath('closing_minor', '120')->assertJsonCount(3, 'rows');
    $this->get($this->finance.'reports/trial?format=excel')->assertOk()->assertHeader('Content-Type', 'application/vnd.ms-excel');
});

it('validates a workbook dry run and commits only valid whole imports', function () {
    $this->actingAs(stageUser(Role::Accountant));
    $template = $this->get($this->finance.'chart/template')->assertOk()->getContent();
    $send = fn ($content, $dry) => $this->post($this->finance.'chart/import', [
        'workbook' => UploadedFile::fake()->createWithContent('chart.xml', $content), 'dry_run' => $dry,
    ], ['Accept' => 'application/json']);
    $send(str_replace('asset', 'INVALID', $template), 1)->assertOk()->assertJsonPath('errors.0.row', 2);
    $send($template, 1)->assertOk()->assertJsonPath('valid_rows', 1);
    $this->assertDatabaseCount('ac_accounts', 0);
    $send($template, 0)->assertOk();
    $this->assertDatabaseCount('ac_accounts', 1);
});

it('rejects a fund account currency mismatch in manual journals', function () {
    $this->actingAs(stageUser(Role::Accountant));
    $this->postJson($this->finance.'periods', ['year' => 1405])->assertCreated();
    foreach (['bank', 'offset'] as $name) {
        $ids[$name] = $this->postJson($this->finance.'accounts', ['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => 'asset'])->assertCreated()->json('id');
    }
    $this->postJson($this->finance.'funds', ['name' => 'Bank', 'kind' => 'bank', 'ledger_account_id' => $ids['bank'], 'currency' => 'IRR'])->assertCreated();
    $this->postJson($this->finance.'journals', [
        'date' => '1405-01-01', 'rates' => ['USD' => '100'],
        'lines' => [
            ['account_id' => $ids['bank'], 'currency' => 'USD', 'debit_minor' => 100, 'credit_minor' => 0],
            ['account_id' => $ids['offset'], 'currency' => 'USD', 'debit_minor' => 0, 'credit_minor' => 100],
        ],
    ])->assertUnprocessable();
    $this->assertDatabaseCount('ac_journals', 0);
});
