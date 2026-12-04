<?php

namespace App\Jobs;

use App\Jobs\Concerns\TrackableJob;
use App\Services\CriticalErrorService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Recalculates listing_item.sales_count / last_sale_date from order_item.
 *
 * Sales = shipped - canceled - refunded quantity; the last sale date is the latest
 * order_date of a shipped line that was neither canceled nor refunded.
 *
 * Each order line is credited to one listing item:
 *  1. order_item.listing_item_id when the order import linked it - the marketplace SKU
 *     on the line (e.g. Shopify sends the product SKU "Y95") often differs from
 *     listing_item.sku, so the link is the reliable key;
 *  2. otherwise by SKU: listing items whose own sku matches, and only when none does,
 *     listing_item_detail.sku (the detail SKUs of one listing item are summed).
 *
 * Driven from the sold lines (indexed lookups) instead of scanning listing_item, and
 * only rows whose values actually change are written.
 */
class UpdateListingItemSalesJob implements ShouldQueue
{
    use Queueable, TrackableJob {
        TrackableJob::withChain insteadof Queueable;
        Queueable::withChain as queueableWithChain;
    }

    public int $timeout = 1800;

    public int $tries = 1;

    private const LOOKUP_CHUNK = 1000;

    private const UPDATE_CHUNK = 500;

    public function handle(): void
    {
        $this->updateTrackingRecord(['status' => 'processing', 'started_at' => now(), 'tags' => 'Listing Sales']);

        try {
            $totals = $this->salesByLinkedListingItem();
            $linked = count($totals);

            $sales = $this->unlinkedSalesBySku();
            $this->addSkuMatchedTotals($totals, $sales);

            $updated = $this->writeChangedTotals($totals);

            $summary = 'Listing items from linked order lines: '.$linked
                .', unlinked SKUs with sales: '.count($sales)
                .', listing items matched: '.count($totals)
                .', updated: '.$updated;
            Log::info('UpdateListingItemSalesJob: '.$summary);

            $this->updateTrackingRecord([
                'status' => 'completed',
                'output' => $summary,
                'finished_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->updateTrackingRecord([
                'status' => 'failed',
                'output' => $e->getMessage(),
                'finished_at' => now(),
            ]);

            CriticalErrorService::report('Update Listing Item Sales Job Failed', [
                'marketplace' => 'N/A',
                'reason' => $e->getMessage().' in file: '.$e->getFile().' on line: '.$e->getLine(),
                'method' => __METHOD__,
            ]);

            throw $e;
        }
    }

    private const SALE_COUNT_SQL = 'SUM(COALESCE(oi.shipped_quantity, 0) - COALESCE(oi.canceled_quantity, 0) - COALESCE(oi.refund_quantity, 0)) AS sale_count';

