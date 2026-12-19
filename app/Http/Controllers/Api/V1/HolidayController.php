<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Holiday;
use App\Models\Place;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HolidayController extends BaseApiController
{
    public function __construct(private readonly AuthorizationService $authz)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = Holiday::with(['place', 'creator'])
            ->when($visiblePlaces !== null, function ($q) use ($visiblePlaces) {
                $q->where(function ($sub) use ($visiblePlaces) {
                    $sub->whereNull('place_id')->orWhereIn('place_id', $visiblePlaces);
                });
            });

        if ($type = $request->input('type')) {
            if ($type === 'organization') {
                $query->where('scope', 'ORGANIZATION');
            } elseif ($type === 'place') {
                $query->where('scope', 'PLACE');
            }
        }

        if ($filter = $request->input('filter')) {
            if ($filter === 'skip') {
                $query->where('skip_sessions', true);
            } elseif ($filter === 'upcoming') {
                $query->whereDate('holiday_date', '>=', now()->toDateString());
            }
        }

        if ($scopeFilter = $request->input('scopeFilter')) {
            $query->where('scope', $scopeFilter);
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->where(function ($q) use ($placeFilter) {
                $q->whereNull('place_id')
                    ->orWhereHas('place', fn ($p) => $p->where('name', $placeFilter));
            });
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('holiday_code', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('scope', 'like', "%{$search}%");
            });
        }

        $sortMap = ['id_syntax' => 'holiday_code', 'title' => 'title', 'date' => 'holiday_date'];
        $sortCol = $sortMap[$request->input('sortCol')] ?? 'holiday_date';
        $sortDir = strtolower((string) $request->input('sortOrder', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortCol, $sortDir);

        $upcomingCount = (clone $query)->whereDate('holiday_date', '>=', now()->toDateString())->count();
        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (Holiday $h) => $this->transformHoliday($h))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $upcomingCount,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', 'unique:holidays,holiday_code'],
            'title' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date'],
            'scope' => ['required', Rule::in(['ORGANIZATION', 'PLACE'])],
            'skip_sessions' => ['boolean'],
            'remarks' => ['nullable', 'string'],
            'places' => ['nullable', 'array'],
        ]);

        $placeId = null;
        if ($validated['scope'] === 'ORGANIZATION') {
            if (! $actor->isAdmin()) {
                return response()->json(['success' => false, 'message' => 'Only Admin can create organization-wide holidays.'], 403);
            }
        } else {
            $firstPlaceName = $validated['places'][0]['place_name'] ?? null;
            $place = $firstPlaceName ? Place::where('name', $firstPlaceName)->firstOrFail() : null;
            if (! $place) {
                return response()->json(['success' => false, 'message' => 'Place is required for PLACE-scoped holidays.'], 422);
            }
            $this->authz->assertCanManagePlace($actor, $place->id);
            $placeId = $place->id;
        }

        $holiday = Holiday::create([
            'holiday_code' => $validated['id_syntax'] ?: 'HOL-' . str_pad((string) (Holiday::count() + 1), 3, '0', STR_PAD_LEFT),
            'place_id' => $placeId,
            'scope' => $validated['scope'],
            'title' => $validated['title'],
            'holiday_date' => $validated['date'],
            'skip_sessions' => $validated['skip_sessions'] ?? true,
            'created_by' => $actor->id,
            'places_meta' => $validated['places'] ?? [],
            'remarks' => $validated['remarks'] ?? null,
        ]);

        AuditService::log($actor, 'HOLIDAY_CREATED', 'Holiday', $holiday->id, ['scope' => $holiday->scope], $request);

        return $this->ok($this->transformHoliday($holiday->load('place', 'creator')), 'Holiday created.', [], 201);
    }

    public function update(Request $request, Holiday $holiday): JsonResponse
    {
        $actor = $this->actor($request);
        if ($holiday->place_id) {
            $this->authz->assertCanManagePlace($actor, $holiday->place_id);
        } elseif (! $actor->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only Admin can update organization-wide holidays.'], 403);
        }

        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', Rule::unique('holidays', 'holiday_code')->ignore($holiday->id)],
            'title' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date'],
            'scope' => ['required', Rule::in(['ORGANIZATION', 'PLACE'])],
            'skip_sessions' => ['boolean'],
            'remarks' => ['nullable', 'string'],
            'places' => ['nullable', 'array'],
        ]);

        $placeId = null;
        if ($validated['scope'] === 'PLACE') {
            $firstPlaceName = $validated['places'][0]['place_name'] ?? null;
            $place = $firstPlaceName ? Place::where('name', $firstPlaceName)->first() : $holiday->place;
            if (! $place) {
                return response()->json(['success' => false, 'message' => 'Place is required for PLACE-scoped holidays.'], 422);
            }
            $this->authz->assertCanManagePlace($actor, $place->id);
            $placeId = $place->id;
        } elseif (! $actor->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only Admin can set organization scope.'], 403);
        }

        $holiday->update([
            'holiday_code' => $validated['id_syntax'] ?: $holiday->holiday_code,
            'place_id' => $placeId,
            'scope' => $validated['scope'],
            'title' => $validated['title'],
            'holiday_date' => $validated['date'],
            'skip_sessions' => $validated['skip_sessions'] ?? $holiday->skip_sessions,
            'places_meta' => $validated['places'] ?? $holiday->places_meta,
            'remarks' => $validated['remarks'] ?? $holiday->remarks,
        ]);

        AuditService::log($actor, 'HOLIDAY_UPDATED', 'Holiday', $holiday->id, [], $request);

        return $this->ok($this->transformHoliday($holiday->fresh(['place', 'creator'])), 'Holiday updated.');
    }

    public function destroy(Request $request, Holiday $holiday): JsonResponse
    {
        $actor = $this->actor($request);
        if ($holiday->place_id) {
            $this->authz->assertCanManagePlace($actor, $holiday->place_id);
        } elseif (! $actor->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Only Admin can delete organization holidays.'], 403);
        }

        AuditService::log($actor, 'HOLIDAY_DELETED', 'Holiday', $holiday->id, ['title' => $holiday->title], $request);
        $holiday->delete();

        return $this->ok(null, 'Holiday removed.');
    }

    private function transformHoliday(Holiday $h): array
    {
        return [
            'id' => $h->id,
            'uuid' => (string) $h->id,
            'id_syntax' => $h->holiday_code,
            'title' => $h->title,
            'date' => $h->holiday_date?->format('Y-m-d') ?? '',
            'scope' => $h->scope,
            'place' => $h->scope === 'ORGANIZATION' ? 'All places' : ($h->place?->name ?? 'Selected'),
            'skip_sessions' => (bool) $h->skip_sessions,
            'createdBy' => $h->creator?->name ?? 'Admin',
            'status' => 'ACTIVE',
            'remarks' => $h->remarks ?? '',
            'created_at' => $h->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $h->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => $h->creator?->name ?? 'Admin',
            'places' => $h->places_meta ?? [],
        ];
    }
}
