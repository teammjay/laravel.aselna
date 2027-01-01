<?php

namespace App\Jobs;

use App\Constants\FeedFilePrefix;
use App\Constants\FeedStatus;
use App\Constants\ListingStatus;
use App\Constants\WebStorePageType;
use App\Exceptions\UpcNotAvailableException;
use App\Helpers\ErrorLogger;
use App\Models\Device;
use App\Models\DeviceRating;
use App\Models\Feed;
use App\Models\GenerateProductImage;
use App\Models\GoodUpc;
use App\Models\ListingItem;
use App\Models\ListingItemDetail;
use App\Models\ListingItemProductImage;
use App\Models\ProductImages;
use App\Models\ProductKeyFeatures;
use App\Models\ProductSpecification;
use App\Models\ProductTitleKeyword;
use App\Models\ProductType;
use App\Models\ProductTypeStoreTypeCATLink;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\StoreDeviceType;
use App\Models\StoreNavigationPage;
use App\Models\StoreProduct;
use App\Models\StoreType;
use App\Models\StoreTypeListing;
use App\Models\StoreTypeManufaturerLink;
use App\Models\UPCCodes;
use App\Services\CriticalErrorService;
use App\Utils\FileUtility;
use App\Utils\ProductSkuUtility;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Jobs\Concerns\TrackableJob;
use App\Jobs\Shopify\SyncShopifyDeviceSkuMetafieldsJob;

class ProcessFeedGenerationJob implements ShouldQueue
{
    use Dispatchable, TrackableJob {
        TrackableJob::withChain insteadof Dispatchable;
        Dispatchable::withChain as dispatchableWithChain;
    }

    public $timeout = 30000; // Set a timeout for the job

    protected $feed_id;
    protected $data;
    protected $store_id;

    private $file_name = 'feed.csv';
    protected $compatibleDeviceTypes;
    // per run lookups, filled once instead of being queried for every feed row
    private $devicePageUrls = null;
    private $excludedSkus = null;
    private $productCategoryCodes = [];
    private $productTypes = [];
    private $manufacturerNames = [];
    private $storeDetail;
    private $store_type_detail;
    private $current_file_index;
    private $feedPart;
    private $directory;
    private $fileNameBase;
    private $fileExtension;
    /**
     * @var array|string[]
     */
    private $columns;
    /**
     * @var false|resource
     */
    private $fileHandle;
    private $max_file_size;
    private $category_store_type_detail;
    private $rowsInCurrentFile = 0;
    // number of files oydera split the shopping feed into when the store sets none (CeaAutoListingServiceBean default)
    private const OYDERA_DEFAULT_FILE_COUNT = 6;
    // number of files the meta feed is split into when the store sets none. UZID's catalog (~1.5 GB,
    // 1,815 products) hashed into 40 files gives a largest file of ~58 MB, room to grow under the cap.
    private const META_DEFAULT_FILE_COUNT = 40;
    // Meta refuses feed files over 100 MB
    private const META_MAX_FILE_SIZE = 98 * 1024 * 1024;
    // public/ relative folder the part files go to, one sub folder per store
    private $feedFolder = 'feeds/google-shopping';

