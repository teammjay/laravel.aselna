<?php

namespace App\Http\Controllers;

use App\Constants\FeedTypes;
use App\Constants\ListingStatus;
use App\Constants\ListingSyncStatus;
use App\Helpers\QueryFilters;
use App\Jobs\FeedGenerationJob;
use App\Jobs\InsertListingItemDetailJob;
use App\Jobs\ListingItemImageCreate;
use App\Models\Brand;
use App\Models\Carrier;
use App\Models\Catalog;
use App\Models\Device;
use App\Models\DeviceRating;
use App\Models\DeviceSeries;
use App\Models\DeviceSeriesSearchReplace;
use App\Models\DevicesLinkedDevice;
use App\Models\DeviceTypes;
use App\Models\GoodUpc;
use App\Models\Interfaces;
use App\Models\Listing;
use App\Models\ListingGenerationType;
use App\Models\ListingGenerationTypeTemplate;
use App\Models\ListingItem;
use App\Models\ListingItemDetail;
use App\Models\ListingItemHistory;
use App\Models\ListingItemLink;
use App\Models\Manufacturer;
use App\Models\OrderItem;
use App\Models\ProductChannelDetail;
use App\Models\ProductTitleKeyword;
use App\Models\ProductType;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\StoreManufactureLink;
use App\Models\StoreProduct;
use App\Models\StoreType;
use App\Models\StoreTypeCategory;
use App\Models\StoreTypeListing;
use App\Models\UPCCodes;
use App\Services\Generator\TitleGenerator;
use App\Utils\ListingUtility;
use App\Utils\ProductSkuUtility;
use App\Utils\Spintax;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\Exception;

class ListingController extends Controller
{
    private $perPage = 20;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        /*Bus::chain([
            new FeedGenerationJob('2e63e6ca-36a6-452a-b0bc-d41bd9f08a54'),
        ])->dispatch();*/
        // get the data in the pagination format for datatable to display
        $stores = Store::with('storeType')->where('store_status', 1)->orderBy('name', 'asc')->get();
        $device_types = DeviceTypes::Where('status', 1)->get();
        $product_types = ProductType::with('children')->whereIn('parent_id', function ($subquery) {
            $subquery->select('id')->from('product_type')->where('code', 'cea');
        })->get();
        $manufacturers = Manufacturer::all();
        $devices = Device::all();
        $brands = Brand::all();
        $code = '';
        if (isset($_GET['code']) && $_GET['code'] != '') {
            $code = $_GET['code'];
        }

