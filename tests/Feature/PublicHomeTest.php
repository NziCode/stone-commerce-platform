<?php

declare(strict_types=1);

use App\Modules\Storefront\Infrastructure\HomeProjection;
use Database\Seeders\PublicHomeSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

it('returns a small public localized response and conditional 304', function () {
    $this->seed(PublicHomeSeeder::class);
    $res = $this->getJson('/api/v1/home?locale=fa')->assertOk()->assertJsonPath('locale', 'fa');
    expect($res->headers->get('Cache-Control'))->toContain('public', 's-maxage=60');
    expect(strlen((string) $res->getContent()))->toBeLessThan(4000);
    $tag = $res->headers->get('ETag');
    expect($tag)->not->toBeNull();
    $this->getJson('/api/v1/home?locale=fa', ['If-None-Match' => $tag])->assertStatus(304)->assertHeader('ETag', $tag);
    $this->getJson('/api/v1/home?locale=en')->assertOk()->assertJsonPath('featured.0.name', 'Sample Sun Block');
    $this->getJson('/api/v1/home?locale=tr')->assertNotFound();
});

it('filters private values and changes the etag when the public projection changes', function () {
    $this->seed(PublicHomeSeeder::class);
    $before = $this->getJson('/api/v1/home?locale=en')->assertOk()->headers->get('ETag');
    $data = json_decode(DB::table('public_home_pages')->where('locale', 'en')->value('content'), true);
    $data['featured'][0]['purchaseMinor'] = 999;
    $data['featured'][0]['ownerId'] = 'SYNTHETIC-PRIVATE';
    $data['featured'][0]['status'] = 'sold';
    app(HomeProjection::class)->replace('en', $data);
    $res = $this->getJson('/api/v1/home?locale=en', ['If-None-Match' => $before])
        ->assertOk()->assertJsonPath('featured.0.status', 'sold')
        ->assertJsonMissingPath('featured.0.ownerId')->assertJsonMissingPath('featured.0.purchaseMinor');
    expect($res->headers->get('ETag'))->not->toBe($before);
});

it('invalidates after commit and does not invalidate rolled-back data', function () {
    config(['storefront.revalidate_url' => 'http://example.test/api/revalidate', 'storefront.revalidate_secret' => bin2hex(random_bytes(24))]);
    Http::fake(['example.test/*' => Http::response(['revalidated' => true])]);
    DB::beginTransaction();
    app(HomeProjection::class)->replace('en', ['site' => []]);
    Http::assertNothingSent();
    DB::rollBack();
    Http::assertNothingSent();
    app(HomeProjection::class)->replace('en', ['site' => []]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer '.config('storefront.revalidate_secret')));
});
