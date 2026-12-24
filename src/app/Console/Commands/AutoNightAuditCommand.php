<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Finance\AutoNightAudit;
use Illuminate\Console\Command;

/** Every 15 minutes: the night audits that are due for properties that run it automatically. */
class AutoNightAuditCommand extends Command
{
    protected $signature = 'pms:auto-night-audit';

    protected $description = 'Run the night audit of properties that switched on the automatic audit, when it is due';

    public function handle(AutoNightAudit $audits): int
    {
        foreach ($audits->run() as $row) {
            $line = "{$row['property']} {$row['business_date']}: {$row['result']}";
            $row['result'] === 'audited' ? $this->info($line) : $this->warn($line . ($row['result'] === 'behind' ? ' (more than one day behind, audit it by hand)' : ''));
        }

        return self::SUCCESS;
    }
}