    private const LAST_SALE_DATE_SQL = 'MAX(CASE WHEN oi.shipped_quantity IS NOT NULL
                                              AND COALESCE(oi.canceled_quantity, 0) = 0
                                              AND COALESCE(oi.refund_quantity, 0) = 0
                                             THEN o.order_date END) AS last_sale_date';

    /**
     * Order lines the import already linked to a listing item.
     *
     * @return array<string, array{count: int, date: ?string}> keyed by listing_item.id
     */
    private function salesByLinkedListingItem(): array
    {
        $rows = DB::table('order_item as oi')
            ->join('order as o', 'o.id', '=', 'oi.order_id')
            ->whereNotNull('oi.listing_item_id')
            ->where('oi.listing_item_id', '<>', '')
            ->groupBy('oi.listing_item_id')
            ->select('oi.listing_item_id', DB::raw(self::SALE_COUNT_SQL), DB::raw(self::LAST_SALE_DATE_SQL))
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row->listing_item_id] = ['count' => (int) $row->sale_count, 'date' => $row->last_sale_date];
        }

        return $totals;
    }

    /**
     * Order lines without a listing item link, grouped by SKU.
     *
     * @return array<string, array{sku: string, count: int, date: ?string}> keyed by normalized sku
     */
    private function unlinkedSalesBySku(): array
    {
        $rows = DB::table('order_item as oi')
            ->join('order as o', 'o.id', '=', 'oi.order_id')
            ->where(fn ($q) => $q->whereNull('oi.listing_item_id')->orWhere('oi.listing_item_id', ''))
            ->whereNotNull('oi.sku')
            ->where('oi.sku', '<>', '')
            ->groupBy('oi.sku')
            ->select('oi.sku', DB::raw(self::SALE_COUNT_SQL), DB::raw(self::LAST_SALE_DATE_SQL))
            ->get();

        $sales = [];
        foreach ($rows as $row) {
            $sales[$this->key($row->sku)] = [
                'sku' => $row->sku,
                'count' => (int) $row->sale_count,
                'date' => $row->last_sale_date,
            ];
        }

        return $sales;
    }

    /**
     * Adds the unlinked SKU sales onto $totals (keyed by listing_item.id).
     */
    private function addSkuMatchedTotals(array &$totals, array $sales): void
    {
        $seen = []; // listing_item_id|sku pairs already counted

        $add = function (string $itemId, string $skuKey) use (&$totals, &$seen, $sales) {
            if (isset($seen[$itemId.'|'.$skuKey])) {
                return;
            }
            $seen[$itemId.'|'.$skuKey] = true;

            $sale = $sales[$skuKey];
            $totals[$itemId] ??= ['count' => 0, 'date' => null];
            $totals[$itemId]['count'] += $sale['count'];
            if ($sale['date'] !== null && ($totals[$itemId]['date'] === null || $sale['date'] > $totals[$itemId]['date'])) {
                $totals[$itemId]['date'] = $sale['date'];
            }
        };

        foreach (array_chunk(array_column($sales, 'sku'), self::LOOKUP_CHUNK) as $skus) {
            // 1. listing items whose own sku sold
            $directKeys = [];
            $items = DB::table('listing_item')
                ->whereIn('sku', $skus)
                ->select('id', 'sku')
                ->get();
            foreach ($items as $item) {
                $key = $this->key($item->sku);
                $directKeys[$key] = true;
                $add($item->id, $key);
            }

            // 2. remaining skus: fall back to listing_item_detail
            $detailSkus = array_values(array_filter($skus, fn ($sku) => !isset($directKeys[$this->key($sku)])));
            if ($detailSkus === []) {
                continue;
            }

            $details = DB::table('listing_item_detail')
                ->whereIn('sku', $detailSkus)
                ->whereNotNull('listing_item_id')
                ->select('listing_item_id', 'sku')
                ->distinct()
                ->get();
            foreach ($details as $detail) {
                $add($detail->listing_item_id, $this->key($detail->sku));
            }
        }
    }

    private function writeChangedTotals(array $totals): int
    {
        $updated = 0;

        foreach (array_chunk(array_keys($totals), self::UPDATE_CHUNK) as $ids) {
            $current = DB::table('listing_item')
                ->whereIn('id', $ids)
                ->select('id', 'sales_count', 'last_sale_date')
                ->get()
                ->keyBy('id');

            // ids missing from $current were deleted since the lookup and are skipped
            $changed = array_values(array_filter($ids, fn ($id) => isset($current[$id])
                && ($current[$id]->sales_count === null
                    || (int) $current[$id]->sales_count !== $totals[$id]['count']
                    || $current[$id]->last_sale_date !== $totals[$id]['date'])));

            if ($changed === []) {
                continue;
            }

            $countCase = '';
            $dateCase = '';
            $countBindings = [];
            $dateBindings = [];
            foreach ($changed as $id) {
                $countCase .= ' WHEN ? THEN ?';
                $countBindings[] = $id;
                $countBindings[] = $totals[$id]['count'];
                $dateCase .= ' WHEN ? THEN ?';
                $dateBindings[] = $id;
                $dateBindings[] = $totals[$id]['date'];
            }
            $placeholders = implode(',', array_fill(0, count($changed), '?'));

            $updated += DB::update(
                "UPDATE listing_item
                    SET sales_count = CASE id{$countCase} END,
                        last_sale_date = CASE id{$dateCase} END
                  WHERE id IN ({$placeholders})",
                array_merge($countBindings, $dateBindings, array_values($changed))
            );
        }

        return $updated;
    }

    /**
     * Matches how MySQL compares the sku columns (utf8mb4_unicode_ci: case-insensitive, trailing spaces ignored).
     */
    private function key(string $sku): string
    {
        return mb_strtolower(rtrim($sku));
    }
}
