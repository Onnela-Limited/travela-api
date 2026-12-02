<?php

namespace App\Services;

use App\Mail\PartnerStockInvitationMail;
use App\Models\{Bundle, Esim, Order, OrderItem, PartnerApplication, PartnerBulkOrder, PartnerStockUnit, Trip, User, UserEsim};
use App\Support\{BundleValidity, BundleVisibility};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\{Crypt, DB, Hash, Log, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PartnerBulkService
{
    public const MAX_DISCOUNT_BPS = 5000;

    public function __construct(private PartnerSalesService $money) {}

    public function eligible(PartnerApplication $application): void
    {
        abort_unless($this->isEligible($application), 403, 'An approved business partner account is required.');
    }

    public function isEligible(PartnerApplication $application): bool
    {
        return $application->status === 'approved' && in_array(data_get($application->application_payload, 'type'), ['hotel', 'tour_operator', 'event_organiser', 'airline'], true);
    }

    public function catalogBundle(Bundle $bundle): bool
    {
        $price = $this->money->cents((string) $bundle->price_usd);
        return $bundle->active && ! BundleVisibility::isAdminOnlyBundle($bundle) && $price > 0 && $price <= 100000000 && ! empty($bundle->sim_bundle_id);
    }

    public function catalog(PartnerApplication $application): array
    {
        $this->eligible($application);
        $rate = $application->bulk_discount_bps ?? 0;
        return ['discountBps' => $rate, 'minimum' => 2, 'maximum' => 500,
            'paymentInstructions' => 'Pay through secure online checkout. After payment is confirmed, matching SIMs are allocated automatically and appear in Stock.',
            'bundles' => Bundle::where('active', true)->orderBy('id')->get()->filter(fn ($bundle) => $this->catalogBundle($bundle))->map(function ($bundle) use ($rate) {
                $price = $this->money->cents((string) $bundle->price_usd);
                $unit = $price - intdiv($price * $rate + 5000, 10000);
                return ['id' => (string) $bundle->id, 'name' => $bundle->name, 'catalogUnit' => $this->money->money($price),
                    'unit' => $this->money->money($unit), 'validityDays' => BundleValidity::DAYS];
            })->values()->all()];
    }

    public function summary(PartnerBulkOrder $order): array
    {
        $order = app(PartnerBulkPaymentService::class)->sync($order);
        return ['id' => (string) $order->id, 'reference' => $order->reference, 'bundle' => $order->bundle_name,
            'simType' => $order->sim_type, 'quantity' => $order->quantity, 'discountBps' => $order->discount_bps,
            'unit' => $this->money->money($order->unit_cents), 'total' => $this->money->money($order->total_cents), 'currency' => 'USD',
            'status' => $order->status, 'version' => $order->version, 'message' => $order->message,
            'checkoutStarted' => $order->payment_order_id !== null,
            'paymentIssue' => in_array($order->status,['paid','approved','rejected','fulfilled']) && ! app(PartnerBulkPaymentService::class)->clear($order),
            'paymentReference' => $order->payment_reference, 'receivedCurrency' => $order->received_currency,
            'receivedAmount' => $order->received_cents === null ? null : $this->money->money($order->received_cents),
            'createdAt' => $order->created_at->toIso8601String(), 'paidAt' => $order->paid_at?->toIso8601String()];
    }

    public function create(PartnerApplication $application, array $data): PartnerBulkOrder
    {
        return DB::transaction(function () use ($application, $data) {
            $application = PartnerApplication::whereKey($application->id)->lockForUpdate()->firstOrFail(); $this->eligible($application);
            $existing = PartnerBulkOrder::where('partner_application_id', $application->id)->where('request_key', strtolower($data['request_key']))->first();
            if ($existing) return $existing;
            $bundle = Bundle::whereKey($data['bundle_id'])->lockForUpdate()->first();
            $rate = $application->bulk_discount_bps ?? 0;
            if (! $bundle || ! $this->catalogBundle($bundle)) throw ValidationException::withMessages(['bundle_id' => 'Choose an available bundle.']);
            $catalog = $this->money->cents((string) $bundle->price_usd);
            $unit = $catalog - intdiv($catalog * $rate + 5000, 10000);
            $total = $unit * (int) $data['quantity'];
            if ($total < 100) throw ValidationException::withMessages(['quantity' => 'Online checkout requires a total of at least USD 1.00. Increase the quantity.']);
            if ($total !== $this->money->cents($data['expected_total'])) throw ValidationException::withMessages(['expected_total' => 'The price has changed. Refresh and check the total before ordering.']);
            $order = PartnerBulkOrder::create(['partner_application_id' => $application->id, 'bundle_id' => $bundle->id,
                'request_key' => strtolower($data['request_key']), 'reference' => 'PB-'.Str::upper((string) Str::uuid()),
                'bundle_name' => $bundle->name, 'bundle_product_id' => (string) $bundle->sim_bundle_id, 'network_id' => $bundle->network_id ?? Esim::defaultNetworkId(),
                'validity_days' => BundleValidity::DAYS, 'data_mb' => $bundle->data_mb ?? $bundle->bundle_size_in_mb,
                'sim_type' => $data['sim_type'], 'quantity' => $data['quantity'], 'catalog_unit_cents' => $catalog,
                'discount_bps' => $rate, 'unit_cents' => $unit, 'total_cents' => $total, 'status' => 'pending_payment']);
            $this->event($order, empty($data['team_actor']) ? 'partner' : 'staff', $data['team_actor'] ?? $application->id, 'created');
            // Load database defaults (including version) before returning the checkout response.
            return $order->refresh();
        }, 3);
    }

    public function inventory(PartnerBulkOrder $order): Builder
    {
        return Esim::availableForAssignment()
            ->where('provider_status', Esim::PROVIDER_STATUS_ACTIVE)
            ->where('network_id', $order->network_id)
            ->where('sim_type', $order->sim_type)
            ->whereNotNull('msisdn')
            ->where('msisdn', '!=', '')
            ->when(
                $order->sim_type === Esim::SIM_TYPE_ESIM,
                fn ($query) => $query->whereNotNull('qr_code_data')->where('qr_code_data', '!=', ''),
                fn ($query) => $query->whereNotNull('iccid')->where('iccid', '!=', ''),
            );
    }

    public function review(int $id, User $admin, array $data): PartnerBulkOrder
    {
        abort_unless(in_array($data['decision'],['rejected','cancelled'],true),422,'Only cancellation and rejection are available for admin review.');
        try {
            return DB::transaction(function () use ($id, $admin, $data) {
                $appId = PartnerBulkOrder::findOrFail($id)->partner_application_id;
                $application = PartnerApplication::whereKey($appId)->lockForUpdate()->firstOrFail();
                $order = PartnerBulkOrder::whereKey($id)->lockForUpdate()->firstOrFail();
                abort_unless($order->version === (int) $data['expected_version'], 409, 'Order changed. Reload before continuing.');
                $decision = $data['decision'];
                if ($decision === 'rejected') {
                    abort_unless(in_array($order->status, ['paid', 'approved'], true), 409, 'Only paid purchases without allocated stock can be rejected.');
                    $order->status = 'rejected';
                } else {
                    abort_unless($order->status === 'pending_payment' && ! $order->payment_order_id, 409, 'Only orders without a started checkout can be cancelled.'); $order->status = 'cancelled';
                }
                $order->message = trim($data['message'] ?? '') ?: null; $order->version++; $order->save();
                $this->event($order, 'admin', $admin->id, $decision, null, $order->message);
                app(PartnerNotificationService::class)->record($application, 'bulk:'.$order->id.':'.$order->version, 'bulk', 'Bulk purchase update',
                    'Bulk purchase '.$order->reference.' is now '.$order->status.'. Open the purchase for details.', '/dashboard/bulk');
                return $order;
            }, 3);
        } catch (UniqueConstraintViolationException) { throw ValidationException::withMessages(['payment_reference' => 'This payment reference is already recorded. Check the order history.']); }
    }

    public function units(PartnerApplication $application): Builder
    {
        return PartnerStockUnit::whereIn('partner_bulk_order_id', PartnerBulkOrder::where('partner_application_id', $application->id)->select('id'));
    }

    public function stock(PartnerStockUnit $unit): array
    {
        $unit->loadMissing(['bulkOrder', 'esim', 'assignment', 'order']);
        $expires = $unit->order?->recharge_status === 'success' ? $unit->order->recharge_completed_at?->copy()->addDays($unit->bulkOrder->validity_days) : null;
        $state = $unit->user_id ? ($unit->handed_over_at ? 'handed_over' : 'assigned') : ($unit->invite_token_hash ? 'invited' : 'unassigned');
        if ($unit->assignment?->device_activated_at) $state = 'installed';
        if ($expires && $expires->isPast()) $state = 'expired';
        return ['id' => (string) $unit->id, 'version' => $unit->version, 'bundle' => $unit->bulkOrder->bundle_name,
            'simType' => $unit->bulkOrder->sim_type, 'msisdn' => $unit->esim->msisdn, 'iccid' => $unit->esim->iccid, 'state' => $state,
            'guest' => $unit->guest, 'bundleReady' => $unit->order?->recharge_status === 'success', 'expiresAt' => $expires?->toIso8601String(),
            'handedOverAt' => $unit->handed_over_at?->toIso8601String()];
    }

    public function assign(PartnerApplication $application, int $id, array $data): array
    {
        $result = DB::transaction(function () use ($application, $id, $data) {
            $application = PartnerApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->eligible($application);
            $unit = $this->units($application)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($unit->version === (int) $data['expected_version'] && ! $unit->user_id, 409, 'This SIM has already changed or been assigned. Refresh stock.');
            [$bulk, $esim] = $this->lockAssignableStock($unit);
            $guest = [
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'arrival' => $data['arrival'],
                'country' => $data['country'],
            ];
            $actor = empty($data['team_actor']) ? 'partner' : 'staff';
            $actorId = $data['team_actor'] ?? $application->id;

            if ($bulk->sim_type === Esim::SIM_TYPE_ESIM) {
                $token = Str::random(64);
                $unit->guest = $guest;
                $unit->invite_token_hash = hash('sha256', $token);
                $unit->invite_expires_at = now()->addDays(7);
                $unit->version++;
                $unit->save();
                $this->event($bulk, $actor, $actorId, 'invited', $unit->id);

                return ['unit' => $unit, 'token' => $token, 'bundle' => $bulk->bundle_name];
            }

            $user = User::where('email', $guest['email'])->where('role', 'user')->whereNotNull('email_verified_at')->lockForUpdate()->first();
            if (! $user || ! $user->kyc()->whereNotNull('passport_id_encrypted')->where('passport_id_encrypted', '!=', '')->whereNotNull('passport_country')->exists() || UserEsim::where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'Use a traveller account with a verified email, completed traveller details, and no existing SIM.']);
            }
            $this->completeAssignment($unit, $bulk, $esim, $user, $guest, $actor, $actorId);

            return ['unit' => $unit, 'token' => null];
        }, 3);

        $sent = null;
        if ($result['token']) {
            try {
                $base = rtrim((string) config('partners.shop_url'), '/');
                $parts = parse_url($base);
                $scheme = $parts['scheme'] ?? null;
                $localHttp = $scheme === 'http' && app()->environment('local', 'testing');
                if (! $parts || ($scheme !== 'https' && ! $localHttp) || empty($parts['host'])
                    || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
                    throw new \RuntimeException('Configure the guest checkout URL.');
                }
                $url = $base.'/checkout#guest='.rawurlencode($result['token']);
                Mail::to($result['unit']->guest['email'])->send(new PartnerStockInvitationMail($result['bundle'], $url));
                $sent = true;
            } catch (\Throwable $failure) {
                Log::warning('Partner stock invitation email could not be sent.', [
                    'stock_unit_id' => $result['unit']->id,
                    'exception_type' => get_class($failure),
                ]);
                $sent = false;
            }
        }

        return ['unit' => $result['unit'], 'invitationSent' => $sent];
    }

    public function invitationDetails(string $token): array
    {
        $unit = $this->findInvitation($token);
        $bulk = $unit->bulkOrder;

        return [
            'name' => $unit->guest['name'],
            'email' => $unit->guest['email'],
            'arrival' => $unit->guest['arrival'],
            'country' => $unit->guest['country'],
            'bundle' => [
                'id' => $bulk->bundle_id,
                'name' => $bulk->bundle_name,
                'data_mb' => $bulk->data_mb,
                'validity_days' => $bulk->validity_days,
            ],
            'existingAccount' => User::where('email', $unit->guest['email'])->exists(),
        ];
    }

    public function claimInvitation(string $token, array $data): array
    {
        $invitation = $this->findInvitation($token);
        [$user, $order, $session] = DB::transaction(function () use ($invitation, $token, $data) {
            $application = PartnerApplication::whereKey($invitation->bulkOrder->partner_application_id)->lockForUpdate()->firstOrFail();
            $this->eligible($application);
            $unit = $this->findInvitation($token, lock: true);
            [$bulk, $esim] = $this->lockAssignableStock($unit);
            $guest = $unit->guest;
            $guest['arrival'] = $data['activation_date'];

            $user = User::where('email', $guest['email'])->lockForUpdate()->first();
            if ($user) {
                if (! $user->isUser() || ! Hash::check($data['password'], $user->password)) {
                    throw ValidationException::withMessages(['password' => 'Enter the password for the invited Travela account.']);
                }
                $guest['name'] = $user->name;
            } else {
                if (strlen($data['password']) < 8) {
                    throw ValidationException::withMessages(['password' => 'Password must be at least 8 characters.']);
                }
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $guest['email'],
                    'role' => 'user',
                    'password' => $data['password'],
                ]);
                $guest['name'] = $user->name;
            }
            if (! $user->hasVerifiedEmail()) {
                $user->forceFill(['email_verified_at' => now(), 'email_verification_code' => null, 'email_verification_expires_at' => null])->save();
            }

            $order = $this->completeAssignment($unit, $bulk, $esim, $user, $guest, 'traveller', $user->id);
            $user->kyc()->firstOrCreate([], [
                'nationality' => $data['nationality'],
                'arrival_date' => $guest['arrival'],
                'departure_date' => $order->trip->departure_date,
            ]);

            return [$user, $order, $user->createToken('partner-guest-checkout')->plainTextToken];
        }, 3);

        try {
            app(\App\Services\Esim\ScheduledEsimActivationService::class)->activateOrder($order);
        } catch (\Throwable $failure) {
            Log::warning('Partner guest recharge will be retried by scheduled activation.', [
                'order_id' => $order->id,
                'exception_type' => get_class($failure),
            ]);
        }

        return [
            'user' => [...$user->only(['id', 'name', 'email', 'role']), 'email_verified' => true],
            'token' => $session,
            'orderId' => $order->id,
            'bundleReady' => $order->fresh()->recharge_status === 'success',
        ];
    }

    private function findInvitation(string $token, bool $lock = false): PartnerStockUnit
    {
        $query = PartnerStockUnit::query()->useWritePdo()
            ->where('invite_token_hash', hash('sha256', $token))
            ->where('invite_expires_at', '>', now())
            ->whereNull('user_id');
        $unit = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_unless($unit, 404, 'This invitation has expired or has already been used. Ask your partner for a new invitation if needed.');

        return $unit;
    }

    private function lockAssignableStock(PartnerStockUnit $unit): array
    {
        $bulk = PartnerBulkOrder::whereKey($unit->partner_bulk_order_id)->lockForUpdate()->firstOrFail();
        abort_unless($bulk->status === 'fulfilled', 422, 'Paid stock is required.');
        abort_unless(app(PartnerBulkPaymentService::class)->clear($bulk), 422, 'The original bulk payment needs review before another SIM can be assigned.');
        $bundle = Bundle::whereKey($bulk->bundle_id)->lockForUpdate()->firstOrFail();
        abort_unless((string) $bundle->sim_bundle_id === $bulk->bundle_product_id && ($bundle->network_id ?? Esim::defaultNetworkId()) == $bulk->network_id && ($bundle->data_mb ?? $bundle->bundle_size_in_mb) == $bulk->data_mb, 422, 'This prepaid bundle has changed. Contact Travela before assigning it.');
        $esim = Esim::whereKey($unit->esim_id)->lockForUpdate()->firstOrFail();
        abort_unless((int) $esim->partner_bulk_order_id === $bulk->id && $esim->provider_status === Esim::PROVIDER_STATUS_ACTIVE && ! UserEsim::where('esim_id', $esim->id)->exists(), 409, 'This reserved SIM is unavailable. Contact Travela.');

        return [$bulk, $esim];
    }

    private function completeAssignment(PartnerStockUnit $unit, PartnerBulkOrder $bulk, Esim $esim, User $user, array $guest, string $actor, int $actorId): Order
    {
        $order = Order::create(['draft_id' => 'PS-'.Str::uuid(), 'user_id' => $user->id, 'status' => 'paid', 'payment_status' => 'paid',
            'subtotal' => '0.00', 'discount_amount' => '0.00', 'total_amount' => '0.00', 'currency' => 'USD',
            'source' => 'partner_bulk', 'platform' => 'partner', 'payment_gateway' => 'partner_prepaid',
            'payment_reference' => 'PSU-'.$unit->id, 'paid_at' => $bulk->paid_at,
            'metadata' => ['pricing_version' => 1, 'simType' => $bulk->sim_type, 'partner_bulk_order_id' => $bulk->id,
                'prepaid_unit_cents' => $bulk->unit_cents, 'esim_id' => $esim->id, 'msisdn' => $esim->msisdn]]);
        $item = OrderItem::create(['order_id' => $order->id, 'bundle_id' => $bulk->bundle_id, 'type' => 'bundle', 'bundle_name' => $bulk->bundle_name,
            'data_amount' => $bulk->data_mb, 'validity_days' => $bulk->validity_days, 'price' => '0.00', 'currency' => 'USD']);
        $arrival = \Illuminate\Support\Carbon::parse($guest['arrival']);
        Trip::create(['order_id' => $order->id, 'destination_country' => $guest['country'], 'arrival_date' => $arrival->toDateString(),
            'departure_date' => $arrival->copy()->addDays($bulk->validity_days)->toDateString(), 'duration_days' => $bulk->validity_days]);
        $assignment = new UserEsim(['user_id' => $user->id, 'esim_id' => $esim->id, 'bundle_id' => $bulk->bundle_id, 'order_id' => $order->id, 'order_item_id' => $item->id]);
        $assignment->partnerStockAssignment = true;
        $assignment->save();
        $order->update(['metadata' => [...$order->metadata, 'user_esim_id' => $assignment->id]]);
        $unit->forceFill(['guest' => $guest, 'user_id' => $user->id, 'order_id' => $order->id, 'user_esim_id' => $assignment->id,
            'invite_token_hash' => null, 'invite_expires_at' => null, 'version' => $unit->version + 1])->save();
        $this->event($bulk, $actor, $actorId, 'assigned', $unit->id);

        return $order;
    }

    public function handover(PartnerApplication $application, int $id, int $version, ?int $staffActor=null): PartnerStockUnit
    {
        return DB::transaction(function () use ($application, $id, $version, $staffActor) {
            $application = PartnerApplication::whereKey($application->id)->lockForUpdate()->firstOrFail(); $this->eligible($application);
            $unit = $this->units($application)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($unit->version === $version && $unit->user_id && ! $unit->handed_over_at, 409, 'Refresh stock before recording handover.');
            $unit->handed_over_at = now(); $unit->version++; $unit->save();
            if ($unit->bulkOrder->sim_type === 'physical') UserEsim::whereKey($unit->user_esim_id)->update(['physical_issued_at' => now()]);
            $this->event($unit->bulkOrder, $staffActor ? 'staff' : 'partner', $staffActor ?? $application->id, 'handed_over', $unit->id); return $unit;
        }, 3);
    }

    private function event(PartnerBulkOrder $order, string $type, int $actor, string $action, ?int $unit = null, ?string $message = null): void
    {
        DB::table('partner_bulk_events')->insert(['partner_bulk_order_id' => $order->id, 'stock_unit_id' => $unit,
            'actor_type' => $type, 'actor_id' => $actor, 'action' => $action, 'message' => $message === null ? null : Crypt::encryptString($message), 'created_at' => now()]);
    }
}
