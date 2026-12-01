<?php

namespace App\Services\Marketplace\Service;

use App\Constants\ListingStatus;
use App\Constants\OrderStatus;
use App\Models\Order;
use DateTime;
use App\Constants\FeedStatus;
use App\Constants\FeedTypes;
use App\Constants\ListingSyncStatus;
use App\Constants\OrderSyncronisationType;
use App\Models\Listing;
use App\Models\ListingFeed;
use App\Models\ListingItem;
use App\Models\ListingItemDetail;
use App\Models\ListingItemLink;
use App\Models\ListingItemProductImage;
use App\Models\ListingTemplate;
use App\Models\OrderSynchronization;
use App\Models\ProductImageAlternative;
use App\Models\ProductKeyFeatures;
use App\Models\ProductSpecification;
use App\Models\ProductTitleKeyword;
use App\Models\StorePage;
use App\Models\StoreProduct;
use App\Models\StoreType;
use App\Models\SysFile;
use App\Services\Auth\EbayAuthService;
use App\Services\Marketplace\Contracts\MarketplaceServiceInterface;
use App\Utils\ListingUtility;
use App\Utils\order\OrderUtility;
use App\Utils\order\ShippingUtility;
use App\Utils\Spintax;
use App\Utils\XmlUtility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EbayService implements MarketplaceServiceInterface
{

    private $version = '1250';

    /**
     * The PictureURL to send for one listing image, or null to leave it out.
     *
     * eBay rejects an item that mixes self hosted and eBay hosted (EPS) pictures
     * (error 20004), so only i.ebayimg.com pictures are sent. A row that still
     * holds our own media path (ListingItemImageCreate could not put it on EPS)
     * is skipped.
     */
    private function resolveEbayPictureUrl(ListingItemProductImage $image, $fileSystem, $sku): ?string
    {
        if (strpos((string) $image->path, 'ebayimg') !== false) {
            return $image->path;
        }

        Log::warning('[EbayService] Skipping picture that is not hosted on eBay EPS', [
            'sku' => $sku,
            'listing_item_product_image_id' => $image->id,
            'url' => $fileSystem->url_base_path . $image->path,
        ]);

        return null;
    }

    public function generateFeed($listingId, $feedId = null)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $identifier = $feedId ?: $listingId;

        // Generate feed for eBay
        switch ($listingInfo->feed_type) {
            case FeedTypes::CREATE:
                $this->generateCreateFeed($listingInfo, $identifier);
                break;
            case FeedTypes::SHIPMENT_UPDATE:
                $this->generateShipmentUpdateFeed($listingInfo, $identifier);
                break;
            case FeedTypes::DELETE:
                $this->generateDeleteFeed($listingInfo, $identifier);
                break;
            case FeedTypes::INVENTORY:
                $this->generatePriceFeed($listingInfo, $identifier);
                break;
            case FeedTypes::PRICE:
                $this->generatePriceFeed($listingInfo, $identifier);
                break;
            default:
                break;
        }

        // create entry for file
        $filePath = public_path('feeds/ebay/' . $identifier . '.xml');
        /* create listing feed */
        return $filePath;
    }

    public function generateCreateFeed($listingInfo, $identifier, $skuFilter = [])
    {
        // Generate feed for Ebay
        $listingItems = ListingItemLink::with('listingItem', 'listingItem.brand', 'listingItem.devices', 'listingItem.devices.device', 'listingItem.storeProduct', 'listingItem.storeProduct.product', 'listingItem.storeProduct.product.color', 'listingItem.storeProduct.store', 'listingItem.storeProduct.StoreTypeCategory', 'listingItem.storeProduct.productImages')->where('listing_id', $listingInfo->id)->get();
        $fileSystem = $listingInfo->store->fileSystem;
        $version = $this->version;

        /*echo '<pre>';
        print_r($listingItems);
        echo '</pre>';die;*/

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><BulkDataExchangeRequests xmlns="urn:ebay:apis:eBLBaseComponents"></BulkDataExchangeRequests>');

        // Add Header
        $header = $xml->addChild('Header');
        $header->addChild('SiteID', '0');
        $header->addChild('Version', $version);

        foreach ($listingItems as $key => $listingItem) {
            $itemDetail = $listingItem->item;

            if (!$itemDetail) {
                continue;
            }

            if (!empty($skuFilter) && !in_array($itemDetail->sku, $skuFilter, true)) {
                continue;
            }

            /*echo '<pre>';
            print_r($itemDetail);
            echo '</pre>';die;*/
            $description = htmlspecialchars($itemDetail->description);
            $store_id = $listingItem->listingItem->storeProduct->store->id;
            $store = $listingItem->listingItem->storeProduct->store;
            $listing_template_id = $listingItem->listingItem->storeProduct->store->listing_template_id;
            $product = $listingItem->listingItem->storeProduct->product;
            if ($listing_template_id != '') {
                $listing_template = ListingTemplate::findOrFail($listing_template_id)->toArray();
                /*echo '<pre>';
                print_r($listing_template['code']);
                echo '</pre>';die;*/
                $template = $listing_template['code'];

                $productTitle = $itemDetail->title;

                $descriptionParagraphs = explode(PHP_EOL, $description);
                $keyFeatures = ProductKeyFeatures::where('product_id', $product->product_id)->orderBy('sort_order')->get();
                $shippingText = StorePage::getStorePageByPageType($store_id, 2);
                $returnsPage = StorePage::with('PageType')->where('store_id', $store_id)->where('page_type', '3')->first();
                $returnsPageContent = \Blade::render($returnsPage->text, compact('store'));
                $returnsText = explode(PHP_EOL, $returnsPageContent);
                $paymentText = StorePage::getStorePageByPageType($store_id, 4);
                $feedbackText = StorePage::getStorePageByPageType($store_id, 8);
                $returnPolicyText = StorePage::getStorePageByPageType($store_id, 10);
                $images = ListingItemProductImage::where('listing_item_id', $itemDetail->id)->get();
                $storeDetails = [
                    'logoUrl' => '',
                    'feedbackUrl' => '',
                    'storeUrl' => '',
                    'contactUsUrl' => '',
                    'aboutUsUrl' => '',
                    'newsletterUrl' => '',
                    'copyrightText' => ''
                ];
                $pimages = [];
                foreach ($images as $image) {
                    if ($image->productImage) {
                        $imagesPath = $fileSystem->url_base_path . $image->path;
                        $pimages[] = $imagesPath;
                    }
                }

                $html = \Blade::render($template, compact('store', 'productTitle', 'keyFeatures', 'shippingText', 'paymentText', 'feedbackText', 'returnPolicyText', 'returnsText', 'descriptionParagraphs', 'pimages', 'product', 'storeDetails'));
                $description = preg_replace('/\s+/', ' ', trim($html));
            }

            $store_type_detail = StoreType::getStoreTypeDetailById($store_id);
            $max_title_length = $store_type_detail->max_title_length;

            $storeProduct = StoreProduct::where('product_id', $product->product_id)->where('store_id', $store_id)->first();
            //$variationtitle = ListingUtility::generateTitle($storeProduct, true, $max_title_length);

            $shortkeywords = ProductTitleKeyword::select('keyword')->where('product_id', $product->product_id)->orderBy('priority', 'asc')->limit(3)->get()->toArray();
            $longkeywords = ProductTitleKeyword::select('keyword')->where('product_id', $product->product_id)->orderBy('priority', 'asc')->offset(3)->limit(2)->get()->toArray();


            ///echo $description;die;

            // Add AddFixedPriceItemRequest
            if(isset($listingInfo->re_list) && ($listingInfo->re_list == 1)){
                $addFixedPriceItemRequest = $xml->addChild('ReviseFixedPriceItemRequest', null, 'urn:ebay:apis:eBLBaseComponents');
            } else {
                $addFixedPriceItemRequest = $xml->addChild('AddFixedPriceItemRequest', null, 'urn:ebay:apis:eBLBaseComponents');
            }
            $addFixedPriceItemRequest->addChild('ErrorLanguage', 'en_US');
            $addFixedPriceItemRequest->addChild('Version', $version);
            //$addFixedPriceItemRequest->addChild('WarningLevel', 'High');

            // Add Item details
            $item = $addFixedPriceItemRequest->addChild('Item');
            if (isset($itemDetail->store_sku) && $itemDetail->store_sku != '') {
                $item->addChild('ItemID', $itemDetail->store_sku);
            }
            //$item->addChild('CategoryMappingAllowed', 'true');
            $item->addChild('Country', 'US');
            $item->addChild('Currency', 'USD');
            $item->addChild('Description', $description);
            $item->addChild('ListingDuration', 'GTC');
            $item->addChild('ListingType', 'FixedPriceItem');
            $item->addChild('Location', '06473');

            //Log::info('Listing Item Id : ' . json_encode($itemDetail->id));
            //Log::info('Listing Item StoreProduct : ' . json_encode($itemDetail->storeProduct));
            //Log::info('Listing Item StoreCategory : ' . json_encode($itemDetail->storeProduct->StoreTypeCategory));
            //Log::info('Listing Item Id : ' . json_encode($listingItem->listingItem));
            // Add PrimaryCategory
            $primaryCategory = $item->addChild('PrimaryCategory');
            $primaryCategory->addChild('CategoryID', (isset($listingItem->listingItem->storeProduct->StoreTypeCategory) && !empty($listingItem->listingItem->storeProduct->StoreTypeCategory)) ? $listingItem->listingItem->storeProduct->StoreTypeCategory->store_type_code : '');

            // Add ProductListingDetails
            if (isset($listingItem->listingItem->storeProduct->store) && !empty($listingItem->listingItem->storeProduct->store)) {
                $productListingDetails = $item->addChild('ProductListingDetails');
                $brandMPN = $productListingDetails->addChild('BrandMPN');
                $brandMPN->addChild('Brand', $listingItem->listingItem->storeProduct->store->name);
                $brandMPN->addChild('MPN', $itemDetail->mpn);
            }

            // Add ShippingDetails
            $shippingDetails = $item->addChild('ShippingDetails');
            $shippingServiceOptions = $shippingDetails->addChild('ShippingServiceOptions');
            $shippingServiceOptions->addChild('ShippingService', 'ShippingMethodStandard');
            $shippingServiceOptions->addChild('ShippingServiceCost', '0.0')->addAttribute('currencyID', 'USD');
            $shippingServiceOptions->addChild('ShippingServiceAdditionalCost', '0.0')->addAttribute('currencyID', 'USD');
            $shippingServiceOptions->addChild('ShippingServicePriority', '1');
            $shippingServiceOptions->addChild('FreeShipping', 'true');
            $shippingDetails->addChild('ShippingType', 'Flat');

            $item->addChild('Site', 'US');
            $item->addChild('Title', htmlspecialchars($itemDetail->title));
            $item->addChild('SKU', $itemDetail->sku);

            // Add PictureDetails
            $pictureDetails = $item->addChild('PictureDetails');
            // select() keeps the joined product_images.id / main_image from overwriting this row's own columns.
            $images = ListingItemProductImage::select('listing_item_product_images.*')->leftJoin('product_images', 'product_images.id', '=', 'listing_item_product_images.product_image_id')->where('listing_item_product_images.listing_item_id', $itemDetail->id)->orderBy('listing_item_product_images.main_image', 'desc')->get();
            $pictureCount = 0;
            foreach ($images as $image) {
                if ($image->productImage) {
                    $imagesPath = $this->resolveEbayPictureUrl($image, $fileSystem, $itemDetail->sku);
                    if ($imagesPath === null) {
                        continue;
                    }
                    $pictureDetails->addChild('PictureURL', $imagesPath);
                    $pictureCount++;
                }
            }
            if ($pictureCount === 0) {
                Log::warning('[EbayService] Item has no eBay hosted pictures, eBay will reject it', ['sku' => $itemDetail->sku]);
            }
            /*if(isset($itemDetail->storeProduct->productImages) && !empty($itemDetail->storeProduct->productImages)){
                foreach($itemDetail->storeProduct->productImages as $image){
                    $pictureDetails->addChild('PictureURL', asset('storage/product_images/'. $image->image));
                }
            }*/

            $item->addChild('DispatchTimeMax', $store->default_handling_time ?? 1);


            // Add ItemSpecifics
            if (isset($listingItem->listingItem->storeProduct->StoreTypeCategory) && !empty($listingItem->listingItem->storeProduct->StoreTypeCategory)) {
                $itemSpecifics = $item->addChild('ItemSpecifics');
                if (isset($listingItem->listingItem->devices) && count($listingItem->listingItem->devices ?? []) > 0) {
                    foreach ($listingItem->listingItem->devices as $k => $device) {
                        if ($k >= 30) {
                            break;
                        }
                        if (strtolower($listingItem->listingItem->brand->name) == 'apple' || strtolower($listingItem->listingItem->brand->name) == 'unlocked') {
                            $fitModel[] = (isset($listingItem->listingItem->brand)) ? $device->device->name : '';
                        } else {
                            $fitModel[] = (isset($listingItem->listingItem->brand)) ? $listingItem->listingItem->brand->name . ' ' . $device->device->name : '';
                        }
                    }
                } else {
                    if (strtolower($listingItem->listingItem->brand->name) == 'apple' || strtolower($listingItem->listingItem->brand->name) == 'unlocked') {
                        $fitModel[] = (isset($listingItem->listingItem->brand)) ? $listingItem->listingItem->device->name : '';
                    } else {
                        $fitModel[] = (isset($listingItem->listingItem->brand)) ? $listingItem->listingItem->brand->name . ' ' . $listingItem->listingItem->device->name : '';
                    }
                }
                sort($fitModel);
                $specifics = [
                    ['Type', $listingItem->listingItem->storeProduct->StoreTypeCategory->name],
                    /* ['Fits Model', $fitModel],*/
                    ['Brand', $listingItem->listingItem->storeProduct->store->name],
                    ['MPN', $itemDetail->mpn],
                    ['Model', $itemDetail->mpn],
                ];

                /*echo '<pre>';
                print_r($fitModel);
                echo '</pre>';die;*/

                foreach ($specifics as $specific) {
                    $nameValueList = $itemSpecifics->addChild('NameValueList');
                    $nameValueList->addChild('Name', htmlspecialchars($specific[0]));
                    if ($specific[0] == 'Fits Model') {
                        if (is_array($specific[1])) {
                            $prevModel = [];
                            foreach ($specific[1] as $fmodle) {
                                if (!in_array($fmodle, $prevModel)) {
                                    $nameValueList->addChild('Value', htmlspecialchars($fmodle));
                                }
                                $prevModel[] = $fmodle;
                            }
                        }
                    } else {
                        $nameValueList->addChild('Value', htmlspecialchars($specific[1]));
                    }
                }

                if (isset($listingItem->listingItem->storeProduct->product->color) && $listingItem->listingItem->storeProduct->product->color->name != '') {
                    //$specifics['Color'] = $listingItem->listingItem->storeProduct->product->color->name;
                    $nameValueList = $itemSpecifics->addChild('NameValueList');
                    $nameValueList->addChild('Name', 'Color');
                    $nameValueList->addChild('Value', $listingItem->listingItem->storeProduct->product->color->name);
                }

                $productSpecification = ProductSpecification::where('product_id', $product->product_id)->where('store_type_id', $store_type_detail->id)->get();
                if (count($productSpecification ?? []) > 0) {
                    foreach ($productSpecification as $specificaiton) {

                        $nameValueList = $itemSpecifics->addChild('NameValueList');
                        $nameValueList->addChild('Name', htmlspecialchars($specificaiton->name));
                        if (str_contains($specificaiton->calculated_value(), ',')) {
                            if (strtolower($specificaiton->name) != 'type') {
                                $values = explode(',', $specificaiton->calculated_value());
                            } else {
                                $values = $specificaiton->calculated_value();
                            }
                            if (is_array($values)) {
                                foreach ($values as $val) {
                                    $nameValueList->addChild('Value', htmlspecialchars($val));
                                }
                            } else {
                                $nameValueList->addChild('Value', htmlspecialchars($values));
                            }
                        } else {
                            $nameValueList->addChild('Value', htmlspecialchars($specificaiton->calculated_value()));
                        }
                    }
                }
            }


            // Add ReturnPolicy
            $returnPolicy = $item->addChild('ReturnPolicy');
            $returnPolicy->addChild('RefundOption', 'MoneyBack');
            $returnPolicy->addChild('ReturnsAcceptedOption', 'ReturnsAccepted');
            $returnPolicy->addChild('ShippingCostPaidByOption', 'Seller');

            // Add InventoryTrackingMethod
            $item->addChild('InventoryTrackingMethod', 'SKU');

            // Add Variations
            $variations = $item->addChild('Variations');

            $field = 'brands.id as brand_id';
            if ($listingInfo->include_carriers || $listingInfo->carrier_combo) {
                $field = 'carrier.name as carrier_name';
            }
            $variationDataQuery = ListingItemDetail::select('listing_item_detail.*', 'brands.name as brand_name', 'device.name as device_name', $field)->with('device', 'device.brand', 'carrier');
            $variationDataQuery->leftJoin('device', 'device.id', '=', 'listing_item_detail.device_id');
            $variationDataQuery->leftJoin('brands', 'brands.id', '=', 'device.brand_id');

            if ($listingInfo->include_carriers || $listingInfo->carrier_combo) {
                $variationDataQuery->leftJoin('carrier', 'carrier.id', '=', 'listing_item_detail.device_carrier_id');
            }
            $variationDataQuery->where('listing_item_id', $itemDetail->id);
            if ($listingInfo->include_carriers || $listingInfo->carrier_combo) {
                $variationDataQuery->orderBy('carrier.name', 'ASC');
            }
            $variationDataQuery->orderBy('brands.name', 'ASC');
            $variationDataQuery->orderBy('device.name', 'ASC');
            //$variationDataQuery->orderBy('listing_item_detail.created_at','ASC');
            $variationData = $variationDataQuery->get();

            /*echo '<pre>';
            print_r($variationData);
            echo '</pre>';die;*/
            $compatibleModels = $compatibleCarriers = [];
            if (!empty((array)$variationData)) {
                foreach ($variationData as $variant) {
                    $variation = $variations->addChild('Variation');
                    $variation->addChild('SKU', $variant->sku);
                    $variation->addChild('StartPrice', $itemDetail->price);
                    $variation->addChild('Quantity', $itemDetail->quantity);
                    $variationSpecifics = $variation->addChild('VariationSpecifics');
                    if (($listingInfo->carrier_combo) && isset($variant->carrier)) {
                        $nameValueList = $variationSpecifics->addChild('NameValueList');
                        $nameValueList->addChild('Name', 'Choose Your Carrier');
                        $nameValueList->addChild('Value', $variant->carrier->name);
                        $compatibleCarriers[] = $variant->carrier->name;
                    }
                    $nameValueList1 = $variationSpecifics->addChild('NameValueList');
                    $nameValueList1->addChild('Name', 'Compatible Model');
                    if (strtolower($variant->device->brand->name) == 'apple' || strtolower($variant->device->brand->name) == 'unlocked') {
                        if ($listingInfo->include_carriers && !$listingInfo->carrier_combo && isset($variant->carrier)) {
                            if (strtolower($variant->carrier->name) == 'unlocked') {
                                $deviceName = $variant->device->name;
                                $compatibleModels[] = $variant->device->name;
                            } else {
                                $deviceName = $variant->carrier->name . ' ' . $variant->device->name;
                                $compatibleModels[] = $variant->carrier->name . ' ' . $variant->device->name;
                            }
                        } else {
                            $deviceName = $variant->device->name;
                            $compatibleModels[] = $variant->device->brand->name . ' ' . $variant->device->name;
                        }
                        $deviceName = str_replace('"', '', $deviceName);
                        $nameValueList1->addChild('Value', htmlspecialchars($deviceName));
                        $variationTitle = $this->generateVariationTitle($deviceName, $shortkeywords, $longkeywords, $max_title_length);
                        //$variationTitle = $variationtitle.' '.$variant->device->name;

                    } else {
                        if ($listingInfo->include_carriers && !$listingInfo->carrier_combo && isset($variant->carrier)) {
                            if (strtolower($variant->carrier->name) == 'unlocked') {
                                $deviceName = $variant->device->brand->name . ' ' . $variant->device->name;
                            } else {
                                $deviceName = $variant->carrier->name . ' ' . $variant->device->brand->name . ' ' . $variant->device->name;
                            }
                        } else {
                            $deviceName = $variant->device->brand->name . ' ' . $variant->device->name;
                        }
                        $deviceName = str_replace('"', '', $deviceName);
                        $nameValueList1->addChild('Value', htmlspecialchars($deviceName));
                        $variationTitle = $this->generateVariationTitle($deviceName, $shortkeywords, $longkeywords, $max_title_length);
                        $compatibleModels[] = $deviceName;
                    }

                    $variation->addChild('VariationTitle', htmlspecialchars($variationTitle));
                    $variationDetails = $variation->addChild('VariationProductListingDetails');
                    $variationDetails->addChild('UPC', $itemDetail->upc);
                }
            }

            // Add VariationSpecificsSet
            $variationSpecificsSet = $variations->addChild('VariationSpecificsSet');
            if (($listingInfo->carrier_combo) && isset($variant->carrier)) {
                $nameValueList = $variationSpecificsSet->addChild('NameValueList');
                $nameValueList->addChild('Name', 'Choose Your Carrier');
                sort($compatibleCarriers);
                $lastvariant = null;
                foreach ($compatibleCarriers as $carrier) {
                    if ($lastvariant != $carrier) {
                        $nameValueList->addChild('Value', $carrier);
                    }
                    $lastvariant = $carrier;
                }
            }
            $nameValueList2 = $variationSpecificsSet->addChild('NameValueList');
            $nameValueList2->addChild('Name', 'Compatible Model');
            // sort the compatible models
            sort($compatibleModels);
            $lastmodel = null;
            foreach ($compatibleModels as $model) {
                $model = str_replace('"', '', $model);
                $model = htmlspecialchars($model);
                if ($lastmodel != $model) {
                    if (strpos($model, 'Apple') !== false) {
                        $newmodel = str_replace('Apple', '', $model);
                        $nameValueList2->addChild('Value', trim($newmodel));
                    } else if (strpos($model, 'UNLOCKED') !== false) {
                        $newmodel = str_replace('UNLOCKED', '', $model);
                        $nameValueList2->addChild('Value', trim($newmodel));
                    } else {
                        $nameValueList2->addChild('Value', trim($model));
                    }
                }
                $lastmodel = $model;
            }

            $item->addChild('ConditionID', '1000');
        }

        $xmlContent = $xml->asXML();

        XmlUtility::saveToFile(public_path('feeds/ebay/' . $identifier . '.xml'), $xmlContent);
    }

    private function generateSiteHostedImages($imagepath)
    {

    }

    private function generateVariationTitle($device_name, $short_keywords = [], $long_keywords = [], $max_length = 80)
    {
        $spintax = new Spintax();
        $title_template = "For #device_name - #short_keywords #long_keywords";

        $skeywords = $lkeywords = [];
        if (!empty($short_keywords)) {
            foreach ($short_keywords as $skey) {
                $skeywords[] = $skey['keyword'];
            }
        }
        if (!empty($long_keywords)) {
            foreach ($long_keywords as $lkey) {
                $lkeywords[] = $lkey['keyword'];
            }
        }
        $short_str = implode(' ', $skeywords);
        $short_str = $spintax->process($short_str);
        $long_str = implode(' ', $lkeywords);
        $long_str = $spintax->process($long_str);

        $title = str_replace(
            ['#device_name', '#short_keywords', '#long_keywords'],
            [$device_name, $short_str, $long_str],
            $title_template
        );

        /*if (strlen($title) > $max_length) {
            $title = str_replace($long_str, '', $title);
            $title = trim(preg_replace('/\s+/', ' ', $title));
        }

        if (strlen($title) > $max_length) {
            $title = substr($title, 0, $max_length - 3);
        }*/

        return $title;
    }

    public function generatePriceFeed($listingInfo, $identifier)
    {
        $listingId = $listingInfo->id;
        $listingItems = ListingItemLink::with('listingItem', 'listingItem.brand', 'listingItem.storeProduct', 'listingItem.storeProduct.product', 'listingItem.storeProduct.productImages')->where('listing_id', $listingId)->cursor();
        $version = $this->version;

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><BulkDataExchangeRequests xmlns="urn:ebay:apis:eBLBaseComponents"></BulkDataExchangeRequests>');

        // Add Header
        $header = $xml->addChild('Header');
        $header->addChild('SiteID', '0');
        $header->addChild('Version', $version);

        $index = 1;
        foreach ($listingItems as $listingItem) {

            $itemDetail = $listingItem->item;

            // $inventoryStatus = $addFixedPriceItemRequest->addChild('InventoryStatus');
            // if(isset($itemDetail->store_sku)) {
            //     $inventoryStatus->addChild('ItemID', $itemDetail->store_sku);
            // }
            // $inventoryStatus->addChild('SKU', $itemDetail->sku);
            // $inventoryStatus->addChild('StartPrice', $itemDetail->price)->addAttribute('currencyID', 'USD');;
            // $inventoryStatus->addChild('Quantity', $itemDetail->quantity);

            $variationData = ListingItemDetail::where('listing_item_id', $itemDetail->id)->orderBy('created_at', 'ASC')->get();
            //Log::info('Variation Data : ' . json_encode($variationData));
            if (!empty((array)$variationData)) {
                foreach ($variationData as $variant) {
                    // Add ReviseInventoryStatusRequest
                    $addFixedPriceItemRequest = $xml->addChild('ReviseInventoryStatusRequest', null, 'urn:ebay:apis:eBLBaseComponents');
                    $addFixedPriceItemRequest->addChild('ErrorLanguage', 'en_US');
                    $addFixedPriceItemRequest->addChild('Version', $version);
                    //$addFixedPriceItemRequest->addChild('WarningLevel', 'High');
                    $inventoryStatus = $addFixedPriceItemRequest->addChild('InventoryStatus');
                    if (isset($itemDetail->store_sku)) {
                        $inventoryStatus->addChild('ItemID', $itemDetail->store_sku);
                    }
                    $inventoryStatus->addChild('SKU', $variant->sku);
                    $inventoryStatus->addChild('StartPrice', $itemDetail->price)->addAttribute('currencyID', 'USD');;
                    $inventoryStatus->addChild('Quantity', $itemDetail->quantity);
                }
            }

            $index++;
        }

        $xmlContent = $xml->asXML();

        XmlUtility::saveToFile(public_path('feeds/ebay/' . $identifier . '.xml'), $xmlContent);

    }

    public function generateDeleteFeed($listingInfo, $identifier)
    {
        $listingId = $listingInfo->id;
        $listingItems = ListingItemLink::with('listingItem', 'listingItem.brand', 'listingItem.storeProduct', 'listingItem.storeProduct.product', 'listingItem.storeProduct.productImages')->where('listing_id', $listingId)->cursor();
        $version = $this->version;

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><BulkDataExchangeRequests xmlns="urn:ebay:apis:eBLBaseComponents"></BulkDataExchangeRequests>');

        // Add Header
        $header = $xml->addChild('Header');
        $header->addChild('SiteID', '0');
        $header->addChild('Version', $version);

        $index = 1;
        foreach ($listingItems as $listingItem) {

            $itemDetail = $listingItem->item;
            // Add ReviseInventoryStatusRequest
            $addFixedPriceItemRequest = $xml->addChild('EndFixedPriceItemRequest', null, 'urn:ebay:apis:eBLBaseComponents');
            $addFixedPriceItemRequest->addChild('ErrorLanguage', 'en_US');
            $addFixedPriceItemRequest->addChild('Version', $version);
            //$addFixedPriceItemRequest->addChild('WarningLevel', 'High');
            $addFixedPriceItemRequest->addChild('EndingReason', 'NotAvailable');
            $addFixedPriceItemRequest->addChild('SKU', $itemDetail->sku);
        }

        $xmlContent = $xml->asXML();

        XmlUtility::saveToFile(public_path('feeds/ebay/' . $identifier . '.xml'), $xmlContent);

    }

    public function generateShipmentUpdateFeed($listingInfo, $identifier)
    {
        $listingId = $listingInfo->id;
        $listingItems = ListingItemLink::with('listingItem', 'listingItem.brand', 'listingItem.storeProduct', 'listingItem.storeProduct.product', 'listingItem.storeProduct.productImages')->where('listing_id', $listingId)->cursor();
        $version = $this->version;

        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><BulkDataExchangeRequests xmlns="urn:ebay:apis:eBLBaseComponents"></BulkDataExchangeRequests>');

        // Add Header
        $header = $xml->addChild('Header');
        $header->addChild('SiteID', '0');
        $header->addChild('Version', $version);

        $index = 1;
        foreach ($listingItems as $listingItem) {

            $itemDetail = $listingItem->item;
            // Add ReviseInventoryStatusRequest
            $addFixedPriceItemRequest = $xml->addChild('SetShipmentTrackingInfoRequest');
            $addFixedPriceItemRequest->addChild('ErrorLanguage', 'en_US');
            $addFixedPriceItemRequest->addChild('Version', $version);
            //$addFixedPriceItemRequest->addChild('WarningLevel', 'High');
            $addFixedPriceItemRequest->addChild('OrderID', 'NotAvailable');

            $shipment = $addFixedPriceItemRequest->addChild('Shipment');
            $shipment->addChild('ShippingCarrierUsed', 'USPS');
            $shipment->addChild('ShippingServiceUsed', 'First Class');
            $shipment->addChild('ShipmentTrackingNumber', '9400111899561627596553');
        }

        $xmlContent = $xml->asXML();

        XmlUtility::saveToFile(public_path('feeds/ebay/' . $identifier . '.xml'), $xmlContent);
    }

    public function submitFeed($feedId, $listingId)
    {
        $version = $this->version;
        $listingInfo = Listing::where('id', $listingId)->first();
        $store = $listingInfo->store;
        $clientId = env('EBAY_CLIENT_ID');
        $clientSecret = env('EBAY_CLIENT_SECRET');
        $redirectUri = env('EBAY_REDIRECT_URI');

        $authService = new EbayAuthService($clientId, $clientSecret, $redirectUri, $store->user_id);

        // New way: check for feedId first
        $identifier = $feedId;
        $fileName = $feedId . '.xml';
        $filePath = public_path('feeds/ebay/' . $fileName);

        // Backward compatibility: check for listingId if feedId file doesn't exist
        if (!file_exists($filePath)) {
             $identifier = $listingId;
             $fileName = $listingId . '.xml';
             $filePath = public_path('feeds/ebay/' . $fileName);
        }

        Log::info('Feed Id : ' . $feedId);

        try {
            $taskID = $authService->createTask($version, $listingInfo);

            $feedInfo = ListingFeed::findOrFail($feedId);
            $feedInfo->update([
                'feed_id' => $taskID,
                'submit_ts' => now(),
                'number_of_attempts' => ($feedInfo->number_of_attempts ?? 0) + 1,
                'status' => FeedStatus::PROCESSING,
                'error_text' => null,
            ]);

            Log::info('File Path : ' . $filePath);
            if (!file_exists($filePath)) {
                throw new \Exception("Feed file not found: " . $filePath);
            }
            $response = $authService->uploadFile($taskID, $fileName, $filePath);
            Log::info('Feed Submitted. Status set to PROCESSING. Feed Id: ' . $feedId);
        } catch (\Throwable $e) {
            Log::error('eBay submitFeed failed: ' . $e->getMessage());
            if (isset($feedInfo) || ($feedInfo = ListingFeed::find($feedId))) {
                $feedInfo->update([
                    'status' => FeedStatus::ERROR,
                    'error_text' => 'Submit failed: ' . $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'success'
        ], 200);
    }

    public function getResultFeed(mixed $listingId, $feedId = null)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $store = $listingInfo->store;

        $clientId = env('EBAY_CLIENT_ID');
        $clientSecret = env('EBAY_CLIENT_SECRET');
        $redirectUri = env('EBAY_REDIRECT_URI');

        $authService = new EbayAuthService($clientId, $clientSecret, $redirectUri, $store->user_id);

        $feedInfo = null;
        if (isset($feedId)) {
            $feedInfo = ListingFeed::where('id', $feedId)->first();
        } else {
            $feedInfo = ListingFeed::where('listing_id', $listingId)->first();
        }


        //Log::info('Feed Response :: ' . json_encode($feedInfo));

        if ($feedInfo) {
            Log::info('Feed Id : ' . $feedInfo->feed_id);
            $identifier = $feedId ?: $listingId;
            $response = $authService->getResultFeed($feedInfo->feed_id, $listingId);
            //Log::info('Feed Response :: ' . json_encode($response));
            if ($response) {
                $zipPath = public_path($response);
                $extractPath = public_path('result-feeds/ebay/' . $identifier);

                $parentPath = dirname($extractPath);
                if (!file_exists($parentPath)) {
                    mkdir($parentPath, 0777, true);
                    @chmod($parentPath, 0777);
                }

                if (!file_exists($extractPath)) {
                    mkdir($extractPath, 0777, true);
                    @chmod($extractPath, 0777);
                    try {
                        @chown($extractPath, 'aselna');
                        @chgrp($extractPath, 'psacln');
                    } catch (\Exception $e) {
                        Log::warning("Could not change ownership of $extractPath: " . $e->getMessage());
                    }
                } else {
                    @chmod($extractPath, 0777);
                }

                try {
                    @chown($zipPath, 'aselna');
                    @chgrp($zipPath, 'psacln');
                    @chmod($zipPath, 0777);
                } catch (\Exception $e) {
                    Log::warning("Could not change ownership of $zipPath: " . $e->getMessage());
                }

                $zip = new \ZipArchive;
                if ($zip->open($zipPath) === true) {
                    $zip->extractTo($extractPath);
                    $zip->close();

                    // Ensure extracted files are readable/writable
                    $files = scandir($extractPath);
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            @chmod($extractPath . '/' . $file, 0777);
                        }
                    }

                    $files = scandir($extractPath, SCANDIR_SORT_DESCENDING);
                    foreach ($files as $key => $file) {
                        if (pathinfo($file, PATHINFO_EXTENSION) === 'xml' && $key == 0) {
                            $filePath = 'result-feeds/ebay/' . $identifier . '/' . $file;
                            $filePath = public_path($filePath);
                            try {
                                @chown($filePath, 'aselna');
                                @chgrp($filePath, 'psacln');
                            } catch (\Exception $e) {
                                // Log if necessary
                            }
                            @chmod($filePath, 0777);

                            $xmlContent = file_get_contents($extractPath . '/' . $file);
                            $xml = simplexml_load_string($xmlContent);

                            $feedType = $feedInfo->feed_type;
                            switch ($feedType) {
                                case FeedTypes::RESUBMIT:
                                case FeedTypes::CREATE:
                                    $successSku = array();
                                    if (isset($xml->AddFixedPriceItemResponse)) {
                                        $responseObj = $xml->AddFixedPriceItemResponse;
                                    } else if (isset($xml->ReviseFixedPriceItemResponse)) {
                                        $responseObj = $xml->ReviseFixedPriceItemResponse;
                                    }
                                    if (isset($responseObj)) {

                                        $successCnt = 0;
                                        $failCnt = 0;
                                        $warningCnt = 0;
                                        $errorMsg = '';
                                        // Not-successful SKUs, per bucket, for the GetItem check below.
                                        // accepted = error 21916271 (already counted as success), uncounted = failure without an Errors node.
                                        $unconfirmedSkus = ['fail' => [], 'warning' => [], 'accepted' => [], 'uncounted' => []];
                                        $unconfirmedWithoutSku = false;
                                        foreach ($responseObj as $item) {
                                            $responseSku = trim((string) ($item->SKU ?? ''));
                                            if (isset($item->Ack) && strtolower($item->Ack) == 'success') {
                                                $successCnt++;
                                                $successSku[] = $item->SKU;
                                                Log::info('SKU : ' . $item->SKU);
                                                //$listingItems = ListingItem::where('sku', $item->SKU)->first();
                                                $listingItems = ListingItem::select('listing_item.*')->leftJoin('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')->where('listing_item.sku', $item->SKU)->where('listing_item_link.listing_id', $listingId)->first();
                                                if (isset($listingItems) && $listingItems->store_sku != $item->ItemID) {
                                                    $listingItems->update([
                                                        'store_sku' => $item->ItemID,
                                                        'sync_status' => ListingSyncStatus::Synchronized
                                                    ]);
                                                }
                                            } else if (isset($item->Ack) && strtolower($item->Ack) == 'warning') {
                                                $warningCnt++;
                                                if (isset($item->Errors)) {
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                                if ($responseSku !== '') {
                                                    $unconfirmedSkus['warning'][] = $responseSku;
                                                } else {
                                                    $unconfirmedWithoutSku = true;
                                                }
                                            } else {

                                                $bucket = 'uncounted';
                                                if (isset($item->Errors)) {
                                                    if (isset($item->Errors->ErrorCode) && $item->Errors->ErrorCode == '21916271') {
                                                        $successCnt++;
                                                        $bucket = 'accepted';
                                                    } else {
                                                        $failCnt++;
                                                        $bucket = 'fail';
                                                    }
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                                if ($responseSku !== '') {
                                                    $unconfirmedSkus[$bucket][] = $responseSku;
                                                } else {
                                                    $unconfirmedWithoutSku = true;
                                                }
                                            }
                                        }

                                        if (!empty($successSku)) {
                                            $listing_items = ListingItemLink::select('listing_item_link.item_id')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.listing_id', $listingId)->whereNotIn('listing_item.sku', $successSku)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {
                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        } else {
                                            $listing_items = ListingItemLink::select('item_id')->where('listing_id', $listingId)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {

                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        }

                                        // eBay sometimes reports an error for an item it did create. Check the
                                        // not-successful items with GetItem before counting them, and before the
                                        // CREATE recount / resubmit below, so live items are not resubmitted.
                                        $confirmed = $this->verifyUnconfirmedItemsOnEbay($authService, $feedInfo, $listingId, $unconfirmedSkus, $unconfirmedWithoutSku);
                                        foreach ($confirmed as $confirmedSku) {
                                            if (in_array($confirmedSku, $unconfirmedSkus['accepted'], true)) {
                                                continue; // error 21916271: already counted as a success above
                                            }
                                            $successCnt++;
                                            if (in_array($confirmedSku, $unconfirmedSkus['warning'], true)) {
                                                $warningCnt = max(0, $warningCnt - 1);
                                            } elseif (!in_array($confirmedSku, $unconfirmedSkus['uncounted'], true)) {
                                                // a 'fail' SKU, or one found through the no-SKU fallback (its node was counted as failed)
                                                $failCnt = max(0, $failCnt - 1);
                                            }
                                        }
                                        if (!empty($confirmed)) {
                                            $errorMsg = 'eBay returned errors but ' . count($confirmed) . ' item(s) exist on eBay (verified via GetItem): '
                                                . implode(', ', $confirmed) . '. ' . $errorMsg;
                                        }

                                        Log::info('Success Count: ' . $successCnt);
                                        Log::info('Failed Count: ' . $failCnt);
                                        Log::info('Warning Cnt: ' . $warningCnt);
                                        Log::info('Error Msg: ' . $errorMsg);

                                        $feedInfo->update([
                                            'success_count' => $successCnt,
                                            'warning_count' => $warningCnt,
                                            'status_check_count' => ($feedInfo->status_check_count != '') ? ($feedInfo->status_check_count + 1) : 0,
                                            'fail_count' => $failCnt,
                                            'error_text' => $errorMsg,
                                            'last_status_check_ts' => date('Y-m-d H:i:s')
                                        ]);

                                        if ($successCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::PROCESSED
                                            ]);
                                        } elseif ($failCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::ERROR
                                            ]);
                                        }

                                        if ($feedType == FeedTypes::CREATE) {
                                            $listing_items = ListingItemLink::select('item_id')->where('listing_id', $listingId)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                $successCnt = $failCnt = 0;
                                                foreach ($listing_items as $item) {

                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    if ($listingItem->store_sku != '') {
                                                        $listingItem->update([
                                                            'sync_status' => ListingSyncStatus::Synchronized
                                                        ]);
                                                        $successCnt++;
                                                    } else {
                                                        $listingItem->update([
                                                            'sync_status' => ListingSyncStatus::Unsynchronize
                                                        ]);
                                                        $failCnt++;
                                                    }
                                                }
                                                $feedInfo->update([
                                                    'success_count' => $successCnt,
                                                    'fail_count' => $failCnt
                                                ]);

                                                if ($failCnt > 0) {
                                                    $this->resubmitFailedItems($listingId);
                                                }
                                            }
                                        }
                                    }
                                    break;
                                case FeedTypes::DELETE:
                                    $successSku = array();
                                    if (isset($xml->EndFixedPriceItemResponse)) {
                                        $successCnt = 0;
                                        $failCnt = 0;
                                        $warningCnt = 0;
                                        $errorMsg = '';
                                        foreach ($xml->EndFixedPriceItemResponse as $item) {
                                            if (isset($item->Ack) && strtolower($item->Ack) == 'success') {
                                                $successCnt++;
                                                $successSku[] = $item->SKU;
                                                Log::info('SKU : ' . $item->SKU);
                                                $listingItems = ListingItem::select('listing_item.*')->leftJoin('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')->where('listing_item.sku', $item->SKU)->where('listing_item_link.listing_id', $listingId)->first();
                                                if (isset($listingItems)) {
                                                    $listingItems->update([
                                                        'status' => ListingStatus::Deleted,
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            } else if (isset($item->Ack) && strtolower($item->Ack) == 'warning') {
                                                $warningCnt++;
                                                if (isset($item->Errors)) {
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                            } else {
                                                $failCnt++;
                                                if (isset($item->Errors)) {
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                            }
                                        }

                                        if (!empty($successSku)) {
                                            $listing_items = ListingItemLink::select('listing_item_link.item_id')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.listing_id', $listingId)->whereNotIn('listing_item.sku', $successSku)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {
                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'status' => ListingStatus::Deleted,
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        } else {
                                            $listing_items = ListingItemLink::select('item_id')->where('listing_id', $listingId)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {

                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'status' => ListingStatus::Deleted,
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        }

                                        $feedInfo->update([
                                            'success_count' => $successCnt,
                                            'warning_count' => $warningCnt,
                                            'status_check_count' => ($feedInfo->status_check_count != '') ? ($feedInfo->status_check_count + 1) : 0,
                                            'fail_count' => $failCnt,
                                            'error_text' => $errorMsg,
                                            'last_status_check_ts' => date('Y-m-d H:i:s')
                                        ]);

                                        if ($successCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::PROCESSED
                                            ]);
                                        } elseif ($failCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::ERROR
                                            ]);
                                        }
                                    }
                                    break;
                                case FeedTypes::PRICE:
                                case FeedTypes::INVENTORY:
                                    $successSku = array();
                                    if (isset($xml->ReviseInventoryStatusResponse)) {
                                        $successCnt = 0;
                                        $failCnt = 0;
                                        $warningCnt = 0;
                                        $errorMsg = '';
                                        foreach ($xml->ReviseInventoryStatusResponse as $item) {
                                            if (isset($item->Ack) && strtolower($item->Ack) == 'success') {
                                                $successCnt++;
                                                $successSku[] = $item->InventoryStatus->SKU;
                                                Log::info('SKU : ' . $item->InventoryStatus->SKU);
                                                $listingItems = ListingItem::select('listing_item.*')->leftJoin('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')->where('listing_item.sku', $item->InventoryStatus->SKU)->where('listing_item_link.listing_id', $listingId)->first();
                                                if (isset($listingItems)) {
                                                    $listingItems->update([
                                                        'store_sku' => $item->ItemID,
                                                        'sync_status' => ListingSyncStatus::Synchronized
                                                    ]);
                                                }
                                            } else if (isset($item->Ack) && strtolower($item->Ack) == 'warning') {
                                                $warningCnt++;
                                                if (isset($item->Errors)) {
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                            } else {
                                                $failCnt++;
                                                if (isset($item->Errors)) {
                                                    $errorMsg = $item->Errors->LongMessage;
                                                }
                                            }
                                        }

                                        if (!empty($successSku)) {
                                            $listing_items = ListingItemLink::select('listing_item_link.item_id')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.listing_id', $listingId)->whereNotIn('listing_item.sku', $successSku)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {
                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        } else {
                                            $listing_items = ListingItemLink::select('item_id')->where('listing_id', $listingId)->get();
                                            if (count($listing_items ?? []) > 0) {
                                                foreach ($listing_items as $item) {

                                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                                    $listingItem->update([
                                                        'sync_status' => ListingSyncStatus::Unsynchronize
                                                    ]);
                                                }
                                            }
                                        }

                                        $feedInfo->update([
                                            'success_count' => $successCnt,
                                            'warning_count' => $warningCnt,
                                            'status_check_count' => ($feedInfo->status_check_count != '') ? ($feedInfo->status_check_count + 1) : 0,
                                            'fail_count' => $failCnt,
                                            'error_text' => $errorMsg,
                                            'last_status_check_ts' => date('Y-m-d H:i:s')
                                        ]);

                                        if ($successCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::PROCESSED
                                            ]);
                                        } elseif ($failCnt > 0) {
                                            $feedInfo->update([
                                                'status' => FeedStatus::ERROR
                                            ]);
                                        }
                                    }
                                    break;

                                default:
                                    break;
                            }

                            /* counting based on store sku*/
                            /*$listing_items = ListingItemLink::select('item_id')->where('listing_id', $listingId)->get();
                            if (count($listing_items ?? []) > 0) {
                                $successCnt = $failCnt = 0;
                                foreach ($listing_items as $item) {

                                    $listingItem = ListingItem::findOrFail($item->item_id);
                                    if($listingItem->store_sku != ''){
                                        $listingItem->update([
                                            'sync_status' => ListingSyncStatus::Synchronized
                                        ]);
                                        $successCnt++;
                                    }else{
                                        $listingItem->update([
                                            'sync_status' => ListingSyncStatus::Unsynchronize
                                        ]);
                                        $failCnt++;
                                    }
                                }
                                $feedInfo->update([
                                    'success_count' => $successCnt,
                                    'fail_count' => $failCnt
                                ]);
                            }*/
                            /* counting based on store sku*/

                            return 'result-feeds/ebay/' . $identifier . '/' . $file;
                        }
                    }
                }
            }
            //$response = $this->authService->getResultFeed('task-1-1275361',$listingId);
            return $response;
        }

        return false;
    }

    /*public function downloadResultFeed($taskID, $listingId)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $store = $listingInfo->store;

        $this->authService = new EbayAuthService($store->seller_id, $store->secret_key,$store->access_key,$store->user_id);

        //$feedInfo = ListingFeed::where('listing_id', $listingId)->first();

        $response = $this->authService->getResultFeed('task-1-1274321',$listingId);

        return $response;

    }*/

    public function getInputFeed($taskID, $listingId)
    {
        $listingInfo = Listing::where('id', $listingId)->first();
        $store = $listingInfo->store;

        $authService = new EbayAuthService($store->seller_id, $store->secret_key, $store->access_key, $store->user_id);

        $response = $authService->downloadInputFeed($taskID, $listingId);

        return $response;

    }

    public function getLatestOrders($store)
    {
        try {

            $filterStartDateFormatted = date('Y-m-d\TH:i:s\Z', strtotime('-2 days'));
            if (env('APP_ENV') !== 'local' && (!isset($store->user_id))) {
                return null;
            }

            $clientId = env('EBAY_CLIENT_ID');
            $clientSecret = env('EBAY_CLIENT_SECRET');
            $redirectUri = env('EBAY_REDIRECT_URI');

            $this->authService = new EbayAuthService($clientId, $clientSecret, $redirectUri, $store->user_id);
            $orders = $this->authService->getOrders($filterStartDateFormatted, null, 1);
//        Log::info('Orders Response : ' . json_encode(array_keys($orders)));

            if (!isset($orders)) {
                Log::info("Error in Ebay Orders : ");
                return null;
            }

            if (isset($orders['total']) && $orders['total'] < 0) {
                Log::info("No Orders Found");
                return null;
            }
        }catch (\Exception $e) {

            \App\Helpers\ErrorLogger::log($e, __METHOD__);

            Log::info('Ebay order error : ' . $e->getMessage());
        }
    }

    public function getOrders($store)
    {
        try {
            $last_synchronization = OrderSynchronization::where('store_id', $store->id)->where('synchronization_type', OrderSyncronisationType::ORDER)->orderBy('last_order_update_date', 'desc')->orderBy('updated_at', 'desc')->first();
            $filterStartDate = OrderUtility::getLastSyncDate($store->id, OrderSyncronisationType::ORDER);

            Log::info('Filter Start Date : ' . $filterStartDate);

            $filterStartDateFormatted = date('Y-m-d\TH:i:s\Z', strtotime($filterStartDate));
            if (env('APP_ENV') !== 'local' && (!isset($store->user_id))) {
                return null;
            }

            $clientId = env('EBAY_CLIENT_ID');
            $clientSecret = env('EBAY_CLIENT_SECRET');
            $redirectUri = env('EBAY_REDIRECT_URI');

            $this->authService = new EbayAuthService($clientId, $clientSecret, $redirectUri, $store->user_id);
            $orders = $this->authService->getOrders($filterStartDateFormatted, $last_synchronization->cursor ?? null);
//        Log::info('Orders Response : ' . json_encode(array_keys($orders)));

            if (!isset($orders)) {
                Log::info("Error in Ebay Orders : ");
                return null;
            }

            if (isset($orders['total']) && $orders['total'] < 0) {
                Log::info("No Orders Found");
                return null;
            }

            $nextCursor = $orders['next'] ?? null;
            Log::info('Next Cursor : ' . $nextCursor);

            $created_by = auth()->user()->name ?? 'admin';
            $synchronizeArr = [
                'store_id' => $store->id,
                'synchronization_type' => OrderSyncronisationType::ORDER,
                'filter_start_date' => isset($nextCursor) && isset($last_synchronization) ? $last_synchronization->filter_start_date : $filterStartDate,
                'filter_end_date' => isset($nextCursor) && isset($last_synchronization) ? $last_synchronization->filter_end_date : date('Y-m-d H:i:s'),
                'created_by' => $created_by,
                'cursor' => $nextCursor
            ];
            //Log::info('Order Synchronization: ' . json_encode($synchronizeArr));
            $order_synchronization = OrderSynchronization::create($synchronizeArr);

            $last_order_update_date = null;
            $noOfOrder = 0;

            if (isset($orders['total']) && $orders['total'] > 0) {
                foreach ($orders['orders'] as $order) {
                    //Log::info('Order : ' . json_encode($order));
                    $newOrder = Order::where('order_id', $order['orderId'])->first();

                    if (isset($newOrder) && ($newOrder->order_status == OrderStatus::Canceled)) {
                        continue;
                    }

                    $persist = false;
                    $statusChange = false;

                    if ($newOrder == null) {

                        switch (strtolower($order['orderFulfillmentStatus'])) {
                            case 'fulfilled';
                                $order_status = OrderStatus::Shipped;
                                break;
                            case 'not_started';
                                $order_status = OrderStatus::Pending;
                                break;
                            default:
                                $order_status = OrderStatus::Synchronizing;
                                break;
                        }

                        if (isset($order['cancelStatus']) && $order['cancelStatus']['cancelState'] == 'CANCELLED') {
                            $order_status = OrderStatus::Canceled;
                        }

                        Log::info('Order :: ' . json_encode($order));
                        $orderData = [
                            'order_id' => $order['orderId'],
                            'order_date' => date('Y-m-d H:i:s', strtotime($order['creationDate'])),
                            'order_status' => $order_status,
                            'order_total' => $order['totalFeeBasisAmount']['value'],
                            'buyer_username' => $order['buyer']['username'],
                            'buyer_first_name' => $order['buyer']['buyerRegistrationAddress']['fullName'],
                            'buyer_last_name' => '',
                            'buyer_email' => $order['buyer']['buyerRegistrationAddress']['email'] ?? '',
                            'purchase_order_id' => $order['orderId'],
                            'store_id' => $store->id,
                            'order_synchronization_id' => $order_synchronization->id
                        ];
                        $newOrder = Order::create($orderData);
                        $persist = true;
                        $statusChange = true;
                    } else {
                        // TODO Need To implement status change
                        $statusChange = true;
                    }

                    if ($statusChange) {
                        OrderUtility::mapEbayOrders($newOrder, $order, $store);
                    }


                    if ($last_order_update_date === null || strtotime($order['lastModifiedDate']) > strtotime($last_order_update_date)) {
                        $last_order_update_date = date('Y-m-d H:i:s', strtotime($order['lastModifiedDate']));
                    }
                    Log::info('Last Order Update Date : ' . $last_order_update_date);
                    $noOfOrder++;
                }
            }

            if (isset($last_synchronization) && strtotime($last_synchronization->last_order_update_date) > strtotime($last_order_update_date)) {
                $last_order_update_date = date('Y-m-d H:i:s', strtotime($last_synchronization->last_order_update_date));
            }
            Log::info('Final Last Order Update Date : ' . $last_order_update_date . ' No of Orders : ' . $noOfOrder);
            $order_synchronization->update(['number_of_items' => $noOfOrder, 'last_order_update_date' => $last_order_update_date]);
            return $orders;
        } catch (\Exception $e) {

            \App\Helpers\ErrorLogger::log($e, __METHOD__);

            Log::info('Ebay order error : ' . $e->getMessage());
        }
        return false;
    }

    /**
     * eBay's bulk result file sometimes reports an error for an item it actually created. For the items of this
     * feed that still have no store_sku, ask eBay (GetItem by SKU) whether the listing exists. When it is active,
     * stamp store_sku = ItemID and mark it Synchronized.
     *
     * Never throws: if anything goes wrong the items simply stay failed, as before.
     *
     * @param  array $unconfirmedSkus  SKU buckets from the result file ('fail', 'warning', 'accepted', 'uncounted')
     * @param  bool  $includeItemsWithoutSku  a failed response node had no SKU; also check every linked item with no store_sku
     * @return string[] SKUs confirmed on eBay (empty in dry-run mode)
     */
    private function verifyUnconfirmedItemsOnEbay(EbayAuthService $authService, ListingFeed $feedInfo, $listingId, array $unconfirmedSkus, bool $includeItemsWithoutSku): array
    {
        if (!config('services.ebay.verify_failed_items', true)) {
            return [];
        }

        $dryRun = (bool) config('services.ebay.verify_dry_run', false);
        $maxPerRun = max(1, (int) config('services.ebay.verify_max_per_run', 50));
        $skus = array_values(array_unique(array_merge(...array_values($unconfirmedSkus))));

        if (empty($skus) && !$includeItemsWithoutSku) {
            return [];
        }

        $confirmed = [];
        $lookupErrors = [];

        try {
            $query = ListingItem::select('listing_item.*')
                ->join('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')
                ->where('listing_item_link.listing_id', $listingId)
                ->where(function ($q) {
                    $q->whereNull('listing_item.store_sku')->orWhere('listing_item.store_sku', '');
                });
            if (!$includeItemsWithoutSku) {
                $query->whereIn('listing_item.sku', $skus);
            }
            $items = $query->limit($maxPerRun)->get();

            foreach ($items as $listingItem) {
                $sku = (string) $listingItem->sku;
                if ($sku === '') {
                    continue;
                }

                $response = $authService->getItemBySku($sku);
                if ($response === null) {
                    $lookupErrors[] = $sku;
                    Log::warning('eBay GetItem verify: SKU ' . $sku . ' -> lookup error (feed ' . $feedInfo->id . ')');
                    continue;
                }

                $ack = $response['Ack'] ?? null;
                $itemId = trim((string) ($response['Item']['ItemID'] ?? ''));
                $listingStatus = $response['Item']['SellingStatus']['ListingStatus'] ?? null;
                $returnedSku = (string) ($response['Item']['SKU'] ?? '');

                $exists = in_array($ack, ['Success', 'Warning'], true)
                    && $itemId !== ''
                    && $listingStatus === 'Active'
                    && ($returnedSku === '' || strcasecmp($returnedSku, $sku) === 0);

                if (!$exists) {
                    $reason = $itemId === '' ? 'not found (Ack ' . ($ack ?? 'n/a') . ')' : 'ItemID ' . $itemId . ' is ' . ($listingStatus ?? 'unknown');
                    Log::info('eBay GetItem verify: SKU ' . $sku . ' -> ' . $reason . ', left as failed (feed ' . $feedInfo->id . ')');
                    continue;
                }

                if ($dryRun) {
                    Log::info('eBay GetItem verify [DRY RUN]: would mark SKU ' . $sku . ' as created with ItemID ' . $itemId . ' (feed ' . $feedInfo->id . ')');
                    continue;
                }

                $listingItem->update([
                    'store_sku' => $itemId,
                    'sync_status' => ListingSyncStatus::Synchronized,
                ]);
                $confirmed[] = $sku;
                Log::info('eBay GetItem verify: SKU ' . $sku . ' -> ItemID ' . $itemId . ', marked as created (feed ' . $feedInfo->id . ')');
            }
        } catch (\Throwable $e) {
            \App\Helpers\ErrorLogger::log($e, __METHOD__, ['feed_id' => $feedInfo->id]);
            Log::error('eBay GetItem verify failed for feed ' . $feedInfo->id . ': ' . $e->getMessage());
        }

        if (!empty($lookupErrors)) {
            \App\Services\CriticalErrorService::report('eBay GetItem verification failed', [
                'marketplace' => 'eBay',
                'reason' => 'GetItem lookup failed for ' . count($lookupErrors) . ' SKU(s); they were left as failed.',
                'method' => __METHOD__,
            ], ['feed_id' => $feedInfo->id, 'failed_skus' => $lookupErrors]);
        }

        return $confirmed;
    }

    public function resubmitFailedItems($listingId, $maxRetry = 3)
    {
        // 1. Get failed SKUs from the feed, within retry limit
        $failedItems = ListingItemLink::select('listing_item.id','listing_item.sku')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.listing_id', $listingId)->where('listing_item.sync_status', ListingSyncStatus::Unsynchronize)->where('listing_item.submit_count', '<=', $maxRetry)->get();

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

            // Always a new row: reusing the listing's RESUBMIT row would reset the feed
            // currently being processed (when a resubmit result triggers another resubmit) back to CREATED.
            $newFeed = ListingFeed::create($feedData);

            $this->generateCreateFeed($listingInfo, $newFeed->id, $skuFilter);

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
    }

    /**
     * Replace the tracking number on an order already shipped in eBay.
     */
    public function updateTrackingNumber($orderOperation): array
    {
        $carrierCode = ShippingUtility::marketplaceCarrierCode($orderOperation);
        if (!$carrierCode) {
            return ['success' => false, 'message' => 'eBay does not accept ' . ($orderOperation->carrier->name ?? 'this carrier') . ' as a carrier. Please choose USPS, UPS, FedEx or DHL.'];
        }

        $orderId = $orderOperation->order->order_id;

        $authService = new EbayAuthService(env('EBAY_CLIENT_ID'), env('EBAY_CLIENT_SECRET'), env('EBAY_REDIRECT_URI'), $orderOperation->store->user_id);
        $response = $authService->completeSaleTracking($orderId, $carrierCode, $orderOperation->tracking_number);

        // Warning still means the tracking was saved.
        if (in_array($response['Ack'] ?? null, ['Success', 'Warning'])) {
            return ['success' => true, 'message' => ''];
        }

        // Errors is a single error or a list of them.
        $errors = $response['Errors'] ?? [];
        $errors = isset($errors['LongMessage']) || isset($errors['ShortMessage']) ? [$errors] : $errors;
        $messages = array_map(fn ($error) => $error['LongMessage'] ?? $error['ShortMessage'] ?? '', $errors);

        return ['success' => false, 'message' => trim(implode(' ', $messages)) ?: 'eBay did not accept the new tracking number.'];
    }

    public function syncAttributes($store)
    {
        // TODO: Implement syncAttributes() method.
    }
}
