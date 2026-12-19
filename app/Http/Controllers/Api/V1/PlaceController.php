<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Place;
use App\Models\PlaceAssignment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlaceController extends BaseApiController
{
    public function __construct(private readonly AuthorizationService $authz)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = Place::with(['assignments' => fn ($q) => $q->where('is_active', true)->with('user')])
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('id', $visiblePlaces));

        if ($type = $request->input('type')) {
            if ($type === 'active') {
                $query->where('status', 'ACTIVE');
            } elseif ($type === 'inactive') {
                $query->where('status', 'INACTIVE');
            }
        }

        if ($filter = $request->input('filter')) {
            if (in_array($filter, ['Main Centre', 'Sub Branch'], true)) {
                $query->where('place_type', $filter);
            } elseif ($filter === 'high_capacity') {
                $query->where('capacity', '>=', 300);
            }
        }

        if ($city = $request->input('cityFilter')) {
            $query->where('city', $city);
        }

        if ($status = $request->input('statusFilter')) {
            $query->where('status', $status);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        if ($request->filled('startDate') && $request->filled('endDate')) {
            $query->whereBetween('created_at', [$request->input('startDate'), $request->input('endDate')]);
        }

        $sortMap = ['id_syntax' => 'code', 'name' => 'name', 'city' => 'city', 'members' => 'capacity', 'updated_at' => 'updated_at'];
        $sortCol = $sortMap[$request->input('sortCol')] ?? 'id';
        $sortDir = strtolower((string) $request->input('sortOrder', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortCol, $sortDir);

        $totalMembers = (clone $query)->sum('capacity');
        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (Place $p) => $this->transformPlace($p))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => (int) $totalMembers,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only Admin can create places.'], 403);
        }

        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', 'unique:places,code'],
            'name' => ['required', 'string', 'max:255'],
            'place_type' => ['nullable', Rule::in(['Main Centre', 'Sub Branch'])],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'members' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'manager' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'rooms' => ['nullable', 'array'],
        ]);

        $rooms = $validated['rooms'] ?? [];
        $roomsCapacity = collect($rooms)->sum(fn ($r) => (int) ($r['capacity'] ?? 0));
        $code = $validated['id_syntax'] ?: 'LOC-' . str_pad((string) (Place::withTrashed()->count() + 1), 3, '0', STR_PAD_LEFT);
        $isActive = $validated['is_active'] ?? true;

        $place = Place::create([
            'code' => $code,
            'name' => $validated['name'],
            'place_type' => $validated['place_type'] ?? 'Sub Branch',
            'city' => $validated['city'],
            'state' => $validated['state'] ?? 'Gujarat',
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'address' => $validated['address'] ?? null,
            'timezone' => $validated['timezone'] ?? 'Asia/Kolkata',
            'capacity' => (int) (($validated['members'] ?? 0) ?: $roomsCapacity),
            'rooms_meta' => $rooms,
            'status' => $isActive ? 'ACTIVE' : 'INACTIVE',
            'remarks' => $validated['remarks'] ?? null,
        ]);

        if (! empty($validated['manager'])) {
            $mgr = User::where('name', $validated['manager'])->first();
            if ($mgr) {
                PlaceAssignment::updateOrCreate(
                    ['place_id' => $place->id, 'user_id' => $mgr->id],
                    ['assignment_type' => 'MANAGER', 'can_approve' => true, 'is_active' => true, 'started_at' => now()->toDateString(), 'ended_at' => null, 'assigned_by' => $actor->id]
                );
            }
        }

        AuditService::log($actor, 'PLACE_CREATED', 'Place', $place->id, ['code' => $place->code], $request);

        return $this->ok($this->transformPlace($place->load('assignments.user')), 'Place created successfully.', [], 201);
    }

    public function show(Request $request, Place $place): JsonResponse
    {
        $this->authz->assertCanAccessPlace($this->actor($request), $place->id);

        return $this->ok($this->transformPlace($place->load('assignments.user')));
    }

    public function update(Request $request, Place $place): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $place->id);

        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', Rule::unique('places', 'code')->ignore($place->id)],
            'name' => ['required', 'string', 'max:255'],
            'place_type' => ['nullable', Rule::in(['Main Centre', 'Sub Branch'])],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'members' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'manager' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'rooms' => ['nullable', 'array'],
        ]);

        $rooms = $validated['rooms'] ?? $place->rooms_meta ?? [];
        $roomsCapacity = collect($rooms)->sum(fn ($r) => (int) ($r['capacity'] ?? 0));
        $isActive = $validated['is_active'] ?? ($place->status === 'ACTIVE');

        $place->update([
            'code' => $validated['id_syntax'] ?: $place->code,
            'name' => $validated['name'],
            'place_type' => $validated['place_type'] ?? $place->place_type,
            'city' => $validated['city'],
            'state' => $validated['state'] ?? $place->state,
            'phone' => $validated['phone'] ?? $place->phone,
            'email' => $validated['email'] ?? $place->email,
            'address' => $validated['address'] ?? $place->address,
            'timezone' => $validated['timezone'] ?? $place->timezone,
            'capacity' => (int) (($validated['members'] ?? 0) ?: $roomsCapacity ?: $place->capacity),
            'rooms_meta' => $rooms,
            'status' => $isActive ? 'ACTIVE' : 'INACTIVE',
            'remarks' => $validated['remarks'] ?? $place->remarks,
        ]);

        AuditService::log($actor, 'PLACE_UPDATED', 'Place', $place->id, ['status' => $place->status], $request);

        return $this->ok($this->transformPlace($place->fresh('assignments.user')), 'Place updated successfully.');
    }

    public function destroy(Request $request, Place $place): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $place->id);

        $place->update(['status' => 'INACTIVE']);
        $place->delete();
        AuditService::log($actor, 'PLACE_ARCHIVED', 'Place', $place->id, [], $request);

        return $this->ok(null, 'Place archived successfully.');
    }

    public function assignUser(Request $request, Place $place): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $place->id);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'assignment_type' => ['required', Rule::in(['MANAGER', 'EMPLOYEE', 'MEMBER'])],
            'can_approve' => ['boolean'],
            'is_active' => ['boolean'],
            'remarks' => ['nullable', 'string'],
        ]);

        $isActive = $validated['is_active'] ?? true;
        $assignment = PlaceAssignment::updateOrCreate(
            ['place_id' => $place->id, 'user_id' => $validated['user_id']],
            [
                'assignment_type' => $validated['assignment_type'],
                'can_approve' => $validated['can_approve'] ?? ($validated['assignment_type'] === 'MANAGER'),
                'is_active' => $isActive,
                'started_at' => $isActive ? now()->toDateString() : null,
                'ended_at' => $isActive ? null : now()->toDateString(),
                'assigned_by' => $actor->id,
                'remarks' => $validated['remarks'] ?? null,
            ]
        );

        AuditService::log($actor, 'PLACE_ASSIGNMENT_UPDATED', 'PlaceAssignment', $assignment->id, $validated, $request);

        return $this->ok($assignment->load('user', 'place'), 'Place assignment saved.');
    }

    private function transformPlace(Place $p): array
    {
        $manager = $p->assignments->where('is_active', true)->where('assignment_type', 'MANAGER')->first()?->user?->name ?? '—';

        return [
            'id' => $p->id,
            'uuid' => (string) $p->id,
            'id_syntax' => $p->code,
            'name' => $p->name,
            'place_type' => $p->place_type,
            'city' => $p->city ?? '',
            'state' => $p->state ?? '',
            'manager' => $manager,
            'phone' => $p->phone ?? '',
            'email' => $p->email ?? '',
            'members' => $p->capacity,
            'is_active' => $p->status === 'ACTIVE',
            'status' => $p->status,
            'address' => $p->address ?? '',
            'remarks' => $p->remarks ?? '',
            'created_at' => $p->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $p->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => 'System',
            'rooms' => $p->rooms_meta ?? [],
        ];
    }
}
