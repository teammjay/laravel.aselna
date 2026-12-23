<?php

namespace App\Jobs\Shopify;

use App\Models\ListingItem;
use App\Models\ListingItemProductImage;
use App\Models\Store;
use App\Services\Auth\ShopifyAuthService;
use App\Services\CriticalErrorService;
use App\Utils\ShopifyImageUtility;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Shopify processes product media asynchronously: right after productSet / productUpdate
 * the media nodes come back without preview.image.url, so listing_item_product_images.path
 * is stored as null, or the media is not in the response at all and no row is stored. This job
 * re-reads the product media later, adds the missing rows and fills in the missing paths,
 * re-queuing itself while Shopify is still processing.
 */
class SyncShopifyMediaPathsJob implements ShouldQueue
{
    use Queueable;

    public $tries = 6;
    public $timeout = 300;

    // Seconds to wait before re-checking media that Shopify is still processing.
    private const RETRY_DELAYS = [60, 120, 300, 600, 900];

    public function __construct(
        public string $listingItemId,
        public string $storeId,
        public string $marketplaceProductId
    ) {
    }

    public function handle(): void
    {
        $store = Store::find($this->storeId);
        if (!$store) {
            return;
        }

        $listingItem = ListingItem::with('storeProduct')->find($this->listingItemId);
        if (!$listingItem) {
            return;
        }

        $rows = ListingItemProductImage::where('listing_item_id', $this->listingItemId)->get();
        $missingPaths = $rows->whereNull('path')->whereNotNull('reference_id')->keyBy('reference_id');

        // Images this store pushes for the product that have no row yet.
        // The worker is long-lived; alternates may have changed since the last run.
        ShopifyImageUtility::flushCache();
        $missingRows = ShopifyImageUtility::generatedImagesFor($store, $listingItem->storeProduct?->product_id)
            ->keyBy('product_image_id')
            ->except($rows->pluck('product_image_id')->filter()->all());

        if ($missingPaths->isEmpty() && $missingRows->isEmpty()) {
            return;
        }

        $nodes = $this->fetchMediaNodes($store);

        if ($nodes === null) {
            Log::warning('SyncShopifyMediaPathsJob: could not fetch media for product ' . $this->marketplaceProductId);
            $this->retryLater();
            return;
        }

        $pending = 0;
        foreach ($nodes as $node) {
            if (($node['mediaContentType'] ?? null) != 'IMAGE' || !isset($node['id'])) {
                continue;
            }

            $referenceId = str_replace('gid://shopify/MediaImage/', '', $node['id']);
            // The alt of pushed media is the product image id.
            $productImageId = $node['alt'] ?? '';
            $image = $missingPaths->get($referenceId);
            $generatedImage = $image ? null : $missingRows->get($productImageId);
            if (!$image && !$generatedImage) {
                continue;
            }

            $url = $node['preview']['image']['url'] ?? null;
            $status = $node['preview']['status'] ?? null;

            if (empty($url) && $status == 'FAILED') {
                $missingRows->forget($productImageId);
                CriticalErrorService::report('Shopify media processing failed', [
                    'marketplace' => 'Shopify',
                    'store' => $store->name,
                    'product' => $this->marketplaceProductId,
                    'media' => $node['id'],
                    'method' => __METHOD__,
                ]);
                continue;
            }

            if ($generatedImage) {
                // Saved even while Shopify is still processing, so the media id is not lost.
                ListingItemProductImage::create([
                    'listing_item_id' => $this->listingItemId,
                    'product_image_id' => $generatedImage->product_image_id,
                    'alt_product_image_id' => $generatedImage->alt_product_image_id,
                    'main_image' => $generatedImage->main_image,
                    'image_file_system_id' => $generatedImage->image_file_system_id,
                    'reference_id' => $referenceId,
                    'path' => $url ?: null,
                ]);
                $missingRows->forget($productImageId);
            } elseif (!empty($url)) {
                $image->update(['path' => $url]);
            }

            if (empty($url)) {
                $pending++;
            }
        }

        // Whatever is left in $missingRows is not on the Shopify product yet.
        $pending += $missingRows->count();

        if ($pending > 0) {
            Log::info('SyncShopifyMediaPathsJob: ' . $pending . ' media still processing for product ' . $this->marketplaceProductId);
            $this->retryLater();
        }
    }

    /**
     * The product's media nodes on Shopify, or null when the request failed.
     */
    protected function fetchMediaNodes(Store $store): ?array
    {
        $response = ShopifyAuthService::forStore($store)->getProductImages($this->marketplaceProductId);

        return $response['data']['product']['media']['nodes'] ?? null;
    }

    private function retryLater(): void
    {
        // Leave the last attempt alone; SyncShopifyMissingMediaPathsJob picks up anything left over.
        if ($this->attempts() >= $this->tries) {
            return;
        }
        $delay = self::RETRY_DELAYS[min($this->attempts(), count(self::RETRY_DELAYS)) - 1];
        $this->release($delay);
    }
}
