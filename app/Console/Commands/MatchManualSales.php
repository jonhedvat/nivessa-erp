<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * READ-ONLY (Sarah 2026-12-07): manual POS lines (typed-in name, no product)
 * that look like a real product we have — near-identical artist + title, same
 * category, price within $1. The "stock here" column shows whether that product
 * still shows on-hand at the store that sold it: those are probably already
 * gone from the shelf but still listed (and for sale online).
 *
 * Report is read-only. The APPLY step (dry run unless --commit) lowers stock
 * at the selling store for CLEAR matches only (score >= 90, 5+ points ahead
 * of the runner-up) whose product still shows stock there, by the units sold,
 * capped at what's on hand. Skips bulk items (> --max-on-hand at the store).
 * Each sale line is applied once (storage/app/manual-sale-match-applied.json).
 * --commit writes an undo snapshot (/admin/admin-action-history) and pushes
 * the products to nivessa.com so they come off the site. Sale lines stay
 * unlinked (product_id untouched).
 *
 *   php artisan sales:match-manual --days=90
 *   php artisan sales:match-manual --days=90 --commit
 */
class MatchManualSales extends Command
{
    protected $signature = 'sales:match-manual
                            {--days=90 : Look back this many days}
                            {--business=1 : business_id}
                            {--tol=1 : Price tolerance in dollars}
                            {--min=80 : Minimum match score (0-100) to list}
                            {--any-category : Do not require the same category}
                            {--max-on-hand=10 : Apply: skip products with more than this many on hand at the store (bulk items like candy)}
                            {--exclude= : Apply: comma-separated product ids to leave alone}
                            {--link-sealed : Apply: also link clear SEALED matches to the product (sale counts as that product for ordering)}
                            {--commit : Apply: lower stock for clear matches (default: dry run of the apply step)}';

    protected $description = 'READ-ONLY: manual sale lines that match a real product by artist/title + price.';

    private const STOP = ['the', 'and', 'of', 'a', 'an', 'in', 'on', 'to', 'for', 'lp', 'cd', 'vinyl', 'used', 'sealed', 'new', 'record', 'records', 'album', 'cassette', 'tape', 'dvd', 'vhs', 'vol', 'edition', 'deluxe', 'remastered'];

    private $poolCache = [];

    public function handle()
    {
        $biz = (int) $this->option('business');
        $days = max(1, (int) $this->option('days'));
        $tol = (float) $this->option('tol');
        $min = (float) $this->option('min');
        $anyCat = (bool) $this->option('any-category');
        $since = now()->subDays($days)->startOfDay();

        $locs = DB::table('business_locations')->pluck('name', 'id');
        $cats = DB::table('categories')->pluck('name', 'id');
        $users = DB::table('users')->select('id', DB::raw("TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) as n"))->pluck('n', 'id');
        $hasArtistCol = Schema::hasColumn('transaction_sell_lines', 'product_artist');
        $prodDeleted = Schema::hasColumn('products', 'deleted_at');

        $lines = DB::table('transaction_sell_lines as l')
            ->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $biz)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.transaction_date', '>=', $since->toDateTimeString())
            ->where(function ($w) { $w->whereNull('l.product_id')->orWhere('l.product_id', 0); })
            ->whereNotNull('l.product_name')->where('l.product_name', '<>', '')
            ->whereRaw('(l.quantity - COALESCE(l.quantity_returned, 0)) > 0')
            ->where('l.unit_price_inc_tax', '>', 0)
            ->orderBy('t.transaction_date')
            ->get([
                'l.id', 't.id as tid', 't.invoice_no', 't.transaction_date', 't.location_id', 't.created_by',
                'l.product_name', $hasArtistCol ? 'l.product_artist' : DB::raw("'' as product_artist"),
                'l.category_id', 'l.unit_price_inc_tax as price',
                DB::raw('(l.quantity - COALESCE(l.quantity_returned, 0)) as qty'),
            ]);

