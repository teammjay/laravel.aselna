<?php

namespace App\Console\Commands;

use App\Constants\ListingStatus;
use App\Models\ListingItem;
use App\Models\Store;
use App\Services\Auth\WalmartAuthService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * One-time repair: finds Walmart listing items that are Suspended/Deleted locally, checks each SKU
 * against the seller's Walmart catalog (GET /v3/items/{sku}), and sets the item back to Active
 * when Walmart still has it with lifecycleStatus ACTIVE.
 *
 * Dry run first, on one store, a small batch:
 *   php artisan walmart:reactivate-items --store=<id|name> --limit=20 --dry-run
 * Then for real:
 *   php artisan walmart:reactivate-items --store=<id|name> --limit=500
 *   php artisan walmart:reactivate-items --all-stores
 *
 * Every run writes a CSV of each checked item to storage/logs/walmart_reactivate/.
 */
class ReactivateWalmartItems extends Command
{
    protected $signature = 'walmart:reactivate-items
        {--store=* : Walmart store id or name (repeatable). Omit to pick interactively}
        {--all-stores : Run for every active Walmart store}
        {--status=* : Local statuses to check: suspended, deleted (default: both)}
        {--chunk=100 : Items loaded from the DB per chunk}
        {--limit=0 : Stop after checking this many items per store (0 = no limit)}
        {--start-after= : Resume: only items whose listing_item.id sorts after this id}
        {--sleep=100 : Milliseconds to wait between Walmart API calls}
        {--dry-run : Check Walmart and report, but do not update anything}';

    protected $description = 'One-time: reactivate Suspended/Deleted Walmart listing items whose SKU is still active on Walmart';

    private const MAX_RATE_LIMIT_RETRIES = 3;

    private $report;

    private array $totals = [];

