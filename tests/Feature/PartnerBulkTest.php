<?php

namespace Tests\Feature;

use App\Models\{Bundle, Esim, Order, PartnerApplication, PartnerBulkOrder, PartnerStockUnit, User, UserEsim};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Schema};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerBulkTest extends TestCase
{
    private Bundle $bundle;
    protected function setUp(): void
    {
        parent::setUp(); $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::preventStrayRequests(); Mail::fake();
        config(['partners.portal_url'=>'https://partners.example.test']);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(),'/api/auth/v1')) return Http::response(['data'=>['accessToken'=>'test-token','expiresIn'=>36000]]);
            if (str_ends_with($request->url(),'/api/v1/payment/card')) return Http::response(['status'=>'PENDING','data'=>['reference'=>'GW-'.$request['orderReference'],'paymentUrl'=>'https://pay.example.test/checkout']]);
            if (str_contains($request->url(),'/api/v1/payment/')) return Http::response(['status'=>'PENDING','data'=>['status'=>'PENDING']]);
            throw new \RuntimeException('Unexpected external request: '.$request->url());
        });
        (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
        Schema::table('users', fn (Blueprint $t) => $t->string('role')->default('user'));
        (require database_path('migrations/2025_10_10_144743_add_email_verification_code_to_users_table.php'))->up();
        (require database_path('migrations/2025_10_05_114523_create_personal_access_tokens_table.php'))->up();
        foreach (['2026_10_25_000001_create_partner_applications_table', '2026_10_26_000001_add_partner_authentication'] as $m) (require database_path("migrations/$m.php"))->up();
        (require database_path('migrations/2026_11_01_000001_create_partner_teams.php'))->up();
        (require database_path('migrations/2026_11_01_000003_create_partner_notifications.php'))->up();
        Schema::create('bundles', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->decimal('price_usd',12,2); $t->boolean('active'); $t->integer('sim_bundle_id')->nullable();
            $t->integer('network_id')->nullable(); $t->integer('data_mb')->nullable(); $t->json('metadata')->nullable(); $t->timestamps();
        });
        Schema::create('esims', function (Blueprint $t) {
            $t->id(); $t->string('msisdn')->unique(); $t->string('iccid')->nullable(); $t->integer('network_id');
            $t->string('sim_type'); $t->string('status'); $t->string('sale_status')->nullable(); $t->string('provider_status');
            $t->text('qr_code_data')->nullable(); $t->timestamps();
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->string('draft_id')->unique(); $t->string('status'); $t->string('payment_status');
            foreach (['subtotal','discount_amount','total_amount'] as $f) $t->decimal($f,12,2);
            foreach (['currency','source','platform','payment_gateway','payment_reference','recharge_status','gateway_payment_id'] as $f) $t->string($f)->nullable();
            $t->json('metadata')->nullable(); $t->json('payment_payload')->nullable(); $t->json('payment_callback')->nullable(); $t->timestamp('paid_at')->nullable(); $t->timestamp('recharge_completed_at')->nullable(); $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->integer('bundle_id'); $t->string('type'); $t->string('bundle_name');
            $t->integer('data_amount')->nullable(); $t->integer('validity_days'); $t->decimal('price',12,2); $t->string('currency'); $t->timestamps();
        });
        Schema::create('trips', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->string('destination_country'); $t->date('arrival_date'); $t->date('departure_date'); $t->integer('duration_days'); $t->timestamps();
        });
        Schema::create('user_esims', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->integer('esim_id')->unique(); $t->integer('bundle_id')->nullable(); $t->integer('order_id')->nullable(); $t->integer('order_item_id')->nullable();
            $t->timestamp('device_activated_at')->nullable(); $t->timestamp('physical_issued_at')->nullable(); $t->timestamps();
        });
        Schema::create('kycs', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->text('passport_id_encrypted')->nullable(); $t->string('passport_country')->nullable(); $t->string('nationality')->nullable(); $t->date('arrival_date')->nullable(); $t->date('departure_date')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_10_31_000003_create_partner_bulk_orders.php'))->up();
        (require database_path('migrations/2026_12_01_000001_add_bulk_discount_to_partner_applications.php'))->up();
        (require database_path('migrations/2026_12_02_000001_add_partner_stock_invitations.php'))->up();
        $this->bundle = Bundle::create(['name' => 'Tanzania 10GB', 'price_usd' => '20.00', 'active' => true, 'sim_bundle_id' => 42, 'network_id' => 1, 'data_mb' => 10240]);
    }

    public function test_only_approved_business_sessions_can_use_catalog_orders_and_stock(): void
    {
        foreach (['bulk/catalog','bulk','stock'] as $path) $this->getJson('/api/partner-auth/'.$path)->assertUnauthorized();
        foreach ([['hotel','under_review'],['content_creator','approved'],['tour_guide','approved'],['hotel','suspended']] as [$type,$status]) {
            $this->asPartner($this->partner($type,$status));
            foreach (['bulk/catalog','bulk','stock'] as $path) $this->getJson('/api/partner-auth/'.$path)->assertForbidden();
            $this->postJson('/api/partner-auth/bulk',$this->payload())->assertForbidden();
        }
    }

    public function test_catalog_uses_supported_real_prices_and_hides_private_free_and_inactive_skus(): void
    {
        $this->bundle->update(['price_usd' => '19.95']);
        foreach ([['metadata'=>['admin_only'=>true]],['price_usd'=>'0.00'],['active'=>false],['sim_bundle_id'=>null]] as $patch) Bundle::create([...$this->bundle->getAttributes(), 'id'=>null, ...$patch]);
        $this->asPartner($this->partner());
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonCount(1,'bundles')->assertJsonPath('bundles.0.unit','18.95')->assertJsonPath('discountBps',500);
        $this->postJson('/api/partner-auth/bulk',$this->payload('189.50'))->assertOk()->assertJsonPath('order.total','189.50');
    }

    public function test_server_pricing_owner_and_status_cannot_be_forged_and_retries_are_idempotent(): void
    {
        $p = $this->partner(); $this->asPartner($p); $payload = [...$this->payload(), 'unit_cents'=>1,'total_cents'=>1,'status'=>'fulfilled','partner_application_id'=>999];
        $reference = $this->postJson('/api/partner-auth/bulk',$payload)->assertOk()->assertJsonPath('order.total','190.00')->assertJsonPath('order.status','pending_payment')->json('order.reference');
        $this->postJson('/api/partner-auth/bulk',$payload)->assertOk()->assertJsonPath('order.reference',$reference);
        $this->assertSame($p->id,PartnerBulkOrder::sole()->partner_application_id); $this->assertDatabaseCount('partner_bulk_orders',1); $this->assertDatabaseCount('partner_stock_units',0);
        foreach ([['quantity'=>1],['quantity'=>501],['quantity'=>10.5],['sim_type'=>'invalid'],['expected_total'=>'1.00'],['purchase_confirmed'=>false],['bundle_id'=>999]] as $patch) $this->postJson('/api/partner-auth/bulk',[...$this->payload(),...$patch])->assertUnprocessable();
    }

    public function test_new_purchase_returns_database_defaults_and_can_immediately_open_checkout(): void
    {
        $this->asPartner($this->partner());
        $payload = $this->payload();
        $created = $this->postJson('/api/partner-auth/bulk', $payload)->assertOk()
            ->assertJsonPath('order.version', 0)
            ->assertJsonPath('order.checkoutStarted', false)
            ->assertJsonPath('order.paymentIssue', false)
            ->assertJsonPath('order.total', '190.00')
            ->assertJsonPath('order.status', 'pending_payment');
        $id = $created->json('order.id');

        // A retry after an interrupted response must reuse the saved purchase.
        $this->postJson('/api/partner-auth/bulk', $payload)->assertOk()
            ->assertJsonPath('order.id', $id)->assertJsonPath('order.version', 0);
        $this->postJson('/api/partner-auth/bulk/'.$id.'/checkout', [])->assertOk()
            ->assertJsonPath('checkoutUrl', 'https://pay.example.test/checkout');
        $this->assertDatabaseCount('partner_bulk_orders', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('pending_payment', PartnerBulkOrder::findOrFail($id)->status);
        $this->assertDatabaseCount('partner_stock_units', 0);
    }

    public function test_bulk_minimum_is_two_and_two_bundles_can_proceed_to_checkout(): void
    {
        $this->asPartner($this->partner());
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonPath('minimum', 2)->assertJsonPath('maximum', 500);
        foreach ([0, 1, 1.5, 2.5, 501] as $quantity) {
            $this->postJson('/api/partner-auth/bulk', [...$this->payload(), 'quantity' => $quantity])->assertUnprocessable();
        }
        $id = $this->postJson('/api/partner-auth/bulk', [...$this->payload('38.00'), 'quantity' => 2])
            ->assertOk()->assertJsonPath('order.quantity', 2)->assertJsonPath('order.total', '38.00')
            ->assertJsonPath('order.version', 0)->json('order.id');
        $this->postJson('/api/partner-auth/bulk/'.$id.'/checkout', [])->assertOk()
            ->assertJsonPath('checkoutUrl', 'https://pay.example.test/checkout');
        $this->assertDatabaseCount('partner_bulk_orders', 1);
        $this->assertSame('38.00', Order::sole()->total_amount);
    }

    public function test_partner_cancellation_requires_confirmation_scope_and_current_version(): void
    {
        $p = $this->partner(); $bulk = $this->bulk($p);
        $url = '/api/partner-auth/bulk/'.$bulk->id.'/cancel';
        $this->withToken('')->postJson($url, ['expected_version' => 0, 'cancellation_confirmed' => true])->assertUnauthorized();
        $this->asPartner($this->partner());
        $this->postJson($url, ['expected_version' => 0, 'cancellation_confirmed' => true])->assertNotFound();
        $this->asPartner($p);
        $this->postJson($url, ['expected_version' => 0])->assertUnprocessable();
        $this->postJson($url, ['expected_version' => 0, 'cancellation_confirmed' => false])->assertUnprocessable();
        $this->postJson($url, ['expected_version' => 99, 'cancellation_confirmed' => true])->assertConflict();
        $this->postJson($url, ['expected_version' => 0, 'cancellation_confirmed' => true])->assertOk()->assertJsonPath('order.status', 'cancelled')->assertJsonPath('order.version', 1);
        $this->postJson($url, ['expected_version' => 0, 'cancellation_confirmed' => true])->assertOk();
        $this->assertSame(1, DB::table('partner_bulk_events')->where('action', 'cancelled')->count());
        $this->assertDatabaseCount('partner_stock_units', 0);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/checkout', [])->assertConflict();
    }

    public function test_unpaid_started_checkout_can_be_cancelled_without_deleting_payment_records(): void
    {
        $p = $this->partner(); $bulk = $this->bulk($p);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/checkout', [])->assertOk();
        $payment = Order::findOrFail($bulk->fresh()->payment_order_id);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/cancel', ['expected_version' => 0, 'cancellation_confirmed' => true])->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->assertSame('cancelled', $payment->fresh()->payment_status);
        $this->assertNotEmpty(data_get($payment->fresh()->metadata, 'customer_cancelled_at'));
        $this->assertNull(data_get($payment->fresh()->payment_payload, 'response.paymentUrl'));
        $this->assertDatabaseCount('orders', 1);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/checkout', [])->assertConflict();
        $this->assertDatabaseCount('partner_stock_units', 0);
    }

    public function test_cancellation_never_hides_a_late_verified_gateway_payment(): void
    {
        $bulk = $this->bulk($this->partner());
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/checkout', [])->assertOk();
        $payment = Order::findOrFail($bulk->fresh()->payment_order_id);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/cancel', ['expected_version' => 0, 'cancellation_confirmed' => true])->assertOk();
        $this->webhook($payment, 190)->assertOk();
        $this->assertSame('paid', $payment->fresh()->payment_status);
        $this->assertSame('paid', $bulk->fresh()->status);
        $this->assertSame(2, $bulk->fresh()->version);
        $this->assertDatabaseCount('partner_stock_units', 0);
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/cancel', ['expected_version' => 2, 'cancellation_confirmed' => true])->assertConflict();
    }

    public function test_paid_and_held_payments_cannot_be_cancelled_by_the_partner(): void
    {
        $bulk = $this->bulk($this->partner()); $this->pay($bulk)->assertOk();
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/cancel', ['expected_version' => 1, 'cancellation_confirmed' => true])->assertConflict();
        $this->assertSame('paid', $bulk->fresh()->status);
        $held = $this->bulk($this->partner());
        $this->postJson('/api/partner-auth/bulk/'.$held->id.'/checkout', [])->assertOk();
        Order::findOrFail($held->fresh()->payment_order_id)->update(['payment_callback' => ['last' => ['event' => 'payment.on_hold']]]);
        $this->postJson('/api/partner-auth/bulk/'.$held->id.'/cancel', ['expected_version' => 0, 'cancellation_confirmed' => true])->assertConflict();
        $this->assertSame('pending_payment', $held->fresh()->status);
    }

    public function test_failed_cancellation_audit_rolls_back_both_purchase_and_payment(): void
    {
        $bulk = $this->bulk($this->partner());
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/checkout', [])->assertOk();
        Schema::drop('partner_bulk_events');
        $this->postJson('/api/partner-auth/bulk/'.$bulk->id.'/cancel', ['expected_version' => 0, 'cancellation_confirmed' => true])->assertStatus(500);
        $this->assertSame('pending_payment', $bulk->fresh()->status);
        $this->assertSame('pending', Order::findOrFail($bulk->fresh()->payment_order_id)->payment_status);
    }

    public function test_bulk_discount_defaults_to_zero_and_admin_updates_only_future_orders(): void
    {
        $partner = $this->partner('airline', discountBps: null);
        $other = $this->partner('hotel', discountBps: null);
        $url = '/api/admin/partner-applications/'.$partner->id.'/bulk-discount';
        $change = ['discount_bps' => 825, 'expected_discount_bps' => 0];
        $this->asPartner($partner);
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonPath('discountBps', 0)
            ->assertJsonPath('bundles.0.unit', '20.00');
        $oldOrderId = $this->postJson('/api/partner-auth/bulk', $this->payload('200.00'))->assertOk()
            ->assertJsonPath('order.discountBps', 0)->json('order.id');
        $this->patchJson($url, $change)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'agent']));
        $this->patchJson($url, $change)->assertForbidden();

        $this->admin();
        $this->patchJson($url, [...$change, 'discount_bps' => -1])->assertUnprocessable();
        $this->patchJson($url, [...$change, 'discount_bps' => 5001])->assertUnprocessable();
        $this->patchJson($url, $change)->assertOk()->assertJsonPath('bulkDiscountBps', 825);
        $this->patchJson($url, $change)->assertOk();
        $this->patchJson($url, [...$change, 'discount_bps' => 1000])->assertConflict();

        $this->asPartner($other);
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonPath('discountBps', 0);
        $this->asPartner($partner);
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonPath('discountBps', 825)
            ->assertJsonPath('bundles.0.unit', '18.35');
        $this->postJson('/api/partner-auth/bulk', $this->payload('200.00'))->assertUnprocessable();
        $newOrderId = $this->postJson('/api/partner-auth/bulk', $this->payload('183.50'))->assertOk()
            ->assertJsonPath('order.discountBps', 825)->assertJsonPath('order.total', '183.50')->json('order.id');
        $this->postJson('/api/partner-auth/bulk/'.$newOrderId.'/checkout', [])->assertOk();
        $this->assertSame('183.50', Order::findOrFail(PartnerBulkOrder::findOrFail($newOrderId)->payment_order_id)->total_amount);

        $this->patchJson($url, ['discount_bps' => 0, 'expected_discount_bps' => 825])
            ->assertOk()->assertJsonPath('bulkDiscountBps', 0);
        $this->asPartner($partner);
        $this->getJson('/api/partner-auth/bulk/catalog')->assertOk()->assertJsonPath('discountBps', 0);
        $this->assertSame(20000, PartnerBulkOrder::findOrFail($oldOrderId)->total_cents);
        $this->assertSame(18350, PartnerBulkOrder::findOrFail($newOrderId)->total_cents);
    }

    public function test_admin_endpoints_reject_partner_tokens_and_non_admin_accounts(): void
    {
        $order=$this->bulk($this->partner());
        $this->getJson('/api/admin/partner-bulk')->assertUnauthorized(); $this->getJson('/api/admin/partner-bulk/'.$order->id)->assertUnauthorized();
        $this->review($order,'paid',0,$this->payment())->assertUnauthorized();
        foreach (['agent','user'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role'=>$role]));
            $this->getJson('/api/admin/partner-bulk')->assertForbidden(); $this->review($order,'paid',0,$this->payment())->assertForbidden();
        }
    }

    public function test_online_checkout_uses_server_total_and_gateway_verified_payment_only(): void
    {
        $p=$this->partner(); $order=$this->bulk($p); $this->asPartner($p);
        $this->postJson('/api/partner-auth/bulk/'.$order->id.'/checkout',['total_amount'=>1,'status'=>'paid'])->assertOk()->assertJsonPath('checkoutUrl','https://pay.example.test/checkout');
        $payment=Order::findOrFail($order->fresh()->payment_order_id);
        $this->assertSame('190.00',$payment->total_amount); $this->assertSame('pending_payment',$order->fresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(),'/api/v1/payment/card') && $request['details']['amount']==190 && str_starts_with($request['details']['redirectUrl'],'https://partners.example.test/dashboard/bulk?'));
        $this->postJson('/api/payments/evpay/callback',['event'=>'payment.succeeded'])->assertForbidden();
        $this->webhook($payment,1)->assertUnprocessable(); $this->assertSame('pending_payment',$order->fresh()->status);
        $this->webhook($payment,190)->assertOk(); $this->assertSame('paid',$order->fresh()->status);
        $this->webhook($payment,190)->assertOk();
        $this->assertSame(1,DB::table('partner_bulk_events')->where('action','paid')->count());
        $this->assertDatabaseCount('partner_stock_units',0); $this->assertDatabaseCount('user_esims',0);
        $this->admin(); $this->review($order,'paid',1,$this->payment())->assertUnprocessable();
    }

    public function test_checkout_and_refresh_are_scoped_and_started_checkouts_cannot_be_cancelled(): void
    {
        $p=$this->partner(); $order=$this->bulk($p); $this->asPartner($this->partner());
        $this->postJson('/api/partner-auth/bulk/'.$order->id.'/checkout',[])->assertNotFound();
        $this->postJson('/api/partner-auth/bulk/'.$order->id.'/refresh-payment',[])->assertNotFound();
        $this->asPartner($p); $this->postJson('/api/partner-auth/bulk/'.$order->id.'/checkout',[])->assertOk();
        $this->postJson('/api/partner-auth/bulk/'.$order->id.'/checkout',[])->assertOk();
        $this->assertDatabaseCount('orders',1);
        $this->admin(); $this->review($order,'cancelled',0,['message'=>'Cancel','no_payment_confirmed'=>true])->assertConflict();
    }

    public function test_insufficient_stock_never_erases_a_received_payment_or_allocates_partial_stock(): void
    {
        $partner = $this->partner();
        $order = $this->bulk($partner);
        $this->inventory(9);
        $this->pay($order)->assertOk();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(19000, $order->fresh()->received_cents);
        $this->assertDatabaseCount('partner_stock_units', 0);
        $this->assertSame(0, Esim::whereNotNull('partner_bulk_order_id')->count());

        $alerts = '/api/admin/partner-bulk/stock-alerts';
        $this->getJson($alerts)->assertUnauthorized();
        $unpaid = $this->bulk($partner);
        Sanctum::actingAs(User::factory()->create(['role' => 'agent']));
        $this->getJson($alerts)->assertForbidden();
        $this->admin();
        $this->inventory(1, ['sim_type' => 'physical']);
        foreach (range(1, 2) as $attempt) {
            $this->getJson($alerts)->assertOk()->assertJsonCount(1, 'alerts')
                ->assertJsonPath('alerts.0.id', (string) $order->id)
                ->assertJsonPath('alerts.0.quantity', 10)
                ->assertJsonPath('alerts.0.available', 9);
        }
        $this->assertSame('pending_payment', $unpaid->fresh()->status);

        $this->inventory(1);
        $this->getJson($alerts)->assertOk()->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.available', 10);
        $this->assertSame('paid', $order->fresh()->status);
        $this->asPartner($this->partner());
        $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonPath('counts.available', 0);
        $this->assertSame('paid', $order->fresh()->status);

        $this->asPartner($partner);
        $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonPath('counts.available', 10);
        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertDatabaseCount('partner_stock_units', 10);
        $this->admin();
        $this->getJson($alerts)->assertOk()->assertExactJson(['alerts' => []]);
    }


    public function test_allocation_matches_type_network_readiness_and_excludes_sold_and_reserved_inventory(): void
    {
        $partner = $this->partner();
        $o = $this->bulk($partner);
        foreach ([['sim_type'=>'physical'],['network_id'=>2],['provider_status'=>'pending'],['qr_code_data'=>null],['sale_status'=>'sold'],['status'=>'MANAGED']] as $patch) $this->inventory(1,$patch);
        $this->inventory(10, ['iccid' => null]);
        $this->pay($o)->assertOk();
        $this->assertSame('fulfilled', $o->fresh()->status);
        $this->assertDatabaseCount('partner_stock_units', 10);
        foreach (PartnerStockUnit::with('esim')->get() as $u) { $this->assertSame('esim',$u->esim->sim_type); $this->assertSame(1,$u->esim->network_id); }
        $this->assertSame(0,Esim::availableForAssignment()->where('sim_type','esim')->where('provider_status','active')->where('network_id',1)->whereNotNull('qr_code_data')->count());
        $this->asPartner($partner);
        $stock = $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonCount(10, 'units')
            ->assertJsonPath('units.0.iccid', null);
        $unit = PartnerStockUnit::findOrFail($stock->json('units.0.id'));
        $stock->assertJsonPath('units.0.msisdn', $unit->esim->msisdn);
    }

    public function test_physical_bulk_allocation_still_requires_iccid(): void
    {
        $partner = $this->partner();
        $order = $this->bulk($partner, 'physical');
        $this->inventory(9, ['sim_type' => 'physical', 'qr_code_data' => null]);
        $this->inventory(1, ['sim_type' => 'physical', 'qr_code_data' => null, 'iccid' => null]);

        $this->pay($order)->assertOk();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseCount('partner_stock_units', 0);

        $this->inventory(1, ['sim_type' => 'physical', 'qr_code_data' => null]);
        $this->asPartner($partner);
        $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonPath('counts.available', 10);
        $this->assertSame('fulfilled', $order->fresh()->status);
    }

    public function test_recycling_partner_stock_returns_it_to_general_inventory_and_counts_once(): void
    {
        (require database_path('migrations/2026_11_30_000001_create_number_recycle_history.php'))->up();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-30 21:05:00', 'UTC'));
        $partner = $this->partner();
        $bulk = $this->fulfilled($partner);
        $unit = PartnerStockUnit::where('partner_bulk_order_id', $bulk->id)->firstOrFail();
        $guest = $this->guest();
        $this->asPartner($partner);
        $this->assign($unit, $guest)->assertOk();
        $this->claimInvitation()->assertOk();
        $unit->refresh();
        $admin = $this->admin();
        $url = '/api/admin/user-esims/'.$unit->user_esim_id.'/recycle';

        $this->postJson($url)->assertUnprocessable();
        $payload = ['ready_for_reassignment' => true, 'reason' => 'Carrier cleared for reuse'];
        $eventId = $this->postJson($url, $payload)->assertOk()->json('id');
        $next = UserEsim::create(['esim_id' => $unit->esim_id, 'user_id' => User::factory()->create()->id]);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $eventId);
        $this->assertDatabaseHas('user_esims', ['id' => $next->id]);
        $next->delete();

        $this->assertDatabaseMissing('user_esims', ['id' => $unit->user_esim_id]);
        $this->assertDatabaseMissing('partner_stock_units', ['id' => $unit->id]);
        $this->assertDatabaseHas('number_recycle_history', [
            'id' => $eventId,
            'user_esim_id' => $unit->user_esim_id,
            'former_user_id' => $guest->id,
            'recycled_by' => $admin->id,
            'partner_bulk_order_id' => $bulk->id,
            'reason' => $payload['reason'],
        ]);
        $this->assertDatabaseHas('partner_bulk_events', ['stock_unit_id' => $unit->id, 'action' => 'recycled']);
        $this->assertDatabaseHas('esims', ['id' => $unit->esim_id, 'sale_status' => 'available', 'partner_bulk_order_id' => null]);
        $this->assertTrue(Esim::availableForAssignment()->whereKey($unit->esim_id)->exists());
        $this->getJson('/api/admin/partner-bulk/'.$bulk->id)->assertOk()->assertJsonPath('order.allocated', $bulk->quantity);
        $this->getJson('/api/admin/user-esims/recycle-report?month=2026-11')->assertOk()->assertJsonPath('count', 0);
        $this->getJson('/api/admin/user-esims/recycle-report?month=2026-12')->assertOk()->assertJsonPath('count', 1);

        Sanctum::actingAs($guest);
        $this->postJson($url, $payload)->assertForbidden();
        $this->getJson('/api/admin/user-esims/recycle-report')->assertForbidden();
    }

    public function test_retained_partner_stock_cannot_be_reassigned_by_the_retail_model(): void
    {
        $o=$this->fulfilled($this->partner()); $unit=PartnerStockUnit::where('partner_bulk_order_id',$o->id)->first();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        UserEsim::create(['user_id'=>User::factory()->create()->id,'esim_id'=>$unit->esim_id]);
    }

    public function test_cancel_requires_reason_and_nonpayment_confirmation_and_paid_orders_are_final(): void
    {
        $o=$this->bulk($this->partner()); $this->admin();
        $this->review($o,'cancelled',0,[])->assertUnprocessable();
        $this->review($o,'cancelled',0,['message'=>'PRIVATE-REASON','no_payment_confirmed'=>true])->assertOk();
        $this->assertStringNotContainsString('PRIVATE-REASON',DB::table('partner_bulk_events')->where('action','cancelled')->value('message'));
        $this->review($o,'paid',1,$this->payment())->assertUnprocessable();
    }

    public function test_invited_guest_claims_a_real_prepaid_order_through_checkout(): void
    {
        $partner = $this->partner();
        $bulk = $this->fulfilled($partner);
        $unit = PartnerStockUnit::where('partner_bulk_order_id', $bulk->id)->firstOrFail();
        $guest = new User(['email' => 'new-traveller@example.test']);
        $this->asPartner($partner);

        $this->assign($unit, $guest)->assertOk()->assertJsonPath('unit.state', 'invited')
            ->assertJsonPath('unit.version', 1)->assertJsonPath('invitationSent', true);
        $this->getJson('/api/partner-auth/stock?filter=unassigned')->assertOk()->assertJsonPath('counts.invited', 1);
        $this->assertDatabaseMissing('users', ['email' => $guest->email]);
        $this->assertDatabaseCount('user_esims', 0);
        $this->assertDatabaseCount('orders', 1);

        $token = $this->latestInvitationToken();
        $this->assertSame(hash('sha256', $token), $unit->fresh()->invite_token_hash);
        $this->assertStringNotContainsString($guest->email, DB::table('partner_stock_units')->where('id', $unit->id)->value('guest'));
        $this->postJson('/api/public/partner-stock-invitation/preview', ['token' => $token])
            ->assertOk()->assertJsonPath('name', 'Synthetic traveller')->assertJsonPath('email', $guest->email)
            ->assertJsonPath('existingAccount', false);
        $this->claimInvitation($token, ['accepted_legal' => false])->assertUnprocessable();
        $response = $this->claimInvitation($token)->assertOk()->assertJsonPath('bundleReady', false);
        $user = User::where('email', $guest->email)->firstOrFail();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertSame('Tanzanian', $user->kyc->nationality);

        $unit->refresh();
        $this->assertSame($user->id, $unit->user_id);
        $this->assertSame(2, $unit->version);
        $this->assertNull($unit->invite_token_hash);
        $this->assertDatabaseHas('user_esims', ['id' => $unit->user_esim_id, 'esim_id' => $unit->esim_id, 'user_id' => $user->id, 'bundle_id' => $bulk->bundle_id]);
        $order = Order::findOrFail($response->json('orderId'));
        $this->assertSame('partner_prepaid', $order->payment_gateway);
        $this->assertSame('0.00', $order->total_amount);
        $this->assertSame(1900, $order->metadata['prepaid_unit_cents']);
        $this->assertSame($unit->user_esim_id, $order->metadata['user_esim_id']);
        $this->assertSame(30, $order->orderItems->first()->validity_days);
        $this->claimInvitation($token)->assertNotFound();
        $this->assign($unit, $guest)->assertConflict();
        $this->assertDatabaseCount('orders', 2);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/recharge'));
        Mail::assertSent(\App\Mail\PartnerStockInvitationMail::class, fn ($mail) => $mail->hasTo($guest->email));
    }

    public function test_resending_invitation_invalidates_old_link_and_existing_account_requires_password(): void
    {
        $partner = $this->partner();
        $bulk = $this->fulfilled($partner);
        $unit = PartnerStockUnit::where('partner_bulk_order_id', $bulk->id)->firstOrFail();
        $guest = $this->guest();
        $this->asPartner($partner);
        $this->assign($unit, $guest)->assertOk();
        $oldToken = $this->latestInvitationToken();
        $this->travel(8)->days();
        $this->postJson('/api/public/partner-stock-invitation/preview', ['token' => $oldToken])->assertNotFound();
        $this->asPartner($partner);
        $this->assign($unit, $guest, ['expected_version' => 1])->assertOk()->assertJsonPath('unit.version', 2);
        $this->claimInvitation($oldToken)->assertNotFound();
        $this->claimInvitation(null, ['password' => 'incorrect', 'password_confirmation' => 'incorrect'])->assertUnprocessable();
        $this->assertDatabaseCount('user_esims', 0);
        $this->claimInvitation()->assertOk()->assertJsonPath('user.id', $guest->id);
        $this->assertDatabaseHas('user_esims', ['user_id' => $guest->id, 'esim_id' => $unit->esim_id]);
    }

    public function test_due_invitation_recharges_the_exact_reserved_esim(): void
    {
        (require database_path('migrations/2026_11_30_000001_create_number_recycle_history.php'))->up();
        $this->travelTo(now('Africa/Dar_es_Salaam')->startOfDay()->addHours(12));
        $partner = $this->partner();
        $bulk = $this->fulfilled($partner);
        $unit = PartnerStockUnit::where('partner_bulk_order_id', $bulk->id)->firstOrFail();
        $guest = $this->guest();
        $this->inventory(1);
        $otherSim = Esim::whereNull('partner_bulk_order_id')->firstOrFail();
        UserEsim::create(['user_id' => $guest->id, 'esim_id' => $otherSim->id]);
        $this->asPartner($partner);
        $this->assign($unit, $guest)->assertOk();

        $this->mock(\App\Services\Esim\OrderRechargeService::class)
            ->shouldReceive('rechargePaidOrder')->once()->andReturnUsing(function (Order $order) use ($unit, $bulk) {
                $assignment = app(\App\Services\Esim\SimAssignmentService::class)->findAssignmentForOrder($order);
                $this->assertSame($unit->esim_id, $assignment->esim_id);
                $this->assertSame($bulk->bundle_id, $assignment->bundle_id);
                $order->update(['recharge_status' => 'success', 'recharge_completed_at' => now()]);

                return ['status' => 'success'];
            });
        $this->mock(\App\Services\Esim\EsimActivationEmailService::class)
            ->shouldReceive('sendIfEligible')->once()->withArgs(fn (UserEsim $assignment) => $assignment->esim_id === $unit->esim_id)->andReturn(true);

        $this->claimInvitation(null, ['activation_date' => now('Africa/Dar_es_Salaam')->toDateString()])
            ->assertOk()->assertJsonPath('bundleReady', true);
        $this->assertSame(2, UserEsim::where('user_id', $guest->id)->count());
    }

    public function test_physical_assignment_rejects_unverified_missing_details_and_existing_sim(): void
    {
        $p=$this->partner(); $o=$this->fulfilled($p,'physical'); $u=PartnerStockUnit::where('partner_bulk_order_id',$o->id)->first();
        $guest=$this->guest(); $guest->update(['email_verified_at'=>null]); $this->asPartner($p); $this->assign($u,$guest)->assertUnprocessable();
        $guest->update(['email_verified_at'=>now()]); DB::table('kycs')->where('user_id',$guest->id)->delete(); $this->assign($u,$guest)->assertUnprocessable();
        $good=$this->guest();
        $this->assign($u,$good,['arrival'=>'2020-01-01'])->assertUnprocessable();
        $this->inventory(1,['sim_type'=>'physical']); $free=Esim::whereNull('partner_bulk_order_id')->first(); UserEsim::create(['user_id'=>$good->id,'esim_id'=>$free->id]);
        $this->assign($u,$good)->assertUnprocessable(); $this->assertDatabaseCount('orders',1);
    }

    public function test_stock_is_owner_scoped_and_handover_is_not_fake_installation(): void
    {
        $p=$this->partner(); $o=$this->fulfilled($p,'physical'); $u=PartnerStockUnit::where('partner_bulk_order_id',$o->id)->first(); $guest=$this->guest();
        $this->asPartner($this->partner()); $this->getJson('/api/partner-auth/stock')->assertJsonCount(0,'units'); $this->assign($u,$guest)->assertNotFound();
        $this->asPartner($p); $this->assign($u,$guest)->assertOk();
        $this->postJson('/api/partner-auth/stock/'.$u->id.'/handover',['expected_version'=>1,'handover_confirmed'=>true])->assertOk()->assertJsonPath('unit.state','handed_over')->assertJsonPath('unit.bundleReady',false);
        $this->assertNotNull(UserEsim::find($u->fresh()->user_esim_id)->physical_issued_at);
        $this->postJson('/api/partner-auth/stock/'.$u->id.'/handover',['expected_version'=>1,'handover_confirmed'=>true])->assertConflict();
        $this->postJson('/api/partner-auth/stock/'.$u->id.'/installed',[])->assertNotFound();
    }

    public function test_installation_and_expiry_are_derived_from_actual_customer_and_recharge_records(): void
    {
        $p=$this->partner(); $o=$this->fulfilled($p); $u=PartnerStockUnit::where('partner_bulk_order_id',$o->id)->first(); $this->asPartner($p); $this->assign($u,$this->guest())->assertOk();
        $this->claimInvitation()->assertOk();
        UserEsim::whereKey($u->fresh()->user_esim_id)->update(['device_activated_at'=>now()]);
        $this->getJson('/api/partner-auth/stock?filter=assigned')->assertJsonPath('units.0.state','installed');
        Order::whereKey($u->fresh()->order_id)->update(['recharge_status'=>'success','recharge_completed_at'=>now()->subDays(31)]);
        $this->getJson('/api/partner-auth/stock?filter=assigned')->assertJsonPath('units.0.state','expired')->assertJsonPath('units.0.bundleReady',true);
    }

    public function test_catalog_product_changes_cannot_silently_change_a_prepaid_bundle(): void
    {
        $p=$this->partner(); $o=$this->fulfilled($p); $u=PartnerStockUnit::where('partner_bulk_order_id',$o->id)->first();
        $this->bundle->update(['sim_bundle_id'=>99]); $this->asPartner($p); $this->assign($u,$this->guest())->assertUnprocessable(); $this->assertDatabaseCount('orders',1);
    }

    public function test_failed_audit_rolls_back_inventory_allocation(): void
    {
        $order = $this->bulk($this->partner());
        $this->pay($order)->assertOk();
        $this->inventory(10);
        Schema::drop('partner_bulk_events');

        try {
            app(\App\Services\PartnerBulkPaymentService::class)->sync($order->fresh());
            $this->fail('Expected audit failure');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseCount('partner_stock_units', 0);
            $this->assertSame(0, Esim::whereNotNull('partner_bulk_order_id')->count());
            $this->assertSame('paid', $order->fresh()->status);
            $this->assertNotNull($order->fresh()->paid_at);
        }
    }


    public function test_gateway_reversal_blocks_new_allocation_and_guest_assignment(): void
    {
        $p=$this->partner(); $order=$this->bulk($p); $this->pay($order)->assertOk(); $this->inventory(10);
        $payment=Order::findOrFail($order->fresh()->payment_order_id);
        $payment->update(['payment_callback'=>['last'=>['event'=>'payment.refunded']]]);
        $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonPath('counts.available', 0);
        $this->assertDatabaseCount('partner_stock_units', 0);
        $payment->update(['payment_callback'=>null]);
        $this->getJson('/api/partner-auth/stock')->assertOk()->assertJsonPath('counts.available', 10);
        $payment->update(['payment_callback'=>['deliveries'=>[['event'=>'payment.reversed']]]]);
        $unit=PartnerStockUnit::where('partner_bulk_order_id',$order->id)->first(); $this->asPartner($p);
        $this->assign($unit,$this->guest())->assertUnprocessable(); $this->assertDatabaseCount('user_esims',0);
        $this->getJson('/api/partner-auth/bulk')->assertJsonPath('orders.0.paymentIssue',true);
    }

    public function test_retail_physical_walk_in_and_admin_assignment_cannot_steal_reserved_stock(): void
    {
        $p=$this->partner(); $order=$this->fulfilled($p,'physical');
        $unit=PartnerStockUnit::where('partner_bulk_order_id',$order->id)->first(); $guest=$this->guest(); $agent=User::factory()->create(['role'=>'agent']);
        $this->assertSame(0,app(\App\Services\Esim\SimAssignmentService::class)->availableCount('physical'));
        try {
            app(\App\Services\Esim\WalkInPhysicalSimService::class)->assign(['esim_id'=>$unit->esim_id,'customer_name'=>'Test guest','customer_email'=>$guest->email],$agent);
            $this->fail('Reserved stock was assigned to a walk-in');
        } catch (\Illuminate\Validation\ValidationException) { $this->assertDatabaseCount('user_esims',0); }
        $this->admin();
        $this->postJson('/api/admin/user-esims',['user_id'=>$guest->id,'esim_id'=>$unit->esim_id])->assertUnprocessable();
        $this->assertDatabaseCount('user_esims',0); Mail::assertSent(\App\Mail\PartnerUpdateMail::class,2); Mail::assertSentCount(2);
    }

    public function test_bulk_billing_orders_do_not_replace_customer_bundle_orders(): void
    {
        $order=$this->bulk($this->partner()); $this->pay($order)->assertOk(); $payment=Order::findOrFail($order->fresh()->payment_order_id);
        $this->assertFalse(app(\App\Services\Esim\UserEsimOrderLinkService::class)->paidOrdersForUser($payment->user_id)->exists());
        $this->assertDatabaseCount('user_esims',0); $this->assertDatabaseCount('partner_stock_units',0);
        Http::assertNotSent(fn ($request)=>str_contains($request->url(),'/api/recharge'));
    }

    public function test_verified_payment_immediately_allocates_stock_and_replays_do_not_duplicate_it(): void
    {
        $partner = $this->partner();
        $order = $this->bulk($partner);
        $this->inventory(10);
        $this->pay($order)->assertOk();

        $this->assertSame('fulfilled', $order->fresh()->status);
        $this->assertSame(2, $order->fresh()->version);
        $this->assertDatabaseCount('partner_stock_units', 10);
        $this->getJson('/api/partner-auth/stock')->assertOk()
            ->assertJsonPath('counts.available', 10)
            ->assertJsonPath('units.0.state', 'unassigned');

        $this->webhook(Order::findOrFail($order->fresh()->payment_order_id), 190)->assertOk();
        $this->assertSame(2, $order->fresh()->version);
        $this->assertDatabaseCount('partner_stock_units', 10);
        $this->assertSame(['paid', 'fulfilled'], DB::table('partner_bulk_events')
            ->whereIn('action', ['paid', 'fulfilled', 'approved'])->orderBy('id')->pluck('action')->all());
    }


    public function test_paid_purchase_rejection_preserves_payment_and_requires_a_reason_and_acknowledgement(): void
    {
        $p=$this->partner(); $order=$this->bulk($p); $this->pay($order)->assertOk(); $this->admin();
        $this->review($order,'rejected',1,[])->assertUnprocessable();
        $this->review($order,'rejected',1,['message'=>'PRIVATE-DECLINE'])->assertUnprocessable();
        $this->review($order,'rejected',1,['message'=>'PRIVATE-DECLINE','rejection_acknowledged'=>true])->assertOk()->assertJsonPath('order.status','rejected');
        $payment=Order::findOrFail($order->fresh()->payment_order_id);
        $this->assertSame('paid',$payment->payment_status); $this->assertSame(19000,$order->fresh()->received_cents);
        $this->assertNotNull($order->fresh()->paid_at); $this->assertDatabaseCount('partner_stock_units',0);
        $this->review($order,'approved',2)->assertUnprocessable(); $this->review($order,'fulfilled',2)->assertUnprocessable();
        $this->assertStringNotContainsString('PRIVATE-DECLINE',DB::table('partner_bulk_events')->where('action','rejected')->value('message'));
        $this->asPartner($p); $this->getJson('/api/partner-auth/bulk')->assertJsonPath('orders.0.status','rejected')->assertJsonPath('orders.0.message','PRIVATE-DECLINE');
    }

    public function test_scheduled_retry_allocates_preexisting_paid_and_approved_orders(): void
    {
        foreach (['paid', 'approved'] as $status) {
            $order = $this->bulk($this->partner());
            $this->pay($order)->assertOk();
            $order->fresh()->update(['status' => $status]);
        }

        $this->inventory(20);
        $this->artisan('partners:allocate-paid-stock')->assertExitCode(0);
        $this->assertSame(2, PartnerBulkOrder::where('status', 'fulfilled')->count());
        $this->assertDatabaseCount('partner_stock_units', 20);
        $this->artisan('partners:allocate-paid-stock')->assertExitCode(0);
        $this->assertDatabaseCount('partner_stock_units', 20);
    }


    public function test_front_desk_can_assign_and_handover_only_its_own_stock_with_staff_audit(): void
    {
        $p=$this->partner();$order=$this->fulfilled($p);$guest=$this->guest();
        $hash=\App\Support\PartnerIdentity::emailHash('desk@example.test');
        $member=\App\Models\PartnerTeamMember::create(['partner_application_id'=>$p->id,'request_key'=>(string)Str::uuid(),'email_hash'=>$hash,'active_email_hash'=>$hash,
            'details'=>['name'=>'Desk','email'=>'desk@example.test'],'role'=>'front_desk','status'=>'active']);
        $token=Str::random(64);DB::table('partner_sessions')->insert(['partner_application_id'=>$p->id,'partner_team_member_id'=>$member->id,'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addHour(),'created_at'=>now(),'updated_at'=>now()]);
        $this->withToken($token)->getJson('/api/partner-auth/stock')->assertOk();
        $unit=PartnerStockUnit::where('partner_bulk_order_id',$order->id)->firstOrFail();
        $this->assign($unit,$guest,['team_actor'=>999])->assertOk();
        $this->claimInvitation()->assertOk();
        $this->postJson('/api/partner-auth/stock/'.$unit->id.'/handover',['expected_version'=>2,'handover_confirmed'=>true])->assertOk();
        foreach(['invited','handed_over'] as $action){$event=DB::table('partner_bulk_events')->where('action',$action)->sole();$this->assertSame('staff',$event->actor_type);$this->assertSame($member->id,$event->actor_id);}
        $this->postJson('/api/partner-auth/bulk',$this->payload())->assertForbidden();
    }

    public function test_paid_and_stock_ready_updates_are_recorded_by_real_workflow(): void
    {
        $p=$this->partner();$order=$this->fulfilled($p);
        $rows=DB::table('partner_notifications')->where('partner_application_id',$p->id)->orderBy('id')->get();
        $this->assertSame(['bulk','stock'],$rows->pluck('category')->all());
        $this->assertSame(2,$rows->pluck('event_key')->unique()->count());
        $this->asPartner($p);$this->getJson('/api/partner-auth/notifications')->assertOk()->assertJsonPath('unread',2);
    }

    private function partner(string $type='hotel',string $status='approved',?int $discountBps=500): PartnerApplication
    {
        return PartnerApplication::create(['submission_key'=>(string)Str::uuid(),'reference'=>'TP-'.Str::uuid(),'status'=>$status,'application_payload'=>['type'=>$type,'profile'=>['displayName'=>'Test hotel','email'=>'bulk-'.Str::uuid().'@example.test']],'documents'=>[],'submitted_at'=>now(), ...($discountBps === null ? [] : ['bulk_discount_bps' => $discountBps])]);
    }
    private function asPartner(PartnerApplication $p): void
    {
        $token=Str::random(64); DB::table('partner_sessions')->insert(['partner_application_id'=>$p->id,'token_hash'=>hash('sha256',$token),'expires_at'=>now()->addHour(),'created_at'=>now(),'updated_at'=>now()]); $this->withToken($token);
    }
    private function payload(string $total='190.00',string $type='esim'): array { return ['request_key'=>(string)Str::uuid(),'bundle_id'=>$this->bundle->id,'quantity'=>10,'sim_type'=>$type,'expected_total'=>$total,'purchase_confirmed'=>true]; }
    private function pay(PartnerBulkOrder $o)
    {
        $this->asPartner(PartnerApplication::findOrFail($o->partner_application_id));
        $this->postJson('/api/partner-auth/bulk/'.$o->id.'/checkout',[])->assertOk();
        return $this->webhook(Order::findOrFail($o->fresh()->payment_order_id),190);
    }
    private function webhook(Order $payment,int $amount)
    {
        $t=(string)time();
        $body=json_encode(['event'=>'payment.succeeded','timestamp'=>(int)$t,'data'=>['id'=>$payment->gateway_payment_id,'orderReference'=>$payment->payment_reference,'amount'=>$amount,'currency'=>'USD','status'=>'SUCCESS']],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $signature=hash_hmac('sha256',$t.'.'.$body,config('services.evpay.signing_key'));
        return $this->call('POST','/api/payments/evpay/callback',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_EVPAY_SIGNATURE'=>'t='.$t.',v1='.$signature,'HTTP_X_EVPAY_DELIVERY'=>(string)Str::uuid()],$body);
    }
    private function payment(): array { return ['payment_reference'=>'RECEIPT-001','received_currency'=>'USD','received_amount'=>'190.00','payment_confirmed'=>true]; }
    private function bulk(PartnerApplication $p,string $type='esim'): PartnerBulkOrder
    {
        $this->asPartner($p); $id=$this->postJson('/api/partner-auth/bulk',$this->payload('190.00',$type))->assertOk()->json('order.id'); return PartnerBulkOrder::findOrFail($id);
    }
    private function admin(): User { $a=User::factory()->create(['role'=>'admin']); Sanctum::actingAs($a); return $a; }
    private function review(PartnerBulkOrder $o,string $decision,int $version,array $data=[]) { return $this->postJson('/api/admin/partner-bulk/'.$o->id.'/review',['decision'=>$decision,'expected_version'=>$version,...$data]); }
    private function inventory(int $count,array $patch=[]): void
    {
        for($i=0;$i<$count;$i++) Esim::create(['msisdn'=>Str::random(18),'iccid'=>Str::random(20),'network_id'=>1,'sim_type'=>'esim','status'=>'AVAILABLE','sale_status'=>'available','provider_status'=>'active','qr_code_data'=>'LPA:TEST',...$patch]);
    }
    private function fulfilled(PartnerApplication $p,string $type='esim'): PartnerBulkOrder
    {
        $o=$this->bulk($p,$type); $this->inventory(10,['sim_type'=>$type]);
        $this->pay($o)->assertOk();
        return $o->fresh();
    }
    private function guest(): User
    {
        $u=User::factory()->create(['role'=>'user','email_verified_at'=>now()]); DB::table('kycs')->insert(['user_id'=>$u->id,'passport_id_encrypted'=>'ENCRYPTED_TEST','passport_country'=>'TZ']); return $u;
    }
    private function latestInvitationToken(): string
    {
        $mail = Mail::sent(\App\Mail\PartnerStockInvitationMail::class)->last();
        parse_str((string) parse_url($mail->checkoutUrl, PHP_URL_FRAGMENT), $params);

        return $params['guest'];
    }

    private function claimInvitation(?string $token = null, array $patch = [])
    {
        return $this->postJson('/api/public/partner-stock-invitation/claim', [
            'token' => $token ?? $this->latestInvitationToken(),
            'name' => 'Synthetic traveller',
            'nationality' => 'Tanzanian',
            'password' => 'password',
            'password_confirmation' => 'password',
            'activation_date' => now('Africa/Dar_es_Salaam')->addDays(2)->toDateString(),
            'accepted_legal' => true,
            ...$patch,
        ]);
    }

    private function assign(PartnerStockUnit $u,User $guest,array $patch=[])
    {
        return $this->postJson('/api/partner-auth/stock/'.$u->id.'/assign',['expected_version'=>0,'name'=>'Synthetic traveller','email'=>$guest->email,'arrival'=>now('Africa/Dar_es_Salaam')->addDays(2)->toDateString(),'country'=>'TZ',...$patch]);
    }
}
