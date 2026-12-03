<?php

namespace App\Services\Marketplace\Service;

use App\Constants\FeedStatus;
use App\Constants\FeedTypes;
use App\Constants\ListingStatus;
use App\Constants\ListingSyncStatus;
use App\Constants\OrderOperationStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderSyncronisationType;
use App\Models\Listing;
use App\Models\ListingFeed;
use App\Models\ListingItem;
use App\Models\ListingItemLink;
use App\Models\ListingItemProductImage;
use App\Models\ListingRequirement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSynchronization;
use App\Models\ProductSpecification;
use App\Models\ProductSpecificationInfo;
use App\Services\Auth\WalmartAuthService;
use App\Services\CriticalErrorService;
use App\Services\Marketplace\Contracts\MarketplaceServiceInterface;
use App\Utils\FileUtility;
use App\Utils\order\OrderUtility;
use App\Utils\order\ShippingUtility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WalmartService implements MarketplaceServiceInterface
{

    public function generateFeed($listingId, $feedId = null)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $feedInfo = ListingFeed::where('id', $feedId)->first();
        $identifier = $feedId ?: $listingId;

        switch ($feedInfo->feed_type) {
            case FeedTypes::CREATE:
                $this->generateCreateFeed($listingInfo, $identifier);
                break;
            case FeedTypes::IMAGE_UPDATE:
                $this->generateImageUpdateFeed($listingInfo, $identifier);
                break;
            case FeedTypes::DELETE:
                $this->generateDeleteFeed($listingInfo, $identifier);
                break;
            case FeedTypes::INVENTORY:
                $this->generateInventoryFeed($listingInfo, $identifier, $feedInfo);
                break;
            case FeedTypes::SHIPMENT_UPDATE:
                $this->callShipmentUpdateFeed($feedId);
                break;
            case FeedTypes::ORDER_CANCEL:
                $this->callOrderCancelFeed($feedId);
                break;
            case FeedTypes::PRICE:
                $this->generatePriceFeed($listingInfo, $identifier);
                break;
            default:
                break;
        }

        return 'feeds/walmart/' . $identifier . '.json';
    }

    /**
     * @param string|null $file Feed file to send. When empty the file is looked up from the listing / feed id.
     */
    public function submitFeed($feedId, $listingId, $file = null)
    {
        try {
            $listingInfo = Listing::where('id', $listingId)->first();
            $feedInfo = ListingFeed::where('id', $feedId)->first();
            $store = $listingInfo->store;

            $feedType = $this->getfeedType($feedInfo->feed_type);

            $authService = new WalmartAuthService($store->seller_id, $store->secret_key);

            // Backward compatibility
            if (empty($file)) {
                $file = public_path('feeds/walmart/' . $listingId . '.json');
            }
            if (!file_exists($file) && $feedId) {
                $file = public_path('feeds/walmart/' . $feedId . '.json');
            }

            if (!file_exists($file)) {
                 // Special case for Inventory feed created during CREATE
                 $invFile = public_path('feeds/walmart/I_' . $listingId . '.json');
                 if (file_exists($invFile)) {
                     $file = $invFile;
                 } else if ($feedId) {
                     $invFile = public_path('feeds/walmart/I_' . $feedId . '.json');
                     if (file_exists($invFile)) {
                         $file = $invFile;
                     }
                 }
            }

            $response = $authService->submitFeed($file, $feedType);
            //Log::info('Response ::' . json_encode($response));

            $resultFeedId = $response['feedId'];

            $feedInfo = ListingFeed::where('id', $feedId)->first();

            if ($feedInfo) {
                $feedInfo->feed_id = $resultFeedId;
                $feedInfo->submit_ts = now();
                $feedInfo->number_of_attempts = ($feedInfo->number_of_attempts ?? 0) + 1;
                $feedInfo->status = FeedStatus::PROCESSING;
                $feedInfo->error_text = null;
                $feedInfo->save();
                Log::info("Feed ID updated successfully. Status set to PROCESSING.");

            } else {
                Log::error("No ListingFeed found for listing_id: " . $listingId);
            }
        }catch (\Throwable $e) {
            Log::error('Walmart submitFeed failed: ' . $e->getMessage());

            $feedInfo = ListingFeed::where('id', $feedId)->first();
            if ($feedInfo) {
                $feedInfo->update([
                    'status' => FeedStatus::ERROR,
                    'error_text' => 'Submit failed: ' . $e->getMessage(),
                    'number_of_attempts' => ($feedInfo->number_of_attempts ?? 0) + 1,
                ]);
            }

            CriticalErrorService::report('Walmart Submit Feed Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['feedId'=>$feedId, 'listingId'=>$listingId]);

            Log::error('Error: ' . $e->getMessage());

        }
    }

    /**
     * Minimum gap between two inventory feeds for the same listing. Items that clear Walmart's review
     * inside the gap wait for the next check (or Walmart\PendingInventorySyncJob), so a long-running
     * create feed does not send a new inventory feed on every 15-minute check.
     */
    const INVENTORY_FEED_MIN_GAP_MINUTES = 30;

    /**
     * Send inventory for the listing's items that are live on Walmart (store_sku set, Synchronized)
     * but never had an inventory feed. Called while the create feed is still in progress, so items
     * that clear review early get stock without waiting for the slowest item in the feed, and by
     * Walmart\PendingInventorySyncJob to catch anything that slipped through.
     *
     * @return ListingFeed|null the inventory feed, or null when nothing was sent
     */
    public function submitInventoryForReadyItems($listingInfo)
    {
        $listingId = $listingInfo->id;

        $recentInventoryFeed = ListingFeed::where('listing_id', $listingId)
            ->where('feed_type', FeedTypes::INVENTORY)
            ->where('submit_ts', '>=', now()->subMinutes(self::INVENTORY_FEED_MIN_GAP_MINUTES))
            ->exists();
        if ($recentInventoryFeed) {
            Log::info('Walmart inventory feed sent less than ' . self::INVENTORY_FEED_MIN_GAP_MINUTES . ' minutes ago for listing ' . $listingId . ', waiting');
            return null;
        }

        $items = ListingItem::select('listing_item.id', 'listing_item.sku', 'listing_item.quantity')
            ->join('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')
            ->where('listing_item_link.listing_id', $listingId)
            ->whereNotNull('listing_item.store_sku')
            ->where('listing_item.store_sku', '!=', '')
            ->where('listing_item.sync_status', ListingSyncStatus::Synchronized)
            ->where(function ($query) {
                $query->whereNull('listing_item.status')
                    ->orWhere('listing_item.status', '!=', ListingStatus::Deleted);
            })
            ->whereNull('listing_item.inventory_submitted_at')
            ->distinct()
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        Log::info('Submitting Walmart inventory for ' . $items->count() . ' item(s) of listing ' . $listingId);

        $feed = ListingFeed::create([
            'listing_id' => $listingId,
            'status' => FeedStatus::CREATED,
            'feed_type' => FeedTypes::INVENTORY,
            'store_id' => $listingInfo->store_id,
            'number_of_items' => $items->count(),
        ]);

        $jsonFeed = [
            'InventoryHeader' => ['version' => '1.4'],
            'Inventory' => $items->map(fn ($item) => [
                'sku' => $item->sku,
                'quantity' => [
                    'unit' => 'EACH',
                    'amount' => $item->quantity
                ]
            ])->values()->all(),
        ];

        $file = public_path('feeds/walmart/I_' . $feed->id . '.json');
        FileUtility::saveToFile($file, json_encode($jsonFeed));

        // submitFeed sets the feed to PROCESSING, or to ERROR when Walmart refuses it
        $this->submitFeed($feed->id, $listingId, $file);
        $feed->refresh();

        if ($feed->status == FeedStatus::PROCESSING) {
            ListingItem::whereIn('id', $items->pluck('id'))->update(['inventory_submitted_at' => now()]);
        }

        return $feed;
    }

    /**
     * Save the Walmart item id as store_sku for the items Walmart reports in the feed result.
     *
     * @param bool $onlySuccess true: only items with ingestionStatus SUCCESS (used while the feed is still
     *                          in progress); false: any item that came back with an item id (the final result)
     */
    private function saveStoreSkus($listingInfo, array $itemStatuses, bool $onlySuccess)
    {
        $skuToItemId = [];
        foreach ($itemStatuses as $item) {
            if (empty($item['sku']) || empty($item['itemid']) || empty($item['ingestionStatus'])) {
                continue;
            }
            if ($onlySuccess && $item['ingestionStatus'] !== 'SUCCESS') {
                continue;
            }
            $skuToItemId[$item['sku']] = $item['itemid'];
        }

        if (empty($skuToItemId)) {
            return;
        }

        // Only this store's items: the same SKU can exist in other stores' listings.
        $listingItems = ListingItem::select('listing_item.*')
            ->join('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')
            ->join('listing', 'listing.id', '=', 'listing_item_link.listing_id')
            ->where('listing.store_id', $listingInfo->store_id)
            ->whereIn('listing_item.sku', array_keys($skuToItemId))
            ->distinct()
            ->get();

        foreach ($listingItems as $listingItem) {
            $updates = ['store_sku' => $skuToItemId[$listingItem->sku]];
            if ($onlySuccess) {
                // Live on Walmart; the final result sets the sync status of the remaining items.
                $updates['sync_status'] = ListingSyncStatus::Synchronized;
            }
            $listingItem->update($updates);
        }
    }

    /**
     * Whether Walmart has a final result for every item in the feed.
     *
     * feedStatus PROCESSED only means Walmart finished ingesting the file; items can still be
     * INPROGRESS (e.g. "under review for compliance", up to 24 hours) with no itemid yet. Treating
     * that as final marks every item Unsynchronize and resubmits the whole feed, so the feed counts
     * as done only when no item is still in progress.
     */
    private function isFeedFullyProcessed(array $response, array $itemStatuses): bool
    {
        if (($response['feedStatus'] ?? null) !== 'PROCESSED') {
            return false;
        }

        if (intval($response['itemsProcessing'] ?? 0) > 0) {
            return false;
        }

        $itemsReceived = intval($response['itemsReceived'] ?? 0);
        $itemsFinished = intval($response['itemsSucceeded'] ?? 0) + intval($response['itemsFailed'] ?? 0);
        if ($itemsReceived > 0 && $itemsFinished < $itemsReceived) {
            return false;
        }

        foreach ($itemStatuses as $item) {
            $status = strtoupper(str_replace('_', '', $item['ingestionStatus'] ?? ''));
            if ($status === 'INPROGRESS') {
                return false;
            }
        }

        return true;
    }

    public function getResultFeed(mixed $listingId, $feedId = null)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $store = $listingInfo->store;

        $authService = new WalmartAuthService($store->seller_id, $store->secret_key);

        $feedInfo = ListingFeed::where('id', $feedId)->first();
        $itemCount = ListingItemLink::where('listing_id', $listingId)->count();
        $isCreateFeed = $feedInfo->feed_type == FeedTypes::CREATE;

        $response = $authService->getFeedStatus($feedInfo->feed_id, $itemCount);
        Log::info('Feed Status: ' . json_encode($response));

        // Always update counts regardless of status
        $feedInfo->update([
            'success_count' => $response['itemsSucceeded'] ?? 0,
            'fail_count' => $response['itemsFailed'] ?? 0,
            'processing_count' => $response['itemsProcessing'] ?? 0,
            'last_status_check_ts' => now(),
        ]);

        $itemStatuses = $response['itemDetails']['itemIngestionStatus'] ?? [];

        // Walmart rejected the whole feed; it will not move on from here.
        if (($response['feedStatus'] ?? null) == 'ERROR') {
            FileUtility::saveToFile(public_path('result-feeds/walmart/' . $feedInfo->id . '.json'), json_encode($response));
            $feedErrors = [];
            foreach ($response['ingestionErrors']['ingestionError'] ?? [] as $error) {
                $feedErrors[] = $error['description'] ?? ($error['code'] ?? 'Unknown error');
            }
            $feedInfo->update([
                'status' => FeedStatus::ERROR,
                'error_text' => 'Walmart rejected the feed' . (!empty($feedErrors) ? ': ' . implode("\n", array_slice($feedErrors, 0, 50)) : '.'),
            ]);
            return 'result-feeds/walmart/' . $feedInfo->id . '.json';
        }

        // If not yet processed, handle the items that already passed and return (status stays PROCESSING).
        // Walmart's compliance / AI review can keep a create feed in progress for up to ~24 hours.
        // Walmart can report feedStatus PROCESSED while items are still INPROGRESS (compliance review),
        // so the item-level state decides, not the top-level feedStatus.
        if (!$this->isFeedFullyProcessed($response, $itemStatuses)) {
            Log::info('Walmart feed still processing. Status: ' . ($response['feedStatus'] ?? 'N/A')
                . ', itemsProcessing: ' . ($response['itemsProcessing'] ?? 'N/A'));
            if ($isCreateFeed) {
                $this->saveStoreSkus($listingInfo, $itemStatuses, true);
                $this->submitInventoryForReadyItems($listingInfo);
            }
            return null;
        }

        // Collect error messages from failed items
        $errorMessages = [];
        foreach ($itemStatuses as $item) {
            foreach ($item['ingestionErrors']['ingestionError'] ?? [] as $error) {
                $errorMessages[] = '[' . ($item['sku'] ?? '') . '] ' . ($error['description'] ?? 'Unknown error');
            }
        }

        if ($isCreateFeed) {
            $this->saveStoreSkus($listingInfo, $itemStatuses, false);
        }
        else if ($feedInfo->feed_type == FeedTypes::DELETE) {
            foreach ($itemStatuses as $item) {
                $listingItems = ListingItem::where('sku', $item['sku'])->get();
                foreach ($listingItems as $listingItem) {
                    if (($item['ingestionStatus']) && $item['ingestionStatus'] == 'SUCCESS') {
                        $listingItem->update(['status' => ListingStatus::Deleted]);
                    }
                }
            }
        }

        // save response into folder
        FileUtility::saveToFile(public_path('result-feeds/walmart/' . $feedInfo->id . '.json'), json_encode($response));

        // Determine final status
        $itemsSucceeded = intval($response['itemsSucceeded'] ?? 0);
        $itemsFailed = intval($response['itemsFailed'] ?? 0);

        if ($itemsSucceeded === 0 && $itemsFailed > 0) {
            $feedInfo->update([
                'status' => FeedStatus::ERROR,
                'error_text' => !empty($errorMessages) ? implode("\n", array_slice($errorMessages, 0, 50)) : 'All items failed',
            ]);
        }
        else {
            $feedInfo->update([
                'status' => FeedStatus::PROCESSED,
                'error_text' => !empty($errorMessages) ? implode("\n", array_slice($errorMessages, 0, 50)) : null,
            ]);
        }

        /* counting based on store sku - only the create feed decides whether the listing's items are live */
        $listing_items = $isCreateFeed ? ListingItemLink::select('item_id')->where('listing_id', $listingId)->get() : [];
        if (count($listing_items ?? []) > 0) {
            $itemResults = $this->getItemResults($itemStatuses);
            $successCnt = $failCnt = 0;
            foreach ($listing_items as $item) {

                $listingItem = ListingItem::findOrFail($item->item_id);
                $result = $itemResults[$listingItem->sku] ?? null;
                // A relisted item keeps the store_sku of its earlier listing, so store_sku alone would
                // report an item Walmart just rejected as live. An error in this feed wins.
                $failedInFeed = $result !== null && !$result['success'];

                if ($listingItem->store_sku != '' && !$failedInFeed) {
                    $updates = ['sync_status' => ListingSyncStatus::Synchronized];
                    if ($result !== null) {
                        $updates['sync_message'] = null;
                    }
                    $listingItem->update($updates);
                    $successCnt++;
                } else {
                    $listingItem->update([
                        'sync_status' => ListingSyncStatus::Unsynchronize,
                        'sync_message' => !empty($result['errors'])
                            ? mb_substr(implode("\n", $result['errors']), 0, 2000)
                            : 'Walmart did not create the item (no item id returned).',
                    ]);
                    $failCnt++;
                }
            }

            if($failCnt > 0){
                $this->resubmitFailedItems($listingId);
            }
//            $feedInfo->update([
//                'success_count' => $successCnt,
//                'fail_count' => $failCnt
//            ]);
        }
        /* counting based on store sku*/

        // Inventory for the items that went live and were not sent while the feed was in progress
        if ($isCreateFeed) {
            $this->submitInventoryForReadyItems($listingInfo);
        }

        return 'result-feeds/walmart/' . $feedInfo->id . '.json';
    }

    /**
     * Per-SKU outcome of a feed: ['success' => bool, 'errors' => string[]].
     */
    private function getItemResults(array $itemStatuses): array
    {
        $results = [];
        foreach ($itemStatuses as $item) {
            if (empty($item['sku'])) {
                continue;
            }
            $errors = [];
            foreach ($item['ingestionErrors']['ingestionError'] ?? [] as $error) {
                $errors[] = $error['description'] ?? ($error['code'] ?? 'Unknown error');
            }
            $results[$item['sku']] = [
                'success' => ($item['ingestionStatus'] ?? '') === 'SUCCESS',
                'errors' => $errors,
            ];
        }
        return $results;
    }

    private function generateCreateFeed($listingInfo, $identifier, $skuFilter = [])
    {
        try {
            $fileSystem = $listingInfo->store->fileSystem;
            $store = $listingInfo->store;
            $listingId = $listingInfo->id;

            $uniqueCategoryNames = ListingItemLink::join('listing_item', 'listing_item_link.item_id', '=', 'listing_item.id')
                ->join('store_product', 'listing_item.store_product_id', '=', 'store_product.id')
                ->join('store_type_category', 'store_product.store_type_category_id', '=', 'store_type_category.id')
                ->where('listing_item_link.listing_id', $listingId)
                ->when(!empty($skuFilter), function ($query) use ($skuFilter) {
                    return $query->whereIn('listing_item.sku', $skuFilter);
                })
                ->distinct()
                ->pluck('store_type_category.name')
                ->filter();

            $categoryAttributesMap = [];
            foreach ($uniqueCategoryNames->chunk(20) as $chunk) {
                $categoryAttributesMap = array_merge($categoryAttributesMap, $this->getVisibleAttributes($chunk->toArray(), $store));
            }

            $listingItems = ListingItemLink::where('listing_id', $listingId)->cursor();

            // Pre-fetch field types for casting
            $specInfoMap = ProductSpecificationInfo::where('store_type_id', $store->store_type_id)
                ->pluck('field_type', 'field_name');

            $jsonFeed = [
                'MPItemFeedHeader' => [
//                'subset' => 'EXTERNAL',
                    'locale' => 'en',
//                'sellingChannel' => 'marketplace',
//                'processMode' => 'REPLACE',
                    'version' => '5.0.20250828-17_32_59-api',
                    'businessUnit' => 'WALMART_US',
//                'subCategory' => 'electronics_other',
//                'requestId' => $listingId,
//                'requestBatchId' => $listingId . '_1',
                ]
            ];

            foreach ($listingItems as $listingItem) {
                $item = $listingItem->item;

                if (!$item) {
                    continue;
                }

                if (!empty($skuFilter) && !in_array($item->sku, $skuFilter, true)) {
                    continue;
                }

                if (!$item->storeProduct || !$item->storeProduct->storeTypeCategory) {
                    continue;
                }
                $storeTypeCategory = $item->storeProduct->storeTypeCategory;
                $productObj = $item->storeProduct->product;
                if (!$productObj) {
                    continue;
                }
                $productColor = $productObj->productColor;
                $price = $item->price;
                if (!isset($price)) {
                    $price = $item->storeProduct->price;
                }
                if (!isset($price)) {
                    $price = $productObj->product_marketplace_price;
                }


                $product = [
                    'Orderable' => [
                        'sku' => $item->sku,
                        'ShippingWeight' => floatval($productObj->product_weight),
                        'fulfillmentLagTime' => 1,
                        'productIdentifiers' => [
                            'productId' => $item->upc,
                            'productIdType' => 'UPC'
                        ],
                        'price' => $price,
                        'endDate' => '2060-01-01T08:00:00Z',
                        'electronicsIndicator' => 'Yes',
                        'shipsInOriginalPackaging' => 'Yes',
                        'startDate' => '2019-01-01T08:00:00Z',
                        'MustShipAlone' => 'No',
                        'country_of_origin_substantial_transformation' => 'China'
                    ]
                ];

                $compatibleDevices = [];
                $compatibleBrands = [];
                foreach ($item->devices as $device) {
                    if (isset($device->device->brand) && (strtolower($device->device->brand->name) == 'apple' || strtolower($device->device->brand->name) == 'unlocked')) {
                        $compatibleDevices[] = $device->device->name;
                    } else {
                        $compatibleDevices[] = $device->device->brand->name . ' ' . $device->device->name;
                    }
                    if (in_array($device->device->brand->name, $compatibleBrands) == false && strtolower($device->device->brand->name) == 'apple') {
                        $compatibleBrands[] = $listingInfo->store->name;
                    } elseif (in_array($device->device->brand->name, $compatibleBrands) == false) {
                        $compatibleBrands[] = $device->device->brand->name;
                    }
                }

                $keyFeatures = [];
                foreach ($productObj->productKeyFeatures as $feature) {
                    if ($feature->value == '' || !isset($feature->value)) continue;
                    $keyFeatures[] = $feature->value;
                }

                $images = ListingItemProductImage::where('listing_item_id', $item->id)->get();
                Log::info('Images: ' . json_encode($images));
                Log::info('File System: ' . json_encode($fileSystem));
                $imagesPath = [];
                $mainImagePath = [];
                foreach ($images as $image) {
                    if ($image->productImage && $image->main_image == 0) {
                        $imagesPath[] = $fileSystem->url_base_path . $image->path;
                    } else {
                        $mainImagePath = $fileSystem->url_base_path . $image->path;
                    }
                }

                $requiredAttributes = $categoryAttributesMap[$storeTypeCategory->name ?? ''] ?? [];

                // skip only the first one for the secondary image
                $visibleAttributes = [
                    'productName' => $item->title,
                    'brand' => $listingInfo->store->name,
                    'shortDescription' => $item->description,
                    'keyFeatures' => $keyFeatures,
                    'mainImageUrl' => $mainImagePath,
                    'productSecondaryImageURL' => $imagesPath,
                    'manufacturerPartNumber' => '' . $item->sku,
                    'modelNumber' => $item->sku,
                ];

                // Fetch all valid attributes for this category from ListingRequirement
                $requirements = ListingRequirement::where('category', $storeTypeCategory->name)
                    ->where('store_type_id', $store->store_type_id)
                    ->get();

                $specifications = $this->getProductSpecifications($listingItem);
                $missingRequired = [];

                foreach ($requirements as $requirement) {
                    $attrName = $requirement->key_value;
                    $value = null;

                    // 1. Resolve value from products table columns if specified
                    if ($requirement->type === 'column' && $requirement->table === 'products') {
                        $colValue = $productObj->{$requirement->column};
                        if ($colValue !== null && $colValue !== '') {
                            switch ($attrName) {
                                case 'assembledProductWidth':
                                case 'assembledProductHeight':
                                case 'assembledProductLength':
                                    $value = ['unit' => 'in', 'measure' => floatval($colValue)];
                                    break;
                                case 'assembledProductWeight':
                                    $value = ['unit' => 'oz', 'measure' => floatval($colValue)];
                                    break;
                                case 'color':
                                    $value = $productColor ? $productColor->name : $colValue;
                                    break;
                                default:
                                    $value = $colValue;
                            }
                        }
                    }
                    // 2. Otherwise, resolve value from the specifications table
                    elseif (isset($specifications[$attrName])) {
                        $value = $specifications[$attrName];
                    }

                    // 3. Process and add to feed if a value exists
                    if ($value !== null && $value !== '') {
                        // Cast value based on Walmart schema requirement
                        $type = $specInfoMap[$attrName] ?? 'string';
                        if ($type === 'integer') {
                            $value = (int)$value;
                        } elseif ($type === 'number') {
                            $value = (float)$value;
                        } elseif ($type === 'boolean') {
                            $value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                        }

                        // Support for nested attributes using dot notation and data_set
                        data_set($visibleAttributes, $attrName, $value);

                        if ($attrName == 'smallPartsWarnings') {
                            data_set($visibleAttributes, 'smallPartsWarnings', [$value]);
                        }
                    } elseif (!$requirement->is_common) {
                        $missingRequired[] = $requirement->type === 'column' ? $requirement->column : $attrName;
                    }
                }

                // Walmart rejects the item without these; say so on the item instead of failing silently.
                if (!empty($missingRequired)) {
                    Log::warning('Walmart feed ' . $identifier . ': ' . $item->sku . ' is missing required ' . implode(', ', $missingRequired));
                    $item->update(['sync_message' => 'Missing required Walmart specification(s): ' . implode(', ', array_unique($missingRequired))]);
                }

                if (in_array('compatibleModels', $requiredAttributes)) $visibleAttributes['compatibleModels'] = $compatibleDevices;
                if (in_array('compatibleBrands', $requiredAttributes)) $visibleAttributes['compatibleBrands'] = $compatibleBrands;
                if (in_array('netContent', $requiredAttributes))
                    $visibleAttributes['netContent'] = [
                        'productNetContentUnit' => 'Each',
                        'productNetContentMeasure' => 1,
                    ];

                // Put the title on the first line of the description (skip if already there)
                $title = trim((string) $item->title);
                $description = trim((string) ($visibleAttributes['shortDescription'] ?? ''));
                if ($title !== '' && !str_starts_with($description, $title)) {
                    $visibleAttributes['shortDescription'] = $description === ''
                        ? $title
                        : $title . ' \n' . $description;
                }

                // Append the title to the end of one bullet point (the last one); skip if any bullet already has it
                $bullets = array_values(array_filter(
                    (array) ($visibleAttributes['keyFeatures'] ?? []),
                    fn ($b) => trim((string) $b) !== ''
                ));
                if ($title !== '') {
                    $alreadyPresent = false;
                    foreach ($bullets as $bullet) {
                        if (str_contains((string) $bullet, $title)) {
                            $alreadyPresent = true;
                            break;
                        }
                    }
                    if (!$alreadyPresent) {
                        if (empty($bullets)) {
                            $bullets[] = $title;
                        } else {
                            $last = count($bullets) - 1;
                            $bullets[$last] = rtrim((string) $bullets[$last]) . ' ' . $title;
                        }
                    }
                    $visibleAttributes['keyFeatures'] = $bullets;
                }

                $product['Visible'][$storeTypeCategory->name] = $visibleAttributes;

                $jsonFeed['MPItem'][] = $product;
            }

            FileUtility::saveToFile(public_path('feeds/walmart/' . $identifier . '.json'), json_encode($jsonFeed));
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Create Feed Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['listingId'=>$listingId]);

            Log::error('Error: ' . $e->getMessage());
            throw $e; // propagate to FeedGenerationJob to update feed status

        }
    }

    private function generateImageUpdateFeed($listingInfo, $identifier)
    {
    }

    private function generateDeleteFeed($listingInfo, $identifier)
    {
        try {
            $listingId = $listingInfo->id;
            $listingItems = ListingItemLink::where('listing_id', $listingId)->cursor();

            $jsonFeed = [
                'RetireItemHeader' => [
                    'version' => '1.0'
                ],
                'RetireItem' => []
            ];

            foreach ($listingItems as $listingItem) {
                $item = $listingItem->item;

                $product = [
                    'sku' => $item->sku
                ];
                $jsonFeed['RetireItem'][] = $product;
            }

            FileUtility::saveToFile(public_path('feeds/walmart/' . $identifier . '.json'), json_encode($jsonFeed));
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Generate Delete Feed Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['listingId'=> $listingId]);

            Log::error('Error: ' . $e->getMessage());
            throw $e; // propagate to FeedGenerationJob to update feed status

        }
    }

    private function generateInventoryFeed($listingInfo, $identifier, $feedInfo)
    {
        try {
            $listingId = $listingInfo->id;
            //create afeed like this {"InventoryHeader":{"version":"1.4"},"Inventory":[{"sku":"Z41-LARWJD","quantity":{"unit":"EACH","amount":500}}]}
            $listingItems = ListingItemLink::where('listing_id', $listingId)->cursor();

            $jsonFeed = [
                'InventoryHeader' => [
                    'version' => '1.4'
                ],
                'Inventory' => []
            ];

            foreach ($listingItems as $listingItem) {
                $item = $listingItem->item;
                $product = [
                    'sku' => $item->sku,
                    'quantity' => [
                        'unit' => 'EACH',
                        'amount' => $item->quantity
                    ]
                ];
                $jsonFeed['Inventory'][] = $product;
            }

            Log::info('Listing Feed Type: ' . $feedInfo->feed_type);
            if ($feedInfo->feed_type == FeedTypes::CREATE) {
                FileUtility::saveToFile(public_path('feeds/walmart/I_' . $identifier . '.json'), json_encode($jsonFeed));
            } else {
                FileUtility::saveToFile(public_path('feeds/walmart/' . $identifier . '.json'), json_encode($jsonFeed));
            }
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Generate Inventory Feed Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['listingId'=>$listingId]);

            Log::error('Error: ' . $e->getMessage());
            throw $e; // propagate to FeedGenerationJob to update feed status

        }
    }

    private function generatePriceFeed($listingInfo, $identifier)
    {
        // create a feed like this {"PriceHeader":{"version":"1.7"},"Price":[{"sku":"D93-JNRVJY","pricing":[{"currentPrice":{"currency":"USD","amount":11.99},"currentPriceType":"BASE"}]}]}

        try {
            $listingId = $listingInfo->id;
            $listingItems = ListingItemLink::where('listing_id', $listingId)->cursor();

            $jsonFeed = [
                'PriceHeader' => [
                    'version' => '1.7'
                ],
                'Price' => []
            ];

            foreach ($listingItems as $listingItem) {
                $item = $listingItem->item;
                $product = [
                    'sku' => $item->sku,
                    'pricing' => [
                        [
                            'currentPrice' => [
                                'currency' => 'USD',
                                'amount' => $item->price
                            ],
                            'currentPriceType' => 'BASE'
                        ]
                    ]
                ];
                $jsonFeed['Price'][] = $product;
            }

            FileUtility::saveToFile(public_path('feeds/walmart/' . $identifier . '.json'), json_encode($jsonFeed));
        } catch (\Throwable $e) {

            CriticalErrorService::report('Walmart Generate Price Feed Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['listingId'=>$listingId]);

            Log::error('Error: ' . $e->getMessage());
            throw $e; // propagate to FeedGenerationJob to update feed status

        }
    }

    public function getOrders($store)
    {
        try {
            if (!isset($store->seller_id) || !isset($store->secret_key)) {
                Log::info("Error in Walmart Orders : No Secret Key Found");
                return null;
            }
            $authService = new WalmartAuthService($store->seller_id, $store->secret_key);
            $last_synchronization = OrderSynchronization::where('store_id', $store->id)->where('synchronization_type', OrderSyncronisationType::ORDER)->orderBy('last_order_update_date', 'desc')->orderBy('updated_at', 'desc')->first();
            $filterStartDate = OrderUtility::getLastSyncDate($store->id, OrderSyncronisationType::ORDER);
            $filterStartDateFormatted = date('Y-m-d\TH:i:s\Z', strtotime($filterStartDate));

            Log::info("Walmart Orders Start Date : " . json_encode($last_synchronization));

            $response = $authService->getOrders($filterStartDateFormatted, $last_synchronization->cursor ?? null);

            if (!isset($response)) {
                Log::info("Error in Walmart Orders : ");
                return null;
            }

//            Log::info('Walmart Orders Response: ' . json_encode($response));
            if (isset($response['list']['meta']['totalCount']) && $response['list']['meta']['totalCount'] == 0) {
                Log::info("No Orders Found");
                return null;
            }

            $nextCursor = $response['list']['meta']['nextCursor'];

            $created_by = auth()->user()->name ?? 'admin';
            $synchronizeArr = [
                'store_id' => $store->id,
                'synchronization_type' => OrderSyncronisationType::ORDER,
                'filter_start_date' => $filterStartDate,
                'filter_end_date' => now(),
                'created_by' => $created_by,
                'cursor' => $nextCursor
            ];
            Log::info('Order Synchronization: ' . json_encode($synchronizeArr));
            $order_synchronization = OrderSynchronization::create($synchronizeArr);

            if (isset($response['list']['elements']['order'])) {
                $noOfOrder = 0;
                $last_order_update_date = $order_synchronization->last_order_update_date ?? null;
                foreach ($response['list']['elements']['order'] as $sorder) {
                    $order = Order::where('order_id', $sorder['customerOrderId'])->where('purchase_order_id', $sorder['purchaseOrderId'])->first();

                    if (isset($order) && ($order->order_status == OrderStatus::Canceled)) {
                        continue;
                    }

                    $persist = false;
                    $statusChange = false;

                    if ($order == null) {
                        $order = Order::updateOrCreate([
                            'order_id' => $sorder['customerOrderId'],
                            'purchase_order_id' => $sorder['purchaseOrderId'],
                        ], [
                            'order_id' => $sorder['customerOrderId'],
                            'purchase_order_id' => $sorder['purchaseOrderId'],
                            'order_date' => date('Y-m-d H:i:s', $sorder['orderDate'] / 1000),
                            'order_status' => OrderStatus::Synchronizing,
                            'store_id' => $store->id,
                            'order_synchronization_id' => $order_synchronization->id
                        ]);
                        $persist = true;
                        $statusChange = true;
                    } else {
                        // TODO Need To implement status change
                        $statusChange = true;
                    }

                    if ($statusChange) {
                        OrderUtility::mapWalmartOrders($order, $sorder, $store);
                    }

                    if ($last_order_update_date === null || strtotime($sorder['orderDate'] / 1000) > strtotime($last_order_update_date)) {
                        $last_order_update_date = date('Y-m-d H:i:s', $sorder['orderDate'] / 1000);
                    }
                    $noOfOrder++;
                }

                if (isset($last_synchronization) && strtotime($last_synchronization->last_order_update_date) > strtotime($last_order_update_date)) {
                    $last_order_update_date = date('Y-m-d H:i:s', strtotime($last_synchronization->last_order_update_date));
                }
                $order_synchronization->update(['number_of_items' => $noOfOrder, 'last_order_update_date' => $last_order_update_date]);
            }

            return $response;
        } catch (\Exception $e) {

            $extraInfo = [
                'store_id' => $store->id
            ];
            \App\Helpers\ErrorLogger::log($e, __METHOD__, $extraInfo);

            CriticalErrorService::report('Error in Walmart Get Orders', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],$extraInfo);

            Log::error("Error in Walmart Orders: " . $e->getMessage());
            return null;
        }
    }

    public function getLatestOrder($store)
    {
        try {
            if (!isset($store->seller_id) || !isset($store->secret_key)) {
                Log::info("Error in Walmart Orders : No Secret Key Found");
                return null;
            }
            $authService = new WalmartAuthService($store->seller_id, $store->secret_key);
            $filterStartDateFormatted = now()->subDays(2)->toIso8601String();

            $response = $authService->getOrders($filterStartDateFormatted, null, 1);

            if (!isset($response)) {
                Log::info("Error in Walmart Orders : ");
                return null;
            }

//            Log::info('Walmart Orders Response: ' . json_encode($response));
            if (isset($response['list']['meta']['totalCount']) && $response['list']['meta']['totalCount'] == 0) {
                Log::info("No Orders Found");
                return null;
            }

            $data = [];
            if (isset($response['list']['elements']['order'])) {
                foreach ($response['list']['elements']['order'] as $sorder) {
                    $data['order_id'] = $sorder['customerOrderId'];
                    $data['order_date'] = date('Y-m-d H:i:s', $sorder['orderDate'] / 1000);
                }
            }

            return $data;

        } catch (\Exception $e) {
            Log::error("Error in Walmart Orders: " . $e->getMessage());
            return null;
        }
    }

    public function syncAttributes($store)
    {
        // TODO: Implement syncAttributes() method.
    }

    public function getfeedType($feedType)
    {
        switch ($feedType) {
            case FeedTypes::RESUBMIT:
            case FeedTypes::CREATE:
                return 'MP_ITEM';
            // case FeedTypes::IMAGE_UPDATE:
            //     return 'MPItem';
            case FeedTypes::DELETE:
                return 'RETIRE_ITEM';
            case FeedTypes::SHIPMENT_UPDATE:
                return 'RETIRE_ITEM';
            case FeedTypes::INVENTORY:
                return 'inventory';
            case FeedTypes::PRICE:
                return 'price';
            default:
                return '';
        }
    }

    private function callShipmentUpdateFeed($feedId)
    {
        $listingInfo = ListingFeed::where('id', $feedId)->first();
        $store = $listingInfo->store;

        $orderItems = OrderItem::where('order_id', $listingInfo->listing_id)->get();

        foreach ($orderItems as $item) {
            $orderLine = [
                'lineNumber' => 1,
                'orderLineStatuses' => [
                    'orderLineStatus' => [
                        [
                            'cancellationReason' => 'CANCEL_REQUESTED_BY_CUSTOMER',
                            'statusCode' => 'CANCELLED',
                            'status' => 'CANCELLED',
                            'statusQuantity' => [
                                'amount' => 10
                            ]
                        ]
                    ]
                ]
            ];
        }

        $cancelOrder = [
            'orderCancellation'
        ];
    }

    private function callOrderCancelFeed(mixed $feedId)
    {

    }

    public function shipmentUpdate($mainOrderOperation, $orderOperation, $store)
    {
        try {
            $finalData = [];
            $count = 1;
            foreach ($orderOperation->order->orderItem as $item) {
                Log::info('Itema data for the operation :: ' . json_encode($item));
                $Id1 = $item->id1;
                $orderLine = [
                    'lineNumber' => $Id1,
                    'orderLineStatuses' => [
                        'orderLineStatus' => [
                            [
                                'status' => 'Shipped',
                                'statusQuantity' => [
                                    'unitOfMeasurement' => 'EACH',
                                    'amount' => $item->quantity
                                ],
                                'trackingInfo' => [
                                    "shipDateTime" => date('Y-m-d\TH:i:sP'),
                                    "carrierName" => [
                                        "carrier" => $mainOrderOperation->carrier->name,
                                    ],
                                    "methodCode" => 'Standard',
                                    "trackingNumber" => $mainOrderOperation->tracking_number,
                                ]
                            ]
                        ]
                    ]
                ];

                $finalData['orderShipment']['orderLines']['orderLine'][] = $orderLine;
                $count++;
            }

            Log::info('Final data for the operation change :: ' . json_encode($finalData));

            $authService = new WalmartAuthService($store->seller_id, $store->secret_key);
            $response = $authService->shipOrder($orderOperation->order->purchase_order_id, $finalData);

            Log::info('Walmart ship order response: ' . json_encode($response));

            if (isset($response)) {
                $orderResp = $response['order'];
                Log::info('Walmart Ship order response: ' . json_encode($orderResp));
                if (isset($orderResp) && isset($orderResp['purchaseOrderId']) && $orderResp['purchaseOrderId'] == $orderOperation->order->purchase_order_id) {
                    Log::info('Walmart ship order successful: ' . json_encode($orderResp));
                    $orderOperation->update(['status' => OrderOperationStatus::MarkAsShipped, 'ship_date' => now()]);
                    if (isset($orderOperation->order_id)) {
                        $order = Order::findOrFail($orderOperation->order_id);
                        $order->update(['order_status' => OrderStatus::Shipped]);
                    }

                    if (isset($orderOperation->order->orderItem)) {
                        foreach ($orderOperation->order->orderItem as $o_item) {
                            $item_qty = $o_item->quantity;
                            $orderItem = OrderItem::findOrFail($o_item->id);
                            $orderItem->update(['shipped_quantity' => $item_qty]);
                        }
                    }
                    $success = true;
                } else {
                    Log::info('Walmart ship order error: ' . json_encode($response));
                    $success = false;
                }
            } else {
                Log::info('Walmart ship order error: No response received');
                $success = false;
            }
            return $success;
        }catch (\Throwable $e){

            CriticalErrorService::report('Walmart Shipment Update Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ],['store_name'=>$store->name]);
        }
    }

    /**
     * Replace the tracking number on order lines already shipped in Walmart. The ship order lines call
     * updates the tracking of shipped lines when processMode is PARTIAL_UPDATE.
     * https://developer.walmart.com/us-marketplace/reference/shippingupdates
     */
    public function updateTrackingNumber($orderOperation): array
    {
        $carrierCode = ShippingUtility::marketplaceCarrierCode($orderOperation);
        if (!$carrierCode) {
            return ['success' => false, 'message' => 'Walmart does not accept ' . ($orderOperation->carrier->name ?? 'this carrier') . ' as a carrier. Please choose USPS, UPS, FedEx or DHL.'];
        }

        $purchaseOrderId = $orderOperation->order->purchase_order_id;
        // The copy keeps the original ship date; editing the tracking does not move it.
        $shipDateTime = date('Y-m-d\TH:i:sP', $orderOperation->ship_date ? strtotime($orderOperation->ship_date) : time());

        $finalData = ['orderShipment' => ['processMode' => 'PARTIAL_UPDATE']];
        foreach ($orderOperation->order->orderItem as $item) {
            $finalData['orderShipment']['orderLines']['orderLine'][] = [
                'lineNumber' => $item->id1,
                'orderLineStatuses' => [
                    'orderLineStatus' => [
                        [
                            'status' => 'Shipped',
                            'statusQuantity' => [
                                'unitOfMeasurement' => 'EACH',
                                'amount' => $item->quantity
                            ],
                            'trackingInfo' => [
                                'shipDateTime' => $shipDateTime,
                                'carrierName' => [
                                    'carrier' => $carrierCode,
                                ],
                                'methodCode' => 'Standard',
                                'trackingNumber' => $orderOperation->tracking_number,
                            ]
                        ]
                    ]
                ]
            ];
        }


        try {
            $store = $orderOperation->store;
            $authService = new WalmartAuthService($store->seller_id, $store->secret_key);
            $response = $authService->shipOrder($purchaseOrderId, $finalData);
            Log::info('Walmart tracking number update response for PO ' . $purchaseOrderId . ': ' . json_encode($response));
        } catch (\Throwable $e) {
            Log::info('Walmart tracking number update error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Walmart did not accept the new tracking number: ' . $e->getMessage()];
        }

        // shipOrder returns nothing when Walmart rejects the call (the error is logged there).
        if (($response['order']['purchaseOrderId'] ?? null) != $purchaseOrderId) {
            return ['success' => false, 'message' => 'Walmart did not accept the new tracking number.'];
        }

        return ['success' => true, 'message' => ''];
    }

    private function getVisibleAttributes($categoryNames, $store)
    {
        $authService = new WalmartAuthService($store->seller_id, $store->secret_key);
        $specifications = $authService->getProductSpecifications('MP_ITEM', '5.0.20250828-17_32_59-api', $categoryNames);
        $resultMap = [];
        if (isset($specifications)) {
            $specMap = $specifications['schema']['properties']['MPItem']['items']['properties']['Visible']['properties'] ?? [];
            foreach ($specMap as $categoryKey => $specification) {
                $allProperties = [];
                if (isset($specification['properties'])) {
                    foreach ($specification['properties'] as $propKey => $property) {
                        $allProperties[] = $propKey;
                    }
                    $resultMap[$categoryKey] = $allProperties;
                }
            }
        }
        return $resultMap;
    }

    private function getProductSpecifications($listingItem)
    {
        $itemDetail = $listingItem->item;
        $storeProduct = $itemDetail->storeProduct;
        $product = $storeProduct->product;

        $productDataA = ProductSpecification::where('product_id', $product->product_id)
            ->where('store_type_id', $storeProduct->store->store_type_id)->get();
        $productData = [];

        foreach ($productDataA as $data) {
            $productData[$data->name] = $data->calculated_value();
        }

        $compatibleModels = [];
        foreach ($listingItem->listingItem->devices as $k => $device) {
            Log::info('Device Name ' . $device->device->name);
            $compatibleModels[] = strtolower($device->device->name);
        }
        $productData['Compatible Model'] = $compatibleModels;

        return $productData;
    }

    public function resubmitFailedItems($listingId, $maxRetry = 3)
    {
        try {
            // 1. Get failed SKUs from the feed, within retry limit
            $failedItems = ListingItemLink::select('listing_item.id', 'listing_item.sku')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.listing_id', $listingId)->where('listing_item.sync_status', ListingSyncStatus::Unsynchronize)->where('listing_item.submit_count', '<=', $maxRetry)->get();

            if ($failedItems->isEmpty()) {
                return null;
            }

            $skuFilter = $failedItems->pluck('sku')->unique()->values()->all();

            return DB::transaction(function () use ($listingId, $skuFilter, $failedItems) {

                $listingInfo = Listing::with('store')->where('id', $listingId)->first();
                $store = $listingInfo->store;

                $feedInfo = ListingFeed::where('listing_id', $listingId)->first();

                // 2. Create a new ListingFeed row for this resubmit
                $created_by = auth()->user()->name ?? 'admin';

                $feedData = array(
                    'listing_id' => $listingId,
                    'status' => FeedStatus::CREATED,
                    'feed_type' => FeedTypes::RESUBMIT,
                    'store_id' => $listingInfo->store_id,
                    'number_of_items' => count($skuFilter),
                    'created_by' => $created_by
                );

                // Always a new row: reusing the listing's previous RESUBMIT row would reset
                // an already processed feed back to CREATED on the dashboard.
                $newFeed = ListingFeed::create($feedData);

                $xmlContent = $this->generateCreateFeed($listingInfo, $listingId, $skuFilter);

                if (isset($store->auto_submit_listing) && $store->auto_submit_listing == 1) {
                    $this->submitFeed($newFeed->id, $listingId);

                    // 5. Increase submit_count for items we just resubmitted
                    ListingItem::whereIn('id', $failedItems->pluck('id'))
                        ->update([
                            'submit_count' => DB::raw('submit_count + 1'),
                        ]);
                }

                return $newFeed;
            });
        }catch (\Throwable $e) {

            CriticalErrorService::report('Walmart resubmitFailedItems Failed', [
                'marketplace' => 'Walmart',
                'reason' => $e->getMessage() . ' in file: ' . $e->getFile() . ' on line: ' . $e->getLine() ?? 'Unknown',
                'method' => __METHOD__
            ]);

            Log::error('Error: ' . $e->getMessage());

        }
    }
}
