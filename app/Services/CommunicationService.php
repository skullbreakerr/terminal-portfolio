<?php

namespace App\Services;

use App\Jobs\SendOutboxEmailJob;
use App\Models\EmailOutbox;
use App\Models\EmailTemplate;
use App\Models\ReminderRule;
use App\Models\SessionOccurrence;
use App\Models\SessionParticipant;
use App\Models\User;
use Carbon\Carbon;

class CommunicationService
{
    public function queueFromTemplate(
        string $recipientEmail,
        string $templateKey,
        array $variables,
        ?User $actor = null,
        ?int $relatedUserId = null,
        ?int $relatedOccurrenceId = null,
        ?string $dedupKey = null
    ): ?EmailOutbox {
        if ($dedupKey && EmailOutbox::where('dedup_key', $dedupKey)->exists()) {
            return null;
        }

        $template = EmailTemplate::where('template_key', $templateKey)->where('active', true)->first();
        $subject = $template?->subject ?? "BAPS Attendance Notification";
        $body = $template?->body_html ?? '<p>Notification from BAPS Attendance Management.</p>';

        foreach ($variables as $key => $value) {
            $safeVal = e((string) ($value ?? ''));
            $subject = str_replace("{{{$key}}}", (string) ($value ?? ''), $subject);
            $body = str_replace("{{{$key}}}", $safeVal, $body);
        }

        // Mask sensitive token fields in stored payload_json audit metadata
        $sanitizedPayload = collect($variables)
            ->except(['setup_url', 'reset_url', 'token'])
            ->all();

        $outbox = EmailOutbox::create([
            'recipient_email' => $recipientEmail,
            'template_key' => $templateKey,
            'subject' => $subject,
            'body_rendered' => $body,
            'payload_json' => $sanitizedPayload,
            'status' => 'QUEUED',
            'scheduled_at' => now(),
            'related_user_id' => $relatedUserId,
            'related_occurrence_id' => $relatedOccurrenceId,
            'dedup_key' => $dedupKey,
            'created_by' => $actor?->id,
        ]);

        $this->deliverNow($outbox);

        return $outbox->fresh();
    }

    public function queueDirectEmail(
        string $recipientEmail,
        string $subject,
        string $bodyHtml,
        ?User $actor = null
    ): EmailOutbox {
        $outbox = EmailOutbox::create([
            'recipient_email' => $recipientEmail,
            'template_key' => 'manual_test',
            'subject' => $subject,
            'body_rendered' => $bodyHtml,
            'status' => 'QUEUED',
            'scheduled_at' => now(),
            'created_by' => $actor?->id,
        ]);

        $this->deliverNow($outbox);

        return $outbox->fresh();
    }

    private function deliverNow(EmailOutbox $outbox): void
    {
        try {
            SendOutboxEmailJob::dispatchSync($outbox->id);
        } catch (\Throwable) {
            // Failure details are already recorded on email_outbox.last_error
        }
    }

    public function dispatchUpcomingSessionReminders(?User $actor = null): array
    {
        $rules = ReminderRule::where('enabled', true)
            ->where('channel', 'EMAIL')
            ->where('event_type', 'UPCOMING_SESSION')
            ->get();

        $queued = 0;
        $skipped = 0;

        foreach ($rules as $rule) {
            $now = now();
            $horizon = $now->copy()->addMinutes($rule->lead_minutes);

            $occurrences = SessionOccurrence::with(['classSession', 'place'])
                ->where('status', 'SCHEDULED')
                ->where('is_holiday_skipped', false)
                ->when($rule->place_id, fn ($q) => $q->where('place_id', $rule->place_id))
                ->whereBetween('session_date', [$now->toDateString(), $horizon->toDateString()])
                ->get();

            foreach ($occurrences as $occ) {
                $tz = $occ->place?->timezone ?? 'Asia/Kolkata';
                $occStart = Carbon::parse($occ->session_date->toDateString().' '.$occ->start_time, $tz);
                $nowTz = Carbon::now($tz);

                if ($occStart->lte($nowTz) || $occStart->gt($nowTz->copy()->addMinutes($rule->lead_minutes))) {
                    continue;
                }

                $participants = SessionParticipant::with('user')
                    ->where('class_session_id', $occ->class_session_id)
                    ->where('status', 'ACTIVE')
                    ->get();

                foreach ($participants as $sp) {
                    $member = $sp->user;
                    if (! $member || $member->status !== 'ACTIVE' || ! $member->email) {
                        continue;
                    }
                    $d = $occ->session_date;
                    if ($sp->effective_from->gt($d) || ($sp->effective_until && $sp->effective_until->lt($d))) {
                        continue;
                    }

                    $dedupKey = "rem:{$member->id}:{$occ->id}:{$rule->lead_minutes}";
                    $sent = $this->queueFromTemplate(
                        $member->email,
                        'session_reminder',
                        [
                            'name' => $member->name,
                            'session_name' => $occ->classSession?->name ?? '',
                            'place_name' => $occ->place?->name ?? '',
                            'session_date' => $occ->session_date->format('d M Y'),
                            'start_time' => substr((string) $occ->start_time, 0, 5),
                            'end_time' => substr((string) $occ->end_time, 0, 5),
                            'timezone' => $tz,
                        ],
                        $actor,
                        $member->id,
                        $occ->id,
                        $dedupKey
                    );

                    if ($sent) {
                        $queued++;
                    } else {
                        $skipped++;
                    }
                }
            }
        }

        return ['queued' => $queued, 'dedup_skipped' => $skipped];
    }
}