        $scanned = 0; $skippedFee = 0; $noToken = 0;
        $hits = [];
        foreach ($lines as $ln) {
            $name = trim((string) $ln->product_name);
            $artist = trim((string) $ln->product_artist);
            if ($this->isFeeLine($name)) { $skippedFee++; continue; }
            $scanned++;

            $lineText = $this->norm($artist . ' ' . $name);
            $tokens = $this->sigTokens($lineText);
            if (!$tokens) { $noToken++; continue; }
            usort($tokens, function ($a, $b) { return strlen($b) <=> strlen($a); });
            $needle = $tokens[0];

            $price = (float) $ln->price;
            $catId = ($anyCat || empty($ln->category_id)) ? 0 : (int) $ln->category_id;
            $pool = $this->pool($biz, $needle, $catId, $prodDeleted);

            $scored = []; $byId = [];
            foreach ($pool as $p) {
                if (abs((float) $p->price - $price) > $tol + 0.001) continue;
                if ($p->created_at && $p->created_at > $ln->transaction_date) continue;
                $prodText = $this->norm(($p->artist ?? '') . ' ' . $p->name);
                // Every significant word the cashier typed must be in the product.
                $prodTokens = array_flip(explode(' ', $prodText));
                $missing = 0;
                foreach ($tokens as $tk) { if (!isset($prodTokens[$tk])) $missing++; }
                if ($missing > 0) continue;
                similar_text($lineText, $prodText, $pct);
                if ($artist === '') {
                    similar_text($this->norm($name), $this->norm($p->name), $p2);
                    $pct = max($pct, $p2);
                }
                $scored[$p->product_id] = max($scored[$p->product_id] ?? 0, $pct);
                $byId[$p->product_id] = $p;
            }
            if (!$scored) continue;
            arsort($scored);
            $ids = array_keys($scored);
            $best = $scored[$ids[0]];
            if ($best < $min) continue;
            $runnerUp = isset($ids[1]) ? $scored[$ids[1]] : 0;
            $hits[] = ['line' => $ln, 'p' => $byId[$ids[0]], 'score' => $best, 'others' => count($ids) - 1, 'gap' => $best - $runnerUp];
        }

        // Stock for every matched product: at the selling store + everywhere.
        $pids = array_values(array_unique(array_map(function ($h) { return (int) $h['p']->product_id; }, $hits)));
        $stock = [];
        foreach (array_chunk($pids, 500) as $chunk) {
            foreach (DB::table('variation_location_details')->whereIn('product_id', $chunk)
                ->groupBy('product_id', 'location_id')
                ->get(['product_id', 'location_id', DB::raw('SUM(qty_available) as q')]) as $r) {
                $stock[$r->product_id][$r->location_id] = (float) $r->q;
            }
        }
        $timesMatched = [];
        foreach ($hits as $h) { $timesMatched[$h['p']->product_id] = ($timesMatched[$h['p']->product_id] ?? 0) + (float) $h['line']->qty; }

        $phantom = 0; $phantomUnits = 0; $phantomValue = 0.0;
        $this->line("MANUAL SALE ↔ PRODUCT MATCH (read-only) — last {$days} days since {$since->toDateString()}, price ±\${$tol}, score ≥ {$min}" . ($anyCat ? ', any category' : ', same category'));
        $this->line('ROW|score|clear|sale_date|store|cashier|invoice|line_id|typed (artist / title)|line_cat|price|qty|product_id|product (artist / name)|product_cat|product_price|stock_at_store|stock_total|other_candidates|manual_units_on_this_product');
        usort($hits, function ($a, $b) { return $b['score'] <=> $a['score'] ?: strcmp($b['line']->transaction_date, $a['line']->transaction_date); });
        foreach ($hits as $h) {
            $ln = $h['line']; $p = $h['p'];
            $here = $stock[$p->product_id][$ln->location_id] ?? 0.0;
            $total = array_sum($stock[$p->product_id] ?? []);
            $clear = ($h['score'] >= 90 && $h['gap'] >= 5) ? 'yes' : 'check';
            if ($here > 0) { $phantom++; $phantomUnits += min($here, (float) $ln->qty); $phantomValue += min($here, (float) $ln->qty) * (float) $p->price; }
            $this->line(implode('|', array_map(function ($v) { return str_replace(["|", "\n", "\r"], ['/', ' ', ' '], (string) $v); }, [
                'ROW', round($h['score']), $clear, substr($ln->transaction_date, 0, 16), $locs[$ln->location_id] ?? $ln->location_id,
                $users[$ln->created_by] ?? $ln->created_by, $ln->invoice_no, $ln->id,
                trim(($ln->product_artist ? $ln->product_artist . ' / ' : '') . $ln->product_name),
                $cats[$ln->category_id] ?? '', number_format((float) $ln->price, 2), (float) $ln->qty,
                $p->product_id, trim(($p->artist ? $p->artist . ' / ' : '') . $p->name), $cats[$p->category_id] ?? '',
                number_format((float) $p->price, 2), $here, $total, $h['others'], $timesMatched[$p->product_id],
            ])));
        }

