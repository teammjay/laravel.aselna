# Implementation Steps: Product Code SKUs

Developer companion to [01-what-will-change.md](01-what-will-change.md).
Line numbers are from the working tree on 2026-12-22. Counts are from the local database copy; re-run them on production (Step 0).

## What was implemented (22 December 2026)

The code is simpler than the steps below, which are kept as the original plan. Where they differ, this section is correct.

- All new logic is in `app/Utils/ProductSkuUtility.php`:
  - `usesProductCode()` / `listingPrefix()`: product code or bin for a new listing SKU.
  - `isProductCodeSku()`: is this SKU in the new style for this product?
  - `findByProductCodeSku()`: finds the product for a new-style SKU, otherwise returns null.
  - `binFromSku()`: the bin to show on screens and labels.
- The old bin lookups are unchanged. Callers try `findByProductCodeSku()` first, then the old lookup.
- Old SKUs still show and print the bin from the SKU. The earlier label fix (`getRubberStampCode`) is not on this branch.
- The switch is `store.sku_generation_type = 5`, on the store page. No migration.
- Not done from the plan: matching by device SKU, longest-bin matching, removing the local `Z67` override, and the `$productDetail` reset in `FetchShopifyProductsJob`.
- Tests: `./vendor/bin/phpunit tests/Utils/ProductSkuUtilityTest.php`

## Rules

- New-style SKU: `{products.product_code}-{6 random}`, for example `2600-K7XQ2M`, with no letters in front. Old style: `{product_sku}-{6 random}`, as today.
- **Listing SKU:** check in this order:
  1. The listing already has a SKU -> reuse it.
  2. Store setting is off, or the product has no `product_code` -> today's behaviour.
  3. The product already has a new-style SKU in any store -> new style.
  4. The product already has any other SKU in any store -> old style.
  5. Its `product_code` equals another product's `product_sku` -> old style, and log a warning.
  6. No SKU anywhere -> new style.
- **Telling the styles apart:** a number at the start is not enough, because 151 existing listing SKUs already start with a number-only prefix. A SKU is new style only if it starts with **its own product's** `product_code` + `-`, and that code is not also the product's own bin.
- **Device SKU:** follow the style of its parent `listing_item.sku`, whatever the store setting. New devices on an old listing stay old style.
- "Already has a SKU" means any `listing_item` row with a SKU for that `product_id`, through `store_product`, whatever its status. A suspended or deleted listing still counts.
- Never rewrite an existing `listing_item.sku` or `listing_item_detail.sku`.
- **Readers ship before writers.** No store is switched on until Steps 1-4 are live.
- `products.product_sku` stays the bin. Many variables and form fields called `product_code` actually hold `product_sku`; check each one.

## Step 0: Preparation

1. Get the client's answers (section 7 of the client document).
2. Commit the pending label fix (`OrderOperationUtility.php`, `RubberStampCodeTest.php`) on its own. Keep the unrelated `SubmitShopifyProductsJob.php` edits separate.
3. On production, read-only, confirm:
   - `product_code` has no duplicates (local: none; 2,513 codes, all numeric).
   - Number-only bins (local: 26 products), and codes that equal another product's bin (local: 22).
   - How many active products have no code (local: 8,225 of 10,087).
   - How many products with a code have never had a SKU (local: 0 active, 3 temporarily disabled). Only these and future products get the new style.
   - Which `store.sku_generation_type` values are in use (local: all null).

## Step 1: One class for the SKU rules

Create `app/Utils/ProductSkuUtility.php` with static methods:

| Method | Purpose |
|---|---|
| `usesProductCode($product, $store)` | Applies listing rules 2-6 above |
| `listingPrefix($product, $store)` | `2600`, the bin, or an empty string (setting 2) |
| `detailPrefix($listingItem, $product, $store)` | Same, but follows the parent listing's style |
| `isNewStyle($sku, $product)` | True if the SKU starts with this product's own code, as defined above |
| `resolveProduct($sku, $storeId = null)` | Finds the product for a marketplace SKU |
| `displayBin($operationSku, $orderItemSku, $product)` | The bin to show on screens and labels |

`resolveProduct()` order:
1. Exact `listing_item.sku`, this store first, then any store.
2. Exact `listing_item_detail.sku`, then its listing item.
3. Number-only prefix, such as `2600`:
   1. The product with that `product_code`, if it has a new-style listing SKU.
   2. Otherwise, the product with that number as its `product_sku` (bin), active first.
   3. Otherwise, the product with that `product_code`.
4. Any other prefix: the part before `-` or `_` -> `product_sku`, active products first. Log a warning, because the bin may have been reused.

Combo bins contain `+`, and 915 products have `-` or `_` in `product_sku`, so also try the longest matching bin before the first segment. Keep the Amazon importer's check of every segment when a SKU has more than two parts.

The "has a SKU" check runs only when a listing SKU is created. Load it once per batch where products are created in a loop.

**Tests:** new `tests/Utils/ProductSkuUtilityTest.php`. Cover every rule above, new and old SKUs, eBay `D35_ac`, `J55+USB-C`, a number that is both a code and a bin (`579`), an unknown number, and a product with no code. Tests use the real configured MySQL database, so keep parsing tests database-free and wrap any others in a transaction.

## Step 2: Order import

Replace the prefix lookups with `resolveProduct()`:

