<?php

namespace App\Services\Esim;

use App\Models\{Esim, Order, PartnerStockUnit, User, UserEsim};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NumberRecycleService
{
    public const REPORT_TIMEZONE = 'Africa/Dar_es_Salaam';

    public function recycle(int $assignmentId, int $adminId, ?string $reason): object
    {
        return DB::transaction(function () use ($assignmentId, $adminId, $reason) {
            $assignment = UserEsim::find($assignmentId);
            if ($assignment?->user_id) {
                // Keep the same lock order as the manual number assignment flow.
                User::whereKey($assignment->user_id)->lockForUpdate()->firstOrFail();
            }

            $assignment = UserEsim::whereKey($assignmentId)->lockForUpdate()->first();
            if (! $assignment) {
                $previous = DB::table('number_recycle_history')->where('user_esim_id', $assignmentId)->lockForUpdate()->first();
                abort_unless($previous, 404, 'Number assignment not found.');

                return $previous;
            }

            $esim = Esim::whereKey($assignment->esim_id)->lockForUpdate()->firstOrFail();
            abort_if(blank($esim->msisdn), 409, 'This assignment has no phone number to recycle.');

            $unit = PartnerStockUnit::where('esim_id', $esim->id)->lockForUpdate()->first();
            abort_if(
                $esim->partner_bulk_order_id !== null && (
                    ! $unit || (int) $unit->partner_bulk_order_id !== (int) $esim->partner_bulk_order_id
                ),
                409,
                'This number has an inconsistent partner reservation. Review it before recycling.'
            );
            abort_if($unit && (int) $unit->user_esim_id !== $assignmentId, 409, 'This partner reservation belongs to another assignment.');

            $recycledAt = Carbon::now('UTC');
            $id = DB::table('number_recycle_history')->insertGetId([
                'user_esim_id' => $assignmentId,
                'esim_id' => $esim->id,
                'msisdn' => $esim->msisdn,
                'former_user_id' => $assignment->user_id,
                'recycled_by' => $adminId,
                'partner_bulk_order_id' => $unit?->partner_bulk_order_id,
                'number_assignment_request_id' => $assignment->number_assignment_request_id,
                'reason' => $reason,
                'assignment_snapshot' => json_encode($assignment->getAttributes(), JSON_THROW_ON_ERROR),
                'partner_stock_snapshot' => $unit
                    ? json_encode($unit->getAttributes(), JSON_THROW_ON_ERROR)
                    : null,
                'recycled_at' => $recycledAt,
            ]);

            if ($unit) {
                DB::table('partner_bulk_events')->insert([
                    'partner_bulk_order_id' => $unit->partner_bulk_order_id,
                    'stock_unit_id' => $unit->id,
                    'actor_type' => 'admin',
                    'actor_id' => $adminId,
                    'action' => 'recycled',
                    'created_at' => $recycledAt,
                ]);
                $unit->delete();
            }

            $assignment->delete();
            $esim->forceFill([
                'partner_bulk_order_id' => null,
                'status' => 'AVAILABLE',
                'sale_status' => Esim::SALE_STATUS_AVAILABLE,
            ])->save();

            return DB::table('number_recycle_history')->find($id);
        }, 3);
    }

    public function endedAssignmentForOrder(Order $order): bool
    {
        $metadata = $order->metadata ?? [];
        $assignmentIds = array_filter([
            (int) data_get($metadata, 'user_esim_id'),
            (int) data_get($metadata, 'recharge.user_esim_id'),
        ]);
        $esimId = (int) data_get($metadata, 'esim_id');
        $msisdn = Esim::normalizeMsisdn((string) data_get($metadata, 'msisdn', ''));

        return DB::table('number_recycle_history')
            ->useWritePdo()
            ->where(function ($query) use ($order, $assignmentIds, $esimId, $msisdn) {
                $query->where('assignment_snapshot->order_id', (int) $order->id);
                if ($assignmentIds !== []) {
                    $query->orWhereIn('user_esim_id', $assignmentIds);
                }
                if ($order->user_id && $order->created_at && ($esimId || $msisdn !== '')) {
                    $query->orWhere(function ($legacy) use ($order, $esimId, $msisdn) {
                        $legacy->where('former_user_id', $order->user_id)
                            ->where('recycled_at', '>=', $order->created_at)
                            ->where(function ($number) use ($esimId, $msisdn) {
                                if ($esimId) {
                                    $number->where('esim_id', $esimId);
                                }
                                if ($msisdn !== '') {
                                    $number->orWhereIn('msisdn', [$msisdn, '+'.$msisdn]);
                                }
                            });
                    });
                }
            })
            ->exists();
    }

    public function monthlyCount(?string $month): array
    {
        $start = $month
            ? Carbon::createFromFormat('!Y-m', $month, self::REPORT_TIMEZONE)
            : Carbon::now(self::REPORT_TIMEZONE)->startOfMonth();

        return [
            'month' => $start->format('Y-m'),
            'timezone' => self::REPORT_TIMEZONE,
            'count' => DB::table('number_recycle_history')
                ->where('recycled_at', '>=', $start->copy()->utc())
                ->where('recycled_at', '<', $start->copy()->addMonth()->utc())
                ->count(),
        ];
    }
}
