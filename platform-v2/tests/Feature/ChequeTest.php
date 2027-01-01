<?php

use App\Modules\Cheques\ChequeService;
use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->actingAs(stageUser(Role::Accountant));
    $this->base = '/api/v1/finance/';
    $this->postJson($this->base.'periods', ['year' => 1405])->assertCreated();
    foreach (['ar' => 'asset', 'rc' => 'asset', 'dc' => 'asset', 'bank' => 'asset', 'ap' => 'liability', 'pc' => 'liability'] as $name => $type) {
        $this->accounts[$name] = DB::table('ac_accounts')->insertGetId(['code' => $name, 'name_fa' => $name, 'name_en' => $name, 'type' => $type]);
    }
    $this->fund = $this->postJson($this->base.'funds', ['name' => 'Fake bank', 'kind' => 'bank',
        'ledger_account_id' => $this->accounts['bank'], 'currency' => 'USD'])->assertCreated()->json('id');
    $this->book = $this->postJson($this->base.'chequebooks', ['cash_account_id' => $this->fund,
        'label' => 'DEMO', 'first_number' => '001', 'last_number' => '999'])->assertCreated()->json('id');
    $this->party = (int) $this->postJson('/api/v1/parties', partyInput())->assertCreated()->json('id');
});

function chequeFixture($test, string $direction, string $serial = '001'): array
{
    $received = $direction === 'received';

    return ['direction' => $direction, 'party_id' => $test->party, 'cheque_number' => $serial, 'bank_name' => 'Fake bank',
        'issued_on' => '1405-01-01', 'due_on' => '1405-02-01', 'date' => '1405-01-01',
        'currency_code' => 'USD', 'amount_minor' => 125, 'rates' => ['USD' => '50.23'],
        'party_account_id' => $test->accounts[$received ? 'ar' : 'ap'],
        'clearing_account_id' => $test->accounts[$received ? 'rc' : 'pc'],
    ] + ($received ? ['deposit_account_id' => $test->accounts['dc']] : ['chequebook_id' => $test->book]);
}

function assertChequeLines(array $accounts, int $journal, string $debit, string $credit): void
{
    $lines = DB::table('ac_journal_lines')->where('journal_id', $journal)->get()->keyBy('account_id');
    expect((int) $lines[$accounts[$debit]]->debit_minor)->toBe(125)
        ->and((int) $lines[$accounts[$credit]]->credit_minor)->toBe(125)
        ->and((int) $lines->sum('rial_minor'))->toBe(0);
}

it('posts every legal transition with the expected accounts and idempotent replay', function (string $direction, string $from, string $target, string $debit, string $credit) {
    $registered = $this->postJson($this->base.'cheques', chequeFixture($this, $direction), ['Idempotency-Key' => 'register001'])->assertCreated();
    assertChequeLines($this->accounts, $registered->json('journal_id'), $direction === 'received' ? 'rc' : 'ap', $direction === 'received' ? 'ar' : 'pc');
    $id = $registered->json('id');
    $url = $this->base."cheques/$id/transition";
    if ($from === 'deposited') {
        $this->postJson($url, ['status' => 'deposited', 'date' => '1405-01-02', 'cash_account_id' => $this->fund], ['Idempotency-Key' => 'deposit001'])->assertOk();
    }
    $payload = ['status' => $target, 'date' => '1405-01-03'];
    if (in_array($target, ['deposited', 'collected'], true)) {
        $payload['cash_account_id'] = $this->fund;
    }
    if ($target === 'endorsed') {
        $payload += ['endorsee_party_id' => $this->party, 'endorsee_account_id' => $this->accounts['ap']];
    }
    $response = $this->postJson($url, $payload, ['Idempotency-Key' => 'transition01'])->assertOk()->assertJsonPath('status', $target);
    assertChequeLines($this->accounts, $response->json('journal_id'), $debit, $credit);
    $this->postJson($url, $payload, ['Idempotency-Key' => 'transition01'])->assertOk()->assertExactJson($response->json());
    $this->postJson($url, $payload, ['Idempotency-Key' => 'transition02'])->assertConflict();
    $this->assertDatabaseCount('ac_cheque_events', $from === 'deposited' ? 3 : 2);
    $this->assertDatabaseHas('ac_posting_audits', ['target_id' => $id, 'target_type' => 'cheque', 'action' => $target]);
})->with([
    ['received', 'registered', 'deposited', 'dc', 'rc'],
    ['received', 'registered', 'collected', 'bank', 'rc'],
    ['received', 'registered', 'endorsed', 'ap', 'rc'],
    ['received', 'registered', 'bounced', 'ar', 'rc'],
    ['received', 'registered', 'returned', 'ar', 'rc'],
    ['received', 'registered', 'cancelled', 'ar', 'rc'],
    ['received', 'deposited', 'collected', 'bank', 'dc'],
    ['received', 'deposited', 'bounced', 'ar', 'dc'],
    ['received', 'deposited', 'returned', 'ar', 'dc'],
    ['received', 'deposited', 'cancelled', 'ar', 'dc'],
    ['issued', 'registered', 'collected', 'pc', 'bank'],
    ['issued', 'registered', 'bounced', 'pc', 'ap'],
    ['issued', 'registered', 'returned', 'pc', 'ap'],
    ['issued', 'registered', 'cancelled', 'pc', 'ap'],
]);

