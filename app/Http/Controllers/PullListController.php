<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pull lists for big customer orders (Sarah, 2026-12-01): the records to pull
 * for one order, with cover, grade, our price, the customer's price and our
 * cost, plus a Pulled checkbox and a note per record that staff fill in.
 *
 * The list itself is a JSON file in resources/pull-lists/{slug}.json (shipped
 * with the code). What staff tick and type is kept in
 * storage/app/pull-lists/{slug}-state.json. Nothing here changes stock,
 * products or sales.
 */
class PullListController extends Controller
{
    private function spec(string $slug): array
    {
        if (!preg_match('/^[a-z0-9-]{3,60}$/', $slug)) abort(404);
        $path = resource_path('pull-lists/' . $slug . '.json');
        if (!is_file($path)) abort(404);
        $spec = json_decode(file_get_contents($path), true);
        if (!is_array($spec) || empty($spec['rows'])) abort(404);
        return $spec;
    }

    private function statePath(string $slug): string
    {
        return storage_path('app/pull-lists/' . $slug . '-state.json');
    }

    private function loadState(string $slug): array
    {
        $p = $this->statePath($slug);
        if (!is_file($p)) return [];
        $s = json_decode(@file_get_contents($p), true);
        return is_array($s) ? $s : [];
    }

    public function show(string $slug)
    {
        $spec = $this->spec($slug);
        $business_id = request()->session()->get('user.business_id');
        $skus = array_values(array_unique(array_map(fn ($r) => (string) $r['sku'], $spec['rows'])));

        $cols = ['p.id', 'p.sku', 'p.image', 'p.name'];
        foreach (['condition', 'sleeve_condition', 'artist', 'bin_position', 'listing_location', 'sub_category_id'] as $c) {
            if (Schema::hasColumn('products', $c)) $cols[] = 'p.' . $c;
        }
        // The list's SKUs are the website's (POS-12345 / DISCOGS-...), so match
        // on the ERP product id first, then the Discogs listing id, then sku.
        $erpIds = array_values(array_filter(array_map(fn ($r) => (int) ($r['erp_id'] ?? 0), $spec['rows'])));
        $dlIds = array_values(array_filter(array_map(fn ($r) => (string) ($r['discogs_listing_id'] ?? ''), $spec['rows'])));
        $hasDl = Schema::hasColumn('products', 'discogs_listing_id');
        if ($hasDl) $cols[] = 'p.discogs_listing_id';
        $found = DB::table('products as p')
            ->where('p.business_id', $business_id)
            ->where(function ($q) use ($skus, $erpIds, $dlIds, $hasDl) {
                $q->whereIn('p.sku', $skus);
                if ($erpIds) $q->orWhereIn('p.id', $erpIds);
                if ($hasDl && $dlIds) $q->orWhereIn('p.discogs_listing_id', $dlIds);
            })
            ->select($cols)->get();
        $byId = $found->keyBy('id');
        $bySku = $found->keyBy('sku');
        $byDl = $hasDl ? $found->filter(fn ($p) => !empty($p->discogs_listing_id))->keyBy('discogs_listing_id') : collect();
        $products = [];
        foreach ($spec['rows'] as $r) {
            $sku = (string) $r['sku'];
            $p = (!empty($r['erp_id']) ? ($byId[(int) $r['erp_id']] ?? null) : null)
                ?? (!empty($r['discogs_listing_id']) ? ($byDl[(string) $r['discogs_listing_id']] ?? null) : null)
                ?? ($bySku[$sku] ?? null);
            if ($p) $products[$sku] = $p;
        }
        $products = collect($products);

        $ids = $products->pluck('id')->unique()->values()->all();
        $prices = $ids ? DB::table('variations')->whereIn('product_id', $ids)->whereNull('deleted_at')
            ->select('product_id', DB::raw('MAX(sell_price_inc_tax) as price'), DB::raw('MAX(default_purchase_price) as cost'))
            ->groupBy('product_id')->get()->keyBy('product_id') : collect();
        $locNames = DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id');
        $stockRows = $ids ? DB::table('variation_location_details')->whereIn('product_id', $ids)
            ->select('product_id', 'location_id', DB::raw('SUM(qty_available) as qty'))
            ->groupBy('product_id', 'location_id')->get() : collect();
        $stock = [];
        foreach ($stockRows as $s) {
            if ((float) $s->qty <= 0) continue;
            $stock[$s->product_id][] = ($locNames[$s->location_id] ?? 'Store') . ' ' . (int) $s->qty;
        }

        // Store per product from live stock (location names hold Hollywood / Pico).
        $storeOf = [];
        foreach ($stockRows as $s) {
            if ((float) $s->qty <= 0) continue;
            $n = strtolower((string) ($locNames[$s->location_id] ?? ''));
            $k = strpos($n, 'pico') !== false ? 'pico' : 'hollywood';
            if (($storeOf[$s->product_id] ?? '') !== 'hollywood') $storeOf[$s->product_id] = $k;
        }
        $subIds = $products->pluck('sub_category_id')->filter()->unique()->values()->all();
        $subNames = $subIds ? DB::table('categories')->whereIn('id', $subIds)->pluck('name', 'id') : collect();

        $state = $this->loadState($slug);
        $rows = [];
        $tot = ['client' => 0, 'ours' => 0, 'cost' => 0, 'picked' => 0, 'cant_find' => 0];
        foreach ($spec['rows'] as $r) {
            $sku = (string) $r['sku'];
            $p = $products[$sku] ?? null;
            $pr = $p ? ($prices[$p->id] ?? null) : null;
            $img = ($p && $p->image) ? asset('/uploads/img/' . rawurlencode($p->image)) : ($r['image'] ?? null);
            $web = (!$p && strpos($sku, 'DISCOGS-') === 0) ? $this->website($sku) : null;
            if ($p) {
                $store = $storeOf[$p->id] ?? null;
                $where = $store === 'hollywood' ? 'Hollywood' : ($store === 'pico' ? 'Pico (bring to Hollywood)' : 'Sold or not in stock: needs a replacement');
                $bin = trim((string) (($p->bin_position ?? '') ?: ($p->listing_location ?? '')));
                // ERP has no bin for some warehouse records: keep the bin from the list.
                if ($bin === '' && preg_match('/^Bin\s+(.+)$/i', (string) ($r['section'] ?? ''), $bm)) $bin = trim($bm[1]);
                $section = $bin !== '' ? $bin : (string) ($subNames[$p->sub_category_id ?? 0] ?? ($r['section'] ?? ''));
                // Warehouse bins (FL##, Pico## are all at Hollywood) get their own group.
                if ($store === 'hollywood' && preg_match('/^(FL|PICO|HWA?)\s*\d/i', $bin)) $where = 'Hollywood Warehouse';
            } elseif ($web) {
                $inStock = (int) ($web['quantity'] ?? 0) > 0;
                $where = $inStock ? 'Hollywood Warehouse (Discogs)' : 'Sold or not in stock: needs a replacement';
                $section = trim((string) ($web['discogsLocation'] ?? '')) ?: ($r['section'] ?? '');
                if (!$img && !empty($web['image'])) $img = $web['image'];
            } else {
                $where = 'Sold or not in stock: needs a replacement';
                $section = $r['section'] ?? '';
            }
            $st = $state[$sku] ?? [];
            $grade = $p ? trim(implode(' / ', array_filter([
                ($p->condition ?? null) ? 'Record ' . $p->condition : null,
                ($p->sleeve_condition ?? null) ? 'Sleeve ' . $p->sleeve_condition : null,
            ]))) : '';
            $row = [
                'sku' => $sku,
                'product_id' => $p->id ?? null,
                'artist' => ($p && !empty($p->artist)) ? $p->artist : ($r['artist'] ?? ''),
                'title' => ($p && !empty($p->name)) ? $p->name : ($r['title'] ?? ''),
                'where' => $where,
                'section' => $section,
                'image' => $img,
                'grade' => $grade,
                'client_price' => (float) ($r['client_price'] ?? 0),
                'our_price' => $pr ? (float) $pr->price : ($web && isset($web['price']) ? (float) $web['price'] : null),
                'replaces' => (string) ($r['replaces'] ?? ''),
                'cost' => $pr ? (float) $pr->cost : null,
                'in_stock' => $p ? implode(', ', $stock[$p->id] ?? []) : (($web && (int) ($web['quantity'] ?? 0) > 0) ? 'Discogs warehouse ' . (int) $web['quantity'] : ''),
                'status' => in_array($st['status'] ?? '', ['picked', 'cant_find'], true) ? $st['status'] : (!empty($st['pulled']) ? 'picked' : ''),
                'note' => (string) ($st['note'] ?? ''),
                'by' => (string) ($st['by'] ?? ''),
                'at' => (string) ($st['at'] ?? ''),
            ];
            $tot['client'] += $row['client_price'];
            $tot['ours'] += $row['our_price'] ?? 0;
            $tot['cost'] += $row['cost'] ?? 0;
            if ($row['status'] !== '') $tot[$row['status']]++;
            $rows[] = $row;
        }

        $order = ['Hollywood Warehouse' => 0, 'Hollywood Warehouse (Discogs)' => 1, 'Hollywood' => 2, 'Pico (bring to Hollywood)' => 3];
        // Within each store, walk the bins in order (FL62, FL65, FL338A...), then artist. Sarah 12/1/26.
        usort($rows, function ($a, $b) use ($order) {
            return (($order[$a['where']] ?? 9) <=> ($order[$b['where']] ?? 9))
                ?: strnatcasecmp(str_replace(' ', '', $a['section']), str_replace(' ', '', $b['section']))
                ?: strcasecmp($a['artist'], $b['artist']);
        });

        return view('pull_lists.show', [
            'spec' => $spec,
            'rows' => $rows,
            'tot' => $tot,
            'canSeeCost' => auth()->user()->can('view_purchase_price'),
            // Money totals are for the owners only (Sarah 8, Jon 1), Sarah 12/1/26.
            'isOwner' => in_array((int) auth()->id(), [1, 8], true),
        ]);
    }

