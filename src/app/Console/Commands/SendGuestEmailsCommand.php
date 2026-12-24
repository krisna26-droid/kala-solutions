<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Guests\ScheduledGuestEmails;
use Illuminate\Console\Command;

/** Hourly: the before-arrival notes and after-stay thank-yous that are due. */
class SendGuestEmailsCommand extends Command
{
    protected $signature = 'pms:send-guest-emails {--property= : Only this property, by code}';

    protected $description = 'Send the before-arrival and after-stay guest emails that are due';

    public function handle(ScheduledGuestEmails $emails): int
    {
        $property = $this->option('property');
        $sent = $emails->run(is_string($property) && $property !== '' ? $property : null);

        $this->info("Before arrival: {$sent['pre_arrival']} sent. After the stay: {$sent['post_stay']} sent.");

        return self::SUCCESS;
    }
}
