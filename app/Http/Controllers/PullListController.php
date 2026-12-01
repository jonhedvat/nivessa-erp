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

        $cols = ['p.id', 'p.sku', 'p.image'];
        foreach (['condition', 'sleeve_condition'] as $c) {
            if (Schema::hasColumn('products', $c)) $cols[] = 'p.' . $c;
        }
        $products = DB::table('products as p')
            ->where('p.business_id', $business_id)
            ->whereIn('p.sku', $skus)
            ->select($cols)
            ->get()->keyBy('sku');

        $ids = $products->pluck('id')->all();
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

        $state = $this->loadState($slug);
        $rows = [];
        $tot = ['client' => 0, 'ours' => 0, 'cost' => 0, 'pulled' => 0];
        foreach ($spec['rows'] as $r) {
            $sku = (string) $r['sku'];
            $p = $products[$sku] ?? null;
            $pr = $p ? ($prices[$p->id] ?? null) : null;
            $img = $r['image'] ?? null;
            if (!$img && $p && $p->image) $img = asset('/uploads/img/' . rawurlencode($p->image));
            $st = $state[$sku] ?? [];
            $grade = $p ? trim(implode(' / ', array_filter([
                ($p->condition ?? null) ? 'Record ' . $p->condition : null,
                ($p->sleeve_condition ?? null) ? 'Sleeve ' . $p->sleeve_condition : null,
            ]))) : '';
            $row = [
                'sku' => $sku,
                'product_id' => $p->id ?? null,
                'artist' => $r['artist'] ?? '',
                'title' => $r['title'] ?? '',
                'where' => $r['where'] ?? '',
                'section' => $r['section'] ?? '',
                'image' => $img,
                'grade' => $grade,
                'client_price' => (float) ($r['client_price'] ?? 0),
                'our_price' => $pr ? (float) $pr->price : null,
                'cost' => $pr ? (float) $pr->cost : null,
                'in_stock' => $p ? implode(', ', $stock[$p->id] ?? []) : '',
                'pulled' => !empty($st['pulled']),
                'note' => (string) ($st['note'] ?? ''),
                'by' => (string) ($st['by'] ?? ''),
                'at' => (string) ($st['at'] ?? ''),
            ];
            $tot['client'] += $row['client_price'];
            $tot['ours'] += $row['our_price'] ?? 0;
            $tot['cost'] += $row['cost'] ?? 0;
            $tot['pulled'] += $row['pulled'] ? 1 : 0;
            $rows[] = $row;
        }

        return view('pull_lists.show', [
            'spec' => $spec,
            'rows' => $rows,
            'tot' => $tot,
            'canSeeCost' => auth()->user()->can('view_purchase_price'),
        ]);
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
        if ($request->has('pulled')) $cur['pulled'] = (bool) $request->boolean('pulled');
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
