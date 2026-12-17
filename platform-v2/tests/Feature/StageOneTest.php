<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Core\Domain\Role;
use App\Modules\Core\Infrastructure\PostingTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function stageUser(Role $role, ?string $password = null): User
{
    $user = new User(['name' => $role->value, 'email' => $role->value.'@example.test', 'password' => $password ?? bin2hex(random_bytes(16))]);
    $user->forceFill(['role' => $role, 'accountant_slot' => $role === Role::Accountant ? 1 : null])->save();

    return $user;
}

function partyInput(string $code = 'DEMO-1'): array
{
    return ['partyCode' => $code, 'nameFa' => 'طرف نمونه', 'nameEn' => 'Demo party', 'roles' => ['customer', 'driver'], 'siteCustomerId' => '987'];
}

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['localhost:3000']]);
    $this->withHeader('Origin', 'http://localhost:3000');
});

it('signs in each role on its explicit portal', function (Role $role, string $portal) {
    $password = bin2hex(random_bytes(16));
    $user = stageUser($role, $password);
    $this->getJson('/api/v1/auth/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
    $this->postJson('/api/v1/auth/'.$portal.'/login', ['email' => $user->email, 'password' => $password])
        ->assertOk()->assertJsonPath('role', $role->value)->assertJsonPath('permissions', $role->permissions());
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('id', (string) $user->getKey());
    $this->postJson('/api/v1/auth/logout')->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
})->with([[Role::Admin, 'admin'], [Role::Accountant, 'accountant'], [Role::Viewer, 'accountant']]);

it('rejects crossed role login and restricts viewers on every party route', function () {
    $password = bin2hex(random_bytes(16));
    $viewer = stageUser(Role::Viewer, $password);
    $this->postJson('/api/v1/auth/admin/login', ['email' => $viewer->email, 'password' => $password])->assertUnauthorized();
    $this->getJson('/api/v1/parties')->assertUnauthorized();
    $this->get('/api/v1/auth/me')->assertUnauthorized();
    $this->actingAs($viewer);
    $this->getJson('/api/v1/parties')->assertForbidden();
    $this->getJson('/api/v1/parties/1')->assertForbidden();
    $this->postJson('/api/v1/parties', partyInput())->assertForbidden();
    $this->patchJson('/api/v1/parties/1', ['nameFa' => 'ویرایش نمونه'])->assertForbidden();
    $this->deleteJson('/api/v1/parties/1')->assertForbidden();
    $this->assertDatabaseCount('ac_parties', 0);
});

it('creates, reads, updates and audits a party atomically and archives as admin', function () {
    $accountant = stageUser(Role::Accountant);
    $admin = stageUser(Role::Admin);
    $this->actingAs($accountant);
    $created = $this->postJson('/api/v1/parties', partyInput())->assertCreated()->assertJsonPath('siteCustomerId', '987');
    $id = $created->json('id');
    $url = '/api/v1/parties/'.$id;
    $version = $this->getJson($url)->assertOk()->headers->get('ETag');
    expect($version)->toBeString();
    $this->patchJson($url, ['nameFa' => 'جدید'])->assertStatus(428);
    $updated = $this->patchJson($url, ['nameFa' => 'ویرایش نمونه', 'roles' => ['owner'], 'active' => false], ['If-Match' => $version])
        ->assertOk()->assertJsonPath('roles', ['owner'])->assertJsonPath('active', false);
    $this->patchJson($url, ['nameFa' => 'کهنه'], ['If-Match' => $version])->assertStatus(412);
    $this->deleteJson($url)->assertForbidden();
    $audit = DB::table('ac_posting_audits')->where('action', 'updated')->first();
    expect((int) $audit->actor_id)->toBe((int) $accountant->id)
        ->and(json_decode($audit->changes, true)['old']['nameFa'])->toBe('طرف نمونه')
        ->and(json_decode($audit->changes, true)['new']['nameFa'])->toBe('ویرایش نمونه')
        ->and($audit->occurred_at)->not->toBeEmpty();
    $newVersion = $updated->headers->get('ETag');
    $this->actingAs($admin)->deleteJson($url, [], ['If-Match' => $newVersion])->assertOk();
    $this->getJson($url)->assertNotFound();
    $this->assertSoftDeleted('ac_parties', ['id' => $id]);
    $this->assertDatabaseCount('ac_posting_audits', 3);
});

it('filters and paginates without leaking disabled or duplicate records when filtered', function () {
    $this->actingAs(stageUser(Role::Accountant));
    foreach (['DEMO-A', 'DEMO-B'] as $code) {
        $input = partyInput($code);
        unset($input['siteCustomerId']);
        $this->postJson('/api/v1/parties', $input)->assertCreated();
    }
    $first = $this->getJson('/api/v1/parties?role=driver&limit=1&q=DEMO&active=1')->assertOk()->assertJsonCount(1, 'items');
    $cursor = $first->json('nextCursor');
    $this->getJson('/api/v1/parties?role=driver&limit=1&q=DEMO&active=1&cursor='.urlencode($cursor))
        ->assertOk()->assertJsonPath('items.0.partyCode', 'DEMO-B');
    $this->getJson('/api/v1/parties?role=owner')->assertOk()->assertJsonCount(0, 'items');
    $this->getJson('/api/v1/parties?cursor=invalid')->assertUnprocessable();
    $this->postJson('/api/v1/parties', partyInput('DEMO-A'))->assertConflict();
    $this->postJson('/api/v1/parties', partyInput('BAD') + ['balance' => 10])->assertUnprocessable();
    $this->assertDatabaseCount('ac_parties', 2);
});

it('rolls back the transaction wrapper on a later failure', function () {
    expect(fn () => app(PostingTransaction::class)->run(function () {
        DB::table('ac_parties')->insert(['party_code' => 'ROLLBACK', 'name_fa' => 'نمونه']);
        throw new RuntimeException('fixture failure');
    }))->toThrow(RuntimeException::class);
    $this->assertDatabaseMissing('ac_parties', ['party_code' => 'ROLLBACK']);
});
