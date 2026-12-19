<?php

namespace App\Console\Commands;

use App\Services\CommunicationService;
use Illuminate\Console\Command;

class SendSessionRemindersCommand extends Command
{
    protected $signature = 'app:send-session-reminders';

    protected $description = 'Queue upcoming session reminder emails for eligible members based on admin rules';

    public function handle(CommunicationService $comm): int
    {
        $result = $comm->dispatchUpcomingSessionReminders();
        $this->info("Reminders queued: {$result['queued']}, deduplicated: {$result['dedup_skipped']}");

        return self::SUCCESS;
    }
}
