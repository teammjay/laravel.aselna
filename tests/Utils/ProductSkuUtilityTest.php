<?php

namespace Tests\Utils;

use App\Jobs\ProcessFeedGenerationJob;
use App\Models\Catalog;
use App\Models\ListingItem;
use App\Models\Store;
use App\Models\StoreProduct;
use App\Utils\order\OrderOperationUtility;
use App\Utils\ProductSkuUtility;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ProductSkuUtilityTest extends TestCase
{
    use DatabaseTransactions;

    private const CODE = '99887701';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->firstOrFail();
        $this->store->sku_generation_type = ProductSkuUtility::TYPE_PRODUCT_CODE;
    }

    private function product(?string $code = self::CODE, string $bin = 'QQ97'): Catalog
    {
        $product = Catalog::query()->whereNotNull('product_code')->firstOrFail()->replicate();
        $product->product_id = null;
        $product->product_code = $code;
        $product->product_sku = $bin;
        $product->save();

        return $product;
    }

    private function listing(Catalog $product, ?string $sku): ListingItem
    {
        $storeProduct = StoreProduct::create(['product_id' => $product->product_id, 'store_id' => $this->store->id, 'active' => 1, 'created_by' => 'test', 'updated_by' => 'test']);

        return ListingItem::create(['store_product_id' => $storeProduct->id, 'sku' => $sku, 'status' => 1, 'created_by' => 'test', 'updated_by' => 'test']);
    }

    public function testNewProductUsesProductCode()
    {
        $product = $this->product();
        $this->listing($product, null);

        $this->assertSame(self::CODE, ProductSkuUtility::listingPrefix($product, $this->store));
    }

    public function testExistingProductKeepsBin()
    {
        $product = $this->product();
        $this->listing($product, 'QQ96-ABCDEF');

        $this->assertSame('QQ97', ProductSkuUtility::listingPrefix($product, $this->store));
    }

    public function testNewProductStaysOnProductCodeForSecondListing()
    {
        $product = $this->product();
        $this->listing($product, self::CODE . '-ABCDEF');

        $this->assertSame(self::CODE, ProductSkuUtility::listingPrefix($product, $this->store));
    }

    public function testOtherStoreSettingsKeepBin()
    {
        $product = $this->product();

        foreach ([null, 1, 2, 3, 4] as $type) {
            $this->store->sku_generation_type = $type;
            $this->assertSame('QQ97', ProductSkuUtility::listingPrefix($product, $this->store));
        }
    }

    public function testProductWithoutCodeKeepsBin()
    {
        $this->assertSame('QQ97', ProductSkuUtility::listingPrefix($this->product(null), $this->store));
    }

    public function testCodeThatIsAnotherBinKeepsBin()
    {
        $product = $this->product();
        $this->product('99887702', self::CODE);

        $this->assertSame('QQ97', ProductSkuUtility::listingPrefix($product, $this->store));
    }

    public function testFindsProductOnlyForProductCodeSkus()
    {
        $product = $this->product();
        $this->assertNull(ProductSkuUtility::findByProductCodeSku(self::CODE . '-DEVICE'));

        $this->listing($product, self::CODE . '-ABCDEF');
        $this->assertSame($product->product_id, ProductSkuUtility::findByProductCodeSku(self::CODE . '-DEVICE')?->product_id);

        foreach (['QQ97-ABCDEF', 'D35_ac', 'J55+USB-C', '', null] as $sku) {
            $this->assertNull(ProductSkuUtility::findByProductCodeSku($sku));
        }
    }

    public function testBinShownForBothSkuStyles()
    {
        $product = $this->product();
        $this->listing($product, self::CODE . '-ABCDEF');

        $this->assertSame('QQ97', ProductSkuUtility::binFromSku(self::CODE . '-DEVICE', $product));
        $this->assertSame('QQ97', ProductSkuUtility::binFromSku(self::CODE . '-DEVICE'));
        $this->assertSame('Y01', ProductSkuUtility::binFromSku('Y01-PJQR', $product));
        $this->assertSame('D35_ac', ProductSkuUtility::binFromSku('D35_ac', $product));

        // the bin moves, the SKU stays
        $product->update(['product_sku' => 'QQ98']);
        $this->assertSame('QQ98', ProductSkuUtility::binFromSku(self::CODE . '-DEVICE', $product));
    }

    public function testLabelPrintsBin()
    {
        $product = $this->product();
        $orderItem = new class { public $product; public function update($data) { return true; } };
        $orderItem->product = $product;
        $storeType = (object) ['name' => 'Walmart'];
        $operation = (object) [
            'store' => (object) ['storeType' => $storeType, 'label_order_prefix' => 'WM'],
            'operationItem' => [
                (object) ['sku' => self::CODE . '-DEVICE', 'quantity' => 2, 'orderItem' => $orderItem],
                (object) ['sku' => 'Y01-PJQR', 'quantity' => 1, 'orderItem' => $orderItem],
            ],
            'order' => (object) ['order_id' => '123', 'orderItem' => [$orderItem]],
            'products_rubber_stamp' => null,
            'rma_number' => null,
        ];

        $details = [];
        OrderOperationUtility::setRubberStampInfo($operation, $details);

        $this->assertSame('(QQ97 x 2) (Y01 x 1)', $details['RubberStamp3']);
    }

    public function testFeedCreatesDeviceSkuWhenSettingIsOn()
    {
        $job = (new \ReflectionClass(ProcessFeedGenerationJob::class))->newInstanceWithoutConstructor();
        foreach (['storeDetail' => $this->store, 'store_id' => $this->store->id] as $name => $value) {
            (new \ReflectionProperty($job, $name))->setValue($job, $value);
        }
        $listing = $this->listing($this->product(), self::CODE . '-ABCDEF');
        $device = \App\Models\Device::query()->firstOrFail();

        $detail = (new \ReflectionMethod($job, 'insertListingItemDetail'))->invoke($job, self::CODE, $listing, $device);

        $this->assertMatchesRegularExpression('/^' . self::CODE . '-[A-Z0-9]{6}$/', $detail->sku);
    }
}
