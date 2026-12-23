<?php

namespace App\Jobs\Shopify;

use App\Jobs\Concerns\ScopesToStores;
use App\Jobs\Concerns\TrackableJob;
use App\Jobs\Contracts\StoreScopedJob;
use App\Models\Store;
use App\Services\CriticalErrorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for SyncShopifyMediaPathsJob: finds Shopify listing images that were pushed
 * (have a reference_id) but never got a path back, and products submitted in the last $days days
 * with pushed images that have no listing image row at all, and queues a media path sync for each
 * listing item. Meant to be scheduled via scheduled_cron_jobs.
 *
 * Pass a store id (or a list of store ids) to limit the run to those stores, e.g. scheduled_cron_jobs.parameters = {"store_id": "<uuid>"}.
 */
class SyncShopifyMissingMediaPathsJob implements ShouldQueue, StoreScopedJob
{
    use Queueable, ScopesToStores, TrackableJob {
        TrackableJob::withChain insteadof Queueable;
        Queueable::withChain as queueableWithChain;
    }

    public $timeout = 3600;

    /**
     * Legacy single-store id. Only set on jobs queued before $storeIds existed; read as a fallback.
     */
    public ?string $storeId = null;

    /**
     * How far back to look for products with missing image rows (empty paths are not limited by date).
     */
    public int $days = 7;

    public static function eligibleStoreTypes(): array
    {
        return ['shopify'];
    }

    public function __construct(string|array|null $storeIds = null, int $days = 7)
    {
        $this->days = $days;
        $this->initStoreScope($storeIds);
    }

    public function handle(): void
    {
        if (empty($this->storeIds) && !empty($this->storeId)) {
            $this->storeIds = [$this->storeId];
        }

        $storeIds = $this->resolveStoreIds();

        $tags = 'Shopify Missing Media Paths';
        if (!empty($storeIds)) {
            $storeNames = Store::whereIn('id', $storeIds)->pluck('name');
            if ($storeNames->isEmpty()) {
                $this->updateTrackingRecord([
                    'status' => 'failed',
                    'output' => 'Store not found: ' . implode(', ', $storeIds),
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);
                return;
            }
        }

        $this->updateTrackingRecord(['status' => 'processing', 'started_at' => now(), 'tags' => $tags]);

        try {
            $emptyPaths = $this->listingItemsQuery($storeIds)
                ->join('listing_item_product_images as lipi', 'lipi.listing_item_id', '=', 'li.id')
                ->whereNull('lipi.path')
                ->whereNotNull('lipi.reference_id')
                ->limit(1000)
                ->get();

            $missingRows = $this->listingItemsQuery($storeIds)
                ->join('product_images as pi', 'pi.product_id', '=', 'sp.product_id')
                ->where('mmp.updated_at', '>=', now()->subDays($this->days))
                ->whereExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('generated_product_image as gpi')
                        ->whereColumn('gpi.product_image_id', 'pi.id');
                })
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('listing_item_product_images as existing')
                        ->whereColumn('existing.listing_item_id', 'li.id')
                        ->whereColumn('existing.product_image_id', 'pi.id');
                })
                ->limit(1000)
                ->get();

            $rows = $emptyPaths->concat($missingRows)->unique('listing_item_id');

            foreach ($rows as $row) {
                SyncShopifyMediaPathsJob::dispatch($row->listing_item_id, $row->store_id, $row->marketplace_product_id);
            }

            Log::info('SyncShopifyMissingMediaPathsJob: queued ' . count($rows) . ' listing items');

            $this->updateTrackingRecord([
                'status' => 'completed',
                'output' => 'Queued ' . count($rows) . ' listing items',
                'finished_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->updateTrackingRecord([
                'status' => 'failed',
                'output' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            CriticalErrorService::report('Shopify Missing Media Paths Job Failed', [
                'marketplace' => 'Shopify',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine(),
                'method' => __METHOD__,
            ]);
        }
    }

    /**
     * Listing items of products already on Shopify, for active Shopify stores.
     */
    private function listingItemsQuery(?array $storeIds): Builder
    {
        return DB::table('listing_item as li')
            ->join('store_product as sp', 'sp.id', '=', 'li.store_product_id')
            ->join('store', 'store.id', '=', 'sp.store_id')
            ->join('store_type', 'store_type.id', '=', 'store.store_type_id')
            ->join('manage_marketplace_products as mmp', function ($join) {
                $join->on('mmp.product_id', '=', 'sp.product_id')
                    ->on('mmp.store_id', '=', 'sp.store_id')
                    ->where('mmp.upload_status', 'success');
            })
            ->where('store_type.code', 'shopify')
            ->where('store.store_status', '<>', 0)
            ->whereNotNull('mmp.marketplace_product_id')
            ->when(!empty($storeIds), function ($query) use ($storeIds) {
                $query->whereIn('sp.store_id', $storeIds);
            })
            ->select('li.id as listing_item_id', 'sp.store_id', 'mmp.marketplace_product_id')
            ->distinct();
    }
}
