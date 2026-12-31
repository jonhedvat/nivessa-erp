<?php

namespace App\Services;

use App\CustomerWant;
use App\Http\Controllers\WebsiteAdmin\WishlistsController;
use Illuminate\Support\Facades\Cache;

/**
 * Wishlists from the last 2 weeks on Weekly Reorder (Sarah 2026-12-30): online
 * requests, hearted items and in-store wants, with what we have in stock and
 * which distributor titles to tick into the order. Read-only.
 *
 * Reading the distributor lists is slow, so it is cached and rebuilt with the
 * search-demand warmer in Console\Kernel; Refresh on the page rebuilds it.
 */
class WishlistDemandService
{
    const DAYS = 14;
    const CACHE_MINUTES = 1560; // 26h, so the morning rebuild always lands first
    const FORMATS = ['Vinyl' => 'lp', 'CD' => 'cd', 'Cassette' => 'cassette'];

    /** @var SearchDemandService */
    protected $demand;

    public function __construct(SearchDemandService $demand)
    {
        $this->demand = $demand;
    }

    public function get(int $business_id, bool $fresh = false): array
    {
        $key = 'wishlist_demand_v1_' . $business_id;
        $data = $fresh ? null : Cache::get($key);
        if (!$data) {
            $data = $this->build($business_id);
            // A failed website call shouldn't stick around all day.
            Cache::put($key, $data, now()->addMinutes($data['web_error'] ? 2 : self::CACHE_MINUTES));
        }
        return $this->demand->markOrdered($data, $business_id);
    }

    protected function build(int $business_id): array
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(120);

        $since = now()->subDays(self::DAYS);
        $resp = WebsiteBridge::erp('GET', '/wishlists', null, 30);
        $asks = array_merge(!empty($resp['success']) ? ($resp['rows'] ?? []) : [], $this->inStore($business_id, $since));

        $wants = []; // same artist + title + format = one line
        foreach ($asks as $r) {
            $at = strtotime((string) ($r['createdAt'] ?? '')) ?: 0;
            if ($at < $since->getTimestamp() || !in_array($r['status'] ?? '', ['open', 'notified'], true)) continue;
            $typed = trim((string) ($r['format'] ?? ''));
            $format = WishlistsController::websiteFormat($typed);
            // DVDs, shirts, posters... aren't on this order.
            if ($format === '' ? ($typed !== '' && !preg_match('/\b(any|either|both|music)\b/i', $typed)) : !isset(self::FORMATS[$format])) continue;
            $artist = WantStock::artistKey($r['artist'] ?? '') === '' ? '' : trim((string) $r['artist']);
            $title = trim((string) ($r['title'] ?? ''));
            $words = $this->demand->wantKey($artist, $title);
            if ($words === '') continue;

            $k = $words . '|' . $format;
            if (!isset($wants[$k])) {
                $wants[$k] = ['key' => $words, 'artist' => $artist, 'title' => $title, 'format' => $format, 'who' => [], 'asks' => [], 'last' => 0];
            }
            $who = mb_strtolower(trim((string) ($r['email'] ?? ''))) ?: $r['kind'] . ($r['contactId'] ?? $r['id'] ?? '');
            $wants[$k]['who'][$who] = true;
            $wants[$k]['last'] = max($wants[$k]['last'], $at);
            $wants[$k]['asks'][] = ['kind' => $r['kind'], 'store' => (string) ($r['store'] ?? ''), 'notes' => mb_substr(trim((string) ($r['notes'] ?? '')), 0, 160)];
        }

        $wants = array_values($wants);
        $stock = WantStock::forWants($business_id, $wants, function ($category) {
            return WishlistsController::websiteFormat($category);
        });
        $listings = $wants ? $this->demand->listingsFor($business_id, $wants) : [];
        $rows = [];
        foreach ($wants as $i => $w) {
            $rows[] = [
                'term' => 'w' . $i,
                'label' => WishlistsController::label($w),
                'format' => self::FORMATS[$w['format']] ?? '',
                'people' => count($w['who']),
                'asks' => $w['asks'],
                'last' => now()->setTimestamp($w['last'])->setTimezone('America/Los_Angeles')->format('Y-m-d'),
                'have' => (object) $stock[$i]['stores'],
                'listings' => $listings[$i],
            ];
        }
        usort($rows, function ($a, $b) {
            return [$b['people'], $b['last']] <=> [$a['people'], $a['last']];
        });
        return [
            'web_error' => empty($resp['success']) ? (string) ($resp['message'] ?? 'Could not load website wishlists.') : null,
            'rows' => $rows,
            'loaded_at' => now()->setTimezone('America/Los_Angeles')->format('M j, g:i A'),
        ];
    }

    /** Customer Wants staff took in store, in the website rows' shape. */
    protected function inStore(int $business_id, $since): array
    {
        return CustomerWant::with(['contact', 'location'])
            ->where('business_id', $business_id)
            ->where('status', 'active')
            ->where('created_at', '>=', $since->toDateTimeString())
            ->get()
            ->map(function ($w) {
                return [
                    'id' => $w->id, 'kind' => 'store', 'status' => 'open',
                    'contactId' => $w->contact_id, 'email' => $w->contact->email ?? '',
                    'artist' => (string) $w->artist, 'title' => (string) $w->title,
                    'format' => (string) $w->format, 'notes' => (string) $w->notes,
                    'store' => $w->location->name ?? '',
                    'createdAt' => $w->created_at ? $w->created_at->toIso8601String() : null,
                ];
            })->all();
    }
}
