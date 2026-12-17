<?php

namespace App\Jobs\Sync;

use App\Jobs\Concerns\TrackableJob;
use App\Jobs\Fonus\CategorySyncJob;
use App\Jobs\Fonus\ChainCompletionJob;
use App\Jobs\Fonus\InterfacesSyncJob;
use App\Jobs\Fonus\ManufacturerSyncJob;
use App\Jobs\Fonus\ProductChannelSyncJob;
use App\Jobs\Fonus\ProductcolorSyncJob;
use App\Jobs\Fonus\ProductInterfacesSyncJob;
use App\Jobs\Fonus\ProductSpecificationsSyncJob;
use App\Jobs\Fonus\ProductSyncJob;
use App\Jobs\Fonus\ProductTitleKeyword;
use App\Jobs\ProductAlternativeImagesSyncJob;
use App\Jobs\ProductImagesSyncJob;
use App\Models\JobStatus;
use App\Services\CriticalErrorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

class FonusProductsSyncJob implements ShouldQueue
{
    use Queueable, TrackableJob {
        TrackableJob::withChain insteadof Queueable;
        Queueable::withChain as queueableWithChain;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $blocking = FonusCombinedSyncJob::runningBlockingJob(self::class);
        if ($blocking) {
            $message = "Skipping FonusProductsSyncJob: {$blocking} is currently running.";
            Log::info($message);
            $this->updateTrackingRecord([
                'status' => 'failed', 'output' => $message, 'started_at' => now(), 'finished_at' => now()
            ]);
            return;
        }

        // Keep parent job as "processing" until ChainCompletionJob marks it completed
        $this->updateTrackingRecord([
            'status' => 'processing',
            'started_at' => now(),
            'tags' => 'Fonus Products Sync'
        ]);

        try {
            $chain = [
                new ProductcolorSyncJob(),
                new ManufacturerSyncJob(),
                new ProductSyncJob(),
                new InterfacesSyncJob(),
                new CategorySyncJob(),
                new ProductInterfacesSyncJob(),
                new ProductTitleKeyword(),
                new ProductChannelSyncJob(),
                new ProductImagesSyncJob(),
                new ProductAlternativeImagesSyncJob(),
                new ProductSpecificationsSyncJob(),
            ];

            $chain[] = new ChainCompletionJob($this->jobId);

            $this->createPendingRecordsForChain($chain, $this->jobId);

            $parentJobId = $this->jobId;

            Bus::chain($chain)
                ->catch(function (\Throwable $e) use ($parentJobId) {
                    JobStatus::where('job_id', $parentJobId)
                        ->update(['status' => 'failed', 'output' => $e->getMessage(), 'finished_at' => now()]);

                    Log::error('Fonus Products Sync Chain Failed: ' . $e->getMessage());

                    CriticalErrorService::report('Fonus Products Sync Chain Failed', [
                        'marketplace' => 'Shopify',
                        'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine(),
                        'method' => __METHOD__
                    ]);
                })
                ->dispatch();
        } catch (\Throwable $e) {
            Log::error('Error: ' . $e->getMessage());

            $this->updateTrackingRecord([
                'status' => 'failed',
                'output' => $e->getMessage(),
                'finished_at' => now()
            ]);

            CriticalErrorService::report('Fonus Products Sync Failed', [
                'marketplace' => 'Shopify',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine(),
                'method' => __METHOD__
            ]);
        }
    }
}
