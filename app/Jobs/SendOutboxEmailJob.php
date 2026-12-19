<?php

namespace App\Jobs;

use App\Models\CommunicationSetting;
use App\Models\EmailOutbox;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendOutboxEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $outboxId)
    {
    }

    public function handle(): void
    {
        $outbox = EmailOutbox::find($this->outboxId);
        if (! $outbox || $outbox->status === 'SENT') {
            return;
        }

        $setting = CommunicationSetting::first();
        if (! $setting || ! $setting->enabled) {
            $outbox->update([
                'status' => 'FAILED',
                'attempts' => $outbox->attempts + 1,
                'last_error' => 'Email communication is disabled in Admin settings.',
            ]);
            return;
        }

        $outbox->increment('attempts');

        try {
            $fromEmail = $setting->from_email ?: (string) env('MAIL_FROM_ADDRESS', 'noreply@baps-attendance.org');
            $fromName = $setting->from_name ?: 'BAPS Attendance Management';

            $secret = '';
            if ($setting->encrypted_secret) {
                $secret = Crypt::decryptString($setting->encrypted_secret);
            } elseif (! app()->runningUnitTests() && env('MAIL_PASSWORD')) {
                $secret = (string) env('MAIL_PASSWORD');
            }

            $useSmtp = ! app()->runningUnitTests()
                && (($setting->provider === 'smtp' && ($setting->host || $secret !== '')) || $secret !== '');

            if ($useSmtp) {
                [$autoHost, $autoPort, $autoEncryption] = self::resolveSmtpDefaults($fromEmail);
                $host = $setting->host ?: $autoHost;
                $port = $setting->port ?: $autoPort;
                $encryption = $setting->encryption ?: $autoEncryption;
                $username = $setting->username ?: $fromEmail;

                Config::set('mail.mailers.dynamic_smtp', [
                    'transport' => 'smtp',
                    'host' => $host,
                    'port' => $port,
                    'encryption' => $encryption ?: null,
                    'username' => $username,
                    'password' => $secret,
                    'timeout' => 20,
                ]);
                Mail::purge('dynamic_smtp');
                $mailer = Mail::mailer('dynamic_smtp');
            } else {
                $mailer = Mail::mailer(app()->runningUnitTests() ? 'array' : 'log');
            }

            $mailer->html($outbox->body_rendered, function ($message) use ($outbox, $fromEmail, $fromName) {
                $message->to($outbox->recipient_email)
                    ->from($fromEmail, $fromName)
                    ->subject($outbox->subject);
            });

            $outbox->update([
                'status' => 'SENT',
                'sent_at' => now(),
                'last_error' => null,
                'provider_message_id' => 'msg-'.$outbox->id.'-'.now()->timestamp,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to deliver outbox email', ['outbox_id' => $outbox->id, 'error' => $e->getMessage()]);
            $outbox->update([
                'status' => 'FAILED',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);
            throw $e;
        }
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function resolveSmtpDefaults(string $email): array
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        return match (true) {
            in_array($domain, ['gmail.com', 'googlemail.com'], true) => ['smtp.gmail.com', 587, 'tls'],
            in_array($domain, ['outlook.com', 'hotmail.com', 'live.com', 'office365.com'], true) => ['smtp.office365.com', 587, 'tls'],
            in_array($domain, ['yahoo.com', 'yahoo.in', 'ymail.com'], true) => ['smtp.mail.yahoo.com', 465, 'ssl'],
            in_array($domain, ['zoho.com', 'zoho.in'], true) => ['smtp.zoho.com', 587, 'tls'],
            $domain !== '' => ['smtp.'.$domain, 587, 'tls'],
            default => ['smtp.gmail.com', 587, 'tls'],
        };
    }
}