    /** Live website product (Discogs warehouse listings aren't ERP products). Cached 5 minutes. */
    private function website(string $sku): ?array
    {
        return \Cache::remember('pull-list-web:' . $sku, 300, function () use ($sku) {
            $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]]);
            $raw = @file_get_contents('https://nivessa.com/api/v1/product/single/' . rawurlencode($sku), false, $ctx);
            $d = $raw ? json_decode($raw, true) : null;
            return is_array($d['data'] ?? null) ? $d['data'] : null;
        });
    }

    public function save(Request $request, string $slug)
    {
        $spec = $this->spec($slug);
        $sku = (string) $request->input('sku');
        $valid = array_map(fn ($r) => (string) $r['sku'], $spec['rows']);
        if (!in_array($sku, $valid, true)) return response()->json(['ok' => false, 'msg' => 'Not on this list.'], 422);

        $path = $this->statePath($slug);
        if (!is_dir(dirname($path))) @mkdir(dirname($path), 0775, true);
        $fh = fopen($path, 'c+');
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $state = json_decode($raw ?: '[]', true) ?: [];
        $cur = $state[$sku] ?? [];
        if ($request->has('status')) {
            $stv = (string) $request->input('status');
            $cur['status'] = in_array($stv, ['picked', 'cant_find'], true) ? $stv : '';
            unset($cur['pulled']);
        }
        if ($request->has('note')) $cur['note'] = mb_substr(trim((string) $request->input('note')), 0, 500);
        $u = auth()->user();
        $cur['by'] = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
        $cur['at'] = now()->timezone('America/Los_Angeles')->format('m/d/y g:ia');
        $state[$sku] = $cur;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($state, JSON_PRETTY_PRINT));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return response()->json(['ok' => true, 'by' => $cur['by'], 'at' => $cur['at']]);
    }
}
