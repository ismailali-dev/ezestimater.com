<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncHomeDepotPrices extends Command
{
    protected $signature = 'homedepot:sync-prices
        {--limit=0 : Most products to check in this run (0 = all)}
        {--reserve=50 : SerpApi searches to leave unused for the app\'s live product search}
        {--dry-run : Show price changes without saving them (still uses SerpApi searches)}';

    protected $description = 'Refresh Home Depot prices older than a week in the products table from homedepot.com (via SerpApi)';

    public function handle()
    {
        $limit = (int) $this->option('limit');
        $dryRun = $this->option('dry-run');

        // Only prices at least a week old, oldest first. A product not checked yet counts from when a
        // search last saved it. Whole days, so a run is not a week minus a few seconds too early.
        $age = 'MIN(COALESCE(price_checked_at, updated_at))';
        $ids = Product::where('engine', 'home_depot')
            ->groupBy('product_id')
            ->havingRaw("{$age} < ?", [now()->subDays(6)->startOfDay()])
            ->orderByRaw("{$age}, product_id")
            ->pluck('product_id');
        if ($limit > 0) {
            $ids = $ids->take($limit);
        }

        // The account lookup is free. One price check costs one search.
        $account = $this->serpApi('account.json');
        if (! $account || ! isset($account->json()['total_searches_left'])) {
            return $this->abort('Could not read the SerpApi account; no prices were checked.');
        }
        $budget = max(0, $account->json()['total_searches_left'] - (int) $this->option('reserve'));
        $skipped = max(0, $ids->count() - $budget);
        $ids = $ids->take($budget);

        $changed = $same = $unavailable = $failed = $failedInARow = 0;

        foreach ($ids as $id) {
            $response = $this->serpApi('search.json', ['engine' => 'home_depot_product', 'product_id' => $id]);
            $status = $response ? $response->status() : 0;
            if ($status === 401 || $status === 429) {
                return $this->abort("SerpApi refused the request (HTTP {$status}); stopped after {$changed} price change(s).");
            }

            $body = $response && $response->successful() ? $response->json() : null;
            $price = $body['product_results']['price'] ?? null;
            $gone = stripos($body['error'] ?? '', "hasn't returned any results") !== false;
            $rows = Product::where('engine', 'home_depot')->where('product_id', $id);

            if (is_numeric($price) && $price > 0) {
                $failedInARow = 0;
                $old = (float) (clone $rows)->value('price');
                if (abs($old - $price) >= 0.005) {
                    $changed++;
                    $this->line("{$id}: {$old} -> {$price}");
                    Log::info("Home Depot price changed for product {$id}: {$old} -> {$price}");
                } else {
                    $same++;
                }
                if (! $dryRun) {
                    $rows->update(['price' => $price, 'price_checked_at' => now()]);
                }
            } elseif ($gone || isset($body['product_results'])) {
                // Delisted or no price shown: keep the last known price rather than writing 0.
                $failedInARow = 0;
                $unavailable++;
                if (! $dryRun) {
                    $rows->update(['price_checked_at' => now()]);
                }
            } else {
                $failed++;
                if (++$failedInARow >= 5) {
                    return $this->abort("5 lookups failed in a row (last HTTP {$status}); stopped.");
                }
            }
        }

        $summary = "Home Depot price sync: {$changed} changed, {$same} unchanged, {$unavailable} without a price, "
            ."{$failed} failed, {$skipped} skipped to keep the SerpApi reserve.".($dryRun ? ' (dry run, nothing saved)' : '');
        $this->info($summary);
        Log::log($failed || $skipped ? 'warning' : 'info', $summary);

        return $failed ? 1 : 0;
    }

    private function serpApi($path, array $query = [])
    {
        try {
            return Http::timeout(60)->get("https://serpapi.com/{$path}", $query + ['api_key' => ProductService::SERPAPI_KEY]);
        } catch (\Exception $e) {
            // The exception message contains the URL with the API key, so it is not logged.
            return null;
        }
    }

    private function abort($message)
    {
        $this->error($message);
        Log::error('Home Depot price sync: '.$message);

        return 1;
    }
}
