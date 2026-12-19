<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends BaseApiController
{
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->hasRole('ADMIN', 'SUB_ADMIN')) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient permissions to view audit logs.',
            ], 403);
        }

        $query = AuditLog::with('actor:id,user_code,name')
            ->when(! $actor->isAdmin(), function ($q) use ($actor) {
                $placeIds = $actor->activePlaceIds();
                $q->where(function ($sub) use ($actor, $placeIds) {
                    $sub->where('actor_user_id', $actor->id)
                        ->orWhereHas('actor.placeAssignments', fn ($pa) => $pa->whereIn('place_id', $placeIds)->where('is_active', true));
                });
            })
            ->orderByDesc('id');

        return $this->ok($query->paginate($this->perPage($request, 25)));
    }
}
