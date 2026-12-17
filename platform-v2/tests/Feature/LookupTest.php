<?php

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('paginates named picker choices and keeps report viewers outside the operational lookups', function () {
    $base = '/api/v1/lookups/';
    $this->getJson($base.'account')->assertUnauthorized();
    $this->actingAs(stageUser(Role::Accountant));
    foreach (range(1, 16) as $index) {
        $id = DB::table('ac_parties')->insertGetId([
            'name_fa' => 'راننده نمونه '.$index, 'party_code' => 'DR-'.$index,
        ]);
        DB::table('ac_party_roles')->insert(['party_id' => $id, 'role_code' => 'driver']);
    }
    DB::table('ac_parties')->insert(['name_fa' => 'طرف بدون نقش راننده', 'party_code' => 'OTHER']);
    $this->getJson($base.'party?role=driver')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(15, 'items')->assertJsonPath('has_more', true);
    $this->getJson($base.'party?role=driver&page=2')->assertOk()
        ->assertJsonCount(1, 'items')->assertJsonPath('has_more', false)
        ->assertJsonPath('items.0.label', 'DR-1 · راننده نمونه 1 · راننده');
    $this->getJson($base.'party?role=driver&q=DR-۱۶')->assertOk()->assertJsonCount(1, 'items');
    $this->getJson($base.'party?role=driver&q=%25')->assertOk()->assertJsonCount(0, 'items');
    $this->getJson($base.'journal-reverse')->assertForbidden();

    $this->actingAs(stageUser(Role::Viewer));
    foreach (['party', 'account', 'fund', 'cheque', 'sale-stone', 'sale-source', 'purchase-line'] as $name) {
        $this->getJson($base.$name)->assertForbidden();
    }
    $this->getJson($base.'statement-party?q=DR-۱۶')->assertOk()->assertJsonCount(1, 'items');
    $this->getJson($base.'report-stone')->assertOk()->assertJsonCount(0, 'items');
});
