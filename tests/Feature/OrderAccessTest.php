<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

class OrderAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_and_payment_require_the_owner(): void
    {
        Http::fake();
        $this->withoutMiddleware(LocaleSessionRedirect::class);
        $this->seed(LanguageSeeder::class);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = Order::create([
            'order_number' => 'TEST-001',
            'user_id' => $owner->id,
            'customer_name' => $owner->name,
            'customer_email' => $owner->email,
            'payment_type' => 'receipt',
            'status' => 'pending',
            'total' => 100000,
            'subtotal' => 100000,
        ]);

        $pages = [route('orders.show', $order), route('payment.index', $order)];
        foreach ($pages as $page) {
            $this->get($page)->assertRedirect(route('login'));
        }

        $this->actingAs($other);
        foreach ($pages as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->post(route('orders.cancel', $order))->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);

        $this->actingAs($owner);
        foreach ($pages as $page) {
            $this->get($page)->assertOk();
        }
        Http::assertNothingSent();
    }
}