    /**
     * Create a new job instance.
     */
    public function __construct($requestdata, $feed_id)
    {
        $this->data = $requestdata;
        $this->feed_id = $feed_id;
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        try {

            $feed_type = $this->data['feed_type'];
            $this->updateTrackingRecord(['status' => 'processing', 'started_at' => now(), 'tags' => ucfirst(strtolower($feed_type)) . ' Feed Generation']);
            $this->store_id = $store_id = $this->data['store_id'];
            $fileType = $this->data['fileType'];
            $this->storeDetail = Store::with('storeType')->where('id', $store_id)->first();
            $fileSystem = $this->storeDetail->fileSystem;
            $this->store_type_detail = StoreType::getStoreTypeDetailById($store_id);
            $this->category_store_type_detail = StoreType::where('code', 'googleShopping')->first();

            // Google takes feed files up to 4 GB. The cap is kept that high because every product has
            // a fixed file (see getOyderaOrderedStoreProducts): splitting a file on size would shift
            // all later products into the next file number.
            // Meta's 100 MB limit is handled per product in writeMetaFeedFiles, so it keeps this cap too.
            $this->max_file_size = 4000 * 1024 * 1024;

            if (env('APP_ENV') == 'local' || env('APP_ENV') == 'development') {
//                $this->max_file_size = 1 * 1024 * 1024; // 1 MB for local testing
            }

            $this->compatibleDeviceTypes = StoreDeviceType::where('store_id', $store_id)
                ->where('purpose', 'feed')->pluck('device_type_id')->toArray();
            Log::info('Sql for Compatible Device Types: ' . StoreDeviceType::where('store_id', $store_id)->where('purpose', 'feed')->toRawSQL());
            Log::info('Compatible Device Types for Feed: ' . json_encode($this->compatibleDeviceTypes));


            if ($this->feed_id == '') {
                Log::error('Feed ID is missing. Cannot proceed with feed generation.');
                return;
            }
            $feedDetail = Feed::findOrFail($this->feed_id);
            Log::info('Feed detail: ' . json_encode($feedDetail));

            $productTypes = ProductType::select('id')->where('code', 'ceabundle')->get()->toArray();
            $ceaProductTypes = [];
            $ceaParentTypes = ProductType::select('id')->where('code', 'cea')->get()->pluck('id')->toArray();

            // Get immediate children
            $ceaChildrenTypes = ProductType::select('id')->whereIn('parent_id', $ceaParentTypes)->get()->pluck('id')->toArray();
            $ceaProductTypes = array_merge($ceaProductTypes, $ceaParentTypes, $ceaChildrenTypes);

            // Get descendants recursively
            $nextLevelParents = $ceaChildrenTypes;
            foreach ($nextLevelParents as $parentId) {
                $children = ProductType::select('id')->where('parent_id', $parentId)->get()->pluck('id')->toArray();
                if (!empty($children)) {
                    $ceaProductTypes = array_merge($ceaProductTypes, $children);
                }
            }

            $query = StoreProduct::with('product', 'product.size', 'StoreTypeCategory', 'product.condition', 'product.Manufacturer', 'product.images', 'product.productType', 'product.interfaces', 'product.interfaces.interfaces', 'product.color');
            //$query = Catalog::with('StoreProduct', 'images', 'productType', 'interfaces.interfaces', 'pinterface.interfaces','condition','Manufacturer')->where('products.product_status', 1);

            $query->select('store_product.*');

            if ($this->data['store_id']) {
                $query->where('store_product.store_id', $store_id);
            }

            $query->leftJoin('products', 'store_product.product_id', '=', 'products.product_id');
//            $query->where('products.oem_generic', 2);
            $query->whereNotIn('products.product_type', $productTypes);
            $query->whereIn('products.product_type', $ceaProductTypes);
            $query->whereNull('products.parent_id');
            $query->where('product_status', '=', 'active');
            $query->where('store_product.active', 1);

            // !empty(): a saved template stores an unused filter as [], and [] != '' is true, which
            // filtered on an empty list and gave a feed with no products.
            if (!empty($this->data['product_code'])) {

                $query->whereIn('products.product_sku', $this->data['product_code']);
            }

            if (!empty($this->data['device'])) {
                if (empty($this->data['interface'])) {
                    $query->leftJoin('product_interface', 'product_interface.product_id', '=', 'store_product.product_id');
                }
                $query->leftJoin('device_interface', 'device_interface.interface_id', '=', 'product_interface.interface_id');
                $query->whereIn('device_interface.device_id', $this->data['device']);
            }

            if (!empty($this->data['excluded_product_code'])) {
                $query->whereNotIn('products.product_sku', $this->data['excluded_product_code']);
            }

            switch (strtolower($feed_type)) {
                case 'google':
                    $this->columns = ['id', 'title', 'description', 'google product category', 'product type', 'link', 'image link', 'condition', 'availability', 'price', 'gtin', 'brand', 'mpn', 'item group id', 'gender', 'age group', 'color', 'size', 'shipping', 'additional_image_link', 'inventory', 'return_policy_info', 'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4', 'product_detail'];
                    break;
                case 'microsoft':
                    $this->columns = ['id', 'title', 'description', 'product_category', 'product_type', 'link', 'image link', 'condition', 'availability', 'price', 'gtin', 'brand', 'mpn', 'item_group_id', 'gender', 'age_group', 'color', 'size', 'shipping', 'additional_image_link', 'inventory', 'return_policy_info', 'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4', 'product_detail'];
                    break;
                case 'meta':
                    // Columns of Meta's catalog template (docs/catalog_products.csv), followed by the
                    // optional Meta fields we also fill for Google.
                    $this->columns = ['id', 'title', 'description', 'availability', 'condition', 'link', 'image_link', 'brand', 'price', 'google_product_category', 'fb_product_category', 'quantity_to_sell_on_facebook', 'sale_price', 'sale_price_effective_date', 'item_group_id', 'gender', 'color', 'size', 'age_group', 'material', 'pattern', 'shipping', 'shipping_weight', 'offer_disclaimer', 'offer_disclaimer_url', 'video[0].url', 'video[0].tag[0]', 'gtin', 'product_tags[0]', 'product_tags[1]', 'style[0]', 'additional_image_link', 'product_type', 'mpn', 'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4'];
                    $this->feedFolder = 'feeds/meta';
                    break;
            }

            $this->current_file_index = 1;
            $this->directory = public_path($this->feedFolder . '/' . $this->store_id);
            // ensure directory exists
            FileUtility::createDirectoryIfNotExists($this->directory);
            // feed_product / feed_device when the dashboard picked one, so this run only replaces those parts
            if (FeedFilePrefix::isValid($this->data['filePrefix'] ?? null)) {
                $this->file_name = $this->data['filePrefix'] . '.' . pathinfo($this->file_name, PATHINFO_EXTENSION);
            }
            $this->fileNameBase = pathinfo($this->file_name, PATHINFO_FILENAME);
            $this->fileExtension = pathinfo($this->file_name, PATHINFO_EXTENSION);

            $this->clearPreviousFeedFiles();

            $this->fileHandle = fopen($this->getFilePath($this->current_file_index), 'w');
            fputcsv($this->fileHandle, $this->columns);

            $this->feedPart = [
                'part_number' => $this->current_file_index,
                'file_name' => $this->getPartFilename($this->current_file_index),
                'path' => $this->getPartPath($this->current_file_index)
            ];

            if (env('APP_ENV') == 'local' || env('APP_ENV') == 'development') {
                Log::info('Feed generation query: ' . $query->toRawSql());
            }

            if (strtolower($feed_type) == 'meta') {
                fclose($this->fileHandle);
                $this->writeMetaFeedFiles($feed_type, $query, $feedDetail);

                $feedDetail->update([
                    'status' => FeedStatus::PROCESSED,
                ]);

                $this->updateTrackingRecord([
                    'status' => 'completed',
                    'finished_at' => now()
                ]);

                $this->dispatchDeviceSkuMetafieldSync();

                return;
            }

            $orderedProducts = $this->getOyderaOrderedStoreProducts($query);
            Log::info('Products in feed: ' . count($orderedProducts));

            // Same order and split as oydera's CeaAutoListingServiceBean: products grouped by file
            // number, and a new file is started when the file number changes. The check runs after
            // the product's rows are written, so as in oydera the first product of a file number
            // ends up in the previous file.
            $prevFileNumber = null;
            foreach (array_chunk($orderedProducts, 10) as $chunk) {
                $products = (clone $query)->whereIn('store_product.id', array_column($chunk, 'id'))->get()->keyBy('id');
                Log::info('Processing chunk of products, count: ' . $products->count());

                foreach ($chunk as $entry) {
                    $product = $products->get($entry['id']);
                    if (!$product) {
                        continue;
                    }

                    $this->addProductsToFeed($feed_type, new EloquentCollection([$product]), $feedDetail);

                    // rowsInCurrentFile: the size cap may have just opened a new part, don't leave it empty
                    if ($prevFileNumber !== null && $entry['file_number'] !== $prevFileNumber && $this->rowsInCurrentFile > 0) {
                        $this->startNextFeedFile($feedDetail);
                    }
                    $prevFileNumber = $entry['file_number'];
                }
            }

            fclose($this->fileHandle);

            // oydera wrote no file for a last part with no rows. The first part is kept even when
            // empty so a feed always has one part.
            if ($this->rowsInCurrentFile == 0 && $this->current_file_index > 1) {
                @unlink($this->getFilePath($this->current_file_index));
            } else {
                $feedDetail->parts()->create([
                    'part_number' => $this->feedPart['part_number'],
                    'file_name' => $this->feedPart['file_name'],
                    'path' => $this->feedPart['path']
                ]);
            }

            $feedDetail->update([
                'status' => FeedStatus::PROCESSED,
            ]);

            $this->updateTrackingRecord([
                'status' => 'completed',
                'finished_at' => now()
            ]);

            $this->dispatchDeviceSkuMetafieldSync();

        } catch (\Throwable $e) {

            $this->updateTrackingRecord([
                'status' => 'failed',
                'output' => $e->getMessage(),
                'finished_at' => now()
            ]);

            // Without this the feed stays on Processing forever after a crash. Running out of UPCs
            // is a deliberate stop, so that feed is marked Failed.
            if ($this->feed_id) {
                Feed::where('id', $this->feed_id)->update([
                    'status' => $e instanceof UpcNotAvailableException ? FeedStatus::FAILED : FeedStatus::ERROR,
                ]);
            }

            if (is_resource($this->fileHandle)) {
                fclose($this->fileHandle);
            }

            // Not a crash: the store ran out of UPCs. Log it once, in words the client can act on,
            // against the store so it shows up under that store on the error log page.
            if ($e instanceof UpcNotAvailableException) {
                ErrorLogger::logMessage($e->getMessage(), __METHOD__, $this->store_id);
                Log::error('Feed ' . $this->feed_id . ' stopped at listing item detail ' . $e->listingItemDetailId . ': ' . $e->getMessage());

                return;
            }

            \App\Helpers\ErrorLogger::log($e, __METHOD__);

            CriticalErrorService::report('Error processing feed generation', [
                'marketplace' => $this->storeDetail->storeType->name ?? '',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ], ['store_id' => $this->store_id]);

            Log::error('Error processing feed generation: ' . $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine());
        }
    }

    public function failed(\Throwable $exception)
    {
        Log::error('Feed generation job failed: ' . $exception->getMessage());

        if ($this->feed_id) {
            Feed::where('id', $this->feed_id)->update(['status' => FeedStatus::FAILED]);
        }

        $this->updateTrackingRecord([
            'status' => 'failed',
            'output' => $exception->getMessage(),
            'finished_at' => now(),
        ]);
    }

