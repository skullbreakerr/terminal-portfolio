<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\ScheduleRule;
use App\Models\SessionOccurrence;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

class OccurrenceGeneratorService
{
    public function generateForHorizon(Carbon $from, Carbon $to, ?int $placeId = null, ?int $classSessionId = null): array
    {
        $rulesQuery = ScheduleRule::with('classSession')
            ->where('status', 'ACTIVE')
            ->where('auto_generate', true)
            ->whereHas('classSession', function ($q) use ($placeId, $classSessionId) {
                $q->where('status', 'ACTIVE');
                if ($placeId) {
                    $q->where('place_id', $placeId);
                }
                if ($classSessionId) {
                    $q->where('id', $classSessionId);
                }
            });

        $rules = $rulesQuery->get();
        $holidays = Holiday::whereBetween('holiday_date', [$from->toDateString(), $to->toDateString()])
            ->where('skip_sessions', true)
            ->get();

        $created = [];
        $skippedHolidays = 0;
        $period = CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay());

        foreach ($rules as $rule) {
            foreach ($period as $date) {
                if ((int) $date->dayOfWeekIso !== (int) $rule->weekday) {
                    continue;
                }

                if ($date->lt($rule->effective_from)) {
                    continue;
                }

                if ($rule->effective_until && $date->gt($rule->effective_until)) {
                    continue;
                }

                $sessionPlaceId = $rule->classSession->place_id;
                $dateStr = $date->toDateString();

                $isHoliday = $holidays->contains(function (Holiday $h) use ($dateStr, $sessionPlaceId) {
                    return $h->holiday_date->toDateString() === $dateStr
                        && ($h->place_id === null || (int) $h->place_id === (int) $sessionPlaceId);
                });

                if ($isHoliday) {
                    $skippedHolidays++;
                    continue;
                }

                $occurrence = SessionOccurrence::firstOrCreate(
                    [
                        'schedule_rule_id' => $rule->id,
                        'session_date' => $dateStr,
                    ],
                    [
                        'class_session_id' => $rule->class_session_id,
                        'place_id' => $sessionPlaceId,
                        'start_time' => $rule->start_time,
                        'end_time' => $rule->end_time,
                        'status' => 'SCHEDULED',
                        'is_holiday_skipped' => false,
                    ]
                );

                if ($occurrence->wasRecentlyCreated) {
                    $created[] = $occurrence;
                }
            }
        }

        return [
            'created_count' => count($created),
            'skipped_holidays' => $skippedHolidays,
            'occurrences' => $created,
        ];
    }

    public function ensureOccurrenceForSessionDate(ClassSession $session, string $dateStr): SessionOccurrence
    {
        $existing = SessionOccurrence::where('class_session_id', $session->id)
            ->where('session_date', $dateStr)
            ->first();

        if ($existing) {
            return $existing;
        }

        $startTime = '07:00:00';
        $endTime = Carbon::createFromFormat('H:i:s', $startTime)
            ->addMinutes(max(15, (int) $session->duration_minutes))
            ->format('H:i:s');

        return SessionOccurrence::create([
            'class_session_id' => $session->id,
            'schedule_rule_id' => null,
            'place_id' => $session->place_id,
            'session_date' => $dateStr,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => 'SCHEDULED',
            'is_holiday_skipped' => false,
        ]);
    }
}
