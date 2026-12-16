<?php

namespace App\Http\Controllers;

use App\Services\SellsOnlineCheck;
use Illuminate\Http\Request;

/**
 * Mass Add "Sells better online" warning (Jon 2026-12-15). The page sends the
 * rows headed to a store in batches in the background (never on Save) and
 * shows a note under the Discogs box for rows our stores don't sell but
 * Discogs does. Logic + thresholds: App\Services\SellsOnlineCheck. Read-only.
 */
class MassAddSellsOnlineController extends Controller
{
    public function check(Request $request)
    {
        if (!auth()->user() || !auth()->user()->can('product.create')) {
            return response()->json(['ok' => false, 'error' => 'Not allowed.'], 403);
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $items = [];
        foreach (array_slice((array) $request->input('items', []), 0, 300) as $it) {
            if (!is_array($it)) continue;
            $items[] = [
                'key' => mb_substr((string) ($it['key'] ?? ''), 0, 40),
                'artist' => mb_substr(trim((string) ($it['artist'] ?? '')), 0, 200),
                'category_id' => (int) ($it['category_id'] ?? 0),
                'location_ids' => array_map('intval', (array) ($it['location_ids'] ?? [])),
                'to_discogs' => !empty($it['to_discogs']),
                'product_id' => (int) ($it['product_id'] ?? 0),
            ];
        }
        try {
            $results = (new SellsOnlineCheck($business_id))->check($items);
        } catch (\Throwable $e) {
            \Log::warning('mass add sells-online check: ' . $e->getMessage());
            return response()->json(['ok' => false, 'results' => (object) []]);
        }
        // Only warnings go back; the page clears notes for everything else it sent.
        $warn = [];
        foreach ($results as $k => $r) {
            if (!empty($r['warn'])) $warn[$k] = $r;
        }
        return response()->json(['ok' => true, 'results' => (object) $warn]);
    }
}
