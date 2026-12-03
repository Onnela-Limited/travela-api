<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Order;
use App\Models\User;
use App\Services\EvPay\EvPayCheckoutService;
use App\Services\EvPay\EvPayClientService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutSecurityTest extends TestCase
{
    private Bundle $bundle;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->string('role')->default('user');
            $t->timestamp('email_verified_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('bundles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('price_usd');
            $t->boolean('active');
            $t->integer('data_mb');
            $t->integer('validity_days');
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->string('draft_id')->unique();
            $t->string('status');
            foreach (['subtotal', 'discount_amount', 'total_amount'] as $field) {
                $t->decimal($field);
            }
            foreach (['currency', 'discount_code', 'source', 'platform', 'payment_status', 'payment_reference'] as $field) {
                $t->string($field)->nullable();
            }
            $t->json('metadata')->nullable();
            $t->json('payment_callback')->nullable();
            $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->integer('order_id');
            $t->integer('bundle_id')->nullable();
            $t->string('type');
            $t->string('bundle_name');
            $t->integer('data_amount')->nullable();
            $t->integer('validity_days');
            $t->decimal('price');
            $t->string('currency');
            $t->timestamps();
        });
        Schema::create('trips', function (Blueprint $t) {
            $t->id();
            $t->integer('order_id');
            $t->string('destination_country');
            $t->date('arrival_date');
            $t->date('departure_date');
            $t->integer('duration_days');
            $t->timestamps();
        });
        Schema::create('kycs', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            foreach (['passport_country', 'nationality', 'gender', 'reason'] as $field) {
                $t->string($field);
            }
            $t->text('passport_id_encrypted')->nullable();
            $t->date('arrival_date');
            $t->date('departure_date');
            $t->timestamps();
        });
        (require database_path('migrations/2026_10_25_000001_create_partner_applications_table.php'))->up();
        (require database_path('migrations/2026_10_26_000001_add_partner_authentication.php'))->up();
        (require database_path('migrations/2026_10_26_000002_add_partner_application_reviews.php'))->up();
        (require database_path('migrations/2026_10_29_000001_create_partner_referrals.php'))->up();
        (require database_path('migrations/2026_10_29_000002_add_partner_referrals_to_orders.php'))->up();
        (require database_path('migrations/2026_10_31_000001_add_partner_commission_to_orders.php'))->up();
        $this->customer = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($this->customer);
        $this->bundle = Bundle::create(['name' => '50GB (30 days)', 'price_usd' => 50,
            'active' => true, 'data_mb' => 51200, 'validity_days' => 30]);
    }

    public function test_one_dollar_payload_and_forged_discount_are_priced_at_fifty_dollars(): void
    {
        $this->mock(EvPayCheckoutService::class, function ($mock) {
            $mock->shouldReceive('startCardPayment')->once()->withArgs(function (Order $order) {
                $this->assertSame('50.00', $order->total_amount);
                $this->assertSame('0.00', $order->discount_amount);
                $this->assertNull($order->discount_code);
                $item = $order->orderItems->first();
                $this->assertSame('50GB (30 days)', $item->bundle_name);
                $this->assertEquals(51200, $item->data_amount);
                $this->assertEquals(50, $item->price);
                $this->assertEquals(30, $item->validity_days);
                $this->assertSame('USD', $item->currency);

                return true;
            })->andReturn(['checkout_url' => 'https://payments.example/test']);
            $mock->shouldReceive('assignmentSummary')->never();
        });
        $this->postJson('/api/orders', $this->payload())->assertCreated()->assertJsonPath('data.total_amount', '50.00');
    }

    public function test_inactive_hidden_and_non_catalog_service_items_are_rejected(): void
    {
        $this->bundle->update(['active' => false]);
        $this->postJson('/api/orders', $this->payload())->assertUnprocessable();
        $this->bundle->update(['active' => true, 'metadata' => ['admin_only' => true]]);
        $this->postJson('/api/orders', $this->payload())->assertUnprocessable();
        $payload = $this->payload();
        $payload['items'][0]['type'] = 'service';
        $this->postJson('/api/orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_another_customer_cannot_read_update_delete_or_reuse_an_order(): void
    {
        $order = $this->order(User::factory()->create()->id);
        $this->getJson('/api/orders/'.$order->draft_id)->assertForbidden();
        $this->putJson('/api/orders/'.$order->draft_id, $this->payload())->assertForbidden();
        $this->deleteJson('/api/orders/'.$order->draft_id)->assertForbidden();
        $this->postJson('/api/orders', $this->payload())->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'total_amount' => 50]);
    }

    public function test_customer_cannot_swap_bundle_or_delete_order_after_checkout_started(): void
    {
        $order = $this->order($this->customer->id);
        $this->putJson('/api/orders/'.$order->draft_id, $this->payload())->assertStatus(409);
        $this->deleteJson('/api/orders/'.$order->draft_id)->assertStatus(409);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'total_amount' => 50]);
    }

    public function test_legacy_pending_orders_cannot_start_or_reuse_a_payment_session(): void
    {
        $order = $this->order($this->customer->id);
        $this->postJson('/api/orders/'.$order->id.'/evpay-checkout-url')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This order requires pricing review. Please create a new checkout.');
    }

    public function test_valid_gateway_payment_cannot_fulfill_a_legacy_underpriced_order(): void
    {
        $order = $this->order($this->customer->id);
        $order->update(['payment_reference' => 'LEGACY-1', 'total_amount' => 1]);
        $this->mock(EvPayClientService::class, function ($mock) {
            $mock->shouldReceive('verifiedWebhookPayload')->once()->andReturn([
                'event' => 'payment.succeeded',
                'data' => ['orderReference' => 'LEGACY-1', 'amount' => 1, 'currency' => 'USD', 'status' => 'SUCCESS'],
            ]);
        });
        $this->postJson('/api/payments/evpay/callback')->assertUnprocessable();
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_referral_is_recorded_but_never_changes_catalog_pricing(): void
    {
        $partner = $this->referralPartner();
        $referral = app(\App\Services\PartnerReferralService::class)->ensureFor($partner);
        $payload = $this->payload();
        $payload['referral_code'] = strtolower($referral->code);
        $payload['partner_referral_id'] = 999999;
        $payload['partner_commission_bps'] = 9999;
        $this->mock(EvPayCheckoutService::class, fn ($mock) => $mock->shouldReceive('startCardPayment')->once()->andReturn(['checkout_url' => 'https://payments.example/test']));
        $this->postJson('/api/orders', $payload)->assertCreated();
        $order = Order::sole();
        $this->assertSame($referral->id, $order->partner_referral_id);
        $this->assertSame($referral->code, $order->referral_code);
        $this->assertSame(1000, $order->partner_commission_bps);
        $this->assertSame('50.00', $order->total_amount);
        $this->assertSame('0.00', $order->discount_amount);
    }

    public function test_invalid_inactive_and_self_referrals_do_not_create_orders(): void
    {
        $payload = $this->payload();
        $payload['referral_code'] = 'TRV-XXXXXXXX';
        $this->postJson('/api/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('referral_code');
        $partner = $this->referralPartner();
        $referral = app(\App\Services\PartnerReferralService::class)->ensureFor($partner);
        $payload['referral_code'] = $referral->code;
        $partner->update(['status' => 'suspended']);
        $this->postJson('/api/orders', $payload)->assertUnprocessable();
        $partner->update(['status' => 'approved', 'email_hash' => \App\Support\PartnerIdentity::emailHash($this->customer->email)]);
        $this->postJson('/api/orders', $payload)->assertUnprocessable();
        $this->assertSame(0, Order::count());
    }

    public function test_order_retry_cannot_change_its_referral(): void
    {
        $first = app(\App\Services\PartnerReferralService::class)->ensureFor($this->referralPartner());
        $second = app(\App\Services\PartnerReferralService::class)->ensureFor($this->referralPartner());
        $payload = $this->payload();
        $payload['referral_code'] = $first->code;
        $this->mock(EvPayCheckoutService::class, fn ($mock) => $mock->shouldReceive('startCardPayment')->twice()->andReturn(['checkout_url' => 'https://payments.example/test']));
        $this->postJson('/api/orders', $payload)->assertCreated();
        config(['partners.commission_bps.content_creator' => 2000]);
        $payload['referral_code'] = $second->code;
        $this->postJson('/api/orders', $payload)->assertOk();
        $this->assertSame(1, Order::count());
        $this->assertSame($first->id, Order::sole()->partner_referral_id);
        $this->assertSame(1000, Order::sole()->partner_commission_bps);
    }

    public function test_returning_customer_order_ignores_a_referral_code(): void
    {
        $this->order($this->customer->id)->update(['status' => 'paid', 'payment_status' => 'paid']);
        $referral = app(\App\Services\PartnerReferralService::class)->ensureFor($this->referralPartner());
        $payload = $this->payload();
        $payload['draft_id'] = 'RETURNING-CUSTOMER';
        $payload['referral_code'] = $referral->code;

        $this->mock(EvPayCheckoutService::class, fn ($mock) => $mock->shouldReceive('startCardPayment')->once()->andReturn(['checkout_url' => 'https://payments.example/test']));
        $this->postJson('/api/orders', $payload)->assertCreated();
        $this->assertNull(Order::where('draft_id', $payload['draft_id'])->sole()->partner_referral_id);
    }

    public function test_top_up_ignores_a_referral_code(): void
    {
        $referral = app(\App\Services\PartnerReferralService::class)->ensureFor($this->referralPartner());
        $payload = $this->payload();

        $this->mock(EvPayCheckoutService::class, fn ($mock) => $mock->shouldReceive('startCardPayment')->twice()->andReturn(['checkout_url' => 'https://payments.example/test']));
        $this->postJson('/api/orders', $payload)->assertCreated();
        $this->postJson('/api/orders', [
            ...$payload,
            'draft_id' => 'TOP-UP',
            'checkoutMode' => 'topup',
            'msisdn' => '255700000001',
            'referral_code' => $referral->code,
        ])->assertCreated();
        $this->assertNull(Order::where('draft_id', 'TOP-UP')->sole()->partner_referral_id);
    }

    private function referralPartner(): \App\Models\PartnerApplication
    {
        return \App\Models\PartnerApplication::create([
            'submission_key' => (string) \Illuminate\Support\Str::uuid(), 'reference' => 'TP-2026-'.\Illuminate\Support\Str::uuid(),
            'status' => 'approved', 'email_hash' => \App\Support\PartnerIdentity::emailHash('referrer@example.test'),
            'application_payload' => ['type' => 'content_creator', 'profile' => ['email' => 'referrer@example.test']], 'documents' => [], 'submitted_at' => now(),
        ]);
    }

    private function order(int $userId): Order
    {
        return Order::create(['draft_id' => 'SECURITY-TEST', 'user_id' => $userId,
            'status' => 'pending_payment', 'payment_status' => 'pending', 'subtotal' => 50,
            'discount_amount' => 0, 'total_amount' => 50, 'currency' => 'USD']);
    }

    private function payload(): array
    {
        return [
            'draft_id' => 'SECURITY-TEST', 'user_id' => $this->customer->id, 'simType' => 'esim',
            'trip' => ['destination_country' => 'TZ', 'arrival_date' => '2026-11-01',
                'departure_date' => '2026-11-05', 'duration_days' => 4],
            'kyc' => ['passport_id' => 'TEST123', 'passport_country' => 'TZ', 'nationality' => 'Tanzanian',
                'gender' => 'Male', 'reason_for_travel' => 'Tourism'],
            'items' => [['type' => 'bundle', 'bundle_id' => $this->bundle->id, 'bundle_name' => 'Fake',
                'data_amount' => 999999, 'validity_days' => 999, 'price' => 1, 'currency' => 'EUR']],
            'pricing' => ['subtotal' => 50, 'discount_amount' => 49, 'discount_code' => 'FAKE',
                'total_amount' => 1, 'currency' => 'EUR'],
            'order_metadata' => ['source' => 'web', 'platform' => 'web', 'created_at' => now()->toIso8601String()],
        ];
    }
}