    /**
     * The feed may have created detail rows (new combination SKUs), so push the Shopify products'
     * device SKU metafields. Runs after the feed is marked done and never fails it. Only for the
     * Shopify stores in services.shopify.device_sku_feed_store_ids (NevaWireless for now).
     */
    private function dispatchDeviceSkuMetafieldSync(): void
    {
        try {
            if (strtolower($this->storeDetail->storeType->code ?? '') !== 'shopify'
                || !SyncShopifyDeviceSkuMetafieldsJob::shouldRunAfterFeed($this->store_id)) {
                return;
            }

            SyncShopifyDeviceSkuMetafieldsJob::dispatch($this->store_id);
        } catch (\Throwable $e) {
            Log::error('Could not dispatch SyncShopifyDeviceSkuMetafieldsJob for store ' . $this->store_id . ': ' . $e->getMessage());
        }
    }

    private function insertListingItemDetail($product_code, $listitem, $device)
    {
        if ($this->storeDetail->sku_generation_type) {
            switch ($this->storeDetail->sku_generation_type) {
                case 1:
                    $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_code, 6);
                    break;
                case 2:
                    $sku = StoreTypeListing::generateUniqueAlphabeticSku('', 6);
                    break;
                case 3:
                    $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_code, 6);
                    break;
                case 4:
                    $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_code, 6);
                    break;
                case ProductSkuUtility::TYPE_PRODUCT_CODE:
                case 'default':
                    $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_code, 6);
                    break;
            }
        } else {
            $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_code, 6);
        }

        $created_by = auth()->user()->name ?? 'admin';

        $itemDetail = array(
            'sku' => $sku,
            'title' => $listitem->title,
            // Left empty when none are left; the caller then stops the feed with UpcNotAvailableException.
            'upc' => $this->claimUnusedUpc() ?? '',
            'device_id' => $device->id,
            'listing_item_id' => $listitem->id,
            'device_carrier_id' => null,
            //'store_sku' => $this->store_id,
            'created_by' => $created_by
        );

        $newlistingItem = ListingItemDetail::create($itemDetail);

        return $newlistingItem;
    }

    /**
     * Claim the next unused UPC and mark it as used. Stores on the UPC pool (upc_usage_type 2,
     * "Upcpool") draw from good_upc; every other store draws from its own upc_codes.
     * Returns null when no UPC is available.
     *
     * The claim is an update that only matches while the code is still unused, so two jobs can't
     * take the same code and no rows stay locked while searching. A code that is already on a
     * listing item detail (its is_used flag was never set) stays marked used and the next is tried.
     */
    private function claimUnusedUpc(): ?string
    {
        $usesUpcPool = (int) $this->storeDetail->upc_usage_type === 2;

        while (true) {
            if ($usesUpcPool) {
                $upc = GoodUpc::where('is_used', 0)->where('upc', '!=', '')->orderBy('upc', 'asc')->value('upc');
                if ($upc === null) {
                    return null;
                }
                // good_upc has no id or timestamp columns, so the update can't go through the model
                $claimed = DB::table('good_upc')->where('upc', $upc)->where('is_used', 0)->update(['is_used' => 1]);
            } else {
                $upcCode = UPCCodes::where('store', $this->store_id)
                    ->where('is_used', 0)
                    ->where('upc_code', '!=', '')
                    ->orderBy('sequence_id', 'asc')
                    ->first(['id', 'upc_code']);
                if (!$upcCode) {
                    return null;
                }
                $upc = $upcCode->upc_code;
                $claimed = UPCCodes::where('id', $upcCode->id)->where('is_used', 0)->update(['is_used' => 1]);
            }

            // 0 rows updated means another job claimed it first
            if ($claimed && !ListingItemDetail::where('upc', $upc)->exists()) {
                return $upc;
            }
        }
    }

    private function generateProductDetail($product_id, $store_type_id)
    {

        $productSpecification = ProductSpecification::where('product_id', $product_id)->where('store_type_id', $store_type_id)->orderBy('name', 'asc')->get();
        $section = 'General';
        $kvSep = ':';
        $pairSep = ',';
        $parts = [];
        foreach ($productSpecification as $specification) {

            $section = trim((string)$section);
            $key = trim((string)$specification->name);
            $value = ucfirst(trim((string)$specification->calculated_value()));

            // if value contains , replace with -
            if (strpos($value, ',') !== false) {
                $value = str_replace(',', ' - ', $value);
            }

            if ($section === '' || $key === '' || $value === '') {
                continue;
            }

            $parts[] = "{$section}{$kvSep}{$key}{$kvSep}{$value}";
        }

        return implode($pairSep, $parts);
    }


    /**
     * Listing item detail SKUs left out of the feed, as a lowercase lookup set.
     */
    private function getExcludedSkus(): array
    {
        if ($this->excludedSkus === null) {
            $this->excludedSkus = [];
            foreach ((array) ($this->data['excluded_sku'] ?? []) as $sku) {
                $sku = strtolower(trim((string) $sku));
                if ($sku !== '') {
                    $this->excludedSkus[$sku] = true;
                }
            }
        }

        return $this->excludedSkus;
    }

    private function getCompatibleDevices($product_id, $devices)
    {
        $excludedDevices = $this->data['excluded_device'] ?? [];
        $excludedRating = $this->data['excluded_ratings'] ?? [];
        $includedRatings = $this->data['included_ratings'] ?? [];

        $query = Device::select('device.*', 'product_interface.product_id')->with('brand', 'rating')->with('deviceType', 'deviceSeries');
        $query->leftJoin('device_interface', 'device_interface.device_id', '=', 'device.id');
        $query->leftJoin('product_interface', 'product_interface.interface_id', '=', 'device_interface.interface_id');
        $query->leftJoin('brands', 'brands.id', '=', 'device.brand_id');

        $query->where('product_interface.product_id', $product_id);

        if ($devices) {
            $query->whereIn('device.id', $devices);
        }

        if (!empty($excludedDevices)) {
            $query->whereNotIn('device.id', $excludedDevices);
        }

        if (isset($this->compatibleDeviceTypes)) {
            $query->whereIn('device_type_id', $this->compatibleDeviceTypes);
        }

        $query->where('device.status', 'active');

        // Only devices that have a device page in this store.
        $query->whereExists(function ($pageQuery) {
            $pageQuery->select(DB::raw(1))
                ->from('store_navigation_page')
                ->whereColumn('store_navigation_page.device_id', 'device.id')
                ->where('store_navigation_page.store_id', $this->store_id)
                ->where('store_navigation_page.page_type', WebStorePageType::DEVICE);
        });

        // An unrated device has rating_id NULL, and both IN and NOT IN evaluate to
        // NULL for it, so it fails either test. Let it through explicitly.
        // Each rating filter applies only when its list is non-empty.
        if (!empty($excludedRating) || !empty($includedRatings)) {
            $query->where(function ($subQuery) use ($excludedRating, $includedRatings) {
                $subQuery->whereNull('device.rating_id')
                    ->orWhere(function ($rated) use ($excludedRating, $includedRatings) {
                        if (!empty($excludedRating)) {
                            $rated->whereNotIn('device.rating_id', $excludedRating);
                        }
                        if (!empty($includedRatings)) {
                            $rated->whereIn('device.rating_id', $includedRatings);
                        }
                    });
            });
        }

        $query->orderBy('brands.name', 'asc');
        $query->orderBy('device.name', 'asc');


        $devices = $query->get();

        return $devices;
    }

    /**
     * url_path of the store's device page for a device, the first one when there are several.
     */
    private function getDevicePageUrl($deviceId): ?string
    {
        if ($this->devicePageUrls === null) {
            $this->devicePageUrls = [];
            $pages = StoreNavigationPage::where('store_id', $this->store_id)
                ->where('page_type', WebStorePageType::DEVICE)
                ->orderBy('id')
                ->toBase()
                ->get(['device_id', 'url_path']);
            foreach ($pages as $page) {
                if (!array_key_exists($page->device_id, $this->devicePageUrls)) {
                    $this->devicePageUrls[$page->device_id] = $page->url_path;
                }
            }
        }

        return $this->devicePageUrls[$deviceId] ?? null;
    }

    private function getProductTypeWithParents($id)
    {
        if (!array_key_exists($id, $this->productTypes)) {
            $this->productTypes[$id] = ProductType::with('parent')->where('id', $id)->first();
        }

        return $this->productTypes[$id];
    }

    private function getCategoryPath($category)
    {
        $path = [];
        while ($category) {
            $path[] = $category->name;
            $category = $category->parent;
        }
        return implode(' > ', array_reverse($path));
    }

    /**
     * Main product type = the category directly below the root of the type tree.
     * e.g. Consumer Electronics Accessories > Armbands > Armband  =>  Armbands
     */
    private function getMainProductTypeName($category)
    {
        if (!$category) return '';
        $path = [];
        while ($category) {
            $path[] = $category->name;
            $category = $category->parent;
        }
        $path = array_reverse($path);
        return $path[1] ?? $path[0];
    }

    /**
     * Sub category = the category directly below the main product type.
     * e.g. Consumer Electronics Accessories > Armbands > Armband  =>  Armband
     * Empty when the product type sits at the main level or above.
     */
    private function getSubProductTypeName($category)
    {
        if (!$category) return '';
        $path = [];
        while ($category) {
            $path[] = $category->name;
            $category = $category->parent;
        }
        $path = array_reverse($path);
        return $path[2] ?? '';
    }

    /**
     * Stores whose feed sends the product's sub category in custom_label_2. Spaces are ignored,
     * the Google store is named "Accessory Choice".
     */
    private function usesSubCategoryLabel(): bool
    {
        return \Illuminate\Support\Str::contains(
            str_replace(' ', '', strtolower($this->storeDetail->name ?? '')),
            ['odemobile', 'accessorychoice', 'uzid']
        );
    }

    /**
     * Shipping column value, from the store settings: free when the price is above "Free shipping
     * amount", otherwise "Default shipping amount" (4.99 when that is empty). An empty or 0 free
     * shipping amount means there is no free shipping threshold.
     */
    private function getShippingValue($price): string
    {
        $amount = (float) ($this->storeDetail->default_shipping_amount ?? 4.99);
        $freeAbove = round((float) $this->storeDetail->free_shipping_amount, 2);

        if ($freeAbove > 0 && is_numeric($price) && round((float) $price, 2) > $freeAbove) {
            $amount = 0;
        }

        return 'US::Standard:' . number_format($amount, 2, '.', '') . ' USD';
    }

    private function isNevaWirelessStore()
    {
        return str_contains(strtolower($this->storeDetail->name ?? ''), 'nevawireless')
            || str_contains(strtolower($this->storeDetail->store_url ?? ''), 'nevawireless');
    }

    /**
     * Price bucket in steps of 5: 32.99 -> "Above 30", anything from 50 up -> "Above 50",
     * under 5 -> "Under 5". Empty when there is no usable price.
     */
    private function getPriceRangeLabel($price)
    {
        if (!is_numeric($price)) {
            return '';
        }

        $price = (float) $price;
        if ($price < 5) {
            return 'Under 5';
        }

        return 'Above ' . min(50, (int) (floor($price / 5) * 5));
    }

    /**
     * Stores whose feed titles get the device appended in place of the comma
     * ("Case, Holster - NW1" => "Case for Samsung Galaxy S24 - Holster - NW1") instead of
     * starting with the device name (the OdeMobile / UZID style). Matched on name as well as
     * store_url, since store_url is not filled in on every store row.
     */
    private function isAppendDeviceTitleStore(): bool
    {
        foreach (['accessorychoice', 'accessorywiz', 'aselna', 'neva'] as $needle) {
            if (str_contains(strtolower($this->storeDetail->store_url ?? ''), $needle)
                || str_contains(strtolower($this->storeDetail->name ?? ''), $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Puts the device into a feed title, in the store's style.
     */
    private function addDeviceToFeedTitle(string $title, $device, $deviceType): string
    {
        $deviceName = $device->brand->name . ' ' . $device->name;

        if ($this->isAppendDeviceTitleStore()) {
            if (str_contains($title, ',')) {
                return str_replace(',', ' for ' . $deviceName . ' -', $title);
            }

            // No comma to replace (title saved without one, or the space joined keyword
            // fallback): put the device before the " - <short code><sku>" suffix, or at the end.
            if (preg_match('/^(.*\S)(\s+-\s+\S+)$/s', $title, $m)) {
                return $m[1] . ' for ' . $deviceName . $m[2];
            }
            return trim($title) . ' for ' . $deviceName;
        }

        if ($deviceType->code != 1 && $deviceType->code != 2) {
            return $deviceName . ' Compatible ' . $title;
        }
        return $deviceName . ' - ' . $title;
    }

    public function generateProductImages($productData, $store)
    {
        //Log::info('Filesystem : ' . json_encode($store->fileSystem));
        ProductImages::where('product_id', $productData->product_id)
            ->chunk(100, function ($productImages) use ($store, $productData) {
                if (!isset($store->fileSystem)) return;
                foreach ($productImages as $productImage) {
                    $Image = $productImage->imageObj;
                    $path = '/store-images/' . $store->id . '/' . $productImage->id . '.jpg';

                    $imageData = [
                        'product_id' => $productData->product_id,
                        'product_image_id' => $productImage->id,
                        'alt_product_image_id' => null,
                        'image_file_system_id' => $Image->id,
                        'path' => $path,
                        'reference_id' => '',
                    ];

                    Log::info("Main Image :: " . json_encode($productImage));

                    if ($productImage->main_image == 1) {
                        $imageData['main_image'] = 1;
                    }
                    $this->uploadImage($store, $Image, $path);

                    GenerateProductImage::updateOrCreate([
                        'product_image_id' => $productImage->id,
                    ], $imageData);
                }
            });
    }

    public function uploadImage($store, $Image, $path)
    {
        $storeFileSystem = $store->fileSystem;
        Log::info("File system :: " . json_encode($storeFileSystem));
        $host = $storeFileSystem->host;
        $port = $storeFileSystem->port ?? 21;
        $loginId = $storeFileSystem->login_id;
        $password = $storeFileSystem->password;
        $rootPath = $storeFileSystem->root_path;
        $localFilePath = storage_path('app/public/' . $Image->location . $Image->name);

        $ftpConn = \ftp_connect($host, $port);
        if (!$ftpConn) {
            Log::info("Could not connect to FTP server: $host");
        }

        $login = \ftp_login($ftpConn, $loginId, $password);
        if (!$login) {
            ftp_close($ftpConn);
            Log::info("Could not login to FTP server with provided credentials.");
        }

        \ftp_pasv($ftpConn, true);

        $remoteFilePath = $rootPath . $path;
        Log::info("Remote Path :: " . $remoteFilePath);

        $this->createFtpDirectory($ftpConn, dirname($remoteFilePath));

        //Upload the file
        if (ftp_put($ftpConn, $remoteFilePath, $localFilePath, FTP_BINARY)) {
            echo "File uploaded successfully to $remoteFilePath";
        } else {
            echo "Error uploading file.";
        }

        // Close FTP connection
        ftp_close($ftpConn);
    }

    public function createFtpDirectory($ftpConn, $dirPath)
    {
        $parts = explode('/', $dirPath);
        $currentDir = '';

        foreach ($parts as $part) {
            if (empty($part)) continue;
            $currentDir .= "/$part";

            if (!@ftp_chdir($ftpConn, $currentDir)) { // Check if directory exists
                ftp_mkdir($ftpConn, $currentDir); // Create directory if it does not exist
            }
        }
    }

    public function getFilePath($index)
    {
        return $this->directory . '/' . $this->fileNameBase . "_{$index}." . $this->fileExtension;
    }

    /**
     * Remove the part files of the previous run for this store. A run that ends up with fewer parts
     * than the last one only overwrites the parts it writes, so without this the leftover parts
     * (feed_4.csv .. feed_7.csv after a 7 part run followed by a 3 part one) stay on disk and keep
     * being served.
     */
    private function clearPreviousFeedFiles(): void
    {
        // Numbered parts of this prefix only: feed_1.csv, feed_12.csv. Anything else named like a part,
        // such as feed_1_asl.csv, a backup copy, or feed_product_1.csv when this run is "feed", is left alone.
        $partPattern = '/^' . preg_quote($this->fileNameBase, '/') . '_\d+\.' . preg_quote($this->fileExtension, '/') . '$/';

        $removed = 0;

        foreach (glob($this->directory . '/' . $this->fileNameBase . '_*.' . $this->fileExtension) ?: [] as $oldFile) {
            if (is_file($oldFile) && preg_match($partPattern, basename($oldFile))) {
                @unlink($oldFile);
                $removed++;
            }
        }

        if ($removed > 0) {
            Log::info('Removed ' . $removed . ' feed part file(s) of the previous run from ' . $this->directory);
        }
    }

    /**
     * Close the current part, record it on the feed and continue in the next numbered part.
     */
    private function startNextFeedFile($feedDetail): void
    {
        fclose($this->fileHandle);

        $feedDetail->parts()->create([
            'part_number' => $this->feedPart['part_number'],
            'file_name' => $this->feedPart['file_name'],
            'path' => $this->feedPart['path']
        ]);

        $this->current_file_index++;
        $this->fileHandle = fopen($this->getFilePath($this->current_file_index), 'w');
        fputcsv($this->fileHandle, $this->columns); // Write header to new file
        $this->rowsInCurrentFile = 0;

        $this->feedPart = [
            'part_number' => $this->current_file_index,
            'file_name' => $this->getPartFilename($this->current_file_index),
            'path' => $this->getPartPath($this->current_file_index)
        ];
    }

    /**
     * Meta feed: every product goes to file md5(product code) mod file count + 1, so a product keeps
     * its file from run to run however the rest of the catalog changes. Each file number is always
     * written, empty or not, so the file URLs Meta fetches stay valid.
     *
     * A product is written whole. A product that would push its file past Meta's limit goes to an
     * overflow file numbered after the regular ones, and the overflow is reported so the store's
     * meta feed file count can be raised. Only products of that full file are affected.
     */
    private function writeMetaFeedFiles($feed_type, $query, $feedDetail): void
    {
        $fileCount = $this->isFilteredFeedRun() ? 1 : (int) ($this->storeDetail->meta_feed_file_count ?: self::META_DEFAULT_FILE_COUNT);
        Log::info('Meta feed file count: ' . $fileCount);

        $rows = (clone $query)->toBase()
            ->select(['store_product.id', 'products.product_sku'])
            ->get();

        $byFile = [];
        $seen = [];
        foreach ($rows as $row) {
            // the device join gives a product once per matching device
            if (isset($seen[$row->id])) {
                continue;
            }
            $seen[$row->id] = true;
            $byFile[self::oyderaFileNumber((string) $row->product_sku, $fileCount) + 1][] = [
                'id' => $row->id,
                'sku' => (string) $row->product_sku,
            ];
        }
        Log::info('Products in meta feed: ' . count($seen));

        $overflowHandle = null;
        $overflowIndex = $fileCount;
        $overflowedFiles = [];

        for ($fileNumber = 1; $fileNumber <= $fileCount; $fileNumber++) {
            $fileHandle = $this->openMetaFeedFile($fileNumber, $feedDetail);

            // product code order, so which products overflow does not depend on the database order
            $entries = $byFile[$fileNumber] ?? [];
            usort($entries, fn ($a, $b) => [$a['sku'], $a['id']] <=> [$b['sku'], $b['id']]);

            foreach (array_chunk($entries, 10) as $chunk) {
                $products = (clone $query)->whereIn('store_product.id', array_column($chunk, 'id'))->get()->keyBy('id');

                foreach ($chunk as $entry) {
                    $product = $products->get($entry['id']);
                    if (!$product) {
                        continue;
                    }

                    // write the product to memory first to know its size before choosing the file
                    $buffer = fopen('php://temp', 'w+');
                    $this->fileHandle = $buffer;
                    $this->addProductsToFeed($feed_type, new EloquentCollection([$product]), $feedDetail);
                    $size = ftell($buffer);

                    if (ftell($fileHandle) + $size > self::META_MAX_FILE_SIZE) {
                        $overflowedFiles[$fileNumber] = true;

                        if ($overflowHandle === null || ftell($overflowHandle) + $size > self::META_MAX_FILE_SIZE) {
                            if ($overflowHandle !== null) {
                                fclose($overflowHandle);
                            }
                            $overflowIndex++;
                            $overflowHandle = $this->openMetaFeedFile($overflowIndex, $feedDetail);
                        }
                        $target = $overflowHandle;
                    } else {
                        $target = $fileHandle;
                    }

                    rewind($buffer);
                    stream_copy_to_stream($buffer, $target);
                    fclose($buffer);
                }
            }

            fclose($fileHandle);
        }

        if ($overflowHandle !== null) {
            fclose($overflowHandle);
        }
        $this->fileHandle = null;

        if (!empty($overflowedFiles)) {
            CriticalErrorService::report('Meta feed file over the 98 MB limit, raise the store\'s Meta Feed File Count', [
                'store_id' => $this->store_id,
                'feed_id' => $this->feed_id,
                'reason' => 'meta_feed_file_overflow',
                'method' => __METHOD__,
            ], [
                'meta_feed_file_count' => $fileCount,
                'full_files' => array_keys($overflowedFiles),
                'overflow_files' => range($fileCount + 1, $overflowIndex),
            ]);
        }
    }

    /**
     * Open meta feed part $index with its header and record the part on the feed.
     *
     * @return resource
     */
    private function openMetaFeedFile(int $index, $feedDetail)
    {
        $handle = fopen($this->getFilePath($index), 'w');
        fputcsv($handle, $this->columns);

        $feedDetail->parts()->create([
            'part_number' => $index,
            'file_name' => $this->getPartFilename($index),
            'path' => $this->getPartPath($index)
        ]);

        return $handle;
    }

    /**
     * Store products of the feed in oydera's order: sorted by file number, and within a file number
     * in the order the database returns them (oydera's query had no ORDER BY either).
     *
     * @return array<int, array{id: string, file_number: int}>
     */
    private function getOyderaOrderedStoreProducts($query): array
    {
        // per store, like oydera's scheduled task parameter (UZID ran with 7)
        $fileCount = $this->isFilteredFeedRun() ? 1 : (int) ($this->storeDetail->feed_file_count ?: self::OYDERA_DEFAULT_FILE_COUNT);
        Log::info('Feed file count: ' . $fileCount);

        $rows = (clone $query)->toBase()
            ->select(['store_product.id', 'products.product_sku'])
            ->get();

        $ordered = [];
        foreach ($rows as $row) {
            // the device join gives a product once per matching device
            if (isset($ordered[$row->id])) {
                continue;
            }
            $ordered[$row->id] = [
                'id' => $row->id,
                'file_number' => self::oyderaFileNumber((string) $row->product_sku, $fileCount),
            ];
        }

        $ordered = array_values($ordered);
        // usort is stable since PHP 8, like Java's List.sort, so equal file numbers keep the database order
        usort($ordered, fn ($a, $b) => $a['file_number'] <=> $b['file_number']);

        return $ordered;
    }

    /**
     * oydera's calculateFileNumber: new BigInteger(md5(code)).mod(buckets). The digest is read as a
     * signed 128 bit number and mod always gives a non-negative result.
     */
    public static function oyderaFileNumber(string $code, int $buckets): int
    {
        $digest = md5($code, true);

        // unsigned value of the digest mod buckets, byte by byte
        $mod = 0;
        foreach (str_split($digest) as $byte) {
            $mod = ($mod * 256 + ord($byte)) % $buckets;
        }

        // top bit set: the signed value is unsigned - 2^128
        if (ord($digest[0]) & 0x80) {
            $twoPow128 = 1;
            for ($i = 0; $i < 16; $i++) {
                $twoPow128 = ($twoPow128 * 256) % $buckets;
            }
            $mod = ($mod - $twoPow128 + $buckets) % $buckets;
        }

        return $mod;
    }

    /**
     * A product / device filtered run (feed_product_*, feed_device_*) holds only a few products, so it
     * is written to one file instead of being split by file number. The size caps still apply. The
     * full feed (feed_*) keeps its fixed split, since the file URLs Google and Meta fetch depend on it.
     */
    private function isFilteredFeedRun(): bool
    {
        return $this->fileNameBase !== FeedFilePrefix::FEED;
    }

    private function getPartFilename($index)
    {
        return $this->fileNameBase . "_{$index}." . $this->fileExtension;
    }

    private function getPartPath($index)
    {
        return $this->feedFolder . '/' . $this->store_id . '/' . $this->fileNameBase . "_{$index}." . $this->fileExtension;
    }

    /**
     * @param mixed $feed_type
     * @param \Illuminate\Database\Eloquent\Collection $products
     * @param $feedDetail
     * @return string
     */
    public function addProductsToFeed(mixed $feed_type, \Illuminate\Database\Eloquent\Collection $products, $feedDetail)
    {
        foreach ($products as $itemDetail) {

            $images = array();
            $manufacturer = null;
            $manufacturer_name = '';
            Log::info('Processing product ID: ' . $itemDetail->id);

            $product_description = '';
            ProductKeyFeatures::where('product_id', $itemDetail->product_id)
                ->orderBy('sort_order', 'asc')
                ->chunk(100, function ($keyFeatures) use (&$product_description) {
                    foreach ($keyFeatures as $feature) {
                        if (isset($feature->value) && !empty($feature->value)) {
                            $product_description .= ((string)$feature->value) . ' ';
                        }
                    }
                });

            if (isset($itemDetail->product->product_description)) {
                $cleanDescription = str_replace(["\r", "\n"], ' ', $itemDetail->product->product_description);
                $product_description .= $cleanDescription;
            }
            $product_description = str_replace(["\r", "\n"], ' ', $product_description);
//            $product_description = str_replace([";"], '.', $product_description);

            //$ptype_id = (isset($itemDetail->StoreTypeCategory) && !empty($itemDetail->StoreTypeCategory)) ? $itemDetail->StoreTypeCategory->store_type_code : '';

            $product_type = '';
            if (isset($itemDetail->product)) {
                $product_code = $itemDetail->product->product_sku;
                $ptype_id = $this->getProductCategoryCode($itemDetail->product->product_type);
                if (!isset($ptype_id)) $ptype_id = 264;

                $keywords = ProductTitleKeyword::select('product_id', 'keyword')->where('product_id', $itemDetail->product_id)->orderBy('priority', 'asc')->limit(6)->get();
                $title = '';
                $itemProductTitle = NULL;
                $product_price = '';
                $title_keyword = [];
                if (!empty($keywords)) {
                    foreach ($keywords as $key => $val) {
                        $title_keyword[] = trim($val['keyword']);
                    }
                    $title = implode(' ', $title_keyword);
                }

                if (isset($itemDetail->title)) {
                    $itemProductTitle = $title = $itemDetail->title;
                } else  {
                    $title = $title . '  - ' . $this->storeDetail->short_code . $itemDetail->product->product_sku;
                }

                if (isset($itemDetail->product->Manufacturer)) {
                    $manufacturer = $itemDetail->product->Manufacturer;
                }

                if (isset($itemDetail->Manufacturer)) {
                    $manufacturer = $itemDetail->Manufacturer;
                }

                if (isset($itemDetail->product)) {
                    $product_price = $itemDetail->product->product_price;
                }

                if (isset($itemDetail->price) && isset($itemDetail->overwrite_price) && $itemDetail->overwrite_price == 1) {
                    $product_price = $itemDetail->price;
                }

                $custom_label_3_prefix = '';
                $singular_name = $itemDetail->product->productType->singular_name ?? '';
                if (isset($singular_name) && $singular_name != '') {
                    $custom_label_3_prefix = $singular_name . ' for ';
                }


                $prodDetail = $this->generateProductDetail($itemDetail->product_id, $this->store_type_detail->id);

                // suspended and deleted listing items stay out of the feed, with all their device rows
                $query = ListingItem::where('store_product_id', $itemDetail->id)
                    ->where('status', ListingStatus::Active);
                $listingItems = $query->get();

                if ($listingItems) {
                    foreach ($listingItems as $listitem) {
                        Log::info('Processing listing item ID: ' . $listitem->id . ' for product ID: ' . $itemDetail->product_id);

                        $product_url = '';
                        $store_sku = $listitem->store_sku;
                        $store_type = isset($this->storeDetail->storeType->name) ? $this->storeDetail->storeType->name : '';
                        $site_url = isset($this->storeDetail->store_url) ? $this->storeDetail->store_url : '';
                        $store_url = isset($listitem->store_url) ? $listitem->store_url : '';

                        $itemUrlPath = $this->getDevicePageUrl($listitem->device_id);

                        if ($itemUrlPath !== null && !isset($listitem->url)) {
                            $listitem->update(['url' => $itemUrlPath]);
                        }

                        $typeDetail = $this->getProductTypeWithParents($itemDetail->product->product_type);
                        $product_type = $this->getCategoryPath($typeDetail);
                        $main_product_type = $this->getMainProductTypeName($typeDetail);
                        $sub_product_type = $this->getSubProductTypeName($typeDetail);

                        // main image first, then the rest in the product image sort_order
                        $listingItemImages = ListingItemProductImage::select('listing_item_product_images.*')
                            ->leftJoin('product_images', 'product_images.id', '=', 'listing_item_product_images.product_image_id')
                            ->where('listing_item_product_images.listing_item_id', $listitem->id)
                            ->orderBy('listing_item_product_images.main_image', 'desc')
                            ->orderByRaw('product_images.sort_order IS NULL, product_images.sort_order ASC')
                            ->limit(5)
                            ->get();
                        $mainImage = null;
                        $images = [];

                        foreach ($listingItemImages as $image) {
                            if ($image->main_image == 1) {
                                $mainImage = $image->path;
                            } else {
                                $images[] = $image->path;
                            }
                        }

                        if (isset($listitem->manufacturer)) {
                            $manufacturer = $listitem->manufacturer;
                        }
                        $manufacturer_name = $this->getManufacturerName($manufacturer);

                        if (isset($listitem->price) && isset($listitem->overwrite_price) && $listitem->overwrite_price == 1) {
                            $product_price = $listitem->price;
                        }


                        $compatibledevices = $this->getCompatibleDevices($itemDetail->product_id, $this->data['device'] ?? []);

                        if ($compatibledevices) {

                            // all details of the listing item in one query, first one per device as ->first() gave
                            $itemDetailsByDevice = [];
                            foreach (ListingItemDetail::where('listing_item_id', $listitem->id)->orderBy('id')->get() as $detail) {
                                $itemDetailsByDevice[$detail->device_id] ??= $detail;
                            }

                            foreach ($compatibledevices as $device) {
                                $item_detail = $itemDetailsByDevice[$device->id] ?? null;

                                // "Exclude SKUs" drops single listing item detail rows; the rest of the
                                // listing item still goes into the feed.
                                if ($item_detail && isset($this->getExcludedSkus()[strtolower($item_detail->sku)])) {
                                    continue;
                                }

                                $productTitle = $itemProductTitle;

                                $custom_label_3 = '';

                                if (strtolower($device->brand->name) == 'apple') {
                                    $custom_label_3 = $custom_label_3_prefix . $device->name;
                                } else {
                                    $custom_label_3 = $custom_label_3_prefix . $device->brand->name . ' ' . $device->name;
                                }
                                // Meta product tag keeps the device text even when custom_label_3 changes below
                                $device_tag = $custom_label_3;

                                // NevaWireless only: custom_label_3 carries the price bucket (Above 5 ... Above 50)
                                if ($this->isNevaWirelessStore()) {
                                    $custom_label_3 = $this->getPriceRangeLabel($product_price);
                                }

                                if ($productTitle == NULL) {
                                    $productTitle = $title;
                                }

                                $deviceType = $device->deviceType;
                                $descriptionTitle = $this->addDeviceToFeedTitle($title, $device, $deviceType);

                                $descriptionTitle = str_replace('Apple ', '', $descriptionTitle);
                                $descriptionTitle = str_replace('apple', '', $descriptionTitle);

                                $final_description = $descriptionTitle . ' for ' . $device->name . '. ' . $product_description;

                                if ($this->can_add_device_to_title($productTitle, $device)) {
                                    $productTitle = $this->addDeviceToFeedTitle($productTitle, $device, $deviceType);
                                }

                                $productTitle = str_replace('Apple ', '', $productTitle);
                                $productTitle = str_replace('apple', '', $productTitle);
                                $productTitle = trim($productTitle);
                                $productTitle = preg_replace('/ +/', ' ', $productTitle);


                                if (!$item_detail) {
                                    Log::info('Inserting new listing item detail for listing item ID: ' . $listitem->id . ' and device ID: ' . $device->id);
                                    // device SKUs follow the listing SKU: product code for new products, bin for the rest
                                    $skuPrefix = ProductSkuUtility::isProductCodeSku($listitem->sku, $itemDetail->product)
                                        ? $itemDetail->product->product_code
                                        : $product_code;
                                    $item_detail = $this->insertListingItemDetail($skuPrefix, $listitem, $device);
                                }

                                // same device_id, so reuse the loaded device (with brand) instead of lazy loading it per row
                                $item_detail->setRelation('device', $device);

                                // Fill a missing UPC from upc_codes. If none are left, stop the whole feed
                                // here: the client has to generate UPCs for the store first.
                                if (empty($item_detail->upc)) {
                                    $newUpc = $this->claimUnusedUpc();
                                    if (!$newUpc) {
                                        throw new UpcNotAvailableException($this->store_id, $this->storeDetail->name ?? null, $item_detail->id);
                                    }
                                    $item_detail->update(['upc' => $newUpc]);
                                    Log::info('Assigned UPC ' . $newUpc . ' to listing item detail ID: ' . $item_detail->id);
                                }

                                $collection_url = '';

                                if ($item_detail->url) {
                                    $collection_url = $item_detail->url;
                                }

                                if (!isset($collection_url) || $collection_url == '') {
                                    $collection_url = $this->getDevicePageUrl($device->id) ?? '';
                                }

                                if ($store_sku != '') {
                                    $product_url = \App\Utils\ListingUtility::generateItemUrl($store_type, $store_sku, $site_url, $store_url, $collection_url);
                                }

                                $custom_label_1 = '';
                                $custom_label_2 = '';

                                if ($deviceType->code != 1 && $deviceType->code != 2) {
                                    $custom_label_2 = (isset($item_detail->device->name)) ? $item_detail->device->name : '';
                                } else {
                                    $custom_label_1 = (isset($item_detail->device->name)) ? $item_detail->device->name : '';
                                }

                                // NevaWireless only: custom_label_2 carries the main product type (e.g. Armbands)
                                if ($this->isNevaWirelessStore()) {
                                    $custom_label_2 = $main_product_type;
                                }

                                // OdeMobile, AccessoryChoice and UZID: custom_label_2 carries the sub category (e.g. Armband)
                                if ($this->usesSubCategoryLabel()) {
                                    $custom_label_2 = $sub_product_type;
                                }

                                // item group id logic
                                //$itemGroupId = $item_detail->sku . '-' . $device->code;
                                $itemGroupId = $listitem->sku . '-' . $device->code;
                                $finalMainImage = $mainImage . '?device=' . $listitem->id;

                                $upcCode = (isset($item_detail->upc)) ? $item_detail->upc : '';

                                // Google wants the 14 digit GTIN, so the UPC goes in zero-padded to 14 digits.
                                // Meta gets the same UPC unpadded.
                                if (strtolower($feed_type) == 'google' && preg_match('/^\d{8,13}$/', $upcCode)) {
                                    $upcCode = str_pad($upcCode, 14, '0', STR_PAD_LEFT);
                                }

                                /*if (!in_array($this->storeDetail->name,['UZID','NevaWireless','AccessoryWiz','OdeMobile','AccessoryChoice','GetAccessory'])) {
                                    $upcCode = $listitem->sku;
                                }*/

                                if(isset($this->storeDetail->include_upc_in_feed) && $this->storeDetail->include_upc_in_feed != 1){
                                    $upcCode = $listitem->sku;
                                }
                                if (strtolower($feed_type) == 'meta') {
                                    $row = $this->metaRow([
                                        'id' => $item_detail->sku,
                                        'title' => $productTitle,
                                        'description' => $final_description,
                                        'condition' => (isset($itemDetail->product->condition)) ? strtolower($itemDetail->product->condition->name) : '',
                                        'link' => $product_url,
                                        'image_link' => (isset($finalMainImage)) ? $finalMainImage : '',
                                        'brand' => $manufacturer_name,
                                        'price' => $product_price,
                                        'google_product_category' => $ptype_id,
                                        'quantity' => (isset($listitem->qunatity)) ? $listitem->qunatity : 1000,
                                        'item_group_id' => (isset($device) ? $itemGroupId : ''),
                                        'color' => (isset($itemDetail->product->color->name)) ? $itemDetail->product->color->name : '',
                                        'size' => (isset($itemDetail->product->size->value)) ? $itemDetail->product->size->value . ' ' . $itemDetail->product->size->value_unit : '',
                                        'gtin' => $upcCode,
                                        'additional_images' => $images,
                                        'product_type' => $product_type,
                                        'custom_label_0' => (isset($item_detail->device->brand->name)) ? $item_detail->device->brand->name : '',
                                        'custom_label_1' => $custom_label_1,
                                        'custom_label_2' => $custom_label_2,
                                        'custom_label_3' => $custom_label_3,
                                        'device_tag' => $device_tag,
                                        'custom_label_4' => (isset($itemDetail->product->product_sku)) ? $itemDetail->product->product_sku : '',
                                    ]);
                                } else {
                                    $row = [
                                        $item_detail->sku,
                                        $productTitle,
                                        $final_description,
                                        $ptype_id,
                                        $product_type,
                                        $product_url,
                                        (isset($finalMainImage)) ? $finalMainImage : '',
                                        (isset($itemDetail->product->condition)) ? strtolower($itemDetail->product->condition->name) : '',
                                        'in stock',
                                        $product_price . ' USD',
                                        $upcCode,
                                        $manufacturer_name,
                                        $item_detail->sku,
                                        (isset($device) ? $itemGroupId : ''),
                                        '',
                                        '',
                                        (isset($itemDetail->product->color->name)) ? $itemDetail->product->color->name : '',
                                        (isset($itemDetail->product->size->value)) ? $itemDetail->product->size->value . ' ' . $itemDetail->product->size->value_unit : '',
                                        $this->getShippingValue($product_price),
                                        (isset($images) && count($images) > 0) ? implode(',', $images) : '',
                                        (isset($listitem->qunatity)) ? $listitem->qunatity : 1000,
                                        'return_policy_days: "30"',
                                        (isset($item_detail->device->brand->name)) ? $item_detail->device->brand->name : '',
                                        $custom_label_1,
                                        $custom_label_2,
                                        $custom_label_3,
                                        (isset($itemDetail->product->product_sku)) ? $itemDetail->product->product_sku : '',
                                        $prodDetail
                                    ];
                                }

                                fputcsv($this->fileHandle, $row);

                                $this->rowsInCurrentFile++;

                                // Size cap on top of oydera's split: a part that grows past the
                                // limit (Meta refuses files over 100 MB) continues in a new part.
                                if (ftell($this->fileHandle) >= $this->max_file_size) {
                                    $this->startNextFeedFile($feedDetail);
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * One Meta feed line, in the order of the meta columns. Values are the ones the Google feed uses
     * for the matching column; Meta fields we have no data for stay empty.
     */
    private function metaRow(array $v): array
    {
        $condition = in_array($v['condition'], ['new', 'refurbished', 'used']) ? $v['condition'] : 'new';
        $price = $v['price'] !== '' && $v['price'] !== null ? number_format((float) $v['price'], 2, '.', '') . ' USD' : '';
        // product tags are limited to 110 characters each
        $tag0 = mb_substr($v['custom_label_0'], 0, 110);
        $tag1 = mb_substr($v['device_tag'] ?? $v['custom_label_3'], 0, 110);
        // Stores that keep UPCs out of the feed put the SKU in gtin. Meta rejects an invalid GTIN,
        // so only real 8/12/13/14 digit codes are sent.
        $gtin = preg_match('/^(\d{8}|\d{12,14})$/', (string) $v['gtin']) ? $v['gtin'] : '';

        return [
            mb_substr($v['id'], 0, 100),
            mb_substr($v['title'], 0, 200),
            mb_substr($v['description'], 0, 9999),
            'in stock',
            $condition,
            $v['link'],
            $v['image_link'],
            mb_substr($v['brand'], 0, 100),
            $price,
            $v['google_product_category'],
            '',                                    // fb_product_category
            $v['quantity'],
            '',                                    // sale_price
            '',                                    // sale_price_effective_date
            mb_substr($v['item_group_id'], 0, 100),
            '',                                    // gender
            mb_substr($v['color'], 0, 200),
            mb_substr(trim($v['size']), 0, 200),
            '',                                    // age_group
            '',                                    // material
            '',                                    // pattern
            $this->getShippingValue($v['price']),
            '',                                    // shipping_weight
            '',                                    // offer_disclaimer
            '',                                    // offer_disclaimer_url
            '',                                    // video[0].url
            '',                                    // video[0].tag[0]
            $gtin,
            $tag0,
            $tag1,
            '',                                    // style[0]
            implode(',', array_slice($v['additional_images'] ?? [], 0, 20)),
            $v['product_type'],
            $v['id'],                              // mpn
            $v['custom_label_0'],
            $v['custom_label_1'],
            $v['custom_label_2'],
            $v['custom_label_3'],
            $v['custom_label_4'],
        ];
    }

    public function getProductCategoryCode($id)
    {
        if (!array_key_exists($id, $this->productCategoryCodes)) {
            $this->productCategoryCodes[$id] = $this->findProductCategoryCode($id);
        }

        return $this->productCategoryCodes[$id];
    }

    private function findProductCategoryCode($id)
    {
        $category = ProductType::where('id', $id)->first();
        while (isset($category) && $category->parent_id != null) {
            $parentCategory = ProductType::where('id', $category->parent_id)->first();

            $categorycode = ProductTypeStoreTypeCATLink::join('store_type_category', 'store_type_category.id', '=', 'product_type_store_type_category_link.channel_category_id')
                ->where('store_type_category.store_type_id', $this->category_store_type_detail->id)
                ->where('product_type_id', $category->id)
                ->orderBy('product_type_store_type_category_link.id', 'desc')
                ->select('store_type_category.code')
                ->first();

            if (isset($categorycode)) {
                return $categorycode->code;
            }
            $category = $parentCategory;
        }

        return $categorycode ? $categorycode->code : null;
    }

    private function can_add_device_to_title($productTitle, mixed $device)
    {
        if ($productTitle == null) {
            return true;
        }
        Log::info('Product Title: ' . $productTitle);
        if (stripos(mb_strtolower($productTitle), mb_strtolower($device->name)) === false) {
            Log::info('Returning True');
            return true;
        }
        return false;
    }

    private function getManufacturerName($manufacturer)
    {
        if ($manufacturer == null) {
            return '';
        }

        return $this->manufacturerNames[$manufacturer->id] ??= $this->findManufacturerName($manufacturer);
    }

    private function findManufacturerName($manufacturer)
    {
        $manufacturerLink = StoreTypeManufaturerLink::where('store_type_id', $this->store_type_detail->id)
            ->where('manufacturer_id', $manufacturer->id)
            ->first();

        if (isset($manufacturerLink)) {
            if (strtolower($manufacturerLink->manufacturer_name) == 'hco') {
                return $this->storeDetail->name;
            } else {
                return $manufacturerLink->manufacturer_name;
            }
        } else {
            if ($manufacturer->name == 'Use store as Brand' || strtolower($manufacturer->name) == 'hco') {
                return $this->storeDetail->name;
            } else {
                return $manufacturer->name;
            }
        }
    }
}