    public function handle(): int
    {
        $statuses = $this->resolveStatuses();
        if ($statuses === null) {
            return self::FAILURE;
        }

        $stores = $this->resolveStores();
        if ($stores->isEmpty()) {
            $this->error('No Walmart stores selected.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));
        $limit = max(0, (int) $this->option('limit'));

        $this->line(sprintf(
            '%s | stores: %s | statuses: %s | chunk: %d | limit/store: %s',
            $dryRun ? '<comment>DRY RUN</comment>' : '<info>LIVE RUN</info>',
            $stores->pluck('name')->implode(', '),
            implode(', ', array_map(fn ($s) => ListingStatus::getListingStatusName($s), $statuses)),
            $chunk,
            $limit ?: 'none'
        ));

        if (!$dryRun && !$this->confirm('This will set matching items back to Active. Continue?', true)) {
            return self::SUCCESS;
        }

        $reportPath = $this->openReport($dryRun);

        foreach ($stores as $store) {
            $this->processStore($store, $statuses, $chunk, $limit, $dryRun);
        }

        fclose($this->report);

        $this->newLine();
        $this->table(['Result', 'Count'], collect($this->totals)->map(fn ($c, $r) => [$r, $c])->values()->all());
        $this->info('Report: ' . $reportPath);

        return self::SUCCESS;
    }

    private function processStore(Store $store, array $statuses, int $chunk, int $limit, bool $dryRun): void
    {
        $this->newLine();
        $this->info("Store: {$store->name} ({$store->id})");

        $auth = new WalmartAuthService($store->seller_id, $store->secret_key);

        $query = ListingItem::query()
            ->select('listing_item.id', 'listing_item.sku', 'listing_item.upc', 'listing_item.status')
            ->join('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')
            ->join('listing', 'listing.id', '=', 'listing_item_link.listing_id')
            ->where('listing.store_id', $store->id)
            ->whereIn('listing_item.status', $statuses)
            ->whereNotNull('listing_item.sku')
            ->where('listing_item.sku', '<>', '')
            ->when($this->option('start-after'), fn ($q, $id) => $q->where('listing_item.id', '>', $id))
            ->distinct();

        $total = (clone $query)->count('listing_item.id');
        $toCheck = $limit ? min($limit, $total) : $total;
        $this->line("Matching items: {$total}" . ($limit ? ", checking {$toCheck}" : ''));

        if ($toCheck === 0) {
            return;
        }

        $bar = $this->output->createProgressBar($toCheck);
        $checked = 0;
        $lastId = null;

        $query->chunkById($chunk, function (Collection $items) use ($store, $auth, $dryRun, $limit, &$checked, &$lastId, $bar) {
            // Same SKU already Active in this store (e.g. the item was replaced): reactivating would duplicate it.
            $alreadyActive = ListingItem::query()
                ->join('listing_item_link', 'listing_item_link.item_id', '=', 'listing_item.id')
                ->join('listing', 'listing.id', '=', 'listing_item_link.listing_id')
                ->where('listing.store_id', $store->id)
                ->where('listing_item.status', ListingStatus::Active)
                ->whereIn('listing_item.sku', $items->pluck('sku')->unique()->all())
                ->pluck('listing_item.sku')
                ->map(fn ($sku) => strtolower($sku))
                ->flip();

            foreach ($items as $item) {
                if ($limit && $checked >= $limit) {
                    return false;
                }

                $this->checkItem($store, $auth, $item, $alreadyActive, $dryRun);

                $checked++;
                $lastId = $item->id;
                $bar->advance();
            }

            return !($limit && $checked >= $limit);
        }, 'listing_item.id', 'id');

        $bar->finish();
        $this->newLine();
        if ($lastId) {
            $this->line("Last checked id for this store (use with --start-after to resume): {$lastId}");
        }
    }

    private function checkItem(Store $store, WalmartAuthService $auth, ListingItem $item, Collection $alreadyActive, bool $dryRun): void
    {
        $oldStatus = ListingStatus::getListingStatusName($item->status);

        if ($alreadyActive->has(strtolower($item->sku))) {
            $this->record($store, $item, $oldStatus, 'skipped_duplicate_active', null, 'another item with this SKU is already Active in this store');
            return;
        }

        $result = $this->lookup($auth, $item->sku);
        usleep(max(0, (int) $this->option('sleep')) * 1000);

        if (isset($result['error'])) {
            $this->record($store, $item, $oldStatus, 'api_error', null, $result['error']);
            return;
        }

        if (!$result['found']) {
            $this->record($store, $item, $oldStatus, 'not_on_walmart');
            return;
        }

        $walmartItem = $result['item'];
        $lifecycle = strtoupper($walmartItem['lifecycleStatus'] ?? '');

        if ($lifecycle !== 'ACTIVE') {
            $this->record($store, $item, $oldStatus, 'skipped_not_active_on_walmart', $walmartItem);
            return;
        }

        if ($dryRun) {
            $this->record($store, $item, $oldStatus, 'would_reactivate', $walmartItem);
            return;
        }

        ListingItem::whereKey($item->id)->update([
            'status' => ListingStatus::Active,
            'updated_by' => 'walmart:reactivate-items',
            'updated_at' => now(),
        ]);

        Log::info('walmart:reactivate-items reactivated listing item', [
            'listing_item_id' => $item->id,
            'store_id' => $store->id,
            'sku' => $item->sku,
            'old_status' => $oldStatus,
        ]);

        $this->record($store, $item, $oldStatus, 'reactivated', $walmartItem);
    }

    /**
     * getItemBySku with a back-off when Walmart rate limits us (HTTP 429).
     */
    private function lookup(WalmartAuthService $auth, string $sku): array
    {
        for ($attempt = 0; ; $attempt++) {
            $result = $auth->getItemBySku($sku);

            if (($result['status'] ?? null) !== 429 || $attempt >= self::MAX_RATE_LIMIT_RETRIES) {
                return $result;
            }

            sleep(5 * ($attempt + 1));
        }
    }

    private function record(Store $store, ListingItem $item, string $oldStatus, string $result, ?array $walmartItem = null, string $note = ''): void
    {
        $this->totals[$result] = ($this->totals[$result] ?? 0) + 1;

        fputcsv($this->report, [
            $store->name,
            $item->id,
            $item->sku,
            $item->upc,
            $oldStatus,
            $result,
            $walmartItem['lifecycleStatus'] ?? '',
            $walmartItem['publishedStatus'] ?? '',
            $walmartItem['wpid'] ?? '',
            $note,
        ]);
    }

    private function openReport(bool $dryRun): string
    {
        $dir = storage_path('logs/walmart_reactivate');
        File::ensureDirectoryExists($dir);

        $path = $dir . '/' . now()->format('Ymd_His') . ($dryRun ? '_dry_run' : '') . '.csv';
        $this->report = fopen($path, 'w');
        fputcsv($this->report, ['store', 'listing_item_id', 'sku', 'upc', 'old_status', 'result', 'walmart_lifecycle', 'walmart_published', 'wpid', 'note']);

        return $path;
    }

    private function resolveStatuses(): ?array
    {
        $map = ['suspended' => ListingStatus::Suspended, 'inactive' => ListingStatus::Suspended, 'deleted' => ListingStatus::Deleted];
        $requested = $this->option('status') ?: ['suspended', 'deleted'];

        $statuses = [];
        foreach ($requested as $name) {
            $key = strtolower(trim($name));
            if (!isset($map[$key])) {
                $this->error("Unknown status '{$name}'. Use: suspended, deleted.");
                return null;
            }
            $statuses[] = $map[$key];
        }

        return array_values(array_unique($statuses));
    }

    private function resolveStores(): Collection
    {
        $walmartStores = Store::whereIn('store_type_id', function ($q) {
            $q->select('id')->from('store_type')->where('code', 'walmart');
        })
            ->where('store_status', '<>', 0)
            ->orderBy('name')
            ->get();

        if ($this->option('all-stores')) {
            return $walmartStores;
        }

        $requested = $this->option('store');

        if (empty($requested)) {
            if ($walmartStores->isEmpty()) {
                return collect();
            }

            $picked = $this->choice(
                'Which Walmart stores? (comma-separated for several)',
                $walmartStores->pluck('name')->all(),
                null,
                null,
                true
            );

            return $walmartStores->whereIn('name', $picked)->values();
        }

        $selected = collect();
        foreach ($requested as $value) {
            $store = $walmartStores->first(fn ($s) => $s->id === $value || strcasecmp($s->name, $value) === 0);
            if (!$store) {
                $this->warn("'{$value}' is not an active Walmart store, skipped.");
                continue;
            }
            $selected->push($store);
        }

        return $selected->unique('id')->values();
    }
}
