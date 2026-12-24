<?php

namespace App\Utils;

use App\Models\Catalog;
use App\Models\ListingItem;

/**
 * SKUs that start with the product code (products.product_code, e.g. 2600-K7XQ2M) instead of the bin
 * (products.product_sku, e.g. G08-K7XQ2M). Only new products get them, and only in stores where
 * "Sku Generation Type" is set to TYPE_PRODUCT_CODE. Products that already have a SKU keep the bin style.
 */
class ProductSkuUtility
{
    // store.sku_generation_type
    const TYPE_PRODUCT_CODE = 5;

    /**
     * Whether a new listing of this product in this store gets a product code SKU.
     */
    public static function usesProductCode($product, $store): bool
    {
        if ((int) $store->sku_generation_type !== self::TYPE_PRODUCT_CODE || empty($product->product_code)) {
            return false;
        }

        $existingSkus = self::listingSkus($product);
        if ($existingSkus->isNotEmpty()) {
            return $existingSkus->contains(fn ($sku) => self::isProductCodeSku($sku, $product));
        }

        // a few bins are plain numbers; a code that is also a bin would point to two products
        return !Catalog::where('product_sku', $product->product_code)->exists();
    }

    /**
     * First part of a new listing SKU: the product code for new products, otherwise the bin as before.
     */
    public static function listingPrefix($product, $store): string
    {
        return (string) (self::usesProductCode($product, $store) ? $product->product_code : $product->product_sku);
    }

    /**
     * Whether the SKU starts with this product's own product code.
     */
    public static function isProductCodeSku($sku, $product): bool
    {
        return !empty($product->product_code)
            && (string) $product->product_code !== (string) $product->product_sku
            && str_starts_with((string) $sku, $product->product_code . '-');
    }

    /**
     * Product of a product code SKU, or null when the SKU is a bin SKU (the caller then uses the bin lookup).
     */
    public static function findByProductCodeSku($sku): ?Catalog
    {
        $code = explode('-', (string) $sku, 2)[0];
        if (!ctype_digit($code)) {
            return null;
        }

        $product = Catalog::where('product_code', $code)->first();
        if (!$product || !self::listingSkus($product)->contains(fn ($listingSku) => self::isProductCodeSku($listingSku, $product))) {
            return null;
        }

        return $product;
    }

    /**
     * Bin to show to the warehouse for an order SKU.
     */
    public static function binFromSku($sku, $product = null): string
    {
        if ($product && self::isProductCodeSku($sku, $product)) {
            return (string) $product->product_sku;
        }

        $product = self::findByProductCodeSku($sku);

        return $product ? (string) $product->product_sku : explode('-', (string) $sku)[0];
    }

    private static function listingSkus($product)
    {
        return ListingItem::join('store_product', 'store_product.id', '=', 'listing_item.store_product_id')
            ->where('store_product.product_id', $product->product_id)
            ->whereNotNull('listing_item.sku')
            ->where('listing_item.sku', '!=', '')
            ->pluck('listing_item.sku');
    }
}
