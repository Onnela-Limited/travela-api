<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Esim\NumberRecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NumberRecycleController extends Controller
{
    public function store(Request $request, int $id, NumberRecycleService $service): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'ready_for_reassignment' => ['required', 'accepted'],
        ]);

        $event = $service->recycle($id, $request->user()->id, $data['reason'] ?? null);

        return response()->json([
            'id' => $event->id,
            'msisdn' => $event->msisdn,
            'message' => 'Number recycled and returned to Travela inventory.',
        ]);
    }

    public function monthly(Request $request, NumberRecycleService $service): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return response()->json($service->monthlyCount($data['month'] ?? null));
    }
}
