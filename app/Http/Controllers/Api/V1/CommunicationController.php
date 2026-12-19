<?php

namespace App\Http\Controllers\Api\V1;

use App\Jobs\SendOutboxEmailJob;
use App\Models\CommunicationSetting;
use App\Models\EmailOutbox;
use App\Models\EmailTemplate;
use App\Models\ReminderRule;
use App\Services\AuditService;
use App\Services\CommunicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class CommunicationController extends BaseApiController
{
    public function __construct(
        private readonly CommunicationService $communicationService
    ) {
    }

    public function getSettings(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can view communication settings.');

        $setting = CommunicationSetting::first();

        return $this->ok($this->transformSettings($setting));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can update communication settings.');

        $validated = $request->validate([
            'provider' => ['nullable', 'in:log,smtp'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['nullable', 'in:tls,ssl,none'],
            'username' => ['nullable', 'string', 'max:255'],
            'secret' => ['nullable', 'string', 'max:500'],
            'from_name' => ['nullable', 'string', 'max:120'],
            'from_email' => ['required', 'email', 'max:150'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $setting = CommunicationSetting::first() ?? new CommunicationSetting();

        if ($request->filled('secret') && $validated['secret'] !== '********') {
            $setting->encrypted_secret = Crypt::encryptString($validated['secret']);
        }

        [$autoHost, $autoPort, $autoEncryption] = SendOutboxEmailJob::resolveSmtpDefaults($validated['from_email']);

        $hasPassword = ! empty($setting->encrypted_secret);
        $provider = $validated['provider'] ?? ($hasPassword ? 'smtp' : 'log');

        $setting->provider = $provider;
        $setting->host = $validated['host'] ?? $autoHost;
        $setting->port = $validated['port'] ?? $autoPort;
        $setting->encryption = ($validated['encryption'] ?? null) === 'none'
            ? null
            : ($validated['encryption'] ?? $autoEncryption);
        $setting->username = $validated['username'] ?? $validated['from_email'];
        $setting->from_name = trim((string) ($validated['from_name'] ?? '')) ?: 'BAPS Attendance Management';
        $setting->from_email = $validated['from_email'];
        $setting->enabled = array_key_exists('enabled', $validated) ? (bool) $validated['enabled'] : true;
        $setting->updated_by = $actor->id;

        $setting->save();

        AuditService::log($actor, 'COMMUNICATION_SETTINGS_UPDATED', 'CommunicationSetting', $setting->id, [
            'provider' => $setting->provider,
            'host' => $setting->host,
            'port' => $setting->port,
            'enabled' => $setting->enabled,
            'from_email' => $setting->from_email,
        ], $request);

        return $this->ok($this->transformSettings($setting->fresh()), 'Mail sender settings saved.');
    }

    public function templates(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can view email templates.');

        $templates = EmailTemplate::orderBy('id')->get();

        return $this->ok($templates);
    }

    public function updateTemplate(Request $request, EmailTemplate $template): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can update email templates.');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'subject' => ['required', 'string', 'max:255'],
            'body_html' => ['required', 'string'],
            'body_text' => ['nullable', 'string'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $template->update([
            'name' => $validated['name'] ?? $template->name,
            'subject' => $validated['subject'],
            'body_html' => $validated['body_html'],
            'body_text' => $validated['body_text'] ?? $template->body_text,
            'active' => array_key_exists('active', $validated) ? (bool) $validated['active'] : $template->active,
            'updated_by' => $actor->id,
        ]);

        AuditService::log($actor, 'EMAIL_TEMPLATE_UPDATED', 'EmailTemplate', $template->id, [
            'template_key' => $template->template_key,
            'active' => $template->active,
        ], $request);

        return $this->ok($template->fresh(), 'Email template updated.');
    }

    public function testEmail(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can send test emails.');

        $validated = $request->validate([
            'recipient_email' => ['required', 'email', 'max:150'],
            'template_key' => ['nullable', 'string', 'exists:email_templates,template_key'],
        ]);

        if (! empty($validated['template_key'])) {
            $outbox = $this->communicationService->queueFromTemplate(
                $validated['recipient_email'],
                $validated['template_key'],
                [
                    'name' => $actor->name,
                    'role' => $actor->primaryRole(),
                    'account_code' => $actor->user_code,
                    'email' => $validated['recipient_email'],
                    'user_code' => $actor->user_code,
                    'session_name' => 'Sample Morning Sabha',
                    'place_name' => 'Main Centre',
                    'session_date' => now()->format('d M Y'),
                    'start_time' => '06:30',
                    'end_time' => '07:45',
                    'timezone' => 'Asia/Kolkata',
                    'decision' => 'APPROVED',
                    'reviewer_notes' => 'Test verification notice',
                    'clock_in_at' => now()->toDateTimeString(),
                    'setup_url' => '[TEST_PLACEHOLDER_LINK]',
                    'reset_url' => '[TEST_PLACEHOLDER_LINK]',
                    'expires_minutes' => '60',
                ],
                $actor,
                $actor->id
            );
        } else {
            $outbox = $this->communicationService->queueDirectEmail(
                $validated['recipient_email'],
                'BAPS AMS SMTP / Mailer Test',
                '<p>This is a test email from BAPS Attendance Management Communication Center.</p>',
                $actor
            );
        }

        AuditService::log($actor, 'COMMUNICATION_TEST_EMAIL', 'EmailOutbox', $outbox?->id, [
            'recipient_email' => $validated['recipient_email'],
            'template_key' => $validated['template_key'] ?? 'manual_test',
        ], $request);

        if ($outbox?->status === 'FAILED') {
            return response()->json([
                'success' => false,
                'message' => $outbox->last_error ?: 'Test email delivery failed.',
                'data' => [
                    'id' => $outbox->id,
                    'recipient_email' => $outbox->recipient_email,
                    'template_key' => $outbox->template_key,
                    'status' => $outbox->status,
                    'last_error' => $outbox->last_error,
                ],
            ], 422);
        }

        return $this->ok([
            'id' => $outbox?->id,
            'recipient_email' => $outbox?->recipient_email,
            'template_key' => $outbox?->template_key,
            'status' => $outbox?->status,
            'sent_at' => $outbox?->sent_at?->toIso8601String(),
            'last_error' => $outbox?->last_error,
        ], 'Test email sent to ' . ($outbox?->recipient_email ?? $validated['recipient_email']) . '.');
    }

    public function logs(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can view email delivery logs.');

        $query = EmailOutbox::with('relatedUser:id,name,user_code,email')
            ->orderByDesc('id');

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($templateKey = $request->input('template_key')) {
            $query->where('template_key', $templateKey);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('recipient_email', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('template_key', 'like', "%{$search}%");
            });
        }

        $paginated = $query->paginate($this->perPage($request, 20));
        $items = $paginated->getCollection()->map(fn (EmailOutbox $row) => [
            'id' => $row->id,
            'recipient_email' => $row->recipient_email,
            'template_key' => $row->template_key,
            'subject' => $row->subject,
            'status' => $row->status,
            'attempts' => $row->attempts,
            'last_error' => $row->last_error,
            'scheduled_at' => $row->scheduled_at?->toIso8601String(),
            'sent_at' => $row->sent_at?->toIso8601String(),
            'related_user' => $row->relatedUser ? [
                'id' => $row->relatedUser->id,
                'name' => $row->relatedUser->name,
                'user_code' => $row->relatedUser->user_code,
            ] : null,
            'created_at' => $row->created_at?->toIso8601String(),
        ])->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
        ]);
    }

    public function reminderRules(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can view reminder rules.');

        $rules = ReminderRule::with('place:id,name,place_code')
            ->orderBy('lead_minutes')
            ->get();

        return $this->ok($rules);
    }

    public function upsertReminderRule(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can update reminder rules.');

        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'exists:reminder_rules,id'],
            'channel' => ['nullable', 'in:EMAIL'],
            'event_type' => ['nullable', 'in:UPCOMING_SESSION'],
            'lead_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            'enabled' => ['required', 'boolean'],
        ]);

        $rule = ! empty($validated['id'])
            ? ReminderRule::findOrFail($validated['id'])
            : ReminderRule::firstOrNew([
                'channel' => $validated['channel'] ?? 'EMAIL',
                'event_type' => $validated['event_type'] ?? 'UPCOMING_SESSION',
                'lead_minutes' => $validated['lead_minutes'],
                'place_id' => $validated['place_id'] ?? null,
            ]);

        $rule->channel = $validated['channel'] ?? 'EMAIL';
        $rule->event_type = $validated['event_type'] ?? 'UPCOMING_SESSION';
        $rule->lead_minutes = $validated['lead_minutes'];
        $rule->place_id = $validated['place_id'] ?? null;
        $rule->enabled = (bool) $validated['enabled'];
        $rule->updated_by = $actor->id;
        $rule->save();

        AuditService::log($actor, 'REMINDER_RULE_UPDATED', 'ReminderRule', $rule->id, [
            'lead_minutes' => $rule->lead_minutes,
            'place_id' => $rule->place_id,
            'enabled' => $rule->enabled,
        ], $request);

        return $this->ok($rule->fresh('place:id,name,place_code'), 'Reminder rule saved.');
    }

    public function sendReminders(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can trigger session reminders.');

        $result = $this->communicationService->dispatchUpcomingSessionReminders($actor);

        AuditService::log($actor, 'REMINDERS_DISPATCHED', 'ReminderRule', null, $result, $request);

        return $this->ok($result, 'Upcoming session reminders processed.');
    }

    private function transformSettings(?CommunicationSetting $setting): array
    {
        if (! $setting) {
            return [
                'provider' => 'log',
                'host' => null,
                'port' => 587,
                'encryption' => 'tls',
                'username' => null,
                'has_secret' => false,
                'secret_masked' => null,
                'from_name' => 'BAPS Attendance',
                'from_email' => 'noreply@baps-attendance.org',
                'enabled' => true,
            ];
        }

        return [
            'id' => $setting->id,
            'provider' => $setting->provider,
            'host' => $setting->host,
            'port' => $setting->port,
            'encryption' => $setting->encryption,
            'username' => $setting->username,
            'has_secret' => ! empty($setting->encrypted_secret),
            'secret_masked' => ! empty($setting->encrypted_secret) ? '********' : null,
            'from_name' => $setting->from_name,
            'from_email' => $setting->from_email,
            'enabled' => (bool) $setting->enabled,
            'updated_at' => $setting->updated_at?->toIso8601String(),
        ];
    }
}
