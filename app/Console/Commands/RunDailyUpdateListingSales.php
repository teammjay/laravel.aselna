<?php

namespace App\Console\Commands;

use App\Jobs\UpdateListingItemSalesJob;
use Illuminate\Console\Command;

class RunDailyUpdateListingSales extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:run-daily-update-listing-sales';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalculate listing item sales count now (runs UpdateListingItemSalesJob synchronously)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        UpdateListingItemSalesJob::dispatchSync();

        $this->info('UpdateListingItemSalesJob executed.');
    }
}