it('filters and exports the operations calendar and requires an administrator and bank reference for correction', function () {
    $input = chequeFixture($this, 'received');
    foreach (['party_id', 'party_account_id', 'clearing_account_id', 'deposit_account_id', 'amount_minor'] as $field) {
        $input[$field] = (string) $input[$field];
    }
    $id = $this->postJson($this->base.'cheques', $input, ['Idempotency-Key' => 'register001'])->assertCreated()->json('id');
    $base = $this->base."cheques/$id";
    $correction = ['date' => '1405-01-03', 'bank_reference' => 'SYNTHETIC-EVIDENCE'];
    $this->postJson($base.'/transition', ['status' => 'collected', 'date' => '1405-01-02', 'cash_account_id' => $this->fund],
        ['Idempotency-Key' => 'transition01'])->assertOk();
    $this->postJson($base.'/reverse-settlement', $correction, ['Idempotency-Key' => 'correction01'])->assertForbidden();
    $this->actingAs(stageUser(Role::Admin));
    $this->postJson($base.'/reverse-settlement', $correction, ['Idempotency-Key' => 'correction01'])->assertOk()->assertJsonPath('status', 'registered');
    $this->assertDatabaseCount('ac_journals', 3);
    $this->getJson($this->base.'cheques?bank=Fake%20bank&from=1405-02-01&to=1405-02-01&party_id='.$this->party)
        ->assertOk()->assertJsonPath('rows.0.due_on', '1405-02-01')->assertJsonPath('rows.0.currency_code', 'USD');
    $this->getJson($this->base.'cheques?from=1405-02-02')->assertJsonCount(0, 'rows');
    $this->get($this->base.'cheques?format=excel')->assertOk()->assertHeader('Content-Type', 'application/vnd.ms-excel');
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($this->base.'cheques')->assertForbidden();
    $this->postJson($this->base.'cheques', [], ['Idempotency-Key' => 'register002'])->assertForbidden();
    $this->getJson($base.'/events')->assertForbidden();
});

it('rejects every unlisted state transition in the rule matrix', function () {
    $states = ['registered', 'deposited', 'collected', 'bounced', 'returned', 'cancelled', 'endorsed'];
    $allowed = [
        'received:registered' => ['deposited', 'collected', 'endorsed', 'bounced', 'returned', 'cancelled'],
        'received:deposited' => ['collected', 'bounced', 'returned', 'cancelled'],
        'issued:registered' => ['collected', 'bounced', 'returned', 'cancelled'],
    ];
    foreach (['received', 'issued'] as $direction) {
        foreach ($states as $from) {
            foreach ($states as $to) {
                expect(in_array($to, ChequeService::allowed($direction, $from), true))
                    ->toBe(in_array($to, $allowed[$direction.':'.$from] ?? [], true));
            }
        }
    }
});

it('returns the service actions for each cheque detail and keeps authorization and conflicts', function () {
    $url = $this->base.'cheques';
    foreach (['issued', 'received'] as $direction) {
        $id = $this->postJson($url, chequeFixture($this, $direction), ['Idempotency-Key' => 'detail-'.$direction])
            ->assertCreated()->json('id');
        $detail = $url.'?id='.$id;
        $transition = $url.'/'.$id.'/transition';
        if ($direction === 'received') {
            $this->postJson($transition, ['status' => 'deposited', 'date' => '1405-01-02', 'cash_account_id' => $this->fund],
                ['Idempotency-Key' => 'detail-deposit'])->assertSuccessful();
        }
        $this->getJson($detail)->assertOk()->assertJsonPath('rows.0.fixed_bank.id', $this->fund)
            ->assertJsonPath('rows.0.fixed_bank.name', 'Fake bank');
        foreach (['registered', 'deposited', 'collected', 'bounced', 'returned', 'cancelled', 'endorsed'] as $status) {
            DB::table('ac_cheques')->where('id', $id)->update(['status' => $status]);
            $this->getJson($detail)->assertOk()->assertJsonPath('rows.0.allowed', ChequeService::allowed($direction, $status));
        }
    }
    $body = ['status' => 'returned', 'date' => '1405-01-03'];
    $this->postJson($transition, $body, ['Idempotency-Key' => 'detail-conflict'])->assertConflict();
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($detail)->assertForbidden();
    $this->postJson($transition, $body, ['Idempotency-Key' => 'detail-denied'])->assertForbidden();
});
