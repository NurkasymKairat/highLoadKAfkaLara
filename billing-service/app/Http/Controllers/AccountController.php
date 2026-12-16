<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\UsageRecord;
use App\Support\DbNode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtered = Account::query()
            ->when($request->query('organization_id'), fn ($q, $org) => $q->where('organization_id', $org));

        $accounts = (clone $filtered)
            ->latest('updated_at')
            ->limit(min((int) $request->query('limit', 50), 200))
            ->get();

        $stats = (clone $filtered)->toBase()->selectRaw(
            'count(*) as total, coalesce(sum(balance_minutes), 0) as balance_minutes, coalesce(sum(used_minutes), 0) as used_minutes'
        )->first();

        return $this->json([
            'data' => $accounts,
            'meta' => [
                'total' => (int) $stats->total,
                'balance_minutes' => (int) $stats->balance_minutes,
                'used_minutes' => (int) $stats->used_minutes,
                'welcome_minutes' => Account::WELCOME_MINUTES,
                'read_from' => DbNode::forReads(),   // replica: GET без записи читает с реплики
            ],
        ]);
    }

    public function usage(Request $request): JsonResponse
    {
        $records = UsageRecord::query()
            ->when($request->query('organization_id'), fn ($q, $org) => $q->where('organization_id', $org))
            ->when($request->query('call_id'), fn ($q, $call) => $q->where('call_id', $call))
            ->latest()
            ->limit(min((int) $request->query('limit', 50), 200))
            ->get();

        return $this->json(['data' => $records]);
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload, 200, [], JSON_UNESCAPED_UNICODE);
    }
}
