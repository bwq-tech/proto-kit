<?php

namespace App\Console\Commands;

use App\Models\ProxyConversion;
use Illuminate\Console\Command;

class PruneExpiredConversions extends Command
{
    protected $signature = 'conversions:prune-expired';

    protected $description = 'Soft-delete proxy conversion records that have exceeded the 7-day retention window.';

    public function handle(): int
    {
        $count = ProxyConversion::pruneExpired();

        $this->info("Soft-deleted {$count} expired proxy conversion record(s).");

        return self::SUCCESS;
    }
}
