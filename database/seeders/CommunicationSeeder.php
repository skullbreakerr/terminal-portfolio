<?php

namespace Database\Seeders;

use App\Jobs\SendOutboxEmailJob;
use App\Models\CommunicationSetting;
use App\Models\EmailTemplate;
use App\Models\ReminderRule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;

class CommunicationSeeder extends Seeder
{
    public function run(): void
    {
        $fromEmail = (string) env('MAIL_FROM_ADDRESS', 'noreply@baps-attendance.org');
        $envSecret = ! app()->runningUnitTests() ? (string) env('MAIL_PASSWORD', '') : '';
        [$autoHost, $autoPort, $autoEncryption] = SendOutboxEmailJob::resolveSmtpDefaults($fromEmail);

        $setting = CommunicationSetting::firstOrCreate(
            ['id' => 1],
            [
                'provider' => $envSecret !== '' ? 'smtp' : (env('MAIL_MAILER', 'log') === 'smtp' ? 'smtp' : 'log'),
                'host' => env('MAIL_HOST') && env('MAIL_HOST') !== '127.0.0.1' ? env('MAIL_HOST') : $autoHost,
                'port' => env('MAIL_HOST') && env('MAIL_HOST') !== '127.0.0.1' ? (int) env('MAIL_PORT', 587) : $autoPort,
                'encryption' => env('MAIL_ENCRYPTION') ?: $autoEncryption,
                'username' => $fromEmail,
                'encrypted_secret' => $envSecret !== '' ? Crypt::encryptString($envSecret) : null,
                'from_name' => 'BAPS Attendance Management',
                'from_email' => $fromEmail,
                'enabled' => true,
            ]
        );

        if ($envSecret !== '' && empty($setting->encrypted_secret)) {
            $setting->update([
                'provider' => 'smtp',
                'host' => $autoHost,
                'port' => $autoPort,
                'encryption' => $autoEncryption,
                'username' => $fromEmail,
                'from_email' => $fromEmail,
                'encrypted_secret' => Crypt::encryptString($envSecret),
            ]);
        }

        $templates = [
            [
                'template_key' => 'welcome_activation',
                'name' => 'Welcome & Account Setup',
                'subject' => 'Welcome to BAPS Attendance — Set up your account',
                'body_html' => '<p>Jai Swaminarayan {{name}},</p><p>Your {{role}} account ({{account_code}}) has been created. Please set your password using this single-use link (expires in {{expires_minutes}} minutes):</p><p><a href="{{setup_url}}">{{setup_url}}</a></p>',
                'body_text' => "Jai Swaminarayan {{name}},\nYour {{role}} account ({{account_code}}) is ready. Set your password using this single-use link (expires in {{expires_minutes}} minutes): {{setup_url}}",
                'variables_json' => ['name', 'role', 'account_code', 'setup_url', 'expires_minutes'],
                'active' => true,
            ],
            [
                'template_key' => 'password_reset',
                'name' => 'Password Setup / Reset Link',
                'subject' => 'BAPS Attendance — Password Reset Request',
                'body_html' => '<p>Jai Swaminarayan {{name}},</p><p>An administrator initiated a password setup/reset for your account ({{account_code}}). Use this single-use link within {{expires_minutes}} minutes:</p><p><a href="{{reset_url}}">{{reset_url}}</a></p>',
                'body_text' => "Jai Swaminarayan {{name}},\nUse this single-use link within {{expires_minutes}} minutes to set your password: {{reset_url}}",
                'variables_json' => ['name', 'account_code', 'reset_url', 'expires_minutes'],
                'active' => true,
            ],
            [
                'template_key' => 'session_reminder',
                'name' => 'Upcoming Session Reminder',
                'subject' => 'Reminder: {{session_name}} on {{session_date}} at {{start_time}}',
                'body_html' => '<p>Jai Swaminarayan {{name}},</p><p>This is a reminder for your upcoming session:</p><ul><li><strong>Session:</strong> {{session_name}}</li><li><strong>Place:</strong> {{place_name}}</li><li><strong>Date:</strong> {{session_date}}</li><li><strong>Time:</strong> {{start_time}} – {{end_time}} ({{timezone}})</li></ul>',
                'body_text' => "Jai Swaminarayan {{name}},\nUpcoming session: {{session_name}} at {{place_name}} on {{session_date}} ({{start_time}} - {{end_time}} {{timezone}}).",
                'variables_json' => ['name', 'session_name', 'place_name', 'session_date', 'start_time', 'end_time', 'timezone'],
                'active' => true,
            ],
            [
                'template_key' => 'approval_outcome',
                'name' => 'Self Clock-In Approval Outcome',
                'subject' => 'Attendance {{decision}}: {{session_name}} ({{session_date}})',
                'body_html' => '<p>Jai Swaminarayan {{name}},</p><p>Your self clock-in request for <strong>{{session_name}}</strong> on {{session_date}} was <strong>{{decision}}</strong>.</p><p>{{reviewer_notes}}</p>',
                'body_text' => "Jai Swaminarayan {{name}},\nYour self clock-in for {{session_name}} on {{session_date}} was {{decision}}. {{reviewer_notes}}",
                'variables_json' => ['name', 'session_name', 'session_date', 'decision', 'reviewer_notes', 'clock_in_at'],
                'active' => true,
            ],
        ];

        foreach ($templates as $tpl) {
            EmailTemplate::updateOrCreate(['template_key' => $tpl['template_key']], $tpl);
        }

        ReminderRule::firstOrCreate(
            ['channel' => 'EMAIL', 'event_type' => 'UPCOMING_SESSION', 'lead_minutes' => 1440, 'place_id' => null],
            ['enabled' => true]
        );
        ReminderRule::firstOrCreate(
            ['channel' => 'EMAIL', 'event_type' => 'UPCOMING_SESSION', 'lead_minutes' => 60, 'place_id' => null],
            ['enabled' => true]
        );
    }
}
