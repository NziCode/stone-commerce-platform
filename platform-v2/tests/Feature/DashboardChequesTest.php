<?php

use App\Models\User;
use App\Modules\Cheques\ChequeService;
use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('separates overdue, today and upcoming cheques and preserves ledger identifiers', function () {
    require_once base_path('scripts/trial-fixture.php');
    seedAccountantTrial(Role::cases());
    $user = User::where('role', 'accountant')->firstOrFail();
    $this->actingAs($user);
    $this->travelTo(now('Asia/Tehran')->setDate(2027, 1, 1)->setTime(12, 0));
    $today = today('Asia/Tehran')->toImmutable();
    $issued = $today->subDays(4)->toDateString();
    $service = app(ChequeService::class);
    foreach ([-1, 0, 1, -2] as $index => $offset) {
        $service->register($user->id, 'calendar-register-'.$index, [
            'direction' => 'received', 'party_id' => 3, 'cheque_number' => (string) (200 + $index),
            'bank_name' => 'بانک نمونه', 'issued_on' => $issued, 'due_on' => $today->addDays($offset)->toDateString(),
            'date' => $issued, 'currency_code' => 'IRR', 'amount_minor' => 1000, 'party_account_id' => 5,
            'clearing_account_id' => 11, 'deposit_account_id' => 12,
        ]);
    }
    $service->change($user->id, 'calendar-collect', 4, [
        'status' => 'collected', 'cash_account_id' => 1, 'date' => $today->toDateString(),
    ]);
    $date = JalaliDate::fromGregorian($today->toDateString());
    $yesterday = JalaliDate::fromGregorian($today->subDay()->toDateString());
    $api = '/api/v1/';
    $report = $api.'reports/upcoming-cheques';
    $this->getJson($report)->assertOk()->assertJsonPath('page.total', 2);
    $this->getJson($report.'?from='.$date)->assertOk()->assertJsonPath('page.total', 2);
    $this->getJson($report.'?from='.$date.'&to='.$date)->assertOk()->assertJsonPath('page.total', 1);
    $past = $this->getJson($report.'?from=1200-01-01&to='.$yesterday)
        ->assertOk()->assertJsonPath('page.total', 1)->assertJsonPath('page.data.0.id', 1);
    $rows = $this->getJson($api.'finance/cheques?all=1')->assertOk()->assertJsonCount(4, 'rows')->json('rows');
    expect(collect($rows)->where('overdue', true)->pluck('id')->all())->toBe([1])
        ->and(collect($rows)->where('overdue', true)->count())->toBe($past->json('page.total'));

    $trial = $this->getJson($api.'finance/reports/trial')->assertOk()->json();
    foreach ($trial['rows'] as $row) {
        $account = DB::table('ac_accounts')->find($row['account_id']);
        expect($trial['account_labels'][$account->id])->toBe($account->code.' · '.$account->name_fa);
    }
    $this->getJson($api.'finance/reports/party')->assertOk()->assertJsonPath('rows.0.party_id', 3)
        ->assertJsonPath('party_labels.3', DB::table('ac_parties')->find(3)->name_fa);
});