| Location | Used for |
|---|---|
| `app/Jobs/FetchShopifyOrders.php:320` | Shopify |
| `app/Utils/order/OrderUtility.php:52` | Walmart order weight |
| `app/Utils/order/OrderUtility.php:228-237` | Walmart |
| `app/Utils/order/OrderUtility.php:560` | eBay |
| `app/Utils/order/OrderUtility.php:814` | Temu |
| `app/Http/Controllers/OrdersController.php:641`, `:812` | Order file import |

- Keep existing listing matches as they are; only replace the fallback.
- Keep the marketplace's SKU in `order_item.sku` where it is saved today.
- `OrderUtility.php:229` forces SKU `Z67` when `APP_ENV=local`. The real SKU overwrites it when present; remove the override.

This path matters: in the last 4 months locally, no listing was linked for 3,519 of 11,791 Shopify, 673 of 988 eBay and all 1,217 Amazon order items.

## Step 3: Shipment screens and labels

| Location | Change |
|---|---|
| `ShipmentsController.php:210`, `:568` | Show `displayBin()`, not the SKU prefix |
| `ShipmentsController.php:814`, `:819` | Use `displayBin()` for the P20 sorting |
| `ShipmentsController.php:1371` | Resolve the typed SKU; keep the active-only rule |
| `OrderOperationUtility.php:429` | If the SKU was edited or no product is linked, resolve it first so the label prints the bin, not `2600` |

Keep the current label rule: when staff type a different SKU, the typed SKU wins. Avoid a query per row in the shipment list by using the products already loaded.

**Tests:** extend `RubberStampCodeTest.php`, then run it with `OrderOperationUtilityTest.php`.

## Step 4: Other readers

1. `OrdersController.php:153`: the order filter only searches `order_item.sku`. Also search the linked product's `product_sku`, or a search by bin will miss new SKUs such as `2600-...`.
2. `FetchShopifyProductsJob.php:244`: use `resolveProduct()`, and save the product's `product_sku` in `manage_marketplace_products.product_code` as the other jobs do. Skip products already mapped in that store, and reset `$productDetail` on each loop so it can't carry over from the previous product.

**Release Steps 1-4 here.** Existing SKUs should behave as before, except where matching improves.

## Step 5: Create new-style SKUs for new products

1. Add option `5` = "Product Code + random (new products)" to `resources/views/store/update.blade.php:247`. The column is already an integer, so no migration is needed. Blank and 1-4 keep today's behaviour. Existing options 3 and 4 have similar names but use the bin, so make the new label clear.
2. Use the prefix methods at every place that creates a SKU: `listingPrefix()` for listings, `detailPrefix()` for devices.

| Location | Creates |
|---|---|
| `SubmitShopifyProductsJob.php:524` | Shopify listing SKU |
| `MagentoProductsSyncJob.php:183` | Magento listing SKU |
| `ProcessFeedGenerationJob.php:387` | Device SKU during feed generation |
| `ListingController.php:4877-4887` | Listing SKU from the create page |
| `ListingController.php:4999-5009` | Device SKU from the create page |

3. In `ListingController.php:4859-4861`, load existing SKUs using the new prefix too, or the duplicate check will look at the wrong ones. Get the product from `final_store_product_id`; the form's `final_product_code` is the bin.
4. The Shopify and Magento jobs ignore the store setting today. For them, only option 5 should change anything.
5. Leave `ProcessFeedGenerationJob.php:1110` (`$product_code`) and `custom_label_4` alone; they are meant to be the bin. The Meta file number also stays based on `product_sku`.

Legacy sync jobs (`Oydera/*`, `ListingItemDataSyncJob`, `OdemobileListingItemSyncJob`) also write listing rows. They import data from other systems rather than call the generator, so leave them alone.

**Tests:**
- New product -> listing and device SKUs start with its product code.
- New product whose code equals another product's bin -> old style.
- Existing product: new device, second listing and new store -> all old style.
- New product already new style in one store, then listed in another enabled store -> new style.
- Product without a code, and each store setting -> today's behaviour.
- An existing SKU is reused, not replaced.

Also run `ProcessFeedGenerationJobTest.php` and `SyncShopifyDeviceSkuMetafieldsJobTest.php`.

## Step 6: Pilot and rollout

1. Deploy, run `php artisan queue:restart`, and set option 5 on the pilot store.
2. Use a **truly new product**; existing products won't trigger the new style. List it and generate one feed. Check that:
   - Its listing and device SKUs start with its product code.
   - Existing products' SKUs are unchanged, and a new device on one still gets a bin SKU.
   - A product without a code still gets a bin SKU.
3. Follow one order through import, shipment screen and printed label. The label must show the bin.
4. Change a test product's bin. Its SKU must stay the same and the label must show the new bin.
5. Check the logs for Step 1 fallback warnings, then enable the other stores one at a time. Keep the gap short: a new product listed first in a disabled store gets a bin SKU and stays old style.

**Rollback:** clear the store's setting. New products go back to bin SKUs; listings that already have a new-style SKU keep that style. Do not roll back Steps 1-4, because new-style SKUs already published still need them.

## Not included

- Renaming existing SKUs, or moving existing products to the new style.
- Giving product codes to combos and other products without one.
- Moving the bin to `product_pick_location`. Fonus sync and many screens use `product_sku` as the bin, so that is a separate project.
- `WalmartExportController.php:53`, which builds its "New SKU" column from the full old SKU. Ask whether that export is still used.
- `app/Utils/SkuGenerator.php`; no callers were found.