        $this->line(str_repeat('-', 72));
        $this->line("Manual lines in window:        {$lines->count()}");
        $this->line("  fee/credit/bag lines skipped: {$skippedFee}");
        $this->line("  no usable words:              {$noToken}");
        $this->line("  scanned:                      {$scanned}");
        $this->line('Matched to a product:          ' . count($hits) . ' (' . count(array_filter($hits, function ($h) { return $h['score'] >= 90 && $h['gap'] >= 5; })) . ' clear)');
        $this->line("  product still shows stock at the store that sold it: {$phantom} lines, ~{$phantomUnits} units, ~\$" . number_format($phantomValue, 2) . ' at list price');
        $this->info('Report above is read-only.');
        $this->applyStep($hits, $stock, $locs, $cats, (float) $this->option('max-on-hand'), (bool) $this->option('commit'), $biz, (bool) $this->option('link-sealed'));
        return 0;
    }

    private const APPLIED_FILE = 'manual-sale-match-applied.json';

    private function applyStep(array $hits, array $stock, $locs, $cats, float $maxOnHand, bool $commit, int $biz, bool $linkSealed = false): void
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $done = $disk->exists(self::APPLIED_FILE) ? array_flip(array_map('intval', json_decode($disk->get(self::APPLIED_FILE), true) ?: [])) : [];

        // Group clear, not-yet-applied lines by product + store.
        $groups = []; $alreadyDone = 0; $bulk = []; $links = [];
        $exclude = array_flip(array_filter(array_map('intval', explode(',', (string) $this->option('exclude')))));
        foreach ($hits as $h) {
            if (!($h['score'] >= 90 && $h['gap'] >= 5)) continue;
            $ln = $h['line']; $p = $h['p'];
            if (isset($done[(int) $ln->id])) { $alreadyDone++; continue; }
            if (isset($exclude[(int) $p->product_id])) continue;
            $sealed = (bool) preg_match('/sealed|new (vinyl|cd|cassette)/i', (string) ($cats[$p->category_id] ?? ''));
            if ($sealed && $linkSealed) $links[(int) $ln->id] = ['line' => $ln, 'p' => $p];
            $here = $stock[$p->product_id][$ln->location_id] ?? 0.0;
            if ($here <= 0) continue;
            if ($here > $maxOnHand) { $bulk[$p->product_id . '@' . $ln->location_id] = trim(($p->artist ? $p->artist . ' / ' : '') . $p->name) . ' @ ' . ($locs[$ln->location_id] ?? $ln->location_id) . " ({$here} on hand)"; continue; }
            $k = $p->product_id . '@' . $ln->location_id;
            $g = $groups[$k] ?? ['p' => $p, 'loc' => (int) $ln->location_id, 'sold' => 0.0, 'line_ids' => [], 'sales' => []];
            $g['sold'] += (float) $ln->qty;
            $g['line_ids'][] = (int) $ln->id;
            $g['sales'][] = substr($ln->transaction_date, 0, 10) . ' inv ' . $ln->invoice_no . ' "' . trim(($ln->product_artist ? $ln->product_artist . ' / ' : '') . $ln->product_name) . '" $' . number_format((float) $ln->price, 2);
            $groups[$k] = $g;
        }

        // Pick the stock rows to lower (variation holding the most there first).
        $plan = [];
        foreach ($groups as $g) {
            $left = $g['sold'];
            $vlds = DB::table('variation_location_details')->where('product_id', $g['p']->product_id)->where('location_id', $g['loc'])
                ->where('qty_available', '>', 0)->orderByDesc('qty_available')->get(['id', 'qty_available']);
            $rows = [];
            foreach ($vlds as $v) {
                if ($left <= 0) break;
                $take = min($left, (float) $v->qty_available);
                $rows[] = ['vld_id' => (int) $v->id, 'old' => (float) $v->qty_available, 'new' => (float) $v->qty_available - $take];
                $left -= $take;
            }
            if ($rows) $plan[] = $g + ['rows' => $rows];
        }

        $this->line(str_repeat('=', 72));
        $this->line('APPLY STEP — ' . ($commit ? 'COMMIT (lowering stock)' : 'DRY RUN (nothing changed; re-run with commit to apply)'));
        $this->line('Clear matches only (score >= 90, 5+ ahead of runner-up), product still on hand at the selling store, <= ' . $maxOnHand . ' on hand there.');
        $units = 0.0;
        foreach ($plan as $g) {
            $old = array_sum(array_column($g['rows'], 'old')); $new = array_sum(array_column($g['rows'], 'new'));
            $units += $old - $new;
            $p = $g['p'];
            $this->line(sprintf('APPLY|%d|%s|%s|%s|%s|%s|%s', $p->product_id, str_replace('|', '/', trim(($p->artist ? $p->artist . ' / ' : '') . $p->name)),
                $cats[$p->category_id] ?? '', $locs[$g['loc']] ?? $g['loc'], $this->fmtQ($old) . ' -> ' . $this->fmtQ($new), number_format((float) $p->price, 2),
                str_replace('|', '/', implode(' ; ', $g['sales']))));
        }
        $this->line('Products: ' . count($plan) . ', units lowered: ' . $this->fmtQ($units) . ", lines already applied earlier: {$alreadyDone}");
        if ($linkSealed) {
            $this->line('SEALED sales to link to their product (count as a real sale of it for ordering): ' . count($links));
            foreach ($links as $lid => $l) {
                $this->line(sprintf('LINK|%d|%s|%s|%d|%s|%s', $lid, substr($l['line']->transaction_date, 0, 10), $locs[$l['line']->location_id] ?? '', $l['p']->product_id,
                    str_replace('|', '/', trim(($l['p']->artist ? $l['p']->artist . ' / ' : '') . $l['p']->name)), str_replace('|', '/', $l['line']->product_name)));
            }
        }
        if ($bulk) { $this->line('Skipped bulk items (too many on hand to be a phantom copy):'); foreach ($bulk as $b) $this->line('  ' . $b); }

        if (!$commit || (!$plan && !$links)) return;

        $snapshot = []; $touched = []; $newDone = []; $linked = [];
        DB::beginTransaction();
        try {
            foreach ($links as $lid => $l) {
                $vid = DB::table('variations')->where('product_id', $l['p']->product_id)->whereNull('deleted_at')->orderBy('id')->value('id');
                if (!$vid) continue;
                $orig = DB::table('transaction_sell_lines')->where('id', $lid)->first(['product_id', 'variation_id']);
                $n = DB::table('transaction_sell_lines')->where('id', $lid)
                    ->where(function ($w) { $w->whereNull('product_id')->orWhere('product_id', 0); })
                    ->update(['product_id' => (int) $l['p']->product_id, 'variation_id' => (int) $vid]);
                if ($n) $linked[] = ['line_id' => $lid, 'product_id' => (int) $l['p']->product_id, 'variation_id' => (int) $vid, 'old_product_id' => $orig->product_id, 'old_variation_id' => $orig->variation_id];
            }
            foreach ($plan as $g) {
                foreach ($g['rows'] as $i => $r) {
                    $n = DB::table('variation_location_details')->where('id', $r['vld_id'])->whereRaw('ABS(qty_available - ?) < 0.001', [$r['old']])
                        ->update(['qty_available' => $r['new'], 'updated_at' => now()]);
                    if (!$n) continue; // changed since we read it — leave it alone
                    $snapshot[] = $r + ['product_id' => (int) $g['p']->product_id, 'location_id' => $g['loc'], 'line_ids' => $i === 0 ? $g['line_ids'] : []];
                    $touched[(int) $g['p']->product_id] = true;
                }
                foreach ($g['line_ids'] as $lid) $newDone[] = $lid;
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Failed, nothing changed: ' . $e->getMessage());
            return;
        }

        $disk->put(self::APPLIED_FILE, json_encode(array_values(array_unique(array_merge(array_keys($done), $newDone)))));
        $key = 'manual-sale-match-' . now()->format('Y-m-d_His');
        $disk->put("admin-snapshots/{$key}.json", json_encode([
            'timestamp' => now()->toDateTimeString(), 'action' => 'manual-sale-match', 'business_id' => $biz,
            'direction' => count($touched) . ' product(s) sold as manual items → stock lowered' . ($linked ? ', ' . count($linked) . ' sealed sale(s) linked' : ''), 'rows' => $snapshot, 'links' => $linked,
        ], JSON_PRETTY_PRINT));
        if ($touched && Schema::hasTable('product_stock_cache')) DB::table('product_stock_cache')->whereIn('product_id', array_keys($touched))->delete();
        try {
            $n = new \App\Services\NivessaStockNotifier();
            foreach (array_chunk(array_keys($touched), 100) as $chunk) $n->push($chunk);
            $this->line('Pushed ' . count($touched) . ' product(s) to nivessa.com.');
        } catch (\Throwable $e) {
            $this->error('Website push failed (nightly sync will catch up): ' . $e->getMessage());
        }
        $this->info('COMMIT complete — lowered stock on ' . count($touched) . ' product(s), linked ' . count($linked) . " sealed sale line(s). Snapshot {$key}; undo at /admin/admin-action-history.");
    }

    private function fmtQ($n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }

    private function pool(int $biz, string $needle, int $catId, bool $prodDeleted)
    {
        $key = $needle . '|' . $catId;
        if (isset($this->poolCache[$key])) return $this->poolCache[$key];
        $q = DB::table('products as p')
            ->join('variations as v', 'v.product_id', '=', 'p.id')
            ->where('p.business_id', $biz)->whereNull('v.deleted_at')
            ->whereRaw("CONCAT(COALESCE(p.artist,''),' ',p.name) LIKE ?", ['%' . $needle . '%']);
        if ($prodDeleted) $q->whereNull('p.deleted_at');
        if ($catId) $q->where('p.category_id', $catId);
        $rows = $q->limit(800)->get(['p.id as product_id', 'p.name', 'p.artist', 'p.category_id', 'p.created_at', 'v.sell_price_inc_tax as price']);
        if (count($this->poolCache) > 5000) $this->poolCache = [];
        return $this->poolCache[$key] = $rows;
    }

    private function sigTokens(string $normText): array
    {
        $out = [];
        foreach (explode(' ', $normText) as $w) {
            if (strlen($w) < 2 || in_array($w, self::STOP, true)) continue;
            $out[$w] = true;
        }
        $out = array_keys($out);
        // Need at least one word of 3+ letters to search on.
        foreach ($out as $w) { if (strlen($w) >= 3) return $out; }
        return [];
    }

    private function isFeeLine(string $name): bool
    {
        return (bool) preg_match('/\b(bag fee|bag|store credit|gift\s?card|gratuity|tip|donation|rounding|deposit|layaway|shipping|postage|restocking|unrecorded item)\b/i', $name);
    }

    private function norm(string $s): string
    {
        $s = mb_strtolower($s);
        if (function_exists('iconv')) { $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s); if ($t !== false) $s = $t; }
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
