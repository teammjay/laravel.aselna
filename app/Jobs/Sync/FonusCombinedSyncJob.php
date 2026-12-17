<?php

namespace App\Jobs\Sync;


use App\Jobs\Concerns\TrackableJob;
use App\Jobs\Fonus\BrandSyncJob;
use App\Jobs\Fonus\CarrierSyncJob;
use App\Jobs\Fonus\CategorySyncJob;
use App\Jobs\Fonus\ChainCompletionJob;
use App\Jobs\Fonus\DeviceCarrierSyncJob;
use App\Jobs\Fonus\DeviceChannelSyncJob;
use App\Jobs\Fonus\DevicesInterfacesSyncJob;
use App\Jobs\Fonus\DevicesSyncJob;
use App\Jobs\Fonus\DeviceTypeSyncJob;
use App\Jobs\Fonus\InterfacesSyncJob;
use App\Jobs\Fonus\ManufacturerSyncJob;
use App\Jobs\Fonus\PopularDevicesSyncJob;
use App\Jobs\Fonus\ProductChannelSyncJob;
use App\Jobs\Fonus\ProductcolorSyncJob;
use App\Jobs\Fonus\ProductInterfacesSyncJob;
use App\Jobs\Fonus\ProductSpecificationsSyncJob;
use App\Jobs\Fonus\ProductSyncJob;
use App\Jobs\Fonus\ProductTitleKeyword;
use App\Jobs\ProductAlternativeImagesSyncJob;
use App\Jobs\ProductImagesSyncJob;
use App\Jobs\SubmitShopifyProductsJob;
use App\Models\JobStatus;
use App\Services\CriticalErrorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

class FonusCombinedSyncJob implements ShouldQueue
{
    use Queueable, TrackableJob {
        TrackableJob::withChain insteadof Queueable;
        Queueable::withChain as queueableWithChain;
    }

    /**
     * The Fonus sync jobs that write the same tables: the full sync and its products-only and devices-only parts.
     */
    public const FONUS_SYNC_JOBS = [
        FonusCombinedSyncJob::class,
        FonusProductsSyncJob::class,
        FonusDevicesSyncJob::class,
    ];

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * The short name of a Fonus sync job that is pending or processing, or null when none is.
     */
    public static function runningFonusSync(?string $except = null): ?string
    {
        foreach (self::FONUS_SYNC_JOBS as $class) {
            if ($class !== $except && JobStatus::isJobRunning($class)) {
                return class_basename($class);
            }
        }

        return null;
    }

    /**
     * The short name of a job a Fonus sync must not run alongside (the Shopify submit jobs or another
     * Fonus sync), or null when none is running. $self is the calling job's class: its own tracking
     * record is already pending, so it is left out.
     */
    public static function runningBlockingJob(string $self): ?string
    {
        foreach ([SubmitShopifyProductsJob::class, ShopifyOnlySyncJob::class] as $class) {
            if (JobStatus::isJobRunning($class)) {
                return class_basename($class);
            }
        }

        return self::runningFonusSync($self);
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $blocking = self::runningBlockingJob(self::class);
        if ($blocking) {
            $message = "Skipping FonusCombinedSyncJob: {$blocking} is currently running.";
            Log::info($message);
            $this->updateTrackingRecord([
                'status' => 'failed', 'output' => $message, 'started_at' => now(), 'finished_at' => now()
            ]);
            return;
        }

        // Keep parent job as "processing" - NOT completed yet
        $this->updateTrackingRecord([
            'status' => 'processing',
            'started_at' => now(),
            'tags' => 'Fonus Combined DB Sync'
        ]);

        try {
            $chain = [
                new ProductcolorSyncJob(), // DONE
                new ManufacturerSyncJob(), // DONE
                new CarrierSyncJob(), // DONE
                new ProductSyncJob(), // Partial Done
                new InterfacesSyncJob(), // DONE
                new CategorySyncJob(), // DONE
                new BrandSyncJob(), // DONE
                new DeviceTypeSyncJob(),// DONE
                new DevicesSyncJob(), // DONE
                new DeviceCarrierSyncJob(), // DONE
                new DevicesInterfacesSyncJob(),// DONE
                new ProductInterfacesSyncJob(), // DONE
                new ProductTitleKeyword(), // DONE
                new ProductChannelSyncJob(), // DONE
//                new DeviceChannelSyncJob(),// DONE
                new PopularDevicesSyncJob(), // DONE
                new ProductImagesSyncJob(), // DONE
                new ProductAlternativeImagesSyncJob(), // DONE
                new ProductSpecificationsSyncJob(),
            ];

            // Add the completion job at the end of the chain to mark parent as completed
            $chain[] = new ChainCompletionJob($this->jobId);

            // Create pending record for the completion job
            $this->createPendingRecordsForChain($chain, $this->jobId);

            // Store parent job ID for the catch callback
            $parentJobId = $this->jobId;

            // Dispatch chain with catch callback to handle failures
            Bus::chain($chain)
                ->catch(function (\Throwable $e) use ($parentJobId) {
                    // Mark parent as failed if chain fails
                    JobStatus::where('job_id', $parentJobId)
                        ->update(['status' => 'failed', 'output' => $e->getMessage(), 'finished_at' => now()]);

                    Log::error('Fonus Combined Sync Chain Failed: ' . $e->getMessage());

                    CriticalErrorService::report('Fonus Combined DB Sync Chain Failed', [
                        'marketplace' => 'Shopify',
                        'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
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

            CriticalErrorService::report('Fonus Combined DB Sync Failed', [
                'marketplace' => 'Shopify',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

        }
    }
}
