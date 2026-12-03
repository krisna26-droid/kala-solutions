<?php

namespace App\Console\Commands;

use App\Services\Compliance\GuestComplianceService;
use Illuminate\Console\Command;

class PurgeExpiredGuestDocumentsCommand extends Command
{
    protected $signature = 'kala:purge-expired-documents';

    protected $description = 'Purge expired encrypted guest identity documents (Passport/KTP) without affecting folios.';

    public function handle(GuestComplianceService $service): int
    {
        $count = $service->purgeExpiredDocuments();
        $this->info("Purged {$count} expired guest document(s).");

        return self::SUCCESS;
    }
}
