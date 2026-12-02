<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtered = Lead::query()
            ->when($request->query('organization_id'), fn ($q, $org) => $q->where('organization_id', $org))
            ->when($request->query('call_id'), fn ($q, $call) => $q->where('call_id', $call));

        $leads = (clone $filtered)
            ->latest()
            ->limit(min((int) $request->query('limit', 50), 200))
            ->get();

        return response()->json([
            'data' => $leads,
            'meta' => ['total' => (clone $filtered)->count()],
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