        return view('listing.list', compact('stores', 'device_types', 'product_types', 'manufacturers', 'devices', 'brands', 'code'))->with('perPage', $this->perPage);
    }

    public function suspended_list()
    {
        $stores = Store::with('storeType')->where('store_status', 1)->orderBy('name', 'asc')->get();
        $device_types = DeviceTypes::Where('status', 1)->get();
        $product_types = ProductType::with('children')->whereIn('parent_id', function ($subquery) {
            $subquery->select('id')->from('product_type')->where('code', 'cea');
        })->get();
        $manufacturers = Manufacturer::all();
        $devices = Device::all();
        $brands = Brand::all();

        return view('listing.suspended_list', compact('stores', 'device_types', 'product_types', 'manufacturers', 'devices', 'brands'))->with('perPage', $this->perPage);
    }

    public function inactive()
    {
        $stores = Store::with('storeType')->where('store_status', 1)->orderBy('name', 'asc')->get();
        $device_types = DeviceTypes::Where('status', 1)->get();
        $product_types = ProductType::with('children')->whereIn('parent_id', function ($subquery) {
            $subquery->select('id')->from('product_type')->where('code', 'cea');
        })->get();
        $manufacturers = Manufacturer::all();
        $devices = Device::all();
        $brands = Brand::all();

        return view('listing.inactive', compact('stores', 'device_types', 'product_types', 'manufacturers', 'devices', 'brands'))->with('perPage', $this->perPage);
    }

    public function filter(Request $request)
    {
        $draw = $request['draw'];
        $start = $request['start'] ?? 0;
        $perPage = $request['length'] ?? 10;
        $columnIndex = $request['order'][0]['column'] ?? 0;
        $columnName = $request['columns'][$columnIndex]['data'] ?? 'created_at';
        $columnSortOrder = $request['order'][0]['dir'] ?? 'desc';

        $shadowQuery = ListingItem::query();

        // Determine minimal joins needed for FILTERING and SORTING only
            $needsProducts = $request->filled('product_status') || $request->filled('product_type') || $request->filled('product_code')
                || in_array($columnName, ['product_sku', 'product_size']);
            $needsStore = $request->filled('store_id') || $columnName === 'store_name';

        Log::info(' Needs Products: ' . ($needsProducts ? 'Yes' : 'No') . ', Needs Store: ' . ($needsStore ? 'Yes' : 'No'));

        if ($needsProducts || $needsStore) {
            $shadowQuery->join('store_product', 'listing_item.store_product_id', '=', 'store_product.id');
        }
        if ($needsProducts) {
            $shadowQuery->join('products', 'store_product.product_id', '=', 'products.product_id');
        }
        if ($needsStore) {
            $shadowQuery->leftJoin('store', 'store_product.store_id', '=', 'store.id');
        }

        $shadowQuery->when($request->store_id, fn($q, $v) => $q->where('store_product.store_id', $v));
        $shadowQuery->when($request->product_status, fn($q, $v) => $q->where('products.product_status', $v));
        $shadowQuery->when($request->product_type, fn($q, $v) => $q->where('products.product_type', $v));
        $shadowQuery->when($request->listing_status, fn($q, $v) => $q->where('listing_item.status', $v));
        $shadowQuery->when($request->quantity, fn($q, $v) => $q->where('listing_item.quantity', $v));

        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.sku', 'sku_operator', 'sku');
        QueryFilters::applyFilter($shadowQuery, $request, 'products.product_sku', 'product_code_operator', 'product_code');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.title', 'title_operator', 'title');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.price', 'price_operator', 'price');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.id', 'id_operator', 'id');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.sales_count', 'sales_count_operator', 'sales_count');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.manufacturer_id', 'manufacturer_operator', 'manufacturer');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.sync_message', 'sync_message_operator', 'sync_message');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.upc', 'upc_operator', 'upc');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.store_sku', 'store_sku_operator', 'store_sku');
        QueryFilters::applyFilter($shadowQuery, $request, 'listing_item.sync_status', 'sync_status_operator', 'sync_status');

        // Apply Sorting
        $sortableColumns = [
            'product_sku'  => 'products.product_sku',
            'store_name'   => 'store.name',
            'created_at'   => 'listing_item.created_at',
        ];
        $sortColumn = $sortableColumns[$columnName] ?? 'listing_item.' . $columnName;
        $shadowQuery->orderBy($sortColumn, $columnSortOrder);
        //Log::info("SQL "  . $shadowQuery->toRawSql());

        // Get only the IDs and total count
        $paginator = $shadowQuery->paginate($perPage, ['listing_item.id'], 'page', floor($start / $perPage) + 1);
        $ids = $paginator->pluck('id')->toArray();

        $items = ListingItem::with([
            'storeProduct.product.color',
            'storeProduct.store.storeType',
            'generationType',
            'manufacturer'
        ])
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(function ($item) use ($ids) {
                return array_search($item->id, $ids);
            });

        $data = [];
        foreach ($items as $product) {
            if (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) {
                $productcode = $product->storeProduct->product->product_sku;
            } else {
                $productcode = '';
            };

            $data[] = array(
                "sku" => $product->sku . '<input type="checkbox" class="proList" name="listing_item[]" data-sku="' . $product->sku . '" data-code="' . $productcode . '" value="' . $product->id . '" style="visibility:hidden;">',
                "sales_count" => $product->sales_count ?? 0,
                "last_sale_date" => $product->last_sale_date ?? '',
                "store_sku" => $product->store_sku,
                "product_sku" => (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) ? $product->storeProduct->product->product_sku : '',
                "store_name" => ((!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->store)) ? $product->storeProduct->store->name : '') . ((!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->store) && !empty((array)$product->storeProduct->store->storeType)) ? ' - ' . $product->storeProduct->store->storeType->name : ''),
                "title" => strlen($product->title) > 50 ? substr($product->title, 0, 50) . "..." : $product->title,
                "status" => ListingStatus::getListingStatusName($product->status),
                "product_size" => (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) ? $product->storeProduct->product->dimensions_width : '',
                "product_color" => (isset($product->storeProduct->product) && !empty((array)$product->storeProduct->product->color) && !empty((array)$product->storeProduct->product->color)) ? $product->storeProduct->product->color->name : '',
                "sync_status" => ListingSyncStatus::getListingSyncStatusName($product->sync_status)
                    . (!empty($product->sync_message)
                        ? ' <i class="fas fa-exclamation-circle text-danger sync-message" style="cursor:pointer" title="' . e($product->sync_message) . '" data-message="' . e($product->sync_message) . '"></i>'
                        : ''),
                "generation_type_name" => (!empty($product->generationType)) ? $product->generationType->name : '',
                "price" => $product->price,
                "qty" => $product->quantity,
                "upc" => $product->upc,
                "manufacturer" => (isset($product->manufacturer)) ? $product->manufacturer->name : '',
                "created_at" => date('Y-m-d H:i:s', strtotime($product->created_at)),
                "title_url" => ListingUtility::generateTitleUrl($product),
                "sync_count" => $product->sync_count,
                "listing_id" => $product->id
                /*"action" => '<a href="'.route('listing.edit', $product->id).'" class="btn btn-primary">
                                <i class="fas fa-fw fa-pencil-alt"></i>
                            </a>',*/
            );
        }

        return response()->json([
            "draw" => intval($draw),
            "iTotalRecords" => $paginator->total(),
            "iTotalDisplayRecords" => $paginator->total(),
            "aaData" => $data
        ]);
    }

    /**
     * Filter listing.
     */
    public function filterbkp(Request $request)
    {

        //DB::enableQueryLog();
        $draw = $request['draw'];
        $start = $request['start'];
        $perPage = $request['length'];
        $columnIndex = $request['order'][0]['column'];
        $columnName = $request['columns'][$columnIndex]['data'];
        $columnSortOrder = $request['order'][0]['dir'];

        // add select
        $query = ListingItem::query()
            ->select([
                'listing_item.id',
                'listing_item.sku',
                'listing_item.title',
                'listing_item.price',
                'listing_item.quantity',
                'listing_item.status',
                'listing_item.sync_status',
                'listing_item.store_product_id',
                'listing_item.created_at',
                'listing_item.last_sale_date',
                'listing_item.sales_count',
                'listing_item.store_sku',
                'listing_item.upc',
                'listing_item.manufacturer_id',
                'listing_item.device_id',
                'listing_item.brand_id',
            ])
            ->with([
            'storeProduct:id,store_id,product_id',
            'storeProduct.store.storeType:id,name',
            'storeProduct.store:id,name,store_type_id',
            'storeProduct.product:product_id,product_status,product_type,product_code,product_sku,dimensions_width,product_color',
            'storeProduct.product.color:id,name',
            'device.deviceType:id,name',
            'generationType:id,name',
            'manufacturer:id,name'
        ]);

        $query->when($request->store_id, fn($q,$v) =>
            $q->whereRelation('storeProduct','store_id',$v)
        );

        $query->when($request->product_status, fn($q,$v) =>
            $q->whereRelation('storeProduct.product','product_status',$v)
        );

        $query->when($request->product_type, fn($q,$v) =>
            $q->whereRelation('storeProduct.product','product_type',$v)
        );

        $query->when($request->device_type, fn($q,$v) =>
            $q->whereRelation('device.deviceType','id',$v)
        );

        /*if ($request->has('store_id') && $request->store_id != '') {
            $query->whereRelation('storeProduct', 'store_id', $request->store_id);
        }

        if ($request->has('product_status') && $request->product_status != '') {
            $query->whereRelation('storeProduct.product', 'product_status', $request->product_status);
        }

        // Filter by product type
        if ($request->has('product_type') && $request->product_type != '') {
            $query->whereRelation('storeProduct.product', 'product_type', $request->product_type);
        }

        // Filter by device type
        if ($request->has('device_type') && $request->device_type != '') {
            $query->whereRelation('device.deviceType', 'id', $request->device_type);
        }*/

        // Filter by product code
        QueryFilters::applyRelationFilter($query, $request, 'storeProduct.product', 'product_sku', 'product_code_operator', 'product_code');

        // Filter by store
        QueryFilters::applyRelationFilter($query, $request, 'storeProduct.store', 'name', 'store_operator', 'store');

        // Filter by sku
        QueryFilters::applyFilter($query, $request, 'listing_item.sku', 'sku_operator', 'sku');

        // Filter by title
        QueryFilters::applyFilter($query, $request, 'listing_item.title', 'title_operator', 'title');

        // Filter by price
        QueryFilters::applyFilter($query, $request, 'listing_item.price', 'price_operator', 'price');

        // Filter by ID
        QueryFilters::applyFilter($query, $request, 'listing_item.id', 'id_operator', 'id');

        // Filter by sales count
        QueryFilters::applyFilter($query, $request, 'listing_item.sales_count', 'sales_count_operator', 'sales_count');

        // Filter by manufacturer
        QueryFilters::applyFilter($query, $request, 'listing_item.manufacturer_id', 'manufacturer_operator', 'manufacturer');

        // Filter by sync message
        QueryFilters::applyFilter($query, $request, 'listing_item.sync_message', 'sync_message_operator', 'sync_message');

        // Filter by upc
        QueryFilters::applyFilter($query, $request, 'listing_item.upc', 'upc_operator', 'upc');

        // Filter by upc
        QueryFilters::applyFilter($query, $request, 'listing_item.store_sku', 'store_sku_operator', 'store_sku');

        // Filter by sync_status
        QueryFilters::applyFilter($query, $request, 'listing_item.sync_status', 'sync_status_operator', 'sync_status');


        $query->when($request->device, fn($q,$v) =>
            $q->where('listing_item.device_id',$v)
        );

        $query->when($request->device_brand, fn($q,$v) =>
            $q->where('listing_item.brand_id',$v)
        );

        $query->when($request->quantity, fn($q,$v) =>
            $q->where('listing_item.quantity',$v)
        );

        $query->when($request->created_at, fn($q,$v) =>
            $q->where('listing_item.created_at',$v)
        );

        $query->when($request->last_sale_date, fn($q,$v) =>
            $q->where('listing_item.last_sale_date',$v)
        );

        $query->when($request->listing_status, fn($q,$v) =>
            $q->where('listing_item.status',$v)
        );

        // Filter by device
        /*if ($request->has('device') && $request->device != '') {
            $query->where('listing_item.device_id', $request->device);
        }

        // Filter by brand
        if ($request->has('device_brand') && $request->device_brand != '') {
            $query->where('listing_item.brand_id', $request->device_brand);
        }

        // Filter by qty
        if ($request->has('quantity') && $request->quantity != '') {
            $query->where('listing_item.quantity', $request->quantity);
        }

        // Filter by created date
        if ($request->has('item_created') && $request->item_created != '') {
            $query->where('listing_item.created_at', $request->item_created);
        }

        // Filter by last sale date
        if ($request->has('last_sale_date') && $request->last_sale_date != '') {
            $query->where('listing_item.last_sale_date', $request->last_sale_date);
        }

        // Filter by product status
        if ($request->has('listing_status') && $request->listing_status != '') {
            $query->where('listing_item.status', $request->listing_status);
        }*/


        if ($columnName != '') {
            switch (strtolower($columnName)) {
                case 'product_sku':

                    $query->orderByRelation('storeProduct.product.product_sku', $columnSortOrder);

                    /*$query->join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
                        ->join('products', 'products.product_id', '=', 'store_product.product_id')
                        ->orderBy('products.product_sku', $columnSortOrder);*/
                    break;
                case 'product_size':

                    $query->orderByRelation('storeProduct.product.dimensions_width', $columnSortOrder);

                    /*$query->join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
                        ->join('products', 'products.product_id', '=', 'store_product.product_id')
                        ->orderBy('products.dimensions_width', $columnSortOrder);*/
                    break;
                case 'product_color':

                    $query->orderByRelation('storeProduct.product.product_color', $columnSortOrder);

                    /*$query->join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
                        ->join('products', 'products.product_id', '=', 'store_product.product_id')
                        ->orderBy('products.product_color', $columnSortOrder);*/
                    break;
                case 'store_name':
                    $query->orderByRelation('storeProduct.store.name', $columnSortOrder);

                    /*$query->join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
                        ->join('store', 'store_product.store_id', '=', 'store.id')
                        ->orderBy('store.name', $columnSortOrder);*/
                    break;
                case 'generation_type_name':
                    $query->join('listing_generation_type', 'listing_generation_type.code', '=', 'listing_item.generation_type_id')
                        ->orderBy('listing_generation_type.name', $columnSortOrder);
                    break;
            }

            //$totalRecords = $query->count();
            //$totalRecords = (clone $query)->toBase()->getCountForPagination();
            $sortableColumns = [
                'sku' => 'sku',
                'sales_count' => 'sales_count',
                'last_sale_date' => 'last_sale_date',
                'store_sku' => 'store_sku',
                'store_name' => 'store.name',
                'title' => 'title',
                'status' => 'status',
                'sync_status' => 'sync_status',
                'price' => 'price',
                'qty' => 'quantity',
                'created_at' => 'created_at',
            ];
            if (isset($sortableColumns[$columnName])) {
                $query->orderBy($sortableColumns[$columnName], $columnSortOrder);
            } else {
                $query->orderBy($columnName, $columnSortOrder);
            }
        }

        //$productsRecord = $query->paginate($perPage); // Paginate results
        //echo $query->toRawSql();die;
        //$products = $query->skip($start)->take($perPage)->get(); // Paginate results

        /*echo '<pre>';
        print_r($products);
        echo '</pre>';die;*/
        /*$totalRecordwithFilter = $productsRecord->total();*/

        /*$products = $query->skip($start)
            ->take($perPage)
            ->get();*/
        $products = $query->paginate($perPage, ['*'], 'page', floor($start / $perPage) + 1);
        //$totalRecordwithFilter = $totalRecords;
        $totalRecordwithFilter = $products->total();
//        echo $query->toSql();die;
        //dd(DB::getQueryLog());

        $data = [];
        if (!empty((array)$products)) {
            foreach ($products as $product) {

                if (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) {
                    $productcode = $product->storeProduct->product->product_sku;
                } else {
                    $productcode = '';
                };

                $data[] = array(
                    "sku" => $product->sku . '<input type="checkbox" class="proList" name="listing_item[]" data-sku="' . $product->sku . '" data-code="' . $productcode . '" value="' . $product->id . '" style="visibility:hidden;">',
                    "sales_count" => $product->sales_count ?? 0,
                    "last_sale_date" => $product->last_sale_date ?? '',
                    "store_sku" => $product->store_sku,
                    "product_sku" => (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) ? $product->storeProduct->product->product_sku : '',
                    "store_name" => ((!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->store)) ? $product->storeProduct->store->name : '') . ((!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->store) && !empty((array)$product->storeProduct->store->storeType)) ? ' - ' . $product->storeProduct->store->storeType->name : ''),
                    "title" => strlen($product->title) > 50 ? substr($product->title, 0, 50) . "..." : $product->title,
                    "status" => ListingStatus::getListingStatusName($product->status),
                    "product_size" => (!empty((array)$product->storeProduct) && !empty((array)$product->storeProduct->product)) ? $product->storeProduct->product->dimensions_width : '',
                    "product_color" => (isset($product->storeProduct->product) && !empty((array)$product->storeProduct->product->color) && !empty((array)$product->storeProduct->product->color)) ? $product->storeProduct->product->color->name : '',
                    "sync_status" => ListingSyncStatus::getListingSyncStatusName($product->sync_status),
                    "generation_type_name" => (!empty($product->generationType)) ? $product->generationType->name : '',
                    "price" => $product->price,
                    "qty" => $product->quantity,
                    "upc" => $product->upc,
                    "manufacturer" => (isset($product->manufacturer)) ? $product->manufacturer->name : '',
                    "created_at" => date('Y-m-d H:i:s', strtotime($product->created_at)),
                    "title_url" => ListingUtility::generateTitleUrl($product),
                    "sync_count" => $product->sync_count,
                    "listing_id" => $product->id
                    /*"action" => '<a href="'.route('listing.edit', $product->id).'" class="btn btn-primary">
                                    <i class="fas fa-fw fa-pencil-alt"></i>
                                </a>',*/
                );
            }
        }

        $response = array(
            "draw" => intval($draw),
            "iTotalRecords" => $totalRecordwithFilter,
            "iTotalDisplayRecords" => $totalRecordwithFilter,
            "aaData" => $data
        );

        return $response;
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {

        $pageAt = 'Add';
        $stores = Store::with('storeType')->where('store_status', 1)->orderBy('name', 'asc')->get();
        /*echo '<pre>';
        print_r($stores);die;*/
        $manufacturers = Manufacturer::orderBy('name', 'asc')->get();
        $productTypes = ProductType::with('children')->whereIn('parent_id', function ($subquery) {
            $subquery->select('id')->from('product_type')->where('code', 'cea');
        })->orderBy('name', 'asc')->get();
        $deviceTypes = DeviceTypes::all();
        $preselectedDeviceTypes = ['Cell Phone','Tablet','iPod'];
        $listingGenerationTypes = ListingGenerationType::orderBy('code', 'asc')->get();
        $brands = Brand::orderBy('name', 'asc')->get();
        $deviceRating = DeviceRating::orderBy('value', 'asc')->get();
        $carriers = Carrier::orderBy('name', 'asc')->get();
        return view('listing.create', compact('pageAt', 'stores', 'manufacturers', 'productTypes', 'deviceTypes','preselectedDeviceTypes', 'brands', 'listingGenerationTypes', 'deviceRating', 'carriers'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $pageAt = 'Edit';
        $stores = Store::all();
        $manufacturers = Manufacturer::all();
        $productDetail = ListingItem::with('storeProduct', 'storeProduct.product', 'store', 'store.storeType', 'generationType')
            //->leftJoin('listing_item_link','listing_item.id', '=', 'listing_item_link.item_id')
            /*->leftJoin('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
            ->leftJoin('products', 'products.product_id', '=', 'store_product.product_id')
            ->leftJoin('store', 'store.id', '=', 'store_product.store_id')
            ->leftJoin('store_type', 'store.store_type_id', '=', 'store_type.id')
            ->leftJoin('listing_generation_type', 'listing_generation_type.code', '=', 'listing_item.generation_type_id')*/
            ->where('id', $id)
            ->first();
        $store_type_listing_id = $productDetail->store_type_listing_id;
        $storeTypeDetail = [];
        if ($store_type_listing_id != '') {
            $storeTypeDetail = StoreTypeListing::findOrFail($store_type_listing_id);
        }
        $productVariants = ListingItemDetail::with('device', 'device.brand', 'carrier')
            //->leftJoin('device', 'device.id', '=', 'listing_item_detail.device_id')
            //->leftJoin('brands', 'brands.id', '=', 'device.brand_id')
            ->where('listing_item_id', $productDetail->id)
            ->orderBy('created_at', 'ASC')
            ->get();

        $feedHistory = ListingItemLink::with('feed')
            ->where('item_id', $productDetail->id)
            ->orderBy('created_at', 'ASC')
            ->get();

        $listingHistory = ListingItemHistory::where('id', $productDetail->id)
            ->orderBy('created_at', 'ASC')
            ->get();

        /*echo '<pre>';
        print_r($productVariants);
        echo '</pre>';die;*/

        /*$productDetail = StoreTypeListing::select('store_type_listing.*','products.product_sku','products.product_description','products.manufacturer_id','products.dimensions_width','products.product_color','store.name as store_name','store.marketplace_name')
            ->leftJoin('products','products.product_id', '=', 'store_type_listing.item_id')
            ->leftJoin('store','store.id', '=', 'store_type_listing.store_id')
            ->where('listing_item.id',$id)
            ->first();*/

        return view('listing.update', compact('manufacturers', 'pageAt', 'stores', 'productDetail', 'storeTypeDetail', 'productVariants', 'feedHistory', 'listingHistory'));
    }

    public function saveListingData(Request $request)
    {

        $listing_item_id = $request->input('listing_item_id');
        $tabId = $request->input('tab');

        if ($tabId == 1) {

            $updateRecords = [
                'title' => $request->input('title'),
                'description' => $request->input('description'),
                'store_url' => $request->input('store_url'),
                'store_sku' => $request->input('store_sku'),
                'price' => $request->input('price'),
                'overwrite_price' => ($request->has('overwrite_price')) ? 1 : 0,
                'overwrite_msrp' => ($request->has('overwrite_msrp')) ? 1 : 0,
                'overwrite_title' => ($request->has('overwrite_title')) ? 1 : 0,
                'overwrite_description' => ($request->has('overwrite_description')) ? 1 : 0,
            ];

            $listingItem = ListingItem::findOrFail($listing_item_id);
            $listingItem->update($updateRecords);

            return response()->json(['success' => true, 'message' => 'Data saved successfully!']);
        }
    }

    public function getProducts(Request $request)
    {

//        $query = StoreProduct::select('store_product.id', 'store_product.product_id', 'store_product.title', 'store_product.price', 'store_product.created_at', 'product_type.name as ProductType')->with('product');
//        $query->leftJoin('products', 'products.product_id', '=', 'store_product.product_id');
//        $query->leftJoin('product_type', 'products.product_type', '=', 'product_type.id');

        //DB::enableQueryLog();
        $query = Catalog::with('StoreProduct', 'image', 'productType', 'interfaces.interfaces', 'pinterface.interfaces')
            ->select('products.product_id', 'product_sku', 'product_title', 'product_price', 'product_qty', 'products.created_at', 'product_type', 'product_image_url')
            ->where('products.product_status', '=','active');


        // Handle Only Active Products (Remove the bundled products)
        if ($request->has('exclude_oem')) {
            $query->where('products.oem_generic', 2);
        }

//        $query->where('products.product_status',1);

        // getting only product which are not listed
        if ($request->has('never_listed_product')) {
            $query->whereNotExists(function ($subquery) use ($request) {
                $subquery->select(DB::raw(1))
                    ->from('listing_item')
                    ->join('store_product', 'listing_item.store_product_id', '=', 'store_product.id')
                    ->whereColumn('store_product.product_id', 'products.product_id')
                    ->whereNull('listing_item.parent_id')
                    ->whereNotIn('listing_item.status', ['2', '3']);

                if ($request->has('store_id') && $request->input('store_id') != '') {
                    $subquery->where('store_product.store_id', $request->input('store_id'));
                }
            });
            /*$query->where('(SELECT count(li) FROM listing_item li left join store_product sp ON(sp.id = li.store_product_id) left join products p ON(p.product_id = sp.product_id) left join store s ON (sp.store_id = s.id) where p.id');*/
        }

        // getting only products which have additional images
        if ($request->has('additional_image_available')) {
            $query->leftJoin('product_image_alternatives', 'product_image_alternatives.product_id', '=', 'store_product.product_id');
            $query->whereNotNull('product_image_alternatives.id');
        }

        if (!$request->has('bundle_product')) {
            $query->whereNotIn('products.product_type', function ($subquery) {
                $subquery->select('id')->from('product_type')->where('code', 'ceabundle');
            });
        }

        // Filter by product store
        if ($request->has('store_id') && $request->input('store_id') != '') {
            $store = Store::where('id',$request->input('store_id'))->first();
//            $enableProducts = ProductChannelDetail::where('store_type_id',$store->store_type_id)->where('status',1)->pluck('product_id');
//            Log::info('Enable Products :: ' . json_encode($enableProducts));

            $query->whereIn('products.product_id', function ($subquery) use ($store) {
                $subquery->select('product_id')->from('product_channel_detail')->where('store_type_id', $store->store_type_id)
                    ->where('status', 1);
            });
            /*$query->where('store_product.store_id', $request->input('store_id'))->OrWhereNull('store_product.store_id');*/
//            $query->leftJoin('store_product', 'products.product_id', '=', 'store_product.product_id');
//            $query->where('store_product.store_id', $request->input('store_id'));
            $query->leftJoin('store_product', function ($join) use ($request) {
                $join->on('products.product_id', '=', 'store_product.product_id')
                    ->where('store_product.store_id', $request->input('store_id'));
            });

            $query->where(function ($q) {
                $q->where('store_product.active', 1)
                    ->orWhereNull('store_product.id');
            });
        }
        // Filter by product code
        if ($request->has('product_code') && $request->product_code != '') {
            $query->whereIn('products.product_sku', $request->product_code);
        }
        // Filter by manufacturer
        if ($request->has('manufacturer') && $request->manufacturer != '') {
            $query->whereIn('products.manufacturer_id', $request->manufacturer);
        }

        // Interface / device / device-series filters share the product_interface and
        // device_interface joins; join each table at most once to avoid duplicate aliases.
        $hasInterfaceFilter = $request->has('interface') && $request->interface != '';
        $hasDeviceFilter = $request->has('device') && $request->device != '';
        $hasDeviceSeriesFilter = $request->has('device_series') && $request->device_series != '';

        if ($hasInterfaceFilter || $hasDeviceFilter || $hasDeviceSeriesFilter) {
            $query->leftJoin('product_interface', 'product_interface.product_id', '=', 'products.product_id');
        }
        if ($hasDeviceFilter || $hasDeviceSeriesFilter) {
            $query->leftJoin('device_interface', 'device_interface.interface_id', '=', 'product_interface.interface_id');
        }

        // Filter by interface
        if ($hasInterfaceFilter) {
            $query->whereIn('product_interface.interface_id', $request->interface);
        }

        if ($hasDeviceFilter) {
            $query->whereIn('device_interface.device_id', $request->device);
        }

        if ($hasDeviceSeriesFilter) {
            $devices = DevicesLinkedDevice::whereIn('device_series_id', $request->device_series)->pluck('device_id');
            $query->whereIn('device_interface.device_id', $devices);
        }

        $all_product_ids = [];

        // Filter by product type and sub type
        if ($request->has('product_sub_sub_type') && $request->product_sub_sub_type != '') {
            $all_product_ids = array_merge($all_product_ids, $request->product_sub_sub_type);
        } else if ($request->has('product_sub_type') && $request->product_sub_type != '') {
            $all_product_ids = array_merge($all_product_ids, $request->product_sub_type);
            foreach ($request->product_sub_type as $sub_type) {
                $product_sub_types = ProductType::select('id')->where('parent_id', $sub_type)->get()->toArray();
                if (!empty($product_sub_types)) {
                    foreach ($product_sub_types as $stype) {
                        $all_product_ids[] = $stype['id'];
                    }
                }
            }
        } else if ($request->has('product_type') && $request->product_type != '') {
            $all_product_ids = array_merge($all_product_ids, $request->product_type);
            foreach ($request->product_type as $type) {
                $product_sub_types = ProductType::select('id')->where('parent_id', $type)->get()->toArray();
                if (!empty($product_sub_types)) {
                    foreach ($product_sub_types as $stype) {
                        $all_product_ids[] = $stype['id'];
                        $product_sub_sub_types = ProductType::select('id')->where('parent_id', $stype['id'])->get()->toArray();
                        if (!empty($product_sub_sub_types)) {
                            foreach ($product_sub_sub_types as $ssubtype) {
                                $all_product_ids[] = $ssubtype['id'];
                            }
                        }
                    }
                }
            }
        } else {
            $product_sub_types = ProductType::select('id', 'code')->whereIn('parent_id', function ($subquery) {
                $subquery->select('id')->from('product_type')->where('code', 'cea');
            })->get()->toArray();
            if (!empty($product_sub_types)) {
                foreach ($product_sub_types as $stype) {
                    if ($stype['code'] === 'ceabundle') continue;
                    $all_product_ids[] = $stype['id'];
                    $product_sub_sub_types = ProductType::select('id')->where('parent_id', $stype['id'])->get()->toArray();
                    if (!empty($product_sub_sub_types)) {
                        foreach ($product_sub_sub_types as $ssubtype) {
                            $all_product_ids[] = $ssubtype['id'];
                        }
                    }
                }
            }
        }
        if (!empty($all_product_ids)) {
            $query->whereIn('products.product_type', $all_product_ids);
        }
        //$query->limit(10);
        $products = $query->distinct()->get();
        //dd(DB::getQueryLog());
//        echo $query->toSql();die;
        /*echo '<pre>';
        print_r($products);
        echo '</pre>';die;*/

        // Return a view or JSON
        if ($request->ajax()) {
            return response()->json([
                'html' => view('listing.search_product_list', compact('products'))->render(),
                'totalRecords' => $products->count()
            ]);
        }
    }

    public function search(Request $request)
    {

        $term = $request->input('term');
        $type = $request->input('type');
        $store_id = $request->input('store_id');
        //echo $term;die;
        $data = [];
        switch ($type) {

            case 'product_code':
                $product_code = $request->input('product_code');
                if (!empty($product_code)) {
                    $query = Catalog::select('products.product_sku');
                    if ($store_id != '') {
                        $query->leftJoin('store_product', 'store_product.product_id', '=', 'products.product_id');
                        $query->where('store_product.store_id', $store_id);
                    }
                    $query->WhereLike('product_sku', '%' . $term . '%');
                    $query->whereNotIn('product_sku', $product_code);
                    $product = $query->get();
                    /*$product = Catalog::select('product_id', 'product_sku')->where->WhereLike('product_sku', '%' . $term . '%')->whereNotIn('product_sku', $product_code)->get();*/
                } else {
                    $query = Catalog::select('products.product_sku');
                    if ($store_id != '') {
                        $query->leftJoin('store_product', 'store_product.product_id', '=', 'products.product_id');
                        $query->where('store_product.store_id', $store_id);
                    }
                    $query->WhereLike('product_sku', '%' . $term . '%');
                    $query->orderBy('product_sku', 'asc');
                    $product = $query->get();
                    /*$product = Catalog::select('product_id', 'product_sku')->WhereLike('product_sku', '%' . $term . '%')->get();*/
                }
                foreach ($product as $key => $value) {
                    $data["display"][] = [
                        "label" => $value->product_sku,
                        "value" => $value->product_sku
                    ];
                    $data["details"][$value->ID] = [
                        "name" => $value->product_sku,
                        "ID" => $value->product_sku
                    ];
                }
                break;
            case 'listing_item_detail_sku':
                // SKUs of the per-device listing item details (not the listing item's own SKU).
                // Prefix match so the sku index is used; the table is large.
                $query = ListingItemDetail::query()
                    ->select('listing_item_detail.sku')
                    ->where('listing_item_detail.sku', 'like', $term . '%')
                    ->whereNotIn('listing_item_detail.sku', (array) $request->input('sku', []));
                if ($store_id != '') {
                    $query->join('listing_item', 'listing_item.id', '=', 'listing_item_detail.listing_item_id')
                        ->join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
                        ->where('store_product.store_id', $store_id);
                }
                $skus = $query->distinct()->orderBy('listing_item_detail.sku')->limit(30)->pluck('sku');
                foreach ($skus as $sku) {
                    $data["display"][] = ["label" => $sku, "value" => $sku];
                }
                break;
            case 'device_series':
                $device_series = $request->input('device_series');
                if (!empty($device_series)) {
                    $deviceSeries = DeviceSeries::select('id', 'name')->WhereLike('name', '%' . $term . '%')->whereNotIn('id', $device_series)->orderBy('name', 'asc')->get();
                } else {
                    $deviceSeries = DeviceSeries::select('id', 'name')->WhereLike('name', '%' . $term . '%')->orderBy('name', 'asc')->get();
                }
                foreach ($deviceSeries as $key => $value) {
                    $data["display"][] = [
                        "label" => $value->name,
                        "value" => $value->id
                    ];
                    $data["details"][$value->ID] = [
                        "name" => $value->name,
                        "ID" => $value->id
                    ];
                }
                break;
            case 'device':
                $device = $request->input('device');
                if (!empty($device)) {
                    $devices = Device::select('id', 'name')->WhereLike('name', '%' . $term . '%')->whereNotIn('id', $device)->orderBy('name', 'asc')->get();
                } else {
                    $devices = Device::select('id', 'name')->WhereLike('name', '%' . $term . '%')->orderBy('name', 'asc')->get();
                }
                foreach ($devices as $key => $value) {
                    $data["display"][] = [
                        "label" => $value->name,
                        "value" => $value->id
                    ];
                    $data["details"][$value->ID] = [
                        "name" => $value->name,
                        "ID" => $value->id
                    ];
                }
                break;
            case 'title_template':
                $template_type = $request->input('template_type');
                $templates = ListingGenerationTypeTemplate::where('generation_type_id', $template_type)->get();
                foreach ($templates as $key => $value) {
                    $data["display"][] = [
                        "label" => $value->template,
                        "value" => $value->template
                    ];
                    $data["details"][$value->ID] = [
                        "name" => $value->tempate,
                        "ID" => $value->template
                    ];
                }
                break;
            default:
                break;

        }

        return response()->json($data);
    }

    /**
     * Get Product Sub Types from Product Type ID's.
     */
    public function getProductSubType(Request $request)
    {

        $product_types = $request->input('product_types');
        if (!empty($product_types)) {
            $option = '';
            $product_sub_types = ProductType::select('id', 'name')->WhereIn('parent_id', $product_types)->orderBy('name', 'asc')->get()->toArray();
            if (!empty($product_sub_types)) {
                foreach ($product_sub_types as $stype) {
                    $option .= '<option value="' . $stype['id'] . '">' . $stype['name'] . '</option>';
                }
            }

            $ioption = '';
            $interface = Interfaces::select('id', 'name')->WhereIn('product_type_id', $product_types)->orderBy('name', 'asc')->get()->toArray();
            if (!empty($interface)) {
                foreach ($interface as $iface) {
                    $ioption .= '<option value="' . $iface['id'] . '">' . $iface['name'] . '</option>';
                }
            }

            return response()->json([
                'success' => true,
                'option' => $option,
                'ioption' => $ioption
            ]);

        } else {
            return response()->json([
                'success' => false,
                'option' => []
            ]);
        }
    }

    /**
     * Get Selected Products.
     */
    public function getSelectedProducts(Request $request)
    {
        try {

            $product_ids = $request->input('product_ids');
            $product_details = $request->input('product_detail');
            $store_id = $request->input('store_id');
            $listing_type = $request->input('listing_type');
            $generation_type_id = $request->input('generate_type');
            $include_carrier = $request->input('include_carrier');
            $store = null;
            $step = $request->input('step');
            $view = '';
            if (!empty($product_ids)) {
                /* check product exist in store product or not*/
                $productDetails = Catalog::select('product_id', 'product_type')->whereIn('product_id', $product_ids)->get();
                if ($productDetails) {
                    $created_by = auth()->user()->name ?? 'admin';
                    foreach ($productDetails as $pid) {
                        $product_exist = StoreProduct::where('product_id', $pid->product_id)->where('store_id', $store_id)->count();
                        if (!$product_exist) {
                            $sPr = [
                                'product_id' => $pid->product_id,
                                'title' => $pid->product_title,
                                'store_type_category_id' => $pid->product_type,
                                'price' => $pid->product_marketplace_price,
                                'active' => 1,
                                'msrp' => $pid->product_msrp,
                                'description' => $pid->product_description,
                                'store_id' => $store_id,
                                'created_by' => $created_by,
                                'updated_by' => $created_by
                            ];
                            StoreProduct::create($sPr);
                        }
                    }
                }

                /* check product exist in store product or not*/
                $query = StoreProduct::select('store_product.id', 'store_product.store_type_category_id', 'store_product.product_id', 'store_product.title', 'store_product.price', 'store_product.overwrite_price', 'store_product.created_at', 'product_type.name as ProductType')->with('product');
                $query->addSelect([
                    'total_alt_images' => DB::table('product_image_alternatives')
                        ->selectRaw('COUNT(*)')
                        ->whereColumn('product_image_alternatives.product_id', 'store_product.product_id'),
                    'total_images' => DB::table('product_images')
                        ->selectRaw('COUNT(*)')
                        ->whereColumn('product_images.product_id', 'store_product.product_id')
                ]);

                //Count of listings for this generation type
                if($generation_type_id != '') {
                    //$listing_gen_type = ListingGenerationType::findOrFail($generation_type_id);
                    if ($include_carrier){

                        $query->addSelect([
                            'listed_count' => DB::table('listing_item')
                                ->join('listing_item_detail', 'listing_item_detail.listing_item_id', '=', 'listing_item.id')
                                ->selectRaw('COUNT(*)')
                                ->whereColumn('listing_item.store_product_id', 'store_product.id')
                                ->where('listing_item.status', ListingStatus::Active)
                                //->where('listing_item.generation_type_id', $generation_type_id)
                                ->whereNotNull('listing_item_detail.device_carrier_id')
                        ]);

                        $query->addSelect([
                            'listed_device_count' => DB::table('listing_item')
                                ->join('listing_item_detail', 'listing_item_detail.listing_item_id', '=', 'listing_item.id')
                                ->selectRaw('COUNT(DISTINCT listing_item_detail.device_id)')
                                ->whereColumn('listing_item.store_product_id', 'store_product.id')
                                ->where('listing_item.status', ListingStatus::Active)
                                ->where('listing_item.generation_type_id', $generation_type_id)
                                ->whereNotNull('listing_item_detail.device_carrier_id')
                        ]);

                    }else {
                        $query->addSelect([
                            'listed_count' => DB::table('listing_item')
                                ->selectRaw('COUNT(*)')
                                ->whereColumn('listing_item.store_product_id', 'store_product.id')
                                ->where('listing_item.status', ListingStatus::Active)
                                //->where('listing_item.generation_type_id', $generation_type_id)
                        ]);

                        $query->addSelect([
                            'listed_device_count' => DB::table('listing_item')
                                ->join('listing_item_detail', 'listing_item_detail.listing_item_id', '=', 'listing_item.id')
                                ->selectRaw('COUNT(DISTINCT listing_item_detail.device_id)')
                                ->whereColumn('listing_item.store_product_id', 'store_product.id')
                                ->where('listing_item.status', ListingStatus::Active)
                                ->where('listing_item.generation_type_id', $generation_type_id)
                                ->whereNotNull('listing_item_detail.device_id')
                        ]);
                    }

                }



                $query->leftJoin('products', 'products.product_id', '=', 'store_product.product_id');
                $query->leftJoin('product_type', 'products.product_type', '=', 'product_type.id');
                $query->whereIn('store_product.product_id', $product_ids);
                $query->where('store_product.store_id', $store_id);

                $deviceIds = [];

                // From device_series
                if ($request->has('device_series') && !empty($request->device_series)) {
                    $seriesDeviceIds = DevicesLinkedDevice::whereIn('device_series_id', $request->device_series)
                        ->pluck('device_id')
                        ->toArray();

                    $deviceIds = array_merge($deviceIds, $seriesDeviceIds);
                }

                // From direct device_id filter
                if ($request->has('device_id') && !empty($request->device_id)) {
                    $deviceIds = array_merge($deviceIds, (array) $request->device_id);
                }

                /* never listed product */
                if($request->has('listing_type') && $request->input('listing_type') == 'neverlisted') {
                    $query->whereNotExists(function ($q) use ($deviceIds){
                        $q->select(DB::raw(1))
                            ->from('listing_item')
                            ->join('listing_item_detail', 'listing_item_detail.listing_item_id', '=', 'listing_item.id')
                            ->whereColumn('listing_item.store_product_id', 'store_product.id')
                            ->where('listing_item.status', ListingStatus::Active);

                        if (!empty($deviceIds)) {
                            $q->whereIn('listing_item_detail.device_id', $deviceIds);
                        }
                    });
                }

                /* never listed for type */
                if($request->has('listing_type') && $request->input('listing_type') == 'Neverlistedfortype') {
                    if ($request->has('generate_type') && $request->input('generate_type') != '') {
                        $query->whereNotExists(function ($q) use ($deviceIds, $generation_type_id) {
                            $q->select(DB::raw(1))
                                ->from('listing_item')
                                ->join('listing_item_detail', 'listing_item_detail.listing_item_id', '=', 'listing_item.id')
                                ->whereColumn('listing_item.store_product_id', 'store_product.id')
                                ->where('listing_item.status', ListingStatus::Active)
                                ->where('listing_item.generation_type_id', $generation_type_id);
                            if (!empty($deviceIds)) {
                                $q->whereIn('listing_item_detail.device_id', $deviceIds);
                            }
                        });
                    }
                }

                $products = $query->get();

                $storeTypeName = Store::select('store_type.name as storeTypeName')
                    ->leftJoin('store_type', 'store_type.id', '=', 'store.store_type_id')
                    ->where('store.id', $store_id)
                    ->first();

                $warning_products = [];
                if ($storeTypeName && $storeTypeName->storeTypeName === 'Walmart') {
                    foreach ($products as $product) {
                        if (($product->total_images) < 4) {
                            $warning_products[] = $product->product->product_sku;
                        }
                    }
                }

                $storeCategories = [];
                $cat_option = '';
                if ($store_id) {
                    $store = Store::with('storeType')->find($store_id);
                    if ($store && $store->storeType->name === 'Magento') {
                        $storeCategories = StoreCategory::where('store_id', $store_id)->orderBy('name', 'asc')->get();
                    } else if ($store && $store->storeType->name === 'Temu') {
                        $parentCategories = StoreTypeCategory::whereNull('parent_id')
                            ->where('store_type_id', $store->storeType->id)
                            ->get();
                        $storeCategories = [];
                        foreach ($parentCategories as $parentCategory) {
                            $childPaths = $this->getTemuCategories($parentCategory, '');
                            $storeCategories = array_merge($storeCategories, $childPaths);
                        }
//                    $storeCategories = StoreTypeCategory::where('store_type_id', $store->storeType->id)
//                        ->orderBy('name', 'asc')
//                        ->get()
//                        ->unique('name')
//                        ->values(); // reset keys
                    } else {
                        //if the storetype code is amazon then fetch all the categories of specific marketplace codes
                        $storeCategories = StoreTypeCategory::select('store_type_category.*')
                            ->leftJoin('store_type', 'store_type.id', '=', 'store_type_category.store_type_id')
                            ->leftJoin('store', 'store_type.id', '=', 'store.store_type_id')
//                            ->when($store->storeType->name === 'Amazon', function ($query) use ($store) {
//                                $qualifiedcategoryCodes = ['ELECTRONIC_CABLE', 'SCREEN_PROTECTOR', 'HEADPHONES', 'PORTABLE_ELECTRONIC_DEVICE_MOUNT', 'CELL_PHONE_HOLSTER',
//                                    'CHARGING_ADAPTER', 'POWER_BANK', 'CAMERA_TRIPOD', 'PORTABLE_ELECTRONIC_DEVICE_ARMBAND', 'PORTABLE_ELECTRONIC_DEVICE_STAND', 'CELLULAR_PHONE_CASE',
//                                    'ELECTRONIC_ADAPTER', 'CABLE_OR_ADAPTER', 'INPUT_PEN', 'MULTIPORT_HUB'];
//                                return $query->whereIn('store_type_category.marketplace_code', $qualifiedcategoryCodes);
//                            })
                            ->where('store.id', $store_id)
                            ->orderBy('store_type_category.name', 'asc')
                            ->get();
                    }


                    if (count($storeCategories ?? []) > 0) {
                        foreach ($storeCategories as $key2 => $sCat) {
                            if ($storeTypeName->storeTypeName === 'Magento') {
                                $cat_option .= '<option value="' . $sCat->id . '">' . $sCat->name . '</option>';
                            } else if ($storeTypeName->storeTypeName === 'Amazon') {
                                $cat_option .= '<option value="' . $sCat->id . '">' . $sCat->name . ' (' . $sCat->marketplace_code . ') ' . '</option>';
                            } else {
                                $cat_option .= '<option value="' . $sCat->id . '">' . $sCat->name . '</option>';
                            }
                        }
                    }
                }


                if ($step == 2) {
                    $issues = [];
                    foreach ($products as $storeProduct) {
                        $categoryId = $storeProduct->store_type_category_id;
                        if (isset($categoryId)) {
                            Log::info("Category ID: " . $categoryId);
                            $currentCategory = StoreTypeCategory::where('id', $categoryId)->first();
                            if (isset($currentCategory)) {
                                if ('Amazon' == $store->storeType->name) {
                                    $issues[$storeProduct->product_id] = ListingUtility::validate($currentCategory->marketplace_code, $storeProduct->product_id, $store->storeType->id);
                                } else {
                                    $issues[$storeProduct->product_id] = ListingUtility::validate($currentCategory->store_type_code, $storeProduct->product_id, $store->storeType->id);
                                }
                            }
                        }
                    }

                    /*echo '<pre>';
                    print_r($issues);
                    echo '</pre>';die;*/
                    $view = view('listing.selected_product_list', compact('products', 'storeCategories', 'storeTypeName', 'issues'))->render();
                } else if ($step == 3) {

                    $device_type = (array)$request->input('device_type');
                    $brand = (array)$request->input('brand');
                    $devices = (array)$request->input('devices');
                    $deviceSeries = (array)$request->input('device_series');
                    $rating = (array)$request->input('rating');
                    $popularity = (array)$request->input('popularity');
                    $carriers = (array)$request->input('carriers');
                    $is_selected = $request->input('is_selected');
                    $include_carrier = $request->input('include_carrier');
                    $generate_type_name = $request->input('generate_type_name');
                    $selected_device = $request->input('selected_device');

                    $query = Device::select(
                        'product_interface.product_id',
                        DB::raw('COUNT(device.id) as device_count')
                    )
                        ->leftJoin('brands', 'brands.id', '=', 'device.brand_id')
                        ->leftJoin('device_interface', 'device_interface.device_id', '=', 'device.id')
                        ->leftJoin('product_interface', 'product_interface.interface_id', '=', 'device_interface.interface_id')
                        ->leftJoin('products', 'product_interface.product_id', '=', 'products.product_id');

                    if ($include_carrier || $generate_type_name == 'Carrier Group') {
                        $this->joinDistinctDeviceCarriers($query);
                        $query->leftJoin('carrier', 'carrier.id', '=', 'device_carrier.carrier_id');

                        if ($carriers) {
                            $query->whereIn('device_carrier.carrier_id', $carriers);
                        }

                        $query->whereNotNull('carrier.id');
                    }

                    $query->whereIn('product_interface.product_id', $product_ids);

                    if ($device_type) {
                        $query->whereIn('device.device_type_id', $device_type);
                    }

                    if ($brand) {
                        $query->whereIn('device.brand_id', $brand);
                    }

                    if ($rating) {
                        $query->whereIn('device.rating_id', $rating);
                    }

                    if ($devices) {
                        $query->whereIn('device.id', $devices);
                    }

                    if ($deviceSeries) {
                        $devices = DevicesLinkedDevice::select('device_id')
                            ->whereIn('device_series_id', $deviceSeries)
                            ->pluck('device_id')
                            ->toArray();

                        $query->whereIn('device.id', $devices);
                    }

                    $productDeviceCounts = $query
                        ->groupBy('product_interface.product_id')
                        ->pluck('device_count', 'product_interface.product_id')->toArray();

                    $view = view('listing.select_device_product_list', compact('products', 'storeCategories', 'storeTypeName','productDeviceCounts'))->render();
                }

                if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'totalproduct' => count($products),
                        'html' => $view,
                        'storeCategories' => $cat_option,
                        'warning_products' => $warning_products
                    ]);
                }

            } else {
                return response()->json([
                    'success' => false
                ]);
            }
        }catch (\Exception $e){
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function getKeywords(Request $request)
    {
        $product_ids = $request->input('selected_product');
        $keyword_seperator = $request->input('keyword_seperator');
        $long_key_length = $request->input('long_key_length');
        $short_key_length = $request->input('short_key_length');
        $append_front = $request->input('append_front');
        $spintax = new Spintax();

        if (!empty($product_ids)) {
            $short_keyword = [];
            $long_keyword = [];
            $sKeyword = $lKeyword = $pro_ids = $shortFlag = $longFlag = [];
            foreach ($product_ids as $pid) {
                $keywords = ProductTitleKeyword::select('product_id', 'keyword')->where('product_id', $pid)->orderBy('priority', 'asc')->get()->toArray();

                if (!empty($keywords)) {

                    $sflag = $lflag = 0;
                    foreach ($keywords as $key => $val) {
                        $pro_id = $val['product_id'];
                        if (!isset($shortFlag[$pro_id])) {
                            $shortFlag[$pro_id] = 0;
                        }
                        if (!isset($longFlag[$pro_id])) {
                            $longFlag[$pro_id] = $short_key_length;
                        }
                        if ((!array_key_exists($pro_id, $shortFlag) || $shortFlag[$pro_id] < $short_key_length) || !array_key_exists($pro_id, $short_keyword)) {
                            $short_keyword[$pro_id][] = trim($val['keyword']);
                            $shortFlag[$pro_id] = $shortFlag[$pro_id] + 1;
                        }

                        if ($key >= $short_key_length) {
                            if (!is_numeric($long_key_length)) {
                                $long_key_length = 7;
                            }
                            if (((!array_key_exists($pro_id, $longFlag) || $longFlag[$pro_id] < ($long_key_length + $short_key_length))) || !array_key_exists($pro_id, $long_keyword)) {
                                $long_keyword[$pro_id][] = trim($val['keyword']);
                                $longFlag[$pro_id] = $longFlag[$pro_id] + 1;
                            }
                        }
                        if (!in_array($pro_id, $pro_ids)) {
                            $pro_ids[] = $pro_id;
                        }
                    }


                }
            }

            /*echo '<pre>';
            print_r($pro_ids);
            print_r($long_keyword);
            print_r($long_keyword);
            echo '</pre>';die;*/

            if (!empty($pro_ids)) {
                foreach ($pro_ids as $id) {
                    if (!empty($short_keyword)) {
                        $temporaryText = implode(' ', $short_keyword[$id]);
                        $temporaryText = $spintax->process($temporaryText);
                        $sKeyword[$id] = $temporaryText;
                    }

                    if (!empty($short_keyword)) {
                        $temporaryText = implode(' ', $long_keyword[$id]);
                        $temporaryText = $spintax->process($temporaryText);
                        $lKeyword[$id] = $temporaryText;
                    }
                }
            }

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'short_keyword' => $sKeyword,
                    'long_keyword' => $lKeyword
                ]);
            }

        }

        return response()->json([
            'success' => false
        ]);
    }

    public function getTitleKeywords(Request $request)
    {
        $product_ids = $request->input('selected_product');
        $title_length = $request->input('title_length');

        if (!empty($product_ids)) {

            $keywords = ProductTitleKeyword::select('product_id', 'keyword')->whereIn('product_id', $product_ids)->orderBy('priority', 'asc')->get()->toArray();
            if (!empty($keywords)) {
                $title_keyword = $tKeyword = $pro_ids = $Flag = [];

                foreach ($keywords as $key => $val) {
                    $pro_id = $val['product_id'];
                    if (!isset($shortFlag[$pro_id])) {
                        $shortFlag[$pro_id] = 0;
                    }
                    if (!isset($Flag[$pro_id])) {
                        $Flag[$pro_id] = 0;
                    }
                    if (((!array_key_exists($pro_id, $Flag) || $Flag[$pro_id] < $title_length)) || !array_key_exists($pro_id, $title_keyword)) {
                        $Flag[$pro_id] = $Flag[$pro_id] + 1;
                    }

                    if (!in_array($pro_id, $pro_ids)) {
                        $pro_ids[] = $pro_id;
                    }
                }
                if (!empty($pro_ids)) {
                    foreach ($pro_ids as $id) {
                        if (!empty($title_keyword)) {
                            $tKeyword[$id] = implode(' ', $title_keyword[$id]);
                        }
                    }
                }
                if ($request->ajax()) {
                    return response()->json([
                        'success' => true,
                        'title_keyword' => $tKeyword
                    ]);
                }
            }
        }

        return response()->json([
            'success' => false
        ]);
    }

    /**
     * Get Compatible Device.
     */
    public function getCompatibleDevice(Request $request)
    {

        $product_ids = (array)$request->input('product_id');
        $device_type = (array)$request->input('device_type');
        $brand = (array)$request->input('brand');
        $devices = (array)$request->input('devices');
        $deviceSeries = (array)$request->input('device_series');
        $rating = (array)$request->input('rating');
        $popularity = (array)$request->input('popularity');
        $carriers = (array)$request->input('carriers');
        $is_selected = $request->input('is_selected');
        $include_carrier = $request->input('include_carrier');
        $generate_type_name = $request->input('generate_type_name');
        $selected_device = $request->input('selected_device');
        $generation_type_id = $request->input('generate_type');
        $store_id = $request->input('store_id');

        if (empty($product_ids)) {
            return response()->json(['error' => true]);
        }

        if ($product_ids) {
            /*$field = 'products.product_title';
            $field2 = 'products.product_title';
            if ($include_carrier == 1 || $generate_type_name == 'Carrier Group') {
                $field = 'carrier.name as carrier_name';
                $field2 = 'carrier.id as carrier_id';
            }*/

            /*$listingSub = DB::table('listing_item as li')
                ->join('listing_item_detail as lid', 'lid.listing_item_id', '=', 'li.id')
                ->join('store_product as sp', 'sp.id', '=', 'li.store_product_id')
                ->select([
                    'sp.product_id',
                    DB::raw('COUNT(*) as total_listing_records'),
                    DB::raw('COUNT(DISTINCT lid.device_id) as unique_device_count')
                ])
                ->where('li.status', ListingStatus::Active)
                ->where('sp.product_id',$product_ids)
                ->where('sp.store_id', $store_id)
                ->when($generation_type_id, function ($q) use ($generation_type_id) {
                    $q->where('li.generation_type_id', $generation_type_id);
                })
                ->groupBy('li.store_product_id');

            $productsQuery = StoreProduct::where('store_product.product_id',$product_ids)->where('store_product.store_id', $store_id); // or your existing query

            $productsQuery->leftJoinSub($listingSub, 'ls', function ($join) {
                $join->on('ls.product_id', '=', 'store_product.product_id');
            });

            $productsQuery->addSelect([
                DB::raw('COALESCE(ls.total_listing_records, 0) as total_listing_records'),
                DB::raw('COALESCE(ls.unique_device_count, 0) as unique_device_count')
            ]);

            $p = $productsQuery->get();

            echo '<pre>';
            print_r($p);
            echo '<pre>';die;*/

            $query = Device::select('device.*', 'product_interface.product_id', 'products.product_sku', 'products.product_title','brands.name as brand_name')
                ->with(['brand', 'rating', 'deviceType', 'deviceSeries']);
            $query->leftJoin('brands', 'brands.id', '=', 'device.brand_id');
            $query->leftJoin('device_interface', 'device_interface.device_id', '=', 'device.id');
            $query->leftJoin('product_interface', 'product_interface.interface_id', '=', 'device_interface.interface_id');
            $query->leftJoin('products', 'product_interface.product_id', '=', 'products.product_id');

            if ($include_carrier || $generate_type_name == 'Carrier Group') {
                $this->joinDistinctDeviceCarriers($query);
                $query->leftJoin('carrier', 'carrier.id', '=', 'device_carrier.carrier_id');
                $query->addSelect('carrier.name as carrier_name', 'carrier.id as carrier_id');
                if ($carriers) {
                    $query->whereIn('device_carrier.carrier_id', $carriers);
                }
                $query->whereNotNull('carrier.id');
            }

            $query->whereIn('product_interface.product_id', $product_ids);

            if ($device_type) {
                $query->whereIn('device.device_type_id', $device_type);
            }
            if ($brand) {
                $query->whereIn('device.brand_id', $brand);
            }
            if ($rating) {
                $query->whereIn('device.rating_id', $rating);
            }
            if ($popularity) {
                $query->whereIn('device.rating_id', $popularity);
            }
            if ($devices) {
                $query->whereIn('device.id', $devices);
            }
            if ($deviceSeries) {
                $devices = DevicesLinkedDevice::select('device_id')->whereIn('device_series_id', $deviceSeries)->pluck('device_id')->toArray();
                $query->whereIn('device.id', $devices);
            }

            $query->orderBy('brand_name')->orderBy('device.name');

            if (count($product_ids) > 1) {
                $query->limit(2000);
            }

            $count = $query->count();

            $devicesList = $query->get();
//            echo '<pre>';
//            print_r($devicesList);
//             echo '</pre>';die;
            //echo $query->toSql();die;
//            $count = $devicesList->count();


            $view = view('listing.target_product_listing', compact('devicesList', 'selected_device', 'is_selected'))->render();

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'html' => $view,
                    'total' => $count
                ]);
            }

        } else {
            return response()->json([
                'error' => true
            ]);
        }
    }

    public function getTitleTemplate(Request $request)
    {

        $generate_type = $request->input('type');
        $typeName = $request->input('typeName');
        $store_type = $request->input('store_type');
        if ($generate_type) {
            if ($typeName == 'Free Group') {
                $templates = ListingGenerationTypeTemplate::where('generation_type_id', $generate_type)->whereLike('used_by_store', '%' . $store_type . '%')->get();
            } else {
                $templates = ListingGenerationTypeTemplate::where('generation_type_id', $generate_type)->get();
            }
            $data = [];
            $option = '';
            if (!empty($templates)) {
                foreach ($templates as $key => $template) {
                    if ($template->default_template == 1) {
                        $option = $template->template;
                    }
                    $data["display"][] = [
                        "label" => $template->template,
                        "value" => $template->template
                    ];
                    $data["details"][$template->id] = [
                        "name" => $template->tempate,
                        "id" => $template->template
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'option' => $option,
                'data' => $data,
            ]);
        }
    }

    public function generateProductListing(Request $request)
    {

        try {
            $product_ids = (array)$request->input('product_id');
            $store_id = $request->input('store_id');
            $title_templates = (array)$request->input('title_template');
            $compress = $request->input('compress');
            $include_carrier = $request->input('include_carrier');
            $generate_type = $request->input('generate_type');
            $generate_type_name = $request->input('generate_type_name');
            $brand_seperator = $request->input('brand_seperator');
            $group_seperator = $request->input('group_seperator');
            $device_seperator = $request->input('device_seperator');
            $selected_device = $request->input('selected_device');
            $selected_carrier = $request->input('selected_carrier');
            $product_details = $request->input('product_detail');
            $store_type = $request->input('store_type');
            $device_series = $request->input('device_series');
            $series_search_text = $request->input('series_search_text');
            $series_replace_value = $request->input('series_replace_value');
            // $use_store_as_brand = $request->input('use_store_as_brand');

            if ($store_id && $product_ids) {
                $productsArray = [];
                //$products = StoreProduct::with('product', 'product.productType')->where('store_id', $store_id)->whereIn('product_id', $product_ids)->get();

                if($device_series && $series_search_text != '' && $series_replace_value != ''){
                    foreach($device_series as $ds){
                        DeviceSeriesSearchReplace::updateOrCreate([
                            'device_series_id' => $ds,
                            'replace_search_text' => $series_search_text,
                            'replace_value' => $series_replace_value,
                        ],[]);
                    }
                }
                $searchReplaceArr = [];
                if($device_series) {
                    $searchReplaceArr = DeviceSeriesSearchReplace::whereIn('device_series_id', $device_series)->get();
                }

                $prod_image = [];
                foreach ($product_ids as $key => $product_id) {

                    $store_type_detail = StoreType::getStoreTypeDetailById($store_id);
                    $max_title_length = $store_type_detail->max_title_length;
                    //$products = StoreProduct::getStoreProducts($product_ids);
                    $product = StoreProduct::with('product', 'product.productType','product.image')->where('store_id', $store_id)->where('product_id', $product_id)->first();


                    if (!empty($product)) {

                        /*if($products[$key]->product_id != $product_id) continue;

                        $product = $products[$key];*/

                        //foreach ($products as $key => $product) {
                        $store_product_id = trim($product->id);
                        Log::info(' store_product_id : ' . $store_product_id);
                        if (array_key_exists($store_product_id, $product_details)) {
                            $pDetail = $product_details[$store_product_id];
                            //Log::info('Product Detail:'. json_encode($pDetail));
                            if (empty($pDetail)) {
                                Log::info('SKIP Product Detail:');
                                continue;
                            }

                            if(isset($product->product->image)){
                                $prod_image[$key] = asset('storage/' .$product->product->image->getFileUrl());
                            }
                            $product_short_keyword = isset($pDetail['short_keyword']) ? $pDetail['short_keyword'] : '';
                            $product_long_keyword = isset($pDetail['long_keyword']) ? $pDetail['long_keyword'] : '';
                            $product_title = $pDetail['title'];
                            /*$product_price = $pDetail['price'];
                            $product_price_overwrite = $pDetail['price_overwrite'];
                            $product_store_type_category_id = $pDetail['store_type_category_id'];*/
                            $title_template = $title_templates[$key];
                            if ($title_template) {
                                if (str_contains($title_template, '#unique_code')) {
                                    $title_template = str_replace('#unique_code', '[^]', $title_template);
                                }

                                /*if ($title_template) {
                                    $titleGenerator = new TitleGenerator(0, $max_title_length, []);
                                    $title_template = $titleGenerator->getProductTitle($title_template, $product_title, $product_short_keyword, $product_long_keyword);
                                }*/

                            }

                            $devices = $this->getDevicesFromRequest($request, $product);

                            if ($generate_type_name) {
                                switch (trim(strtolower($generate_type_name))) {
                                    case 'combined devices':
                                        $productsArray[] = $this->generateFreeGroupProductTitles($title_template, $product, $devices, $max_title_length, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type);
                                        break;
                                    case 'free group':
                                        $prevBrand = null;
                                        $flag = false;
                                        $brandName = null;
                                        foreach ($devices as $val) {
                                            $brandName = $val->brand_name;
                                            if ($prevBrand != NULL && $brandName != $prevBrand && str_contains($title_template, '#device_series')) {
                                                $flag = true;
                                                break;
                                            }
                                            $prevBrand = $brandName;
                                        }
                                        if ($flag) {
                                            continue 2;
                                        }
                                        if (strtolower($store_type) == 'ebay' && (strtolower($brandName) != 'google')) {
                                            $productsArray[] = $this->generateFreeGroupProductTitlesEbay($title_template, $product, $devices, $max_title_length, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type);
                                        } else {
                                            $productsArray[] = $this->generateFreeGroupProductTitles($title_template, $product, $devices, $max_title_length, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type);
                                        }
                                        break;
                                    case 'single device':
                                        $productsArray[] = $this->generateSingleDeviceProductTitles($title_template, $product, $devices, $max_title_length, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type);
                                        break;
                                    case 'brand gruop':
                                        $productsArray[] = $this->generateBrandGroupProductTitles($title_template, $product, $devices, $max_title_length, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type);
                                        break;
                                    case 'carrier group':
                                        $productsArray[] = $this->generateCarrierGroupProductTitles($title_template, $product, $devices, $generate_type, $pDetail, $store_product_id, $store_type);
                                        break;
                                    case 'all carriers':
                                        $productsArray[] = $this->generateAllCarrierProductTitles($title_template, $product, $devices, $generate_type, $pDetail, $store_product_id, $store_type);
                                        break;
                                }
                            }

                            /*echo '<pre>';
                            print_r($productsArray);
                            echo '</pre>';die;*/

                            if (!empty($productsArray)) {
                                foreach ($productsArray as $k => $product) {
                                    if (!empty($product)) {
                                        foreach ($product as $key => $pro) {
                                            if (isset($pro['title'])) {

                                                $titleGenerator = new TitleGenerator(0, $max_title_length, []);
                                                $newTitle = $titleGenerator->getProductTitle($pro['title'], $product_title, $product_short_keyword, $product_long_keyword);
                                                if ($searchReplaceArr) {
                                                    foreach($searchReplaceArr as $i=>$sr){
                                                        if(isset($sr->replace_value)) {
                                                            $newTitle = str_replace($sr->replace_search_text, $sr->replace_value, $newTitle);
                                                        }
                                                    }
                                                }else{
                                                    $newTitle = str_replace($series_search_text, $series_replace_value, $newTitle);
                                                }

                                                $productsArray[$k][$key]['title'] = $newTitle;
                                                $productsArray[$k][$key]['pimage'] = $prod_image[$k];
                                            }

                                        }
                                    }
                                }
                            }

                        }
                    }
                }

                if (!empty($productsArray)) {
                    $view = view('listing.target_listing', compact('productsArray', 'max_title_length'))->render();

                    $models = $modelDetail = array();
                    $totalCount = 0;
                    foreach ($productsArray as $k => $product) {
                        if (!empty($product)) {
                            foreach ($product as $key => $pro) {
                                if (isset($pro['model'])) {
                                    $totalCount++;
                                    $proid = $pro['product_id'];
                                    $models[$proid][$key] = $pro['model'];
                                    $modelDetail[$proid][$key] = $pro['model_detail'];
                                }
                            }
                        }
                    }

                    if ($request->ajax()) {
                        return response()->json([
                            'success' => true,
                            'html' => $view,
                            'models' => $models,
                            'modelDetail' => $modelDetail,
                            'totalproduct' => $totalCount,
                            'generate_type' => $generate_type,
                        ]);
                    }
                } else {
                    return response()->json([
                        'error' => true,
                        'message' => 'no title generated',
                    ]);
                }
            } else {
                return response()->json([
                    'error' => true,
                    'message' => 'store id and product id missing',
                ]);
            }
        } catch (Exception $e) {
            return response()->json([
                'error' => true,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    protected function generateFinalTitle($title, $product_title, $product_short_keyword, $product_long_keyword, $max_title_length)
    {

        $titleGenerator = new TitleGenerator(0, $max_title_length, []);
        $newTitle = $titleGenerator->getProductTitle($title, $product_title, $product_short_keyword, $product_long_keyword);

        return $newTitle;
    }

    /**
     * Join device_carrier as one row per (device_id, carrier_id). The table can hold
     * several rows for the same pair (legacy sync inserted copies under legacy ids),
     * and a plain join would return the device once per copy.
     */
    private function joinDistinctDeviceCarriers($query): void
    {
        $distinctDeviceCarriers = DB::table('device_carrier')->select('device_id', 'carrier_id')->distinct();
        $query->leftJoinSub($distinctDeviceCarriers, 'device_carrier', function ($join) {
            $join->on('device_carrier.device_id', '=', 'device.id');
        });
    }

    public function getDevicesFromRequest(Request $request, $product)
    {
        $device_type = $request->input('device_type');
        $brand = $request->input('brand');
        $device = $request->input('devices');
        $deviceSeries = $request->input('device_series');
        $rating = $request->input('rating');
        $popularity = $request->input('popularity');
        $carriers = $request->input('carriers');
        $include_carrier = $request->input('include_carrier');
        $generate_type_name = $request->input('generate_type_name');
        $selected_device = $request->input('selected_device');
        $selected_carrier = $request->input('selected_carrier');
        $store_type = $request->input('store_type');

        $field = 'brands.order_no';
        $field2 = 'brands.notes2';

        if ($include_carrier == 1 || $generate_type_name == 'Carrier Group') {
            $field = 'carrier.name as carrier_name';
            $field2 = 'carrier.id as carrier_id';
        }

        $query = Device::select('device.*', 'brands.name as brand_name', $field, $field2)->with('deviceType', 'deviceSeries', 'carriers');
        $query->leftJoin('brands', 'brands.id', '=', 'device.brand_id');
        $query->leftJoin('device_interface', 'device_interface.device_id', '=', 'device.id');
        $query->leftJoin('product_interface', 'product_interface.interface_id', '=', 'device_interface.interface_id');

        if ($include_carrier == 1 || strtolower($generate_type_name) == 'carrier group') {
            $this->joinDistinctDeviceCarriers($query);
            $query->leftJoin('carrier', 'carrier.id', '=', 'device_carrier.carrier_id');
            if ($carriers) {
                $query->whereIn('device_carrier.carrier_id', $carriers);
            }
            $query->whereNotNull('carrier.id');

            if (isset($selected_carrier[$product->product_id]) && !empty($selected_carrier[$product->product_id])) {
                $query->whereIn('device_carrier.carrier_id', $selected_carrier[$product->product_id]);
            }
        }
        $query->where('product_interface.product_id', $product->product_id);
        if (isset($selected_device[$product->product_id]) && !empty($selected_device[$product->product_id])) {
            $query->whereIn('device.id', $selected_device[$product->product_id]);
        }
        if ($device_type) {
            $query->whereIn('device.device_type_id', $device_type);
        }
        if ($brand) {
            $query->whereIn('device.brand_id', $brand);
        }
        if ($rating) {
            $query->whereIn('device.rating_id', $rating);
        }
        if ($popularity) {
            $query->whereIn('device.rating_id', $popularity);
        }
        if ($device) {
            $query->whereIn('device.id', $device);
        }
        if ($deviceSeries) {
            $devices = DevicesLinkedDevice::select('device_id')->whereIn('device_series_id', $deviceSeries)->get();
            $query->whereIn('device.id', $devices);
        }
        if ($include_carrier == 1 || strtolower($generate_type_name) == 'carrier group') {

            $query->orderBy('carrier.name', 'asc');
        }
        $query->orderBy('brand_name', 'asc');
        $query->orderBy('device.name', 'asc');
        if (strtolower($store_type) == 'ebay') {

            $query->limit(250);
        }
        return $query->get();
    }


    private function generateProductTitles($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $currentModels = [];
        $currentDevices = [];
        $currentTitle = $baseTitle;
        $separator = $device_seperator; // Separator between device names
        $lastBrand = null;
        $currentBrand = null;
        $prevBrand = null;
        $currentMod = null;
        $lastModel = null;
        $cnt = 0;

        foreach ($devices as $key => $device) {
            // Split the device into brand and model
            $currentBrand = $device->brand_name . ' ' . $device->name;
            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }
            $brandName = $device->brand_name;
            $currentMod = $device->name;
            $parts = explode(' ', $device->name, 2);
            $brand = $parts[0];
            $model = $parts[1] ?? '';

            if ($compress) {
                if ($prevBrand != null && $brandName != $prevBrand) {
                    $nameToAdd = $brand_seperator . ' ' . $brandName . ' ' . $currentMod;
                } else {
                    if ($brand === $lastBrand) {
                        $parts2 = explode(' ', $model, 2);
                        if (isset($parts2[1])) {
                            if ($parts2[0] == $lastModel) {
                                $model = $parts2[1];
                            }
                            //$model = $parts2[1];
                        }
                        $lastModel = $parts2[0];
                        $nameToAdd = $model;
                    } else {
                        /*$brandparts = explode(' ', $brand, 2);
                        if(isset($brandparts[1])) {
                            //$brand = $brandparts[1];
                        }*/
                        $lastModel = $model;
                        if ($key == 0) {
                            $nameToAdd = $currentBrand;
                        } else {
                            $nameToAdd = $brand_seperator . ' ' . $currentBrand;
                        }

                        $nameToAdd = $currentMod;
                    }
                }
                //$nameToAdd = ($brand === $lastBrand) ? $model : $currentBrand;
            } else {
                $nameToAdd = $currentMod;
            }

            //echo $nameToAdd.'<br>';

            $tempDevices = array_merge($currentDevices, [str_replace($device->brand_name . ' ', '', $nameToAdd)]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#devices', $tempDeviceString, $baseTitle);

            $tempDevices = array_merge($currentDevices, [str_replace($device->brand_name . ' ', '', $currentBrand)]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#device_series', $tempDeviceString, $tempTitle);


            $tempModels = array_merge($currentModels, [$currentMod]);
            $tempModelString = implode($device_seperator, $tempModels);
            $tempTitle = str_replace('#model_series', $tempModelString, $tempTitle);


            /*// Check if adding the device exceeds the character limit
            $tempModels = array_merge($currentModels, [str_replace($device->brand_name.' ','',$nameToAdd)]);
            $tempModelString = implode($brand_seperator . ' ', $tempModels);
            $tempTitle = str_replace('#model_series', $tempModelString, $baseTitle);

            $tempDevices = array_merge($currentDevices, [$currentBrand]);
            $tempDeviceString = implode($device_seperator . ' ', $tempDevices);
            $tempTitle = str_replace('#devices', $tempDeviceString, $tempTitle);

            $tempDevices = array_merge($currentDevices, [$currentBrand]);
            $tempDeviceString = implode($device_seperator . ' ', $tempDevices);
            $tempTitle = str_replace('#device_series', $tempDeviceString, $tempTitle);*/

            /*$sku = StoreTypeListing::generateUniqueAlphabeticSku($product->product_sku);*/

            // Check if adding the device exceeds the character limit
            //echo strlen($tempTitle) .'>'. $charLimit.'<br>';
            if (strlen($tempTitle) > $charLimit) {

                // Save the current title and start a new one
                //$titles[$cnt]['title'] = rtrim($currentTitle, $separator); // Remove trailing separator
                $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);

                $cnt++;
                //$currentTitle = $baseTitle . ' ' . $nameToAdd;
                $currentDevices = [$currentBrand];
                $currentModels = [$currentMod];
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;

            } else {
                // Append the device name
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
                //$currentTitle .= ($currentTitle === $baseTitle ? ' ' : ' '.$separator.' ') . $nameToAdd;
                $currentModels[] = str_replace($device->brand_name . ' ', '', $nameToAdd);
                if (empty($currentDevices) && strtolower($device->brand_name) != 'apple') {
                    $currentDevices[] = $device->brand_name . ' ' . $nameToAdd;
                } else {
                    $currentDevices[] = $nameToAdd;
                }
                //$currentDevices[] = $nameToAdd;
            }

            // Update the last brand
            $lastBrand = $brand;
            $prevBrand = $brandName;
        }

        // Add the last title
        if (!empty($currentTitle)) {
            /*$titles[$cnt]['title'] = rtrim($currentTitle, ' '.$separator.' ');*/
            //$titles[$cnt]['title'] = str_replace('#model_series', implode($separator.' ', $currentModels), $baseTitle);
            $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);
        }
        /*echo '<pre>';
        print_r($titles);die;*/
        return $titles;
    }

    private function generateSingleDeviceProductTitles($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $separator = $device_seperator; // Separator between device names
        foreach ($devices as $k => $device) {
            $currentBrand = $device->brand_name . ' ' . $device->name;
            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }

            $tempTitle = str_replace('#device_series', $currentBrand, $baseTitle);
            $tempTitle = str_replace('#devices', $currentBrand, $tempTitle);
            $tempTitle = str_replace('#model_series', $device->name, $tempTitle);

            if (strlen($tempTitle) > $charLimit) {
                continue;
            }

            $titles[$k]['title'] = $tempTitle;
            $titles[$k]['product_code'] = $product->product->product_sku;
            $titles[$k]['product_id'] = $product->product_id;
            $titles[$k]['price'] = $pDetail['price'];
            $titles[$k]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$k]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$k]['generate_type'] = $generate_type;
            $titles[$k]['store_product_id'] = $store_product_id;
            $titles[$k]['brand_id'] = $device->brand_id;
            $titles[$k]['device_id'] = $device->id;
            $titles[$k]['model'][] = $device->name;
            $titles[$k]['model_detail'][] = $device;
        }
        return $titles;
    }

    private function generateFreeGroupProductTitles_old($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $separator = $device_seperator; // Separator between device names
        foreach ($devices as $k => $device) {

            $currentBrand = $device->brand_name . ' ' . $device->name;
            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }

            $tempTitle = str_replace('#device_series', $currentBrand, $baseTitle);
            $tempTitle = str_replace('#devices', $currentBrand, $tempTitle);
            $tempTitle = str_replace('#model_series', $currentBrand, $tempTitle);

            if (strlen($tempTitle) > $charLimit) {
                continue;
            }

            $titles[$k]['title'] = $tempTitle;
            $titles[$k]['product_code'] = $product->product->product_sku;
            $titles[$k]['product_id'] = $product->product_id;
            $titles[$k]['price'] = $pDetail['price'];
            $titles[$k]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$k]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$k]['generate_type'] = $generate_type;
            $titles[$k]['store_product_id'] = $store_product_id;
            $titles[$k]['brand_id'] = $device->brand_id;
            $titles[$k]['device_id'] = $device->id;
            $titles[$k]['model'][] = $device->name;
            $titles[$k]['model_detail'][] = $device;
        }
        return $titles;
    }

    private function generateFreeGroupProductTitlesBKP($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $currentModels = [];
        $currentDevices = [];
        $currentTitle = $baseTitle;
        $separator = $brand_seperator; // Separator between device names
        $lastBrand = null;
        $currentBrand = null;
        $prevBrand = null;
        $currentMod = null;
        $lastModel = null;
        $cnt = 0;

        foreach ($devices as $key => $device) {
            // Split the device into brand and model
            $currentBrand = $device->brand_name . ' ' . $device->name;
            /*if (strtolower($store_type) == 'ebay' && strtolower($device->brand_name) == 'apple') {*/

            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }

            $brandName = $device->brand_name;
            $currentMod = $device->name;
            $parts = explode(' ', $device->name, 2);
            $brand = $parts[0];
            $model = $parts[1] ?? '';

            if ($compress) {
                if ($prevBrand != null && $brandName != $prevBrand) {
                    $nameToAdd = $brand_seperator . ' ' . $brandName . ' ' . $currentMod;
                } else {
                    if ($brand === $lastBrand) {
                        $parts2 = explode(' ', $model, 2);
                        if (isset($parts2[1])) {
                            if ($parts2[0] == $lastModel) {
                                $model = $parts2[1];
                            }
                            //$model = $parts2[1];
                        }
                        $lastModel = $parts2[0];
                        $nameToAdd = $model;
                    } else {
                        /*$brandparts = explode(' ', $brand, 2);
                        if(isset($brandparts[1])) {
                            //$brand = $brandparts[1];
                        }*/
                        $lastModel = $model;
                        if ($key == 0) {
                            $nameToAdd = $currentBrand;
                        } else {
                            $nameToAdd = $brand_seperator . ' ' . $currentBrand;
                        }

                        $nameToAdd = $currentMod;
                    }
                }
                //$nameToAdd = ($brand === $lastBrand) ? $model : $currentBrand;
            } else {
                $nameToAdd = $currentMod;
            }

            //echo $nameToAdd.'<br>';

            $tempDevices = array_merge($currentDevices, [str_replace($device->brand_name . ' ', '', $nameToAdd)]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#devices', $tempDeviceString, $baseTitle);

            $tempDevices = array_merge($currentDevices, [str_replace($device->brand_name . ' ', '', $currentBrand)]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#device_series', $tempDeviceString, $tempTitle);


            $tempModels = array_merge($currentModels, [$currentMod]);
            $tempModelString = implode($device_seperator, $tempModels);
            $tempTitle = str_replace('#model_series', $tempModelString, $tempTitle);

            // Check if adding the device exceeds the character limit
            //echo strlen($tempTitle) .'>'. $charLimit.'<br>';
            if (strlen($tempTitle) > $charLimit) {

                // Save the current title and start a new one
                //$titles[$cnt]['title'] = rtrim($currentTitle, $separator); // Remove trailing separator
                $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);

                $cnt++;
                //$currentTitle = $baseTitle . ' ' . $nameToAdd;
                $currentDevices = [$currentBrand];
                $currentModels = [$currentMod];
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;

            } else {
                // Append the device name
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
                //$currentTitle .= ($currentTitle === $baseTitle ? ' ' : ' '.$separator.' ') . $nameToAdd;
                $currentModels[] = str_replace($device->brand_name . ' ', '', $nameToAdd);
                if (empty($currentDevices) && strtolower($device->brand_name) != 'apple') {
                    $currentDevices[] = $brandName . ' ' . $nameToAdd;
                } else {
                    $currentDevices[] = $nameToAdd;
                }
                //$currentDevices[] = $nameToAdd;
            }

            // Update the last brand
            $lastBrand = $brand;
            $prevBrand = $brandName;
        }

        // Add the last title
        if (!empty($currentTitle)) {
            /*$titles[$cnt]['title'] = rtrim($currentTitle, ' '.$separator.' ');*/
            //$titles[$cnt]['title'] = str_replace('#model_series', implode($separator.' ', $currentModels), $baseTitle);
            $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);
        }
        /*echo '<pre>';
        print_r($titles);die;*/
        return $titles;
    }


    private function generateFreeGroupProductTitlesBKPP($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $cnt = 0;

        $brandModels = [];
        $brandDeviceObjects = [];
        foreach ($devices as $device) {
            $brand = $device->brand_name;
            $model = trim($device->name);

            if (stripos($model, $brand) === 0) {
                $model = trim(substr($model, strlen($brand)));
            }

            $brandModels[$brand][] = $model;
            $brandDeviceObjects[$brand][] = $device;
        }

        $compressedDevices = [];
        $modelSeries = [];
        foreach ($brandModels as $brand => $models) {
            $models = array_unique($models);

            if (strtolower($brand) === 'apple') {
                $groups = [];
                foreach ($models as $m) {
                    if (preg_match('/^(iPhone|iPad|iPod)/i', $m, $match)) {
                        $base = $match[1];
                        $groups[$base][] = trim(str_replace($match[1], '', $m));
                    } else {
                        $groups['Other'][] = $m;
                    }
                }

                foreach ($groups as $base => $suffixList) {
                    $numbers = [];
                    $suffixes = [];

                    if ($base == 'iPad') {

                        $cleanList = [];

                        // Normalize suffix list
                        foreach ($suffixList as $s) {

                            preg_match_all('/\([^()]+\)/', $s, $parenMatches);
                            $parenBlocks = $parenMatches[0] ?? [];

                            $clean = trim(str_replace($parenBlocks, " ", $s));
                            preg_match_all('/[A-Za-z0-9\."]+/', $clean, $tokens);

                            $tokens = $tokens[0];
                            $cleanModel = implode(" ", $tokens);

                            foreach ($parenBlocks as $pb) {
                                $cleanModel .= " $pb";
                            }

                            $cleanList[] = trim($cleanModel);
                        }

                        $first = $cleanList[0];

                        preg_match('/^(iPad(?:\s+[A-Za-z0-9]+)*)/i', $first, $pm);
                        $seriesPrefix = trim($pm[1] ?? "iPad");

                        $firstBody = trim(preg_replace(
                            '/^' . preg_quote($seriesPrefix, '/') . '\s*/i',
                            '',
                            $first
                        ));

                        preg_match('/^[0-9\."]+/', $firstBody, $sz);
                        $firstSize = $sz[0] ?? "";

                        preg_match('/\(.+\)/', $firstBody, $gm);
                        $firstGen = $gm[0] ?? "";

                        $finalParts = [];
                        $finalParts[] = $firstBody; // full first entry

                        foreach (array_slice($cleanList, 1) as $cm) {

                            $m = trim(preg_replace(
                                '/^' . preg_quote($seriesPrefix, '/') . '\s*/i',
                                '',
                                $cm
                            ));

                            preg_match('/^[0-9\."]+/', $m, $sz2);
                            $size = $sz2[0] ?? "";

                            preg_match('/\(.+\)/', $m, $gm2);
                            $gen = $gm2[0] ?? "";

                            if ($size && $size === $firstSize) {
                                if (count($finalParts) >= 2) {
                                    $m = trim(substr($m, strlen($size)));
                                }
                            }

                            $m = trim(preg_replace('/\s+/', ' ', $m));
                            $finalParts[] = $m;
                        }

                        $final = $seriesPrefix . " " . implode($device_seperator, $finalParts);

                        $compressedDevices[$brand] = $final;
                        $modelSeries[$brand] = $final;

                        continue;
                    }


                    foreach ($suffixList as $s) {


                        if (preg_match('/[()]/', $s)) {
                            // string has a bracket
                            $tokens[] = $s;
                        }else{
                            $tokens = preg_split('/[\s\-\/\(\)]+/', $s);
                        }

                        foreach ($tokens as $token) {
                            $token = trim($token);
                            if ($token === '') continue;

                            // 1) Roman numerals or single-letter versions like "X", "V", "I" (iPhone X)
                            if (preg_match('/^[IVXLCDM]+$/i', $token)) {
                                $numbers[] = strtoupper($token);
                                continue;
                            }

                            if (preg_match('/[()]/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 2) Alphanumeric model codes: letters+digits or digits+letters (A2374, M1, S10, 11Pro)
                            if (preg_match('/^[A-Za-z]*\d+[A-Za-z0-9]*$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 3) Short uppercase tokens (1–3 letters) often model codes too: "XR", "SE", "XL"
                            if (preg_match('/^[A-Z]{1,3}$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 4) Pure numeric (could be gen or size without the " sign — you might already filter sizes elsewhere)
                            if (preg_match('/^\d+$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 5) Year-like tokens (e.g., 2021) — treat as suffix
                            if (preg_match('/^(19|20)\d{2}$/', $token)) {
                                $suffixes[] = $token;
                                continue;
                            }

                            // 6) Otherwise treat as suffix (words like Pro, Plus, Mini, Cellular, WiFi, etc.)
                            if (strlen($token) > 1) {
                                $suffixes[] = $token;
                            }
                        }
                    }

                    $numbers = array_filter($numbers);
                    sort($numbers, SORT_NATURAL);
                    $suffixes = array_unique(array_filter($suffixes));

                    if(count($numbers) > 1) {
                        $sufPart = $suffixes ? $device_seperator . implode($device_seperator, $suffixes) : '';
                    }else{
                        $sufPart = $suffixes ? ' '.implode($device_seperator, $suffixes) : '';
                    }

                    $numPart = $numbers ? implode($device_seperator, array_unique($numbers)) : '';

                    $final = trim("$base $numPart$sufPart");

                    $compressedDevices[$brand] = $final;
                    $modelSeries[$brand] = $final;
                }
                continue;
            }

            $prefixParts = [];
            $splitModels = array_map(fn($m) => explode(' ', $m), $models);
            $minLength = min(array_map('count', $splitModels));

            for ($i = 0; $i < $minLength; $i++) {
                $word = $splitModels[0][$i];
                $same = true;
                foreach ($splitModels as $parts) {
                    if (!isset($parts[$i]) || strtolower($parts[$i]) !== strtolower($word)) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    $prefixParts[] = $word;
                } else {
                    break;
                }
            }

            $prefix = implode(' ', $prefixParts);

            if (stripos($prefix, 'Galaxy Tab') === 0 || stripos($prefix, 'Fire') === 0) {

                // Remove prefix and normalize
                $cleanModels = [];
                foreach ($models as $m) {
                    $cleanModels[] = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));
                }

                // Grouping by series
                $seriesGroups = [];
                foreach ($cleanModels as $cm) {

                    // Detect "S10", "S9", "S6", etc
                    if (preg_match('/\b[A-Za-z]\d{1,2}\b/i', $cm, $match)) {
                        $series = strtoupper($match[0]);
                    } else {
                        $series = 'OTHER';
                    }

                    $seriesGroups[$series][] = $cm;
                }

                // Build final output list
                $finalParts = [];

                foreach ($seriesGroups as $series => $items) {

                    $first = array_shift($items);
                    $finalParts[] = $first;

                    $firstTokens = $this->tokenize($first);

                    foreach ($items as $it) {

                        $clean = preg_replace('/^' . preg_quote($series, '/') . '\s*/i', '', $it);

                        $parts = $this->tokenize($clean);
                        $filtered = [];

                        foreach ($parts as $p) {

                            if ($p['raw'] === '') continue;

                            $dup = false;
                            foreach ($firstTokens as $f) {
                                if ($f['compare'] !== '' && $f['compare'] === $p['compare']) {
                                    $dup = true;
                                    break;
                                }
                            }

                            if (!$dup) {
                                $filtered[] = $p['raw']; // keep full original raw text
                            }
                        }

                        $finalParts[] = trim(implode(' ', $filtered));
                    }
                }

                $finalParts = array_values(array_unique(array_filter($finalParts)));
                if(count($finalParts ?? []) == 1) {
                    $finalModel = $prefix . $device_seperator . implode($device_seperator, $finalParts);
                }else{
                    $finalModel = $prefix . ' ' . implode($device_seperator, $finalParts);
                }

                $compressedDevices[$brand] = "$brand $finalModel";
                $modelSeries[$brand] = $finalModel;

                continue;
            }

            $numbers = [];
            $suffixes = [];
            foreach ($models as $m) {
                $clean = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));


                if (preg_match('/[()]/', $s)) {
                    // string has a bracket
                    $tokens[] = $s;
                }else{
                    $tokens = preg_split('/[\s\-\/\(\)]+/', $s);
                }

                //$tokens = preg_split('/[\s\-\/]+/', $clean);
                $tokens = array_filter($tokens);

                if($tokens) {
                    foreach ($tokens as $token) {

                        $original = trim($token);
                        if ($original === '') continue;

                        //echo $original.'<br>';

                        // model code
                        if (preg_match('/^[A-Za-z]+\d+$/', $original)) {
                            $numbers[] = $original;
                            continue;
                        }

                        if (preg_match('/^[A-Za-z0-9]{1}$/', $original)) {
                            $numbers[] = $original;
                            continue;
                        }

                        // suffix
                        if (preg_match('/^[A-Za-z]+$/', $original)) {
                            // Tab is not a suffix
                            if (strcasecmp($original, 'Tab') !== 0) {
                                $suffixes[] = $original;
                            }
                            continue;
                        }

                        // screen size
                        if (preg_match('/^\d+(\.\d+)?$/', $original)) {
                            continue;
                        }

                        // year
                        if (preg_match('/^(19|20)\d{2}$/', $original)) {
                            $suffixes[] = $original;
                            continue;
                        }

                        // others
                        $suffixes[] = $original;
                    }
                }
            }

            $numbers = array_unique(array_filter($numbers));
            sort($numbers, SORT_NATURAL);
            $suffixes = array_unique(array_filter($suffixes));

            usort($numbers, 'strnatcasecmp');

            $pureModels = [];
            $networkSuffixes = [];

            foreach ($numbers as $n) {
                if (preg_match('/^(5G|4G|LTE|PLUS|PRO|ULTRA|MAX|MINI)$/i', $n)) {
                    $networkSuffixes[] = $n;
                } else {
                    $pureModels[] = $n;
                }
            }

            //$orderedNumbers = array_merge($pureModels, $networkSuffixes);
            $orderedNumbers = $pureModels;//array_merge($pureModels, $networkSuffixes);
            $orderedSuffixes = array_unique(array_merge($suffixes, $networkSuffixes));


            $numPart = $orderedNumbers ? implode($device_seperator, $orderedNumbers) : '';
            $sufPart = $orderedSuffixes ? $device_seperator . implode($device_seperator, $orderedSuffixes) : '';
            //$finalModel = trim("$prefix $numPart$sufPart");

            if (!$numPart && $sufPart) {
                $finalModel = trim("$prefix$sufPart");
            } else {
                $finalModel = trim("$prefix $numPart$sufPart");
            }

            if (strtolower($brand) == 'apple') {
                $compressedDevices[$brand] = $finalModel;
            } else {
                $compressedDevices[$brand] = "$brand $finalModel";
            }

            $modelSeries[$brand] = $finalModel;
        }


        $currentDevices = [];
        $currentModelSeries = [];
        $currentModels = [];
        $currentModelDetails = [];
        foreach ($compressedDevices as $brand => $comp) {
            $testDevices = array_merge($currentDevices, [$comp]);
            $mb = $modelSeries[$brand];
            $testMDevices = array_merge($currentModelSeries, [$mb]);
            $tempTitle = str_replace(
                ['#model_series', '#devices', '#device_series'],
                [implode($device_seperator, $testMDevices), implode($device_seperator, $testDevices), implode($device_seperator, $testDevices)],
                $baseTitle
            );

            $brandDeviceList = $brandDeviceObjects[$brand] ?? [];

            if (strlen($tempTitle) > $charLimit && !empty($currentDevices)) {
                // Save current title
                $titles[$cnt]['title'] = str_replace(
                    ['#model_series', '#devices', '#device_series'],
                    [implode($device_seperator, $currentModelSeries), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)],
                    $baseTitle
                );
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'] = $currentModels;
                $titles[$cnt]['model_detail'] = $currentModelDetails;

                $cnt++;
                $currentDevices = [$comp];
                $currentModelSeries = [$mb];
                $currentModels = array_column($brandDeviceList, 'name');
                $currentModelDetails = $brandDeviceList;
            } else {
                $currentDevices[] = $comp;
                $currentModelSeries[] = $mb;
                foreach ($brandDeviceList as $dev) {
                    $currentModels[] = $dev->name;
                    $currentModelDetails[] = $dev;
                }
            }
        }

        if (!empty($currentDevices)) {
            $titles[$cnt]['title'] = str_replace(
                ['#model_series', '#devices', '#device_series'],
                [implode($device_seperator, $currentModelSeries), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)],
                $baseTitle
            );
            $titles[$cnt]['product_code'] = $product->product->product_sku;
            $titles[$cnt]['product_id'] = $product->product_id;
            $titles[$cnt]['price'] = $pDetail['price'];
            $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$cnt]['generate_type'] = $generate_type;
            $titles[$cnt]['store_product_id'] = $store_product_id;
            $titles[$cnt]['brand_id'] = $device->brand_id;
            $titles[$cnt]['device_id'] = $device->id;
            $titles[$cnt]['model'] = $currentModels;
            $titles[$cnt]['model_detail'] = $currentModelDetails;
        }

        if (count($titles) > 1) {
            $total = count($titles);
            foreach ($titles as $i => &$t) {
                $t['title'] .= " (" . ($i + 1) . "/$total)";
            }
        }

        return $titles;
    }

    private function generateFreeGroupProductTitles($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $cnt = 0;

        $brandModels = [];
        $brandDeviceObjects = [];
        foreach ($devices as $device) {
            $brand = $device->brand_name;
            $model = trim($device->name);

            if (stripos($model, $brand) === 0) {
                $model = trim(substr($model, strlen($brand)));
            }

            $brandModels[$brand][] = $model;
            $brandDeviceObjects[$brand][] = $device;
        }



        $compressedDevices = [];
        $modelSeries = [];
        foreach ($brandModels as $brand => $models) {
            $models = array_unique($models);


            $prefixParts = [];
            $splitModels = array_map(fn($m) => explode(' ', $m), $models);
            $minLength = min(array_map('count', $splitModels));



            for ($i = 0; $i < $minLength; $i++) {
                $word = $splitModels[0][$i];
                $same = true;
                foreach ($splitModels as $parts) {
                    if (!isset($parts[$i]) || strtolower($parts[$i]) !== strtolower($word)) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    $prefixParts[] = $word;
                } else {
                    break;
                }
            }

            //$prefix = implode(' ', $prefixParts);
            $prefix = $prefixParts[0] ?? '';

            $cleanModels = [];
            foreach ($models as $m) {
                $cleanModels[] = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));
            }

            //$groupModels = $this->groupFormatedDeviceModels($cleanModels);
            $clean = $this->compressModels($cleanModels);
            if(is_array($clean)) {
                $groupModels = $this->normalize_model_series($clean, $prefix);
            }else{
                $groupModels = $clean;
            }

            if($groupModels){

                if(is_array($groupModels)) {
                    $finalModel = implode($device_seperator, $groupModels);
                }else{
                    $finalModel = $groupModels;
                }

                if (strtolower($brand) == 'apple') {
                    $compressedDevices[$brand] = "$prefix $finalModel";
                } else {
                    $compressedDevices[$brand] = "$brand $prefix $finalModel";
                }

                //$compressedDevices[$brand] = "$brand $prefix $finalModel";
                $modelSeries[$brand] = "$prefix $finalModel";
            }

        }


        $currentDevices = [];
        $currentModelSeries = [];
        $currentModels = [];
        $currentModelDetails = [];
        foreach ($compressedDevices as $brand => $comp) {
            $testDevices = array_merge($currentDevices, [$comp]);
            $mb = $modelSeries[$brand];
            $testMDevices = array_merge($currentModelSeries, [$mb]);
            $tempTitle = str_replace(
                ['#model_series', '#devices', '#device_series'],
                [implode($device_seperator, $testMDevices), implode($device_seperator, $testDevices), implode($device_seperator, $testDevices)],
                $baseTitle
            );

            $brandDeviceList = $brandDeviceObjects[$brand] ?? [];

            if (strlen($tempTitle) > $charLimit && !empty($currentDevices)) {
                // Save current title
                $titles[$cnt]['title'] = str_replace(
                    ['#model_series', '#devices', '#device_series'],
                    [implode($device_seperator, $currentModelSeries), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)],
                    $baseTitle
                );
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'] = $currentModels;
                $titles[$cnt]['model_detail'] = $currentModelDetails;

                $cnt++;
                $currentDevices = [$comp];
                $currentModelSeries = [$mb];
                $currentModels = array_column($brandDeviceList, 'name');
                $currentModelDetails = $brandDeviceList;
            } else {
                $currentDevices[] = $comp;
                $currentModelSeries[] = $mb;
                foreach ($brandDeviceList as $dev) {
                    $currentModels[] = $dev->name;
                    $currentModelDetails[] = $dev;
                }
            }
        }

        if (!empty($currentDevices)) {
            $titles[$cnt]['title'] = str_replace(
                ['#model_series', '#devices', '#device_series'],
                [implode($device_seperator, $currentModelSeries), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)],
                $baseTitle
            );
            $titles[$cnt]['product_code'] = $product->product->product_sku;
            $titles[$cnt]['product_id'] = $product->product_id;
            $titles[$cnt]['price'] = $pDetail['price'];
            $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$cnt]['generate_type'] = $generate_type;
            $titles[$cnt]['store_product_id'] = $store_product_id;
            $titles[$cnt]['brand_id'] = $device->brand_id;
            $titles[$cnt]['device_id'] = $device->id;
            $titles[$cnt]['model'] = $currentModels;
            $titles[$cnt]['model_detail'] = $currentModelDetails;
        }

        if (count($titles) > 1) {
            $total = count($titles);
            foreach ($titles as $i => &$t) {
                $t['title'] .= " (" . ($i + 1) . "/$total)";
            }
        }

        return $titles;
    }

    private function groupDeviceModels333($devices, $deviceSeparator = '/')
    {
        $brandModels = [];
        $brandDeviceObjects = [];
        foreach ($devices as $device) {
            $brand = $device->brand_name;
            $model = trim($device->name);

            if (stripos($model, $brand) === 0) {
                $model = trim(substr($model, strlen($brand)));
            }

            $brandModels[$brand][] = $model;
            $brandDeviceObjects[$brand][] = $device;
        }



        $compressedDevices = [];
        $modelSeries = [];
        foreach ($brandModels as $brand => $models) {
            $models = array_unique($models);

            if (strtolower($brand) === 'apple') {
                $groups = [];
                foreach ($models as $m) {
                    if (preg_match('/^(iPhone|iPad|iPod)/i', $m, $match)) {
                        $base = $match[1];
                        $groups[$base][] = trim(str_replace($match[1], '', $m));
                    } else {
                        $groups['Other'][] = $m;
                    }
                }

                foreach ($groups as $base => $suffixList) {
                    $numbers = [];
                    $suffixes = [];

                    if ($base == 'iPad') {

                        $cleanList = [];

                        // Normalize suffix list
                        foreach ($suffixList as $s) {

                            preg_match_all('/\([^()]+\)/', $s, $parenMatches);
                            $parenBlocks = $parenMatches[0] ?? [];

                            $clean = trim(str_replace($parenBlocks, " ", $s));
                            preg_match_all('/[A-Za-z0-9\."]+/', $clean, $tokens);

                            $tokens = $tokens[0];
                            $cleanModel = implode(" ", $tokens);

                            foreach ($parenBlocks as $pb) {
                                $cleanModel .= " $pb";
                            }

                            $cleanList[] = trim($cleanModel);
                        }

                        $first = $cleanList[0];

                        preg_match('/^(iPad(?:\s+[A-Za-z0-9]+)*)/i', $first, $pm);
                        $seriesPrefix = trim($pm[1] ?? "iPad");

                        $firstBody = trim(preg_replace(
                            '/^' . preg_quote($seriesPrefix, '/') . '\s*/i',
                            '',
                            $first
                        ));

                        preg_match('/^[0-9\."]+/', $firstBody, $sz);
                        $firstSize = $sz[0] ?? "";

                        preg_match('/\(.+\)/', $firstBody, $gm);
                        $firstGen = $gm[0] ?? "";

                        $finalParts = [];
                        $finalParts[] = $firstBody; // full first entry

                        foreach (array_slice($cleanList, 1) as $cm) {

                            $m = trim(preg_replace(
                                '/^' . preg_quote($seriesPrefix, '/') . '\s*/i',
                                '',
                                $cm
                            ));

                            preg_match('/^[0-9\."]+/', $m, $sz2);
                            $size = $sz2[0] ?? "";

                            preg_match('/\(.+\)/', $m, $gm2);
                            $gen = $gm2[0] ?? "";

                            if ($size && $size === $firstSize) {
                                if (count($finalParts) >= 2) {
                                    $m = trim(substr($m, strlen($size)));
                                }
                            }

                            $m = trim(preg_replace('/\s+/', ' ', $m));
                            $finalParts[] = $m;
                        }

                        $final = $seriesPrefix . " " . implode($deviceSeparator, $finalParts);

                        $compressedDevices[] = $final;
                        $modelSeries[] = $final;

                        continue;
                    }

                    foreach ($suffixList as $s) {
//                        if (preg_match('/([0-9]+)/', $s, $numMatch)) {
//                            $numbers[] = $numMatch[1];
//                        }

                        if (preg_match('/[()]/', $s)) {
                            // string has a bracket
                            $tokens[] = $s;
                        }else{
                            $tokens = preg_split('/[\s\-\/\(\)]+/', $s);
                        }

                        foreach ($tokens as $token) {
                            $token = trim($token);
                            if ($token === '') continue;

                            // 1) Roman numerals or single-letter versions like "X", "V", "I" (iPhone X)
                            if (preg_match('/^[IVXLCDM]+$/i', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            if (preg_match('/[()]/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 2) Alphanumeric model codes: letters+digits or digits+letters (A2374, M1, S10, 11Pro)
                            if (preg_match('/^[A-Za-z]*\d+[A-Za-z0-9]*$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 3) Short uppercase tokens (1–3 letters) often model codes too: "XR", "SE", "XL"
                            if (preg_match('/^[A-Z]{1,3}$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 4) Pure numeric (could be gen or size without the " sign — you might already filter sizes elsewhere)
                            if (preg_match('/^\d+$/', $token)) {
                                $numbers[] = $token;
                                continue;
                            }

                            // 5) Year-like tokens (e.g., 2021) — treat as suffix
                            if (preg_match('/^(19|20)\d{2}$/', $token)) {
                                $suffixes[] = $token;
                                continue;
                            }

                            // 6) Otherwise treat as suffix (words like Pro, Plus, Mini, Cellular, WiFi, etc.)
                            if (strlen($token) > 1) {
                                $suffixes[] = $token;
                            }
                        }


                        /*if (preg_match('/\b([A-Z]*\d+(?:\.\d+)?(?:\s*\(\d{4}\s*\d*(?:st|nd|rd|th)?\s*Gen\))?[A-Z]*|[A-Z]{2,})\b/i', $s, $numMatch)) {
                            $numbers[] = $numMatch[1];
                        }
                        if (preg_match('/(?:[0-9]+|[A-Z]{1,3})\s+([A-Za-z+ ]+)/i', $s, $sufMatch)) {
                            $val = trim($sufMatch[1]);
                            if (strlen($val) > 1) {
                                $suffixes[] = $val;
                            }
                        }*/

                        //$tokens = preg_split('/[\s\-\/]+/', $s);
//                        $tokens = preg_split('/(?<![0-9A-Za-z])[\s\-\/]+(?![0-9A-Za-z])/', $s);
//
//                        foreach ($tokens as $token) {
//                            $token = trim($token);
//                            if ($token === '') continue;
//
//                            if (preg_match('/^[A-Z]*\d+[A-Z]*$/', $token)) {
//                                if (preg_match('/^\d/', $token)) {
//                                    $suffixes[] = $token;
//                                } else {
//                                    $numbers[] = $token;
//                                }
//                            }
//                            else {
//                                $suffixes[] = $token;
//                            }
//                        }
                    }

                    /*echo '<pre>';
                    print_r($numbers);
                    print_r($suffixes);
                    echo '</pre>';die;*/

                    $numbers = array_filter($numbers);
                    sort($numbers, SORT_NATURAL);
                    $suffixes = array_unique(array_filter($suffixes));

                    if(count($numbers) > 1) {
                        $sufPart = $suffixes ? $deviceSeparator . implode($deviceSeparator, $suffixes) : '';
                    }else{
                        $sufPart = $suffixes ? ' '.implode(' ', $suffixes) : '';
                    }

                    //echo $sufPart;die;

                    $numPart = $numbers ? implode($deviceSeparator, array_unique($numbers)) : '';

                    $final = trim("$base $numPart$sufPart");

                    $compressedDevices[] = $final;
                    $modelSeries[] = $final;
                }
                continue;
            }


            $prefixParts = [];
            $splitModels = array_map(fn($m) => explode(' ', $m), $models);
            $minLength = min(array_map('count', $splitModels));

            for ($i = 0; $i < $minLength; $i++) {
                $word = $splitModels[0][$i];
                $same = true;
                foreach ($splitModels as $parts) {
                    if (!isset($parts[$i]) || strtolower($parts[$i]) !== strtolower($word)) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    $prefixParts[] = $word;
                } else {
                    break;
                }
            }

            $prefix = implode(' ', $prefixParts);

            if (stripos($prefix, 'Galaxy Tab') === 0 || stripos($prefix, 'Fire') === 0) {

                // Remove prefix and normalize
                $cleanModels = [];
                foreach ($models as $m) {
                    $cleanModels[] = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));
                }

                // Grouping by series
                $seriesGroups = [];
                foreach ($cleanModels as $cm) {

                    // Detect "S10", "S9", "S6", etc
                    if (preg_match('/\b[A-Za-z]\d{1,2}\b/i', $cm, $match)) {
                        $series = strtoupper($match[0]);
                    } else {
                        $series = $cm;
                    }

                    $seriesGroups[$series][] = $cm;
                }

                // Build final output list
                $finalParts = [];

                foreach ($seriesGroups as $series => $items) {

                    $first = array_shift($items);
                    $finalParts[] = $first;

                    $firstTokens = $this->tokenize($first);

                    foreach ($items as $it) {

                        $clean = preg_replace('/^' . preg_quote($series, '/') . '\s*/i', '', $it);
                        $parts = $this->tokenize($clean);
                        $filtered = [];

                        foreach ($parts as $p) {

                            if ($p['raw'] === '') continue;

                            $dup = false;
                            foreach ($firstTokens as $f) {
                                if ($f['compare'] !== '' && $f['compare'] === $p['compare']) {
                                    $dup = true;
                                    break;
                                }
                            }

                            if (!$dup) {
                                $filtered[] = $p['raw']; // keep full original raw text
                            }
                        }

                        $finalParts[] = trim(implode(' ', $filtered));
                    }
                }

                /*echo '<pre>';
                print_r($prefix);
                print_r($finalParts);
                echo '</pre>';*/

                //$finalParts = array_values(array_unique(array_filter($finalParts)));

                $array = array_unique(array_reverse(array_filter($finalParts)));
                $array = array_reverse($array);
                $finalParts = array_values($array);

                /*echo '<pre>';
                print_r($finalParts);
                echo '<pre>';die;*/

                if(count($finalParts ?? []) == 1) {
                    $finalModel = $prefix . $deviceSeparator . implode($deviceSeparator, $finalParts);
                }else{
                    $finalModel = $prefix . ' ' . implode($deviceSeparator, $finalParts);
                }

                $compressedDevices[] = "$brand $finalModel";
                $modelSeries[] = $finalModel;

                continue;
            }

            $numbers = [];
            $suffixes = [];
            foreach ($models as $m) {
                $clean = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));

                /*preg_match_all('/[A-Z0-9]+/i', $clean, $tokens);
                $tokens = array_map(null, $tokens[0]);

                foreach ($tokens as $token) {
                    if (preg_match('/\d/', $token)) {
                        $numbers[] = $token;
                    }
                    elseif (strlen($token) > 1) {
                        $suffixes[] = $token;
                    }
                }*/

                //echo $clean.'<br>';
                //$tokens = preg_split('/[\s\-\/]+/', $clean);
                if (preg_match('/[()]/', $clean)) {
                    // string has a bracket
                    $tokens[] = $clean;
                }else{
                    $tokens = preg_split('/[\s\-\/\(\)]+/', $clean);
                }
                $tokens = array_filter($tokens);

                if($tokens) {
                    foreach ($tokens as $token) {

                        $original = trim($token);
                        if ($original === '') continue;

                        //echo $original.'<br>';

                        // model code
                        if (preg_match('/^[A-Za-z0-9]+\d+$/', $original)) {
                            $numbers[] = $original;
                            continue;
                        }

                        if (preg_match('/^[A-Za-z0-9]{1}$/', $original)) {
                            $numbers[] = $original;
                            continue;
                        }

                        // suffix
                        if (preg_match('/^[A-Za-z]+$/', $original)) {
                            // Tab is not a suffix
                            if (strcasecmp($original, 'Tab') !== 0) {
                                $suffixes[] = $original;
                            }
                            continue;
                        }

                        // screen size
                        if (preg_match('/^\d+(\.\d+)?$/', $original)) {
                            continue;
                        }

                        // year
                        if (preg_match('/^(19|20)\d{2}$/', $original)) {
                            $suffixes[] = $original;
                            continue;
                        }

                        // others
                        $suffixes[] = $original;
                    }
                }
            }


            $numbers = array_unique(array_filter($numbers));
            sort($numbers, SORT_NATURAL);
            $suffixes = array_unique(array_filter($suffixes));

            /*echo '<pre>';
            print_r($numbers);
            print_r($suffixes);
            echo '</pre>';die;*/

            usort($numbers, 'strnatcasecmp');

            $pureModels = [];
            $networkSuffixes = [];

            foreach ($numbers as $n) {
                if (preg_match('/^(5G|4G|LTE|PLUS|PRO|ULTRA|MAX|MINI)$/i', $n)) {
                    $networkSuffixes[] = $n;
                } else {
                    $pureModels[] = $n;
                }
            }

            //$orderedNumbers = array_merge($pureModels, $networkSuffixes);
            $orderedNumbers = $pureModels;//array_merge($pureModels, $networkSuffixes);
            $orderedSuffixes = array_unique(array_merge($suffixes, $networkSuffixes));


            $numPart = $orderedNumbers ? implode($deviceSeparator, $orderedNumbers) : '';
            $sufPart = $orderedSuffixes ? $deviceSeparator . implode($deviceSeparator, $orderedSuffixes) : '';
            //$finalModel = trim("$prefix $numPart$sufPart");



            if (!$numPart && $sufPart) {
                $finalModel = trim("$prefix$sufPart");
            } else {
                $finalModel = trim("$prefix $numPart$sufPart");
            }

            if (strtolower($brand) == 'apple') {
                $compressedDevices[] = $finalModel;
            } else {
                $compressedDevices[] = "$brand $finalModel";
            }

            $modelSeries[] = $finalModel;
        }


        return array('compressedDevices' => $compressedDevices,'modelSeries' => $modelSeries);
    }

    private function compressModels2(array $models, $sep = '/')
    {
        $models = array_values(array_filter(array_map('trim', $models)));
        if (count($models) === 0) return '';
        if (count($models) === 1) return $models[0];

        $groups = [];
        $groupOrder = [];

        foreach ($models as $m) {
            $parts = preg_split('/\s+/', $m);
            $first = $parts[0] ?? '';
            $key   = mb_strtolower($first);

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'keyRaw' => $first, // original capitalization
                    'items'  => []
                ];
                $groupOrder[] = $key;
            }
            $groups[$key]['items'][] = $m;
        }

        usort($groupOrder, function ($a, $b) {
            $isNumA = ctype_digit($a);
            $isNumB = ctype_digit($b);

            if ($isNumA && $isNumB) {
                return (int)$a <=> (int)$b;
            }
            if ($isNumA !== $isNumB) {
                return $isNumA ? -1 : 1;
            }
            return 0;
        });



        $compressGroup = function (array $groupModels, $sep) {
            $groupModels = array_values(array_filter(array_map('trim', $groupModels)));
            if (count($groupModels) === 0) return '';
            if (count($groupModels) === 1) return $groupModels[0];

            $split = array_map(fn($m) => preg_split('/\s+/', $m), $groupModels);

            $common = [];
            $idx = 0;
            while (true) {
                $token = $split[0][$idx] ?? null;
                if ($token === null) break;

                $allSame = true;
                foreach ($split as $parts) {
                    if (!isset($parts[$idx]) || mb_strtolower($parts[$idx]) !== mb_strtolower($token)) {
                        $allSame = false;
                        break;
                    }
                }
                if (!$allSame) break;

                $common[] = $token;
                $idx++;
            }

            $prefixStr = trim(implode(' ', $common));

            $tails = [];
            foreach ($split as $parts) {
                $tailParts = array_slice($parts, count($common));
                $tails[]   = trim(implode(' ', $tailParts));
            }

            $hasBase = in_array('', $tails, true);

            $nonEmptyTails = array_values(array_filter($tails, fn($t) => $t !== ''));

            $groupable   = [];
            $baseOrder   = [];
            $nonGrouped  = [];

            foreach ($nonEmptyTails as $tail) {
                if (preg_match('/^(.*?)(\s*\(.*\))$/', $tail, $m)) {
                    $base  = trim($m[1]);
                    $paren = trim($m[2]);

                    if($base === '') {
                        $nonGrouped[] = $tail;
                        continue;
                    }

                    if(!isset($groupable[$base])) {
                        $groupable[$base] = [];
                        $baseOrder[] = $base;
                    }
                    $groupable[$base][] = $paren;
                }else{
                    $nonGrouped[] = $tail;
                }
            }

            $compressedNonEmpty = [];

            foreach ($nonGrouped as $ng) {
                $compressedNonEmpty[] = $ng;
            }

            if (!empty($groupable)) {
                $sortedBases = $baseOrder;
                usort($sortedBases, function($a, $b) {
                    if (preg_match('/^\d+/', $a, $ma) && preg_match('/^\d+/', $b, $mb)) {
                        return (int)$ma[0] <=> (int)$mb[0];
                    }
                    return strcasecmp($a, $b);
                });

                foreach ($sortedBases as $base) {
                    $parens = $groupable[$base];
                    if (count($parens) === 1) {
                        $compressedNonEmpty[] = $base . ' ' . $parens[0];
                    } else {
                        $first = array_shift($parens);
                        $str   = $base . ' ' . $first;
                        foreach ($parens as $p) {
                            $str .= $sep . preg_replace('/^\s+/', '', $p);
                        }
                        $compressedNonEmpty[] = $str;
                    }
                }
            }

            $parts = [];
            $firstNonEmptyUsed = false;

            if ($hasBase && $prefixStr !== '') {
                $parts[] = $prefixStr; // e.g. "12"
            }

            foreach ($compressedNonEmpty as $i => $tail) {
                if ($tail === '') continue;

                if (!$firstNonEmptyUsed) {
                    if ($prefixStr !== '') {
                        $parts[] = $prefixStr . ' ' . $tail;
                    } else {
                        $parts[] = $tail;
                    }
                    $firstNonEmptyUsed = true;
                } else {
                    $parts[] = $tail;
                }
            }

            if (!$hasBase && empty($parts) && $prefixStr !== '' && !empty($compressedNonEmpty)) {
                foreach ($compressedNonEmpty as $i => $tail) {
                    if ($i === 0) {
                        $parts[] = $prefixStr . ' ' . $tail;
                    } else {
                        $parts[] = $tail;
                    }
                }
            }

            // If nothing built yet, fallback to joining originals
            if (empty($parts)) {
                return implode($sep, $groupModels);
                //return $groupModels;
            }
            //return $parts;
            return implode($sep, $parts);
        };

        $allParts = [];
        foreach ($groupOrder as $gKey) {
            $group = $groups[$gKey];
            $groupStr = $compressGroup($group['items'], $sep);
            //print_r($group);
            //echo $groupStr.'<br>';
            if ($groupStr !== '') {
                $allParts[] = $groupStr;
            }
        }
        return $allParts;
        //return implode($sep, $allParts);
    }


    private function compressModels(array $models, $sep = '/')
    {
        // normalize
        $models = array_values(array_filter(array_map('trim', $models)));
        if (count($models) === 0) return '';
        if (count($models) === 1) return $models;

        // split into token arrays
        $split = array_map(fn($m) => preg_split('/\s+/', $m), $models);

        // find longest common prefix across all models (word-by-word)
        $common = [];
        $idx = 0;
        while (true) {
            $token = $split[0][$idx] ?? null;
            if ($token === null) break;
            $allSame = true;
            foreach ($split as $parts) {
                if (!isset($parts[$idx]) || mb_strtolower($parts[$idx]) !== mb_strtolower($token)) {
                    $allSame = false;
                    break;
                }
            }
            if (!$allSame) break;
            $common[] = $token;
            $idx++;
        }
        $prefixStr = trim(implode(' ', $common));

        // build tails (parts after prefix) for each model
        $tails = [];
        foreach ($split as $parts) {
            $tailParts = array_slice($parts, count($common));
            $tails[] = trim(implode(' ', $tailParts)); // '' if base
        }

        $hasBase = in_array('', $tails, true);
        $nonEmptyTails = array_values(array_filter($tails, fn($t) => $t !== ''));

        if (!empty($nonEmptyTails)) {
            $matches = [];
            $ok = true;
            foreach ($nonEmptyTails as $tail) {
                if (!preg_match('/^([A-Za-z]+)(\d+)\s+(\S+)$/', $tail, $m)) {
                    $ok = false;
                    break;
                }
                $matches[] = [$m[1], $m[2], $m[3]];
            }

            if ($ok && count($matches) === count($nonEmptyTails)) {
                $alpha = $matches[0][0];
                $suffix = $matches[0][2];
                $nums = [];
                foreach ($matches as [$a, $num, $suf]) {
                    if (strcasecmp($a, $alpha) !== 0 || strcasecmp($suf, $suffix) !== 0) {
                        $ok = false;
                        break;
                    }
                    $nums[] = $num;
                }

                if ($ok) {
                    $nums = array_values(array_unique($nums));
                    natsort($nums);
                    $nums = array_values($nums);
                    $seriesPart = implode($sep, array_map(fn($n) => $alpha . $n, $nums));
                    $res = trim(($prefixStr !== '' ? $prefixStr . ' ' : '') . $seriesPart . ' ' . $suffix);
                    return $res;
                }
            }
        }
        $groupable = []; $baseOrder = []; $nonGrouped = [];
        foreach ($nonEmptyTails as $tail) {
            if (preg_match('/^(.*?)(\s*\(.*\))$/', $tail, $m)) {
                $base = trim($m[1]); $paren = trim($m[2]);
                if ($base === '') { $nonGrouped[] = $tail; continue; }
                if (!isset($groupable[$base])) { $groupable[$base] = []; $baseOrder[] = $base; }
                $groupable[$base][] = $paren;
            } else {
                $nonGrouped[] = $tail;
            }
        }

        $compressedNonEmpty = [];
        foreach ($nonGrouped as $ng) $compressedNonEmpty[] = $ng;

        if (!empty($groupable)) {
            $sortedBases = $baseOrder;
            usort($sortedBases, function($a, $b) {
                if (preg_match('/^\d+/', $a, $ma) && preg_match('/^\d+/', $b, $mb)) {
                    return (int)$ma[0] <=> (int)$mb[0];
                }
                return strcasecmp($a, $b);
            });

            foreach ($sortedBases as $base) {
                $parens = $groupable[$base];
                if (count($parens) === 1) {
                    $compressedNonEmpty[] = $base . ' ' . $parens[0];
                } else {
                    $first = array_shift($parens);
                    $s = $base . ' ' . $first;
                    foreach ($parens as $p) $s .= $sep . preg_replace('/^\s+/', '', $p);
                    $compressedNonEmpty[] = $s;
                }
            }
        }

        $parts = []; $firstNonEmptyUsed = false;
        if ($hasBase && $prefixStr !== '') {
            $parts[] = $prefixStr;
        }

        foreach ($compressedNonEmpty as $i => $tail) {
            if ($tail === '') continue;
            if (!$firstNonEmptyUsed) {
                if ($prefixStr !== '') $parts[] = $prefixStr . ' ' . $tail;
                else $parts[] = $tail;
                $firstNonEmptyUsed = true;
            } else {
                $parts[] = $tail;
            }
        }

        if (!$hasBase && empty($parts) && $prefixStr !== '' && !empty($compressedNonEmpty)) {
            foreach ($compressedNonEmpty as $i => $tail) {
                if ($i === 0) $parts[] = $prefixStr . ' ' . $tail;
                else $parts[] = $tail;
            }
        }

        $final = [];
        $seen = [];

        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') continue;
            $key = mb_strtolower($p);

            if (!isset($seen[$key])) {
                // not seen before — add
                $final[] = $p;
                $seen[$key] = count($final) - 1; // store index
                continue;
            }

            $existingIndex = $seen[$key];
            $existing = $final[$existingIndex];

            if (mb_strlen($p) > mb_strlen($existing)) {
                $final[$existingIndex] = $p;
            }
        }

        // final string (preserve prefix if needed earlier in your logic)

        //return $final;
        return $this->compact_parts($final);
        //return implode($sep, $final);
    }


    private function compact_parts(array $parts)
    {
        $out = [];
        $seenFirst = []; // group key => true

        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') continue;

            // split on whitespace, preserve words for safe removal
            $words = preg_split('/\s+/', $p);
            $firstWord = mb_strtolower($words[0]);

            if (!isset($seenFirst[$firstWord])) {
                // first occurrence of this group -> keep full form
                $out[] = $p;
                $seenFirst[$firstWord] = true;
                continue;
            }

            // subsequent occurrence -> remove the first token if it appears at start
            // use a regex so we preserve punctuation/quotes
            $rest = preg_replace('/^\s*' . preg_quote($words[0], '/') . '\s*/iu', '', $p);

            // if removing first word left empty (rare), keep the original first word
            $out[] = ($rest === '') ? $words[0] : $rest;
        }

        return $out;
    }

    function normalize_model_series2(array $models)
    {
        $knownSpecialSeries = ['XR','XS','SE','G'];

        $result = [];
        $currentSeries = null;
        $seenTokens = [];
        $seriesPattern = null;

        foreach ($models as $model) {

            $model = trim($model);
            if ($model === '') continue;

            $tokens = preg_split('/\s+/', $model);
            $first = $tokens[0];

            // ----------------------------------------------------
            // 1. Samsung Tab / S / A / M Series
            // ----------------------------------------------------
            if (preg_match('/^(Tab\s*)?(S|A|M)\d+[A-Za-z]*/i', $model)) {

                // Extract prefix like S8, S9, A54, M32
                preg_match('/(S|A|M)\d+[A-Za-z]*/i', $model, $pm);
                $prefix = $pm[0];

                // New series begins
                if ($prefix !== $currentSeries) {
                    $currentSeries = $prefix;

                    $result[] = $model;

                    // strip both "Tab S8" and "S8"
                    $seriesPattern = '/^(Tab\s*)?' . preg_quote($prefix, '/') . '\s*/i';
                    $seenTokens[$prefix] = [];

                    continue;
                }

                // Same series → strip prefix from model
                $clean = trim(preg_replace($seriesPattern, '', $model));

                // tail tokens without prefix
                $key = strtolower($clean);

                // Avoid duplicates (e.g. FE appears twice)
                if (!in_array($key, $seenTokens[$currentSeries])) {
                    $result[] = $clean;
                    $seenTokens[$currentSeries][] = $key;
                }

                continue;
            }

            // ----------------------------------------------------
            // 2. iPhone Numeric Series (11, 12, 13…)
            // ----------------------------------------------------
            if (preg_match('/^[0-9]+[A-Za-z]*$/', $first)) {
                if ($first !== $currentSeries) {
                    $currentSeries = $first;
                    $result[] = $model;
                    $seenTokens[$currentSeries] = [];
                    continue;
                }

                // dedupe single words
                $clean = $model;
                $key = strtolower($clean);

                if (!in_array($key, $seenTokens[$currentSeries])) {
                    $result[] = $clean;
                    $seenTokens[$currentSeries][] = $key;
                }

                continue;
            }

            // ----------------------------------------------------
            // 3. XR / XS / SE / G style series
            // ----------------------------------------------------
            if (in_array(strtoupper($first), $knownSpecialSeries)) {

                if ($model !== $currentSeries) {
                    $currentSeries = $model;
                    $result[] = $model;
                    $seenTokens[$currentSeries] = [];
                    continue;
                }

                continue;
            }

            // ----------------------------------------------------
            // 4. (2020), (2022) etc.
            // ----------------------------------------------------
            if (preg_match('/^\(.*\)$/', $model)) {
                $result[] = $model;
                $currentSeries = $model;
                $seenTokens[$currentSeries] = [];
                continue;
            }

            // ----------------------------------------------------
            // 5. Standalone model (Tab, Fold, Lite…)
            // ----------------------------------------------------
            if ($currentSeries === null) {
                $result[] = $model;
                continue;
            }

            // ----------------------------------------------------
            // 6. Inside a series but not prefix — keep full tail
            // ----------------------------------------------------
            $clean = $model;
            $key = strtolower($clean);

            if (!in_array($key, $seenTokens[$currentSeries])) {
                $result[] = $clean;
                $seenTokens[$currentSeries][] = $key;
            }
        }

        return $result;
    }

    private function normalize_model_series(array $models, $prefix)
    {
        $knownSpecialSeries = ['XR','XS','SE'];

        /*echo '<pre>';
        echo $prefix;
        print_r($models);
        echo '</pre>';*/

        $result = [];
        $currentSeries = null;
        $seenTokens = [];

        foreach ($models as $model) {
            $model = trim($model);
            if ($model === '') continue;

            if (preg_match('/^(?:Galaxy\s+)?(?:Tab\s+)?(S|A|M)\d+[A-Za-z]*/i', $model)) {

                preg_match('/(S|A|M)\d+[A-Za-z]*/i', $model, $pm);
                $prefix = $pm[0];

                if ($prefix !== $currentSeries) {
                    $currentSeries = $prefix;
                    $result[] = $model;
                    $seenTokens[$currentSeries] = [];
                    continue;
                }

                $clean = trim(preg_replace(
                    '/^(?:Galaxy\s+)?(?:Tab\s+)?' . preg_quote($prefix, '/') . '\s*/i',
                    '',
                    $model
                ));

                $key = strtolower($clean);
                if (!in_array($key, $seenTokens[$currentSeries])) {
                    $result[] = $clean;
                    $seenTokens[$currentSeries][] = $key;
                }

                continue;
            }

            $tokens = preg_split('/\s+/', $model);
            $first = $tokens[0];
            $sec = $tokens[1] ?? null;

//            if (preg_match('/^(Tab\s*)?(S|A|M)\d+[A-Za-z]*/i', $model)) {
//
//                preg_match('/(S|A|M)\d+[A-Za-z]*/i', $model, $pm);
//                $prefix = $pm[0];
//
//                if ($prefix !== $currentSeries) {
//                    $currentSeries = $prefix;
//                    $result[] = $model;
//                    $seriesPattern = '/^(Tab\s*)?' . preg_quote($prefix, '/') . '\s*/i';
//                    $seenTokens[$prefix] = [];
//                    continue;
//                }
//
//                $clean = trim(preg_replace($seriesPattern, '', $model));
//                $key = strtolower($clean);
//
//                if (!in_array($key, $seenTokens[$currentSeries])) {
//                    $result[] = $clean;
//                    $seenTokens[$currentSeries][] = $key;
//                }
//                continue;
//            }
            if (preg_match('/^[0-9]+[a-zA-Z]*$/', $first)) {
                $currentSeries = $first;
                if($sec == '5G'){
                    $result[] = $first;
                    $seenTokens[$currentSeries] = [strtolower($first)];
                }else {
                    $result[] = $model;
                    $seenTokens[$currentSeries] = [strtolower($model)];
                }
                continue;
            }

            $upper = strtoupper($first);
            if (in_array($upper, $knownSpecialSeries)) {
                $currentSeries = $upper;
                $result[] = $model;
                $seenTokens[$currentSeries] = [ strtolower($model) ];
                continue;
            }

            if (preg_match('/^\(.*\)$/', $model)) {
                $currentSeries = $model;
                $result[] = $model;
                $seenTokens[$currentSeries] = [ strtolower($model) ];
                continue;
            }

            if ($currentSeries === null) {
                $result[] = $model;
                continue;
            }

            /*$clean = $model;
            $key   = strtolower($clean);*/

            /*echo '<pre>';
            print_r($seenTokens);
            print_r($currentSeries);
            echo '</pre>';*/

            /*if (!in_array($key, $seenTokens[$currentSeries])) {
                $result[] = $clean;
                $seenTokens[$currentSeries][] = $key;
            }*/

            if($prefix == 'iPhone') {
                foreach ($tokens as $tok) {
                    $key = strtolower($tok);

                    if (!in_array($key, $seenTokens[$currentSeries])) {
                        $result[] = $tok;
                        $seenTokens[$currentSeries][] = $key;
                    }
                }
            }else{
                $clean = $model;
                $key   = strtolower($clean);
                if (!in_array($key, $seenTokens[$currentSeries])) {
                    $result[] = $clean;
                    $seenTokens[$currentSeries][] = $key;
                }
            }
        }

        /*echo '<pre>';
        print_r($result);
        echo '</pre>';die;*/

        return $result;
    }


    private function normalize_device_series_array($input)
    {

        $parts = array_values(array_filter(array_map('trim', $input)));
        if (empty($parts)) return [];

        // Codes that start a new series even without numbers
        $knownSeriesCodes = ['XR', 'XS', 'SE','G', '5G'];

        $result = [];
        $currentSeriesKey = null;
        $seenTokens = [];   // seriesKey => seen tokens

        // Helper: detect if part begins a new series
        $isSeriesStart = function(string $part) use ($knownSeriesCodes): bool {
            $p = trim($part);
            if (preg_match('/\d/', $p)) return true;
            if (preg_match('/^\(.*\)$/', $p)) return true;
            if (in_array(strtoupper($p), $knownSeriesCodes)) return true;
            return false;
        };

        // Tokenizer for splitting parts
        $tokenize = function(string $str): array {
            $str = trim($str);
            if ($str === '') return [];
            return preg_split('/\s+/', $str);
        };

        foreach ($parts as $part) {

            if ($isSeriesStart($part)) {
                if (preg_match('/\d+(\.\d+)?/', $part, $m)) {
                    $currentSeriesKey = $m[0];
                } else {
                    $currentSeriesKey = strtoupper($part);
                }

                $result[] = $part;
                $seenTokens[$currentSeriesKey] = [];

                foreach ($tokenize($part) as $tk) {
                    $seenTokens[$currentSeriesKey][] = strtolower($tk);
                }

                continue;
            }

            if ($currentSeriesKey === null) {
                $result[] = $part;
                continue;
            }

            foreach ($tokenize($part) as $token) {
                $key = strtolower($token);

                if (!in_array($key, $seenTokens[$currentSeriesKey])) {
                    $result[] = $token;
                    $seenTokens[$currentSeriesKey][] = $key;
                }
            }
        }

        return $result;
    }

    private function groupFormatedDeviceModels(array $models) {
        $grouped = [];

        foreach ($models as $m) {
            $m = trim($m);
            if ($m === '') continue;

            // If it has parentheses -> treat entire thing as unique series
            if (strpos($m, '(') !== false && strpos($m, ')') !== false) {
                $series = $m;

                if (!isset($grouped[$series])) {
                    $grouped[$series] = [];
                }
                continue; // nothing more to add
            }

            // Normal logic for models WITHOUT parentheses
            $parts = array_values(array_filter(explode(' ', $m), fn($p) => $p !== ''));

            $first = $parts[0];
            $second = $parts[1] ?? '';

            $prefix2 = $first . ' ' . $second;

            if (
                strcasecmp($first, 'Tab') === 0 ||
                strcasecmp($first, 'Watch') === 0 ||
                strcasecmp($first, 'Book') === 0 ||
                strcasecmp($first, 'iPad') === 0
            ) {
                $series = $prefix2;
            } else {
                $series = $parts[0];

                if (isset($parts[1])) {
                    $firstCharSecond = substr($parts[1], 0, 1);
                    if ($firstCharSecond !== '' && is_numeric($firstCharSecond)) {
                        $series = $parts[0] . ' ' . $parts[1];
                    } elseif (strpbrk($parts[0], '0123456789') !== false) {
                        $series = $parts[0];
                    }
                }
            }

            if (!isset($grouped[$series])) {
                $grouped[$series] = [];
            }

            if (strcasecmp($m, $series) !== 0 && count($grouped[$series]) === 0) {
                $grouped[$series][] = $m;
                continue;
            }

            $pos = stripos($m, $series);
            $suffix = ($pos === 0) ? trim(substr($m, strlen($series))) : $m;

            if ($suffix === '') {
                continue;
            }

            $grouped[$series][] = $suffix;
        }

        $nparts = [];

        foreach ($grouped as $series => $items) {
            // Add series first
            $nparts[] = $series;

            // Add sub items
            foreach ($items as $item) {
                $nparts[] = $item;
            }
        }

        return $nparts;
    }

    private function groupDeviceModels($devices, $deviceSeparator = '/')
    {

        $brandModels = [];
        $brandDeviceObjects = [];
        foreach ($devices as $device) {
            $brand = $device->brand_name;
            $model = trim($device->name);

            if (stripos($model, $brand) === 0) {
                $model = trim(substr($model, strlen($brand)));
            }

            $brandModels[$brand][] = $model;
            $brandDeviceObjects[$brand][] = $device;
        }

        $compressedDevices = [];
        $modelSeries = [];
        foreach ($brandModels as $brand => $models) {
            $models = array_unique($models);

            $prefixParts = [];
            $splitModels = array_map(fn($m) => explode(' ', $m), $models);

            $minLength = min(array_map('count', $splitModels));

            for ($i = 0; $i < $minLength; $i++) {
                $word = $splitModels[0][$i];
                $same = true;
                foreach ($splitModels as $parts) {
                    if (!isset($parts[$i]) || strtolower($parts[$i]) !== strtolower($word)) {
                        $same = false;
                        break;
                    }
                }

                if ($same) {
                    $prefixParts[] = $word;
                } else {
                    break;
                }
            }

            //print_r($prefixParts);die;
            //$prefix = implode(' ', $prefixParts);
            $prefix = $prefixParts[0] ?? '';

            $cleanModels = [];
            foreach ($models as $m) {
                $cleanModels[] = trim(preg_replace('/^' . preg_quote($prefix, '/') . '\s*/i', '', $m));
            }

            //$groupModels = $this->groupFormatedDeviceModels($cleanModels);
            $clean = $this->compressModels($cleanModels);
            if(is_array($clean)) {
                $groupModels = $this->normalize_model_series($clean, $prefix);
            }else{
                $groupModels = $clean;
            }

            /*echo '<pre>';
            print_r($groupModels);
            echo '</pre>';die;*/
            //echo $groupModels;die;

            if($groupModels){

                if(is_array($groupModels)) {
                    $finalModel = implode($deviceSeparator, $groupModels);
                }else{
                    $finalModel = $groupModels;
                }

                if (strtolower($brand) == 'apple') {
                    $compressedDevices[] = "$prefix $finalModel";
                } else {
                    $compressedDevices[] = "$brand $prefix $finalModel";
                }

                //$compressedDevices[] = "$brand $prefix $finalModel";
                $modelSeries[] = "$prefix $finalModel";
            }

            /*echo '<pre>';
            print_r($groupModels);
            print_r($compressedDevices);
            print_r($modelSeries);
            echo '</pre>';die;*/

        }

        return array('compressedDevices' => $compressedDevices,'modelSeries' => $modelSeries);
    }

    private function tokenize($str) {
        // Split only on spaces
        $raw = preg_split('/\s+/', trim($str));

        $tokens = [];

        foreach ($raw as $r) {
            if ($r === '') continue;

            // "Comparable" version: letters only, for matching
            $compare = strtolower(preg_replace('/[^a-z]/i', '', $r));

            $tokens[] = [
                'raw'     => $r,       // preserve full text (14.6", (2024), SM-T800)
                'compare' => $compare  // simplified token
            ];
        }

        return $tokens;
    }


    private function groupDeviceModels123($devices, $deviceSeparator = '/')
    {
        $grouped = [];
        $noOfDevices = count($devices);

        foreach ($devices as $device) {
            $fullName = trim($device->name);
            $brand = $device->brand_name;
//            $parts = preg_split('/\s+/', $fullName);
//
//            if (count($parts) < 2) continue;

            $parts = explode(' ', $fullName);
//            if($brand === 'Apple') {
                $prefix = $parts[0];
                $model = $parts[1] ?? '';
                $suffix = implode(' ', array_slice($parts, 2)) ?: '__base__';
//            }else{
//                $prefix = $brand === 'Apple' ? 'iPhone' : $parts[1];
//                $model = $parts[2] ?? '';
//                $suffix = implode(' ', array_slice($parts, 3)) ?: '__base__';
//            }

            $groupKey = strtolower($brand) === 'apple' ? "$prefix" : "$brand $prefix";

            $grouped[$groupKey][$suffix][] = $model;

        }
        Log::info("grouped" . json_encode($grouped));

        $result = [];

        foreach ($grouped as $groupLabel => $suffixes) {
            $allModels = [];
            $allSuffixes = [];

            foreach ($suffixes as $suffix => $models) {
                $models = array_unique($models);
                sort($models, SORT_NATURAL);

                foreach ($models as $m) {
                    if (is_numeric($m)) {
                        $allModels[] = $m;
                    } else {
                        $allSuffixes[] = $m;
                    }
                }

                if ($suffix !== '__base__') {
                    $allSuffixes[] = $suffix;
                }
            }

            $allModels = array_unique($allModels);
            $allSuffixes = array_unique($allSuffixes);

            $combined = array_merge($allModels, $allSuffixes);
            if (count($combined) <= 2 && $noOfDevices == 1 || (count($suffixes) == 1 && count($models) == 1)) {
                $groupText = implode(' ', $combined);
            } else {
                $groupText = implode($deviceSeparator, $combined);
            }

            $result[] = $groupLabel . ' ' . $groupText;
        }

        return $result;
    }


    /*private function groupDeviceModelsOld($devices, $deviceSeparator='/'): array
    {
        $grouped = [];

        foreach ($devices as $key=>$device) {
            $fullName = $device->name;
            //Log::info('Device :: ' . $fullName);
            $brand = $device->brand_name;
            if($brand === 'Apple') {
                $parts = explode(' ', $fullName, 3);
            }else{
                $parts = explode(' ', $fullName);
            }

            $prefix = $brand === 'Apple' ? 'iPhone' : $parts[0];
            //$prefix = $parts[0];
            $model = $parts[1] ?? '';
            $suffix = implode(' ', array_slice($parts, 2)) ?: '__base__';

            $groupKey = $brand . ' ' . $prefix;
            if(strtolower($brand) == 'apple'){
                $groupKey = $prefix;
            }
            //Log::info('Grouped cook' . $brand . $prefix);

            //Log::info('Model' . json_encode($model));

            $grouped[$groupKey][$suffix][] = $model;
        }

        //Log::info("grouped" . json_encode($grouped));


        $result = [];

        foreach ($grouped as $groupLabel => $suffixes) {
            //Log::info("Suffixes" . json_encode($suffixes));
            $cnt = 0;

            foreach ($suffixes as $suffix => $models) {
                if($cnt > 0){
                    $bpart = explode(' ',$groupLabel);
                    $groupLabel = array_pop($bpart);
                }

                sort($models, SORT_NATURAL);
                $lastModel = null;
                $newmodels = [];
                //print_r($models);
                foreach($models as $key=>$model){
                    if($key == 0){
                        $lastModel = $model;
                    }
                    if(str_contains($model,$lastModel)){
                        $gpart = explode(' ',$model);
                        $model = array_pop($gpart);
                    }
                    $newmodels[] = $model;
                    $lastModel = $model;
                }

                $uniqueModels = array_unique($newmodels);
                $groupText = implode($deviceSeparator, $uniqueModels);
                //Log::info("Group Label - " . $groupLabel);
                $full = $groupLabel . ' ' . $groupText;
                //echo $full;
                if ($suffix !== '__base__') {
                    $full .= ' ' . $suffix;
                }
                //Log::info('Full' . json_encode($full));
                $result[] = trim($full);
                $cnt++;
            }

        }

        return $result;
    }*/

    private function generateFreeGroupProductTitlesEbay($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $currentModels = [];
        $currentDevices = [];
        $currentTitle = $baseTitle;
        $separator = $brand_seperator; // Separator between device names
        $lastBrand = null;
        $lastModel = null;
        $currentBrand = null;
        $currentMod = null;
        $suffix = null;
        $allDevice = [];
        $cnt = 0;

        foreach ($devices as $key => $device) {
            $titles[$cnt]['title'] = $baseTitle;
            $titles[$cnt]['product_code'] = $product->product->product_sku;
            $titles[$cnt]['product_id'] = $product->product_id;
            $titles[$cnt]['price'] = $pDetail['price'];
            $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$cnt]['generate_type'] = $generate_type;
            $titles[$cnt]['store_product_id'] = $store_product_id;
            $titles[$cnt]['brand_id'] = $device->brand_id;
            $titles[$cnt]['device_id'] = $device->id;
            $titles[$cnt]['model'][] = $device->name;
            $titles[$cnt]['model_detail'][] = $device;
        }
        $results = $this->groupDeviceModels($devices, $device_seperator);
        $deviceSeries = $results['compressedDevices'];
        $modelSeries = $results['modelSeries'];
        //Log::info('Device Series :: ' . json_encode($deviceSeries));

        // Add the last title
        if (!empty($currentTitle)) {
            //$titles[$cnt]['title'] = str_replace('#device_series', implode($brand_seperator, $deviceSeries), $baseTitle);
            $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $modelSeries), implode($device_seperator, $deviceSeries), implode($device_seperator, $deviceSeries)], $baseTitle);
        }

        return $titles;
    }

    private function generateFreeGroupProductTitlesEbayBKP($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $currentModels = [];
        $currentDevices = [];
        $currentTitle = $baseTitle;
        $separator = $brand_seperator; // Separator between device names
        $lastBrand = null;
        $lastModel = null;
        $currentBrand = null;
        $currentMod = null;
        $suffix = null;
        $allDevice = [];
        $cnt = 0;

        foreach ($devices as $key => $device) {
            // Split the device into brand and model
            $currentBrand = $device->brand_name . ' ' . $device->name;
            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }

            $currentMod = $device->name;
            $parts = explode(' ', $device->name, 2);
            $brand = $parts[0];
            $model = $parts[1] ?? '';

            // Use only the model if the brand is the same as the last one
            if ($compress) {
                if ($brand === $lastBrand) {
                    $parts2 = explode(' ', $model, 2);

                    if (isset($parts2[1])) {
                        //echo $parts2[0] .'=='. $lastModel.'<br>';
                        if ($parts2[0] == $lastModel) {
                            $model = $suffix = $parts2[1];
                        } else {
                            $model = $parts2[0];
                        }
                        //$model = $parts2[1];
                    }
                    //echo $model.'<br>';
                    $lastModel = $parts2[0];
                    /*$parts2 = explode(' ', $model, 2);
                    if (isset($parts2[1])) {
                        $model = $parts2[1];
                    }*/
                    //echo count($devices) .'=='. ($key + 1).'</br>';
                    $nameToAdd = $model;
                } else {
                    if ($key == 0) {
                        $nameToAdd = $currentBrand;
                    } else {
                        //$nameToAdd = $brand_seperator.' '.$currentBrand;
                        $nameToAdd = $currentMod;
                    }
                    //$nameToAdd = $currentMod;
                }
                //$nameToAdd = ($brand === $lastBrand) ? $model : $currentBrand;
            } else {
                $nameToAdd = $currentBrand;
            }

            //echo '<pre>';
            //print_r($currentDevices);
            //echo '</pre>';

            //echo $nameToAdd;
            if (!in_array($currentBrand, $currentDevices) && !in_array($currentBrand, $allDevice)) {
                $tempDevices = array_merge($currentDevices, [$nameToAdd]);
                $tempDeviceString = implode($device_seperator, $tempDevices);
                $tempTitle = str_replace('#devices', $tempDeviceString, $baseTitle);
            }

            if (!in_array($currentBrand, $currentDevices) && !in_array($currentBrand, $allDevice)) {
                $tempDevices = array_merge($currentDevices, [$currentBrand]);
                $tempDeviceString = implode($device_seperator, $tempDevices);
                $tempTitle = str_replace('#device_series', $tempDeviceString, $tempTitle);
            }


            $tempModels = array_merge($currentModels, [str_replace($device->brand_name . ' ', '', $currentBrand)]);
            $tempModelString = implode($device_seperator, $tempModels);
            $tempTitle = str_replace('#model_series', $tempModelString, $tempTitle);

            if (strlen($tempTitle) > $charLimit || (!str_contains($baseTitle, '#device_series'))) {
                //$cnt++;
                //continue;
            }

            $titles[$cnt]['title'] = $tempTitle;
            $titles[$cnt]['product_code'] = $product->product->product_sku;
            $titles[$cnt]['product_id'] = $product->product_id;
            $titles[$cnt]['price'] = $pDetail['price'];
            $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$cnt]['generate_type'] = $generate_type;
            $titles[$cnt]['store_product_id'] = $store_product_id;
            $titles[$cnt]['brand_id'] = $device->brand_id;
            $titles[$cnt]['device_id'] = $device->id;
            $titles[$cnt]['model'][] = $device->name;
            $titles[$cnt]['model_detail'][] = $device;
            $currentModels[] = str_replace($device->brand_name . ' ', '', $nameToAdd);

            /*if(empty($currentDevices)){
                $currentDevices[] = $nameToAdd;
            }else {
                $currentDevices[] = $nameToAdd;
            }*/
            if (!in_array($currentBrand, $currentDevices) && !in_array($currentBrand, $allDevice)) {
                $currentDevices[] = $nameToAdd;
            }
            // Update the last brand
            $lastBrand = $brand;
            $allDevice[] = $currentBrand;
        }

        /*echo '<pre>';
        print_r($currentDevices);
        echo '</pre>';die;*/

        // Add the last title
        if (!empty($currentTitle)) {
            $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($device_seperator, $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);
        }

        return $titles;
    }

    private function generateBrandGroupProductTitles($baseTitle, $product, $devices, $charLimit, $brand_seperator, $device_seperator, $compress, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $currentModels = [];
        $currentDevices = [];
        $currentTitle = $baseTitle;
        $separator = $brand_seperator; // Separator between device names
        $lastBrand = null;
        $currentBrand = null;
        $cnt = 0;
        foreach ($devices as $device) {
            // Split the device into brand and model
            $currentBrand = $device->brand_name . ' ' . $device->name;
            if (strtolower($device->brand_name) == 'apple') {
                $currentBrand = $device->name;
            }
            $parts = explode(' ', $device->name, 2);
            $brand = $parts[0];
            $model = $parts[1] ?? ''; // If no model, treat as empty

            // Use only the model if the brand is the same as the last one
            if ($compress) {
                if ($brand === $lastBrand) {
                    $parts2 = explode(' ', $model, 2);
                    if (isset($parts2[1])) {
                        $model = $parts2[1];
                    }
                    $nameToAdd = $model;
                } else {
                    $nameToAdd = $currentBrand;
                }
                //$nameToAdd = ($brand === $lastBrand) ? $model : $currentBrand;
            } else {
                $nameToAdd = $device->name;
            }

            // Check if adding the device exceeds the character limit
            $tempModels = array_merge($currentModels, [$nameToAdd]);
            $tempModelString = implode($brand_seperator . ' ', $tempModels);
            $tempTitle = str_replace('#model_series', $tempModelString, $baseTitle);

            $tempDevices = array_merge($currentDevices, [$currentBrand]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#devices', $tempDeviceString, $tempTitle);

            $tempDevices = array_merge($currentDevices, [$currentBrand]);
            $tempDeviceString = implode($device_seperator, $tempDevices);
            $tempTitle = str_replace('#device_series', $tempDeviceString, $tempTitle);

            // Check if adding the device exceeds the character limit
            if ($brand !== $lastBrand || strlen($tempTitle) > $charLimit) {
                // Save the current title and start a new one
                //$titles[$cnt]['title'] = rtrim($currentTitle, $separator); // Remove trailing separator
                if (!empty($currentDevices)) {
                    $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($separator . ' ', $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);
                }
                $cnt++;
                //$currentTitle = $baseTitle . ' ' . $nameToAdd;
                $currentDevices = [$currentBrand];
                $currentModels = [$currentBrand];
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
            } else {
                // Append the device name
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
                $currentModels[] = $nameToAdd;
                if (empty($currentDevices) && strtolower($device->brand_name) != 'apple') {
                    $currentDevices[] = $device->brand_name . ' ' . $nameToAdd;
                } else {
                    $currentDevices[] = $nameToAdd;
                }
                //$currentDevices[] = $nameToAdd;
            }

            // Update the last brand
            $lastBrand = $brand;
        }

        // Add the last title
        if (!empty($currentTitle)) {
            $titles[$cnt]['title'] = str_replace(['#model_series', '#devices', '#device_series'], [implode($separator . ' ', $currentModels), implode($device_seperator, $currentDevices), implode($device_seperator, $currentDevices)], $baseTitle);
        }

        return $titles;
    }

    private function generateCarrierGroupProductTitles($baseTitle, $product, $devices, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $lastCarrier = null;
        $cnt = -1;

        foreach ($devices as $device) {
            $currentCarrier = $device->carrier_name;

            if ($currentCarrier !== $lastCarrier) {
                $cnt++;

                $titles[$cnt]['title'] = str_replace('#carrier', $currentCarrier, $baseTitle);

                // Store general product details
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
            } else {
                $titles[$cnt]['product_code'] = $product->product->product_sku;
                $titles[$cnt]['product_id'] = $product->product_id;
                $titles[$cnt]['price'] = $pDetail['price'];
                $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
                $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
                $titles[$cnt]['generate_type'] = $generate_type;
                $titles[$cnt]['store_product_id'] = $store_product_id;
                $titles[$cnt]['brand_id'] = $device->brand_id;
                $titles[$cnt]['device_id'] = $device->id;
                $titles[$cnt]['model'][] = $device->name;
                $titles[$cnt]['model_detail'][] = $device;
            }
            $lastCarrier = $currentCarrier;
        }

        return $titles;
    }

    private function generateAllCarrierProductTitles($baseTitle, $product, $devices, $generate_type, $pDetail, $store_product_id, $store_type)
    {
        $titles = [];
        $lastCarrier = null;
        $cnt = 0;

        foreach ($devices as $device) {
            $currentCarrier = $device->carrier_name;

            $titles[$cnt]['title'] = str_replace('#carrier', $currentCarrier, $baseTitle);

            $titles[$cnt]['product_code'] = $product->product->product_sku;
            $titles[$cnt]['product_id'] = $product->product_id;
            $titles[$cnt]['price'] = $pDetail['price'];
            $titles[$cnt]['price_overwrite'] = $pDetail['price_overwrite'];
            $titles[$cnt]['store_type_category_id'] = $pDetail['store_type_category_id'];
            $titles[$cnt]['generate_type'] = $generate_type;
            $titles[$cnt]['store_product_id'] = $store_product_id;
            $titles[$cnt]['brand_id'] = $device->brand_id;
            $titles[$cnt]['device_id'] = $device->id;
            $titles[$cnt]['model'][] = $device->name;
            $titles[$cnt]['model_detail'][] = $device;
        }

        return $titles;
    }


    public function saveListingProducts(Request $request)
    {

        Log::info('Entering saveListingProducts ');
        if ($request->input()) {
            try {
                DB::beginTransaction();
                if (is_array($request->input('final_product_title'))) {
                    //$generate_type = $request->input('generate_type');
                    $generation_type_id = $request->input('generation_type_id');
                    $product_titles = (array)$request->input('final_product_title');
                    $product_prices = (array)$request->input('final_product_price');
                    $product_price_overwrites = (array)$request->input('final_product_price_overwrite');
                    //$store_type_category_id =  $request->input('final_store_type_category_id');
                    $product_codes = (array)$request->input('final_product_code');
                    $store_product_ids = (array)$request->input('final_store_product_id');
                    $product_ids = (array)$request->input('final_product_id');
                    $brand_id = (array)$request->input('final_brand_id');
                    $device_id = (array)$request->input('final_device_id');
                    $include_carrier = $request->input('include_carrier');
                    $brand_combo = $request->input('brand_combo');
                    $carrier_combo = $request->input('carrier_combo');
                    $store_id = $request->input('store_id');
                    $store_type = $request->input('store_type');
                    $manufacturer_id = $request->input('manufacturer_id');
                    $store_detail = Store::with('storeType')->where('id', $store_id)->first();
                    $product_models = $request->input('product_models');
                    if ($product_models) {
                        $product_models = json_decode($product_models);
                    }
                    /*echo '<pre>';
                    print_r($product_titles);
                    print_r($product_models);
                    echo '<pre>';die;*/
                    $created_by = auth()->user()->name ?? 'admin';

                    Log::info('Start save listing ' . date('Y-m-d H:i:s'));

                    $listingArr = [
                        'store_id' => $store_id,
                        'generation_type_id' => $generation_type_id,
                        'feed_type' => 1,
                        'status' => 1,
                        'chained' => 1,
                        'include_carriers' => $include_carrier,
                        'brand_combo' => $brand_combo,
                        'carrier_combo' => $carrier_combo,
                        'created_by' => $created_by,
                        'updated_by' => $created_by
                    ];

                    if (isset($manufacturer_id) && $manufacturer_id != '' && $manufacturer_id != 'use-store') {
                        $listingArr['manufacturer_id'] = $manufacturer_id;
                    }

                    //Log::info(' Listing :: ' . json_encode($listingArr));
                    $lisrecord = Listing::create($listingArr);
                    $listing_id = $lisrecord->id;
                    Log::info(' Listing ID :: ' . $listing_id);

                    $summary_products = [];
                    if ($listing_id && !empty($product_titles)) {

                        /* fetch all upc code at once*/
                        $upcCodes = $this->fetchUpcCode($store_detail, $store_id, count($product_titles));

                        Log::info('Fetch UPC ' . date('Y-m-d H:i:s'));

                        /* fetch all sku for all product code for listing*/
                        $jobs = [];
                        foreach ($product_titles as $key => $product) {

                            // new products: SKUs start with the product code instead of the bin
                            $skuProduct = StoreProduct::with('product')->find($store_product_ids[$key])?->product;
                            if ($skuProduct && ProductSkuUtility::usesProductCode($skuProduct, $store_detail)) {
                                $product_codes[$key] = $skuProduct->product_code;
                            }

                            $skus = ListingItem::Where('sku', 'like', "{$product_codes[$key]}-%")->whereNotIn('status', [3])->pluck('sku')->toArray();

                            $detailSkus = ListingItemDetail::where('sku', 'like', "{$product_codes[$key]}-%")->where(function ($q) {
                                $q->whereNull('kicked');
                                $q->orWhere('kicked', 0);

                            })->pluck('sku')->toArray();

                            $skuCache = array_flip(array_merge($skus, $detailSkus));

                            Log::info('Count ::' . count($skuCache));
                            Log::info('Fetch all sku ' . date('Y-m-d H:i:s'));

                            /*$existingSkus = ListingItem::whereLike('sku',$product_codes[$key].'-%')->pluck('sku')->toArray();
                            $detailSkus = ListingItemDetail::whereLike('sku',$product_codes[$key].'-%')->pluck('sku')->toArray();
                            $skuCache = array_flip(array_merge($existingSkus, $detailSkus));*/

                            //Log::info('Title :: ' . $key);
                            if ($store_detail->sku_generation_type) {
                                switch ($store_detail->sku_generation_type) {
                                    case 2:
                                        $sku = StoreTypeListing::generateUniqueAlphabeticSku('', 6, $skuCache);
                                        break;
                                    default:
                                        $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_codes[$key], 6, $skuCache);
                                        break;
                                }
                            } else {
                                $sku = StoreTypeListing::generateUniqueAlphabeticSku($product_codes[$key], 6, $skuCache);
                            }

                            $upc = $upcCodes[$key]['upc_code'] ?? null;
                            //Log::info(' UPC Code :: ' . json_encode($upcCodes));

                            $productDetail = StoreProduct::with('product', 'product.productType')->where('id', $store_product_ids[$key])->first();
                            $productDetail = $productDetail->toArray();
                            /*$product_name = $product;
                            if (str_contains($product, '[^]')) {
                                $product_name = str_replace('[^]', $sku, $product);
                            }*/
                            $product_name = str_contains($product, '[^]') ? str_replace('[^]', $sku, $product) : $product;
                            $summary_products[$key]['title'] = $product_name;
                            $summary_products[$key]['sku'] = $sku;
                            $summary_products[$key]['product_type'] = $productDetail['product']['product_type']['name'];
                            $summary_products[$key]['product_code'] = $productDetail['product']['product_sku'];
                            //$upc_code = $upcCodes->upc_code;
                            //$upc_id = $upcCodes->upc_code;
                            $listingProductArr = [
                                'product_name' => $product_name,
                                'description' => ($productDetail['description'] != '') ? $productDetail['description'] : $productDetail['product']['product_description'],
                                'product_category' => $productDetail['product']['product_type']['name'],
                                'sku' => $sku,
                                'price' => $product_prices[$key],
                                'item_id' => $product_ids[$key],
                                'upc' => $upc,
                                'store_id' => $store_id,
                                'has_offers' => 0,
                                'status' => 1,
                                'created_by' => $created_by,
                                'updated_by' => $created_by
                            ];
                            // log the time required to create store type listing
                            Log::info('Before Store Type Listing ' . date('Y-m-d H:i:s'));
                            //Log::info(' Store Type Listing :: ' . json_encode($listingProductArr));
                            $record = StoreTypeListing::create($listingProductArr);
                            $store_type_listing_id = $record->id;
                            //Log::info(' Store Type Listing ID :: ' . $store_type_listing_id);

                            if ($store_type_listing_id) {

                                $modelDetail = array(
                                    'title' => $product_name,
                                    'description' => ($productDetail['description'] != '') ? $productDetail['description'] : $productDetail['product']['product_description'],
                                    'store_type_listing_id' => $store_type_listing_id,
                                    'sku' => $sku,
                                    'store_sku' => '',
                                    'price' => $product_prices[$key],
                                    'quantity' => ($store_detail->default_listing_quantity) ? $store_detail->default_listing_quantity : 10,
                                    'sync_status' => ListingSyncStatus::Synchronizing,
                                    'store_product_id' => $store_product_ids[$key],
                                    'manufacturer_id' => ($productDetail['manufacturer_id'] != '') ? $productDetail['manufacturer_id'] : $productDetail['product']['manufacturer_id'],
                                    'brand_id' => $brand_id[$key],
                                    'device_id' => $device_id[$key],
                                    'generation_type_id' => $generation_type_id,
                                    'overwrite_title' => 1,
                                    'overwrite_price' => $product_price_overwrites[$key],
                                    'mpn' => $this->generateMPN($store_detail->short_code),
                                    'status' => ListingStatus::Active,
                                    'upc' => $upc,
                                    'created_by' => $created_by
                                );

                                //Log::info(' Listing Item :: ' . json_encode($modelDetail));
                                $item = ListingItem::create($modelDetail);
                                /*if ($item) {
                                    UPCCodes::where('upc_code', $upc)->update(['is_used' => 1]);
                                }*/

                                Log::info('Store listing Item' . date('Y-m-d H:i:s'));
                                $listing_item_id = $item->id;
                                $modelNames = [];
                                if ($listing_item_id) {
                                    $product_key = $product_ids[$key];
                                    //Log::info(' Product Models :: ' . json_encode($product_models->$product_key));
                                    $product_model = $product_models->$product_key;
                                    if (isset($product_model) && is_array($product_model)) {
                                        //Log::info(' Models :: ' . count($product_model));
                                        $itemDetail = [];
                                        $addedDeviceCarriers = [];
                                        foreach ($product_model as $k => $models) {

                                            if (!is_array($models) || empty($models)) continue;
                                            //Log::info(' Models :: ' . count($models));
                                            foreach ($models as $j => $model) {

                                                if (!$model) continue;

                                                // one detail row per device + carrier, even if the posted models repeat a pair
                                                $deviceCarrierKey = $model->id . '|' . ($model->carrier_id ?? '');
                                                if (isset($addedDeviceCarriers[$deviceCarrierKey])) continue;
                                                $addedDeviceCarriers[$deviceCarrierKey] = true;
                                                //Log::info(' Model :: ' . json_encode($model));

                                                /*if ($store_type != '') {
                                                    switch (strtolower($store_type)) {
                                                        case 'walmart':
                                                            //case 'shopify':
                                                            $newupcCodes = $this->generateUpcCode($store_detail, $store_id);
                                                            break;
                                                        default:
                                                            $newupcCodes = $upcCodes;
                                                            break;
                                                    }
                                                }*/

                                                /*if(isset($models[0])) {
                                                    $model = $models[0];
                                                }else{
                                                    $model = $models;
                                                }*/
                                                if ($store_detail->sku_generation_type) {
                                                    switch ($store_detail->sku_generation_type) {
                                                        case 2:
                                                            $nsku = StoreTypeListing::generateUniqueAlphabeticSku('', 6, $skuCache);
                                                            break;
                                                        default:
                                                            $nsku = StoreTypeListing::generateUniqueAlphabeticSku($product_codes[$key], 6, $skuCache);
                                                            break;
                                                    }
                                                } else {
                                                    $nsku = StoreTypeListing::generateUniqueAlphabeticSku($product_codes[$key], 6, $skuCache);
                                                }

                                                /*if (str_contains($product, '[^]')) {
                                                    $product = str_replace('[^]', $nsku, $product);
                                                }*/

                                                $product = str_contains($product, '[^]') ? str_replace('[^]', $sku, $product) : $product;

                                                $modelNames[] = $model->name;
                                                $itemDetail[] = array(
                                                    'id' => (string)Str::uuid(),
                                                    'sku' => $nsku,
                                                    'title' => $product,
                                                    'upc' => $upc,
                                                    'device_id' => $model->id,
                                                    'listing_item_id' => $listing_item_id,
                                                    'device_carrier_id' => $model->carrier_id ?? null,
                                                    'created_by' => $created_by,
                                                    'created_at' => now(),
                                                    'updated_at' => now()
                                                );

                                                //Log::info(' Listing Item Detail :: ' . json_encode($itemDetail));
                                                //$rec = ListingItemDetail::create($itemDetail);
                                                //Log::info(' Listing Item Detail ID :: ' . $rec->id);


                                                /*if ($rec && isset($upc)) {
                                                    UPCCodes::where('upc_code', $upc)->update(['is_used' => 1]);
                                                }*/
                                            }

                                            Log::info('Store Listing Item Detail ' . date('Y-m-d H:i:s'));
                                        }

                                        foreach (array_chunk($itemDetail, 500) as $chunk) {

                                            //InsertListingItemDetailJob::dispatch($chunk);
                                            $jobs[] = new InsertListingItemDetailJob($chunk, $store_detail);
                                            //DB::table('listing_item_detail')->insert($chunk);
                                            //$jobs[] = $chunk;
                                        }

                                        if (isset($upc)) {
                                            UPCCodes::where('upc_code', $upc)->update(['is_used' => 1]);
                                        }

                                        $itemLink = array(
                                            'item_id' => $listing_item_id,
                                            'listing_id' => $listing_id,
                                            'sync_status' => ListingSyncStatus::Synchronizing,
                                            'old_price' => $product_prices[$key],
                                            'created_by' => $created_by
                                        );

                                        //Log::info(' Listing Item Link :: ' . json_encode($itemLink));
                                        ListingItemLink::create($itemLink);
                                        //Log::info(' Listing Item Link created successfully!');
                                    }
                                }
                            }

                            Log::info('Before Store Type Listing ' . date('Y-m-d H:i:s'));
                            Log::info(' Listing Product created successfully!');
                            $summary_products[$key]['models'] = implode(', ', array_unique($modelNames));
                        }
                        DB::commit();

                        $view = view('listing.listing_summary', compact('summary_products'))->render();

                        /*$batch = Bus::batch([])->then(function ($batch) use ($listing_id) {
                            ListingItemImageCreate::dispatch($listing_id);
                            FeedGenerationJob::dispatch($listing_id);
                        })->catch(function ($batch, Throwable $e) {
                            Log::error('Insert batch failed: ' . $e->getMessage());
                        })->dispatch();

                        foreach ($jobs as $chunk) {
                            $batch->add([new InsertListingItemDetailJob($chunk)]);
                        }*/

                        Bus::chain(array_merge(
                            $jobs,
                            [
                                new ListingItemImageCreate($listing_id),
                                new FeedGenerationJob($listing_id),
                            ]
                        ))->dispatch();

                        return response()->json([
                            'success' => true,
                            'summary' => $view,
                            'message' => 'Product listing created successfully!'
                        ]);
                    }

                    DB::rollBack();
                    return response()->json([
                        'error' => true,
                        'message' => 'Listind id or product titles are missing!'
                    ]);
                }

                DB::rollBack();
                return response()->json([
                    'error' => true,
                    'message' => 'Missing final product titles!'
                ]);

            } catch (Exception $e) {
                DB::rollBack();
                return response()->json([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], 500);
            }
        }


        return response()->json(['error' => true, 'message' => 'Something went wrong! Please try again!']);
    }


    protected function fetchUpcCode($store_detail, $store_id = '', $limit = 1)
    {
        if ($store_detail->upc_usage_type) {
            switch ($store_detail->upc_usage_type) {
                case 2:
                    $upcCodes = GoodUpc::select('id', 'upc_code')->where('is_used', 0)->orderBy('upc', 'asc')->limit($limit)->get()->toArray();
                    break;
                default:
                    $upcCodes = UPCCodes::select('id', 'upc_code')->where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit($limit)->get()->toArray();
                    break;
            }
        } else {
            $upcCodes = UPCCodes::select('id', 'upc_code')->where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit($limit)->get()->toArray();
        }

        return $upcCodes;
    }

    private function generateUpcCode($store_detail, $store_id = '')
    {
        if ($store_detail->upc_usage_type) {
            switch ($store_detail->upc_usage_type) {
                case 0:
                    $upcCodes = UPCCodes::where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit(1)->first();
                    break;
                case 1:
                    $upcCodes = UPCCodes::where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit(1)->first();
                    break;
                case 2:
                    $upcCodes = GoodUpc::where('is_used', 0)->orderBy('upc', 'asc')->limit(1)->first();
                    break;
                case 3:
                    $upcCodes = UPCCodes::where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit(1)->first();
                    break;
                default:
                    $upcCodes = UPCCodes::where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit(1)->first();
                    break;
            }
        } else {
            $upcCodes = UPCCodes::where('store', $store_id)->where('is_used', 0)->orderBy('sequence_id', 'asc')->limit(1)->first();
        }

        return $upcCodes;
    }

    private function generateMPN($suffix = '')
    {
        $randomPart = strtoupper(Str::random(6)); // 6 random alphanumeric characters
        //$suffix = 'GI'; // Fixed suffix
        if ($suffix != '') {
            return "{$randomPart}-{$suffix}";
        } else {
            return "{$randomPart}";
        }
    }

    public function syncListingPrice(Request $request)
    {

        $selected_listing = $request->input('selected_list');
        $updated_price = $request->input('price');

        if (!empty($selected_listing)) {
            try {
                $listingDetails = ListingItem::with('storeProduct.store:id')->whereIn('id', $selected_listing)->get();
                /*echo '<pre>';
                print_r($listingDetails);
                echo '</pre>';die;*/
                if (!empty((array)$listingDetails)) {
                    $listing_id = '';
                    foreach ($listingDetails as $key => $list) {
                        $created_by = auth()->user()->name ?? 'admin';
                        if ($key == 0) {
                            $listingArr = [
                                'store_id' => $list->storeProduct->store->id,
                                'generation_type_id' => $list->generation_type_id,
                                'feed_type' => 3,
                                'status' => 0,
                                'chained' => 1,
                                'include_carriers' => 0,
                                'brand_combo' => 0,
                                'carrier_combo' => 0,
                                'created_by' => $created_by,
                                'updated_by' => $created_by
                            ];

                            $listrecord = Listing::create($listingArr);
                            $listing_id = $listrecord->id;
                        }

                        // Insert everything from listing_item to listing_item_history
                        $itemRecord = ListingItem::find($list->id);
                        if ($itemRecord) {
                            ListingItemHistory::createBackup($itemRecord);
                        }
                        $itemRecord->price = $updated_price;
                        $itemRecord->updated_by = $created_by;
                        $itemRecord->update();
//                        $clonedRecord = $itemRecord->replicate();
                        //$clonedRecord->store_sku = NULL;
//                        $clonedRecord->submit_count = 0;
//                        $clonedRecord->price = $updated_price;
//                        $clonedRecord->created_by = $created_by;
//                        $clonedRecord->updated_by = $created_by;
//                        $clonedRecord->save();
//                        $listing_item_id = $clonedRecord->id;
//                        $itemDetails = ListingItemDetail::where('listing_item_id', $list->id)->get();

                        if (!empty((array)$itemRecord)) {
//                            foreach ($itemDetails as $item_detail) {
//                                $itemDetail = ListingItemDetail::find($item_detail->id);
//                                $itemclonedRecord = $itemDetail->replicate();
//                                $itemclonedRecord->listing_item_id = $listing_item_id;
//                                $itemclonedRecord->created_by = $created_by;
//                                $itemclonedRecord->updated_by = $created_by;
//                                $itemclonedRecord->save();
//                            }
                            $itemLink = array(
                                'item_id' => $itemRecord->id,
                                'listing_id' => $listing_id,
                                'sync_status' => ListingSyncStatus::Synchronized,
                                'old_price' => $updated_price,
                                'created_by' => $created_by
                            );
                            ListingItemLink::create($itemLink);
                            FeedGenerationJob::dispatch($listing_id);
                        }
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Product price sync successfully!'
                    ]);
                }
            } catch (Exception $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        return response()->json([
            'error' => true,
            'message' => 'Something went wrong! Please try again!'
        ]);
    }

    public function syncListingInventory(Request $request)
    {

        $selected_listing = $request->input('selected_list');
        $updated_inventory = $request->input('inventory');

        if (!empty($selected_listing)) {
            try {
                Log::info('Inside Inventory Sync ');
                $listingDetails = ListingItem::with('storeProduct.store:id')->whereIn('id', $selected_listing)->get();
                if (!empty((array)$listingDetails)) {
                    Log::info('Listing Info Found');
                    $listing_id = '';
                    foreach ($listingDetails as $key => $list) {
                        $created_by = auth()->user()->name ?? 'admin';
                        if ($key == 0) {
                            $listingArr = [
                                'store_id' => $list->storeProduct->store->id,
                                'generation_type_id' => $list->generation_type_id,
                                'feed_type' => FeedTypes::INVENTORY,
                                'status' => 0,
                                'chained' => 1,
                                'include_carriers' => 0,
                                'brand_combo' => 0,
                                'carrier_combo' => 0,
                                'created_by' => $created_by,
                                'updated_by' => $created_by
                            ];

                            $listrecord = Listing::create($listingArr);
                            $listing_id = $listrecord->id;
                        }

                        $itemRecord = ListingItem::find($list->id);
                        if ($itemRecord) {
                            ListingItemHistory::createBackup($itemRecord);
                        }
                        $itemRecord->quantity = $updated_inventory;
                        $itemRecord->update();

                        if (!empty((array)$itemRecord)) {
                            $itemLink = array(
                                'item_id' => $itemRecord->id,
                                'listing_id' => $listing_id,
                                'sync_status' => ListingSyncStatus::Synchronized,
                                'old_price' => $itemRecord->price,
                                'created_by' => $created_by
                            );
                            ListingItemLink::create($itemLink);
                            FeedGenerationJob::dispatch($listing_id);
                        }

//                        $listingItemLink = ListingItemLink::where('listing_id', $list->id)->get();
//                        Log::info("Item Item Link");
//                        if (!empty((array)$listingItemLink)) {
//                            foreach ($listingItemLink as $item) {
//                                Log::info("Inside Item " . json_encode($item));
//                                $itemRecord = ListingItem::find($item->item_id);
//
//                                $clonedRecord = $itemRecord->replicate();
//                                $clonedRecord->quantity = $updated_inventory;
//                                $clonedRecord->save();
//                                $listing_item_id = $clonedRecord->id;
//
//                                $itemDetails = ListingItemDetail::where('listing_item_id', $item->item_id)->get();
//
//                                if (!empty((array)$itemDetails)) {
//                                    foreach ($itemDetails as $item_detail) {
//                                        $itemDetail = ListingItemDetail::find($item_detail->id);
//                                        $itemclonedRecord = $itemDetail->replicate();
//                                        $itemclonedRecord->listing_item_id = $listing_item_id;
//                                        $itemclonedRecord->save();
//                                    }
//
//                                    $itemLink = array(
//                                        'item_id' => $listing_item_id,
//                                        'listing_id' => $listing_id,
//                                        'sync_status' => ListingSyncStatus::Synchronized,
//                                        'old_price' => $itemRecord->price,
//                                        'created_by' => $created_by
//                                    );
//
//                                    ListingItemLink::create($itemLink);
//                                    FeedGenerationJob::dispatch($listing_id);
//
//                                }
//                            }
//                        }
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Product inventory sync successfully!'
                    ]);
                }
            } catch (Exception $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        return response()->json([
            'error' => true,
            'message' => 'Something went wrong! Please try again!'
        ]);
    }

    public function updateStoreProduct(Request $request)
    {

        $id = $request->input('id');
        $category_id = $request->input('category_id');
        $store_id = $request->input('store_id');
        $product = StoreProduct::findOrFail($id); // Retrieve the product by ID
        $product->update(['store_type_category_id' => $category_id]);

        $store = Store::findOrFail($store_id);
        $currentCategory = StoreTypeCategory::where('id', $category_id)->first();
        if ('Amazon' == $store->storeType->name) {
            $issues = ListingUtility::validate($currentCategory->marketplace_code, $product->product_id, $store->storeType->id);
        } else {
            $issues = ListingUtility::validate($currentCategory->store_type_code, $product->product_id, $store->storeType->id);
        }

        $table_html = view('listing.error_tables', ['issues' => $issues, 'product' => $product])->render();

        return response()->json([
            'success' => true,
            'issues' => $issues,
            'issue_table_html' => $table_html
        ]);
    }

    public function updateAllStoreProduct(Request $request)
    {

        $store_product_ids = $request->input('store_product_ids');
        $category_id = $request->input('category_id');
        $store_id = $request->input('store_id');
        $issues = $table_html = [];
        if (!empty($store_product_ids)) {
            foreach ($store_product_ids as $id) {
                $product = StoreProduct::findOrFail($id); // Retrieve the product by ID
                $product->update(['store_type_category_id' => $category_id]);

                $store = Store::findOrFail($store_id);
                $currentCategory = StoreTypeCategory::where('id', $category_id)->first();
                if ('Amazon' == $store->storeType->name) {
                    $issues[$product->product_id] = ListingUtility::validate($currentCategory->marketplace_code, $product->product_id, $store->storeType->id);
                } else {
                    $issues[$product->product_id] = ListingUtility::validate($currentCategory->store_type_code, $product->product_id, $store->storeType->id);
                }

                $table_html[$product->product_id] = view('listing.error_tables', ['issues' => $issues[$product->product_id], 'product' => $product])->render();
            }
        }


        return response()->json([
            'success' => true,
            'issues' => $issues,
            'issue_table_html' => $table_html
        ]);
    }

    public function endList(Request $request)
    {
        $created_by = auth()->user()->name ?? 'admin';
        $selected_listing = $request->input('selected_list');
        $selected_sku = $request->input('selected_sku');

        if (empty($selected_listing)) {
            return response()->json([
                'error' => true,
                'message' => 'No items selected.'
            ]);
        }

        $storeGroupedItems = [];

        foreach ($selected_listing as $key => $listing_item_id) {
            $listingItem = ListingItem::find($listing_item_id);
            if (!$listingItem) continue;

            if($listingItem && ($listingItem->store_sku == '' || $listingItem->store_sku == NULL)){
                $listingItem->update(['status' => ListingStatus::Deleted]);
                continue;
            }

            $sku = $selected_sku[$key] ?? null;

            $listingDetail = ListingItemLink::select('listing_item_link.*')
                ->with('listing')
                ->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')
                ->where('listing_item_link.item_id', $listing_item_id)
                ->where('listing_item.sku', $sku)
                ->first();

            if ($listingDetail && $listingDetail->listing) {
                $store_id = $listingDetail->listing->store_id;

                $storeGroupedItems[$store_id][] = [
                    'item_id' => $listingDetail->item_id,
                    'listing' => $listingDetail->listing
                ];
            } else {
                // Fallback: get store from storeProduct
                $storeProduct = $listingItem->storeProduct;
                if ($storeProduct && $storeProduct->store_id) {
                    $storeGroupedItems[$storeProduct->store_id][] = [
                        'item_id' => $listingItem->id,
                        'listing' => (object)[
                            'generation_type_id' => $listingItem->generation_type_id,
                            'include_carriers' => false,
                            'brand_combo' => $listingItem->brand_combo ?? 0,
                            'carrier_combo' => $listingItem->carrier_combo ?? 0,
                        ]
                    ];
                }
            }
        }

        if (empty($storeGroupedItems)) {
            return response()->json([
                'error' => true,
                'message' => 'No valid listings found for items OR listing item inactivated.'
            ]);
        }

        foreach ($storeGroupedItems as $store_id => $items) {
            if (empty($items)) continue;

            $firstListing = $items[0]['listing'];

            // Create one listing per store
            $listingArr = [
                'store_id' => $store_id,
                'generation_type_id' => $firstListing->generation_type_id,
                'feed_type' => FeedTypes::DELETE,
                'status' => 0,
                'chained' => 1,
                'include_carriers' => $firstListing->include_carriers,
                'brand_combo' => $firstListing->brand_combo,
                'carrier_combo' => $firstListing->carrier_combo,
                'created_by' => $created_by,
                'updated_by' => $created_by
            ];

            $listingRecord = Listing::create($listingArr);
            $listing_id = $listingRecord->id;

            foreach ($items as $item) {
                ListingItemLink::create([
                    'item_id' => $item['item_id'],
                    'listing_id' => $listing_id,
                    'sync_status' => ListingSyncStatus::Synchronized,
                    'created_by' => $created_by
                ]);
            }

            // Dispatch one job per store listing
            Bus::chain([
                new FeedGenerationJob($listing_id),
            ])->dispatch();
        }

        return response()->json([
            'success' => true
        ]);
    }


    public function endList_bkp(Request $request)
    {
        $created_by = auth()->user()->name ?? 'admin';
        $selected_listing = $request->input('selected_list');
        $selected_sku = $request->input('selected_sku');

        if (!empty($selected_listing)) {
            foreach ($selected_listing as $key => $listing_item) {
                $listingItem = ListingItem::findOrFail($listing_item);
                $listingDetail = ListingItemLink::select('listing_item_link.*')->with('listing')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.item_id', $listing_item)->where('listing_item.sku', $selected_sku[$key])->first();

                if ($listingDetail) {
                    Log::info('Listing Info Found');
                    $created_by = auth()->user()->name ?? 'admin';
                    $listingArr = [
                        'store_id' => $listingDetail->listing->store_id,
                        'generation_type_id' => $listingDetail->listing->generation_type_id,
                        'feed_type' => FeedTypes::DELETE,
                        'status' => 0,
                        'chained' => 1,
                        'include_carriers' => $listingDetail->listing->include_carriers,
                        'brand_combo' => $listingDetail->listing->brand_combo,
                        'carrier_combo' => $listingDetail->listing->carrier_combo,
                        'created_by' => $created_by,
                        'updated_by' => $created_by
                    ];


                    $listrecord = Listing::create($listingArr);
                    $listing_id = $listrecord->id;


                    if ($listing_id) {
                        $itemLink = array(
                            'item_id' => $listingDetail->item_id,
                            'listing_id' => $listing_id,
                            'sync_status' => ListingSyncStatus::Synchronized,
                            'created_by' => $created_by
                        );

                        //$listingItem->update(['status' => ListingStatus::Deleted, 'sync_status' => ListingSyncStatus::Unsynchronize]);
                        ListingItemLink::create($itemLink);

                        Bus::chain([
                            new FeedGenerationJob($listing_id),
                        ])->dispatch();
                    }


                }
            }

            return response()->json([
                'success' => true
            ]);
        }

        return response()->json([
            'error' => true
        ]);
    }

    /*public function reListOld(Request $request)
    {

        $selected_listing = $request->input('selected_list');
        $selected_sku = $request->input('selected_sku');

        if (!empty($selected_listing)) {
            try {
                Log::info('Inside Relist Sync ');
                foreach ($selected_listing as $key => $list) {

                    $listingDetail = ListingItemLink::select('listing_item_link.*')->with('listing')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.item_id', $list)->where('listing_item.sku', $selected_sku[$key])->first();

                    if ($listingDetail) {
                        Log::info('Listing Info Found');
                        $created_by = auth()->user()->name ?? 'admin';
                        $listingArr = [
                            'store_id' => $listingDetail->listing->store_id,
                            'generation_type_id' => $listingDetail->listing->generation_type_id,
                            'feed_type' => FeedTypes::CREATE,
                            'status' => 0,
                            'chained' => 1,
                            'include_carriers' => $listingDetail->listing->include_carriers,
                            'brand_combo' => $listingDetail->listing->brand_combo,
                            'carrier_combo' => $listingDetail->listing->carrier_combo,
                            'created_by' => $created_by,
                            'updated_by' => $created_by,
                            're_list' => 1
                        ];

                        $listrecord = Listing::create($listingArr);
                        $listing_id = $listrecord->id;

//                        $itemRecord = ListingItem::find($list->item_id);
//
//                        $clonedRecord = $itemRecord->replicate();
//                        $clonedRecord->save();
//                        $listing_item_id = $clonedRecord->id;
//
//                        $itemDetails = ListingItemDetail::where('listing_item_id', $list->item_id)->get();

                        if ($listing_id) {
//                            foreach ($itemDetails as $item_detail) {
//                                $itemDetail = ListingItemDetail::find($item_detail->id);
//                                $itemclonedRecord = $itemDetail->replicate();
//                                $itemclonedRecord->listing_item_id = $list->item_id;
//                                $itemclonedRecord->save();
//                            }

                            $itemLink = array(
                                'item_id' => $listingDetail->item_id,
                                'listing_id' => $listing_id,
                                'sync_status' => ListingSyncStatus::Synchronized,
                                'created_by' => $created_by
                            );

                            ListingItemLink::create($itemLink);
                            Bus::chain([
                                new ListingItemImageCreate($listing_id),
                                new FeedGenerationJob($listing_id),
                            ])->dispatch();
                        }
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Re-list successfully!'
                ]);

            } catch (Exception $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        return response()->json([
            'error' => true,
            'message' => 'Something went wrong! Please try again!'
        ]);
    }*/


    public function reList(Request $request)
    {

        $selected_listing = $request->input('selected_list');
        $selected_sku = $request->input('selected_sku');

        if (!empty($selected_listing)) {
            try {
                Log::info('Inside Relist Sync ');
                $listingsData = [];
                $created_by = auth()->user()->name ?? 'admin';
                foreach ($selected_listing as $key => $list) {

                    $listingDetail = ListingItemLink::select('listing_item_link.*')->with('listing')->leftJoin('listing_item', 'listing_item.id', '=', 'listing_item_link.item_id')->where('listing_item_link.item_id', $list)->where('listing_item.sku', $selected_sku[$key])->first();

                    if ($listingDetail && isset($listingDetail->listing)) {
                        $store_id = $listingDetail->listing->store_id;
                        $listingsData[$store_id][] = $listingDetail;
                    }
                }

                if (empty($listingsData)) {
                    return response()->json([
                        'error' => true,
                        'message' => 'No valid listings found!'
                    ]);
                }

                foreach ($listingsData as $store_id => $listingDetails) {
                    $baseListing = $listingDetails[0]->listing;

                    $listingArr = [
                        'store_id' => $store_id,
                        'generation_type_id' => $baseListing->generation_type_id,
                        'feed_type' => FeedTypes::CREATE,
                        'status' => 0,
                        'chained' => 1,
                        'include_carriers' => $baseListing->include_carriers,
                        'brand_combo' => $baseListing->brand_combo,
                        'carrier_combo' => $baseListing->carrier_combo,
                        'created_by' => $created_by,
                        'updated_by' => $created_by,
                        're_list' => 1
                    ];

                    $newListing = Listing::create($listingArr);
                    $listing_id = $newListing->id;

                    foreach ($listingDetails as $listingDetail) {
                        ListingItemLink::create([
                            'item_id' => $listingDetail->item_id,
                            'listing_id' => $listing_id,
                            'sync_status' => ListingSyncStatus::Synchronized,
                            'created_by' => $created_by
                        ]);
                    }

                    Bus::chain([
                        new ListingItemImageCreate($listing_id),
                        new FeedGenerationJob($listing_id),
                    ])->dispatch();
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Re-list successfully!'
                ]);

            } catch (\Exception $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        return response()->json([
            'error' => true,
            'message' => 'Something went wrong! Please try again!'
        ]);
    }

    /**
     * Check the selected items against the marketplace's listing requirements before relisting.
     *
     * Relist reuses the existing listing items and goes straight to feed generation, so a product whose
     * title / category / required specifications changed after it was first listed would otherwise be
     * pushed with the required specifications missing. Returns one entry per store product that has issues,
     * with the same issue table the listing create screen uses so the values can be filled in place.
     */
    public function reListValidate(Request $request)
    {
        $selected = (array) $request->input('selected_list', []);
        if (empty($selected)) {
            return response()->json(['success' => false, 'message' => 'No items selected.']);
        }

        $items = ListingItem::with(['storeProduct.product', 'storeProduct.store.storeType', 'storeProduct.StoreTypeCategory'])
            ->whereIn('id', $selected)
            ->get();

        $products = [];
        foreach ($items as $item) {
            $storeProduct = $item->storeProduct;
            if (!$storeProduct || !$storeProduct->store || !$storeProduct->store->storeType) {
                continue;
            }

            // Several listing items (devices / carriers) share one store product: validate it once.
            if (isset($products[$storeProduct->id])) {
                $products[$storeProduct->id]['skus'][] = $item->sku;
                continue;
            }

            $store = $storeProduct->store;
            $category = $storeProduct->StoreTypeCategory;

            if (!$category) {
                $issues = [['title' => 'No channel category is set for this product in store ' . $store->name]];
            } else {
                $categoryCode = $store->storeType->name === 'Amazon' ? $category->marketplace_code : $category->store_type_code;
                $issues = array_values(ListingUtility::validate($categoryCode, $storeProduct->product_id, $store->storeType->id));
            }

            $products[$storeProduct->id] = [
                'product_id' => $storeProduct->product_id,
                'product_sku' => $storeProduct->product->product_sku ?? '',
                'title' => $item->title,
                'store_id' => $store->id,
                'store_name' => $store->name . ' - ' . $store->storeType->name,
                'category_id' => $category->id ?? null,
                'category_name' => $category->name ?? '',
                'skus' => [$item->sku],
                'issue_count' => count($issues),
                'issues' => $issues,
            ];
        }

        $withIssues = [];
        foreach ($products as $product) {
            if ($product['issue_count'] === 0) {
                continue;
            }
            $product['issues_html'] = view('listing.error_tables', [
                'issues' => $product['issues'],
                'product' => (object) ['product_id' => $product['product_id']],
            ])->render();
            unset($product['issues']);
            $withIssues[] = $product;
        }

        return response()->json([
            'success' => true,
            'checked' => count($products),
            'issue_count' => array_sum(array_column($withIssues, 'issue_count')),
            'products' => $withIssues,
        ]);
    }

    public function checkUpcExist(Request $request)
    {

        $store_id = $request->input('store_id');
        if ($store_id) {
            $upc_count = UPCCodes::where('store', $store_id)->where('is_used', 0)->count();
            $storeDetail = Store::findOrFail($store_id);

            return response()->json([
                'success' => true,
                'upc_cnt' => $upc_count,
                'filesystem' => $storeDetail->file_system_id,
            ]);
        }
        return response()->json([
            'success' => false,
            'message' => 'Something went wrong! Please try again!'
        ]);
    }

    public function getStoreManufacturer(Request $request)
    {
        $store_id = $request->input('store_id');

        if ($store_id != '') {

            $storeManufacturers = StoreManufactureLink::with('manufacturer')->where('store_id', $store_id)->get();

            $option = '<option value=""></option><option value="use-store">Use store as brand</option>';
            if (!empty($storeManufacturers)) {
                foreach ($storeManufacturers as $manufacturer) {
                    $option .= '<option value="' . $manufacturer->manufacturer->id . '">' . $manufacturer->manufacturer->name . '</option>';
                }
            }

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'option' => $option
                ]);
            }
        }

        return response()->json([
            'success' => false
        ]);
    }

    private function getTemuCategories($parentCategory, $path = '')
    {
        // Start with the current category name
        $currentPath = $path ? $path . ' > ' . $parentCategory->name : $parentCategory->name;

        // Get child categories
        $childCategories = StoreTypeCategory::where('parent_id', $parentCategory->id)->get();

        $results = [];

        if ($childCategories->isEmpty()) {
            // If no children, this is a leaf node - add the complete path
            $results[] = (object)['id' => $parentCategory->id, 'name' => $currentPath];
        } else {
            // Process each child and collect their paths
            foreach ($childCategories as $childCategory) {
                $childPaths = $this->getTemuCategories($childCategory, $currentPath);
                $results = array_merge($results, $childPaths);
            }
        }
        //Log::info('Temu Categories Path :: ' . json_encode($results));

        return $results;
    }

    public function getDeviceSeries(Request $request){
        $deviceSeries = $request->input('deviceSeries');

        if($deviceSeries){
            $results = DeviceSeriesSearchReplace::whereIn('device_series_id',$deviceSeries)->get();

            $data = [];
            $vdata = [];
            $option = '';
            $optionData = [];
            $voption = '';
            $voptionData = [];
            if (!empty($results)) {
                foreach ($results as $key => $value) {
                    if ($value->replace_search_text) {
                        $option = $value->replace_search_text;
                        $optionData[] = $value->replace_search_text;

                        $data["display"][] = [
                            "label" => $value->replace_search_text,
                            "value" => $value->replace_search_text
                        ];
                        $data["details"][$value->id] = [
                            "name" => $value->replace_search_text,
                            "id" => $value->replace_search_text
                        ];
                    }
                    if ($value->replace_value) {
                        $voption = $value->replace_value;
                        $voptionData[] = $value->replace_value;

                        $vdata["display"][] = [
                            "label" => $value->replace_value,
                            "value" => $value->replace_value
                        ];
                        $vdata["details"][$value->id] = [
                            "name" => $value->replace_value,
                            "id" => $value->replace_value
                        ];
                    }

                }
            }

            return response()->json([
                'success' => true,
                'option' => $option,
                'data' => $data,
                //'optionData' => ($optionData) ? implode(PHP_EOL,$optionData) : '',
                //'voptionData' => ($voptionData) ? implode(PHP_EOL,$voptionData) : '',
                'voption' => $voption,
                'vdata' => $vdata,
            ]);
        }

        return response()->json([
            'success' => false,
            'option' => '',
            'data' => [],
            'voption' => '',
            'vdata' => [],
        ]);
    }
}
