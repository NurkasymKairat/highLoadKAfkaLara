<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtered = Notification::query()
            ->when($request->query('organization_id'), fn ($q, $org) => $q->where('organization_id', $org))
            ->when($request->query('call_id'), fn ($q, $call) => $q->where('payload->call_id', $call));

        $notifications = (clone $filtered)
            ->when($request->query('type'), fn ($q, $type) => $q->where('type', $type))
            ->latest()
            ->limit(min((int) $request->query('limit', 50), 200))
            ->get();

        $byType = (clone $filtered)->toBase()
            ->selectRaw('type, count(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type')
            ->map(fn ($v) => (int) $v);

        return response()->json([
            'data' => $notifications,
            'meta' => ['total' => $byType->sum(), 'by_type' => $byType],
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
