<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BaseApiController extends Controller
{
    protected function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user()->loadMissing('roles', 'placeAssignments');

        return $user;
    }

    protected function ok(mixed $data = null, string $message = 'Success', array $meta = [], int $status = 200): JsonResponse
    {
        $payload = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];

        if (! empty($meta)) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $status);
    }

    protected function perPage(Request $request, int $default = 10): int
    {
        return max(1, min(100, (int) $request->integer('perPage', $default)));
    }
}
