<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PartnerBulkService;
use App\Support\ActivationSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerStockInvitationController extends Controller
{
    public function preview(Request $request, PartnerBulkService $service): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64', 'alpha_num:ascii']]);

        return response()->json($service->invitationDetails($data['token']))->header('Cache-Control', 'private, no-store');
    }

    public function claim(Request $request, PartnerBulkService $service): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
            'name' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:72', 'confirmed'],
            'nationality' => ['required', 'string', 'max:80'],
            'activation_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.ActivationSchedule::today()],
            'accepted_legal' => ['accepted'],
        ]);

        return response()->json($service->claimInvitation($data['token'], $data))->header('Cache-Control', 'private, no-store');
    }
}
