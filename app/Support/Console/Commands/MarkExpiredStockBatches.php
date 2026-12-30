<?php

namespace App\Support\Console\Commands;

use App\Modules\Inventory\Actions\StockActions;
use Illuminate\Console\Command;

/**
 * Daily expiry sweep (plan 4.2): mark batches past their
 * branch-local expiry as expired. Idempotent catch-up scan,
 * scheduled hourly so every branch timezone crosses its local
 * midnight promptly; allocation re-checks expiry regardless,
 * so a missed run can never allocate expired stock.
 */
class MarkExpiredStockBatches extends Command
{
    protected $signature = 'inventory:mark-expired-batches';

    protected $description = 'Mark stock batches past their branch-local expiry as expired';

    public function handle(StockActions $stock): int
    {
        $marked = $stock->markExpiredBatches();
        $this->info("Marked {$marked} expired stock batch(es).");

        return self::SUCCESS;
    }
}
