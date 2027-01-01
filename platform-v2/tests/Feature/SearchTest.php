<?php

use App\Models\User;
use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('limits ranked matches, normalizes both sides and keeps query count independent of hits', function () {
    $url = '/api/v1/search?q=';
    $this->getJson($url.'12')->assertUnauthorized();
    $this->actingAs(stageUser(Role::Accountant));
    $this->getJson($url.'x')->assertUnprocessable();
    DB::table('ac_parties')->insert(['party_code' => 'A۱٢', 'name_fa' => 'علي‌  کريمى']);
    foreach (range(1, 8) as $i) {
        DB::table('ac_parties')->insert(['party_code' => 'A12-'.$i, 'name_fa' => 'نمونه']);
    }
    $this->getJson($url.'۱')->assertOk();
    foreach (['%25%25', '__'] as $pattern) {
        $this->getJson($url.$pattern)->assertJsonCount(0, 'groups.parties.items');
    }
    $q = urlencode('علی كریمی');
    $this->getJson($url.$q)->assertJsonCount(1, 'groups.parties.items');
    $this->getJson('/api/v1/lookups/party?q='.$q)->assertJsonCount(1, 'items');
    $this->getJson('/api/v1/parties?q='.$q)->assertJsonCount(1, 'items');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->getJson($url.'A۱۲')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(5, 'groups.parties.items')->assertJsonPath('groups.parties.has_more', true)
        ->assertJsonPath('groups.parties.items.0.subtitle', 'A۱٢');
    $count = count(DB::getQueryLog());
    DB::flushQueryLog();
    $this->getJson($url.'missing')->assertOk();
    expect(count(DB::getQueryLog()))->toBe($count);
    DB::disableQueryLog();
    $this->actingAs(stageUser(Role::Viewer));
    $this->getJson($url.'A12')->assertOk()->assertJsonCount(0, 'groups');
    $this->actingAs(stageUser(Role::Admin));
    $this->getJson($url.'A12')->assertJsonCount(6, 'groups')->assertJsonMissingPath('groups.waybills');
});

it('opens the matching purchase and filters sales before pagination', function () {
    require_once base_path('scripts/trial-fixture.php');
    require_once base_path('scripts/trial-presentation.php');
    seedAccountantTrial(Role::cases());
    seedTrialPresentation();
    $this->actingAs(User::where('role', 'accountant')->firstOrFail());
    $url = '/api/v1/';
    $this->getJson($url.'search?q=Mo-۱')->assertOk()->assertJsonCount(7, 'groups')
        ->assertJsonPath('groups.stones.items.0.purchase_id', 1);
    $this->getJson($url.'purchase-invoices?q=mo-۱')->assertJsonPath('total', 1);
    $this->getJson($url.'sales-invoices?status=bad')->assertUnprocessable();
    foreach (['posted', 'proforma', 'reversed'] as $status) {
        $count = DB::table('ac_sales_invoices')->where('status', $status)->count();
        $this->getJson($url.'sales-invoices?q=خرِیدار&status='.$status)->assertJsonPath('total', 0);
        $this->getJson($url.'sales-invoices?q=خريدار&status='.$status)->assertJsonPath('total', $count);
    }
    $this->getJson($url.'waybills?q=missing')->assertJsonCount(0, 'rows');
    $this->getJson($url.'finance/cheques?q=missing')->assertJsonCount(0, 'rows');
});
