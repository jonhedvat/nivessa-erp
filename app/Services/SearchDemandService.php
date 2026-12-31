<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "What people asked for" on Order for this Week (Sarah 2026-12-21).
 *
 * Joins two want-lists for the last 30 or 60 days:
 *   - nivessa.com searches (the website's search log)
 *   - /pos/create searches that found nothing (pos_search_misses)
 * then checks each one against music stock (vinyl / CD / cassette) per store,
 * last year's sales, and the distributor price lists, so whoever is ordering
 * can see what was asked for that we can't sell and tick it.
 *
 * Read-only. Everything is computed in one pass over products and one over the
 * distributor listings. That is slow, so the search-demand warmer in
 * Console\Kernel rebuilds it before opening and mid-afternoon; Refresh on the
 * page rebuilds it on demand.
 */
class SearchDemandService
{
    const CACHE_MINUTES = 1560; // 26h, so the morning rebuild always lands first
    const MAX_WEB_QUERIES = 5000;
    const MAX_LISTINGS = 8; // per format

    /** Format / filler words that say nothing about which title was wanted (as words() returns them: doubled letters once). */
    const SKIP_WORDS = ['the', 'a', 'an', 'and', 'of', 'vinyl', 'vinyls', 'record', 'records', 'lp', 'lps', 'cd', 'cds',
        'album', 'albums', 'casete', 'casetes', 'casette', 'casettes', 'tape', 'tapes', 'sealed', 'used', 'new', 'rsd', 'music', 'on', 'in', 'for'];

    /** A search with one of these words isn't asking for vinyl, CDs or tapes. */
    const NON_MUSIC = '/\b(dvds?|vhs|blu ?ray|posters?|t ?shirts?|shirts?|hoodies?|hats?|magazines?|books?|comics?|manga|toys?|funko|pokemon|digimon|yugioh|cards?|video ?games?|playstation|xbox|nintendo|turntables?|record players?|cd players?|speakers?|headphones|needles?|stylus|sleeves?|stickers?|pins?|keychains?|mugs?|playboy|jobs?|hours|sell|selling|appointment|shipping|refund|tickets?)\b/';

    /** Words that say which format they wanted. "record" and "tape" are left out: too many titles use them. */
    const FORMAT_WORDS = [
        'lp' => '/\b(vinyls?|\d?lps?)\b/i',
        'cd' => '/\b(cds?|compact discs?)\b/i',
        'cassette' => '/\b(cass?ett?es?|(?<!the )tapes?$)\b/i',
    ];

    /** @var InventoryCheckService */
    protected $ica;

    public function __construct(InventoryCheckService $ica)
    {
        $this->ica = $ica;
    }

    public function get(int $business_id, int $days, bool $fresh = false): array
    {
        $days = $days === 60 ? 60 : 30;
        $key = 'search_demand_v6_' . $business_id . '_' . $days;
        if (!$fresh && ($hit = Cache::get($key))) {
            return $this->markOrdered($hit, $business_id);
        }
        $data = $this->build($business_id, $days);
        // A failed website call shouldn't stick around for half an hour.
        Cache::put($key, $data, now()->addMinutes($data['web_error'] ? 2 : self::CACHE_MINUTES));
        return $this->markOrdered($data, $business_id);
    }

    /**
     * Put the order date on titles already ordered but not here yet, so nobody
     * orders them twice. Done on every load: the cached list can be hours old.
     */
    public function markOrdered(array $data, int $business_id): array
    {
        $on = [];
        try {
            $add = function ($code, $at) use (&$on) {
                foreach (preg_split('/[,\s;|]+/', (string) $code) as $tok) {
                    $u = strlen($tok) >= 10 && ctype_digit($tok) ? $this->ica->upcKey($tok) : '';
                    if ($u !== '') $on[$u] = max($on[$u] ?? '', substr((string) $at, 0, 10));
                }
            };
            // Weekly Reorder: marked as ordered in the last 3 weeks.
            $since = now()->subDays(21)->toDateTimeString();
            foreach (app(ReorderService::class)->loadState($business_id)['orders'] ?? [] as $o) {
                if (($o['at'] ?? '') < $since) continue;
                foreach ($o['lines'] ?? [] as $l) $add($l['upc'] ?? '', $o['at']);
            }
            // Distributor invoices in the ERP that haven't been received.
            $lines = DB::table('purchase_lines as pl')
                ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'purchase')
                ->whereIn('t.status', ['ordered', 'pending'])
                ->where('t.transaction_date', '>=', now()->subDays(45)->toDateTimeString())
                ->select('v.sub_sku', 't.transaction_date')
                ->get();
            foreach ($lines as $l) $add($l->sub_sku, $l->transaction_date);
        } catch (\Throwable $e) {
            \Log::warning('search demand: could not read open orders: ' . $e->getMessage());
        }
        foreach ($data['rows'] as &$row) {
            foreach ($row['listings'] as &$l) {
                $u = $l['upc'] !== '' ? $this->ica->upcKey($l['upc']) : '';
                $l['ordered'] = $u !== '' ? ($on[$u] ?? null) : null;
            }
            unset($l);
        }
        return $data;
    }

    protected function build(int $business_id, int $days): array
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(120);

        $ms = [];
        $t = microtime(true);
        $lap = function ($name) use (&$ms, &$t) {
            $ms[$name] = (int) round((microtime(true) - $t) * 1000);
            $t = microtime(true);
        };

        $asks = [];
        [$webError, $webAsOf] = $this->addWebsiteSearches($asks, $days);
        $this->addRegisterMisses($asks, $business_id, $days);
        $lap('searches');

        $byWord = [];    // lookup word => [ask key, ...]
        $byPrefix = [];  // last word => [ask key, ...] (half-typed searches)
        $byUpc = [];
        foreach ($asks as $k => &$a) {
            $a += ['stock' => [[], []], 'sealed' => [[], []], 'ids' => [[], []], 'ever' => false, 'exact' => false,
                'other' => false, 'last_known' => false, 'prefix' => false, 'listings' => [[], []], 'upc_name' => null, 'upc_format' => null];
            if ($a['upc'] !== '') {
                $byUpc[$a['upc']][] = $k;
                continue;
            }
            $long = $a['words'][0];
            foreach ($a['words'] as $w) {
                if (strlen($w) > strlen($long)) $long = $w;
            }
            $byWord[$long][] = $k;
            $last = end($a['words']);
            if (strlen($last) >= 4) $byPrefix[$last][] = $k;
        }
        unset($a);

        if ($asks) {
            // Distributors first: rebuilding that index lowers the memory limit.
            $this->matchDistributors($asks, $byWord, $byUpc, $business_id);
            @ini_set('memory_limit', '1024M');
            $lap('distributors');
            $this->matchProducts($asks, $byWord, $byPrefix, $byUpc, $business_id);
            $lap('products');
        }

        $locations = $this->locations($business_id);
        $rows = [];
        $sold = $asks ? $this->soldLastYear($business_id) : [];
        $lap('sold');
        $stores = array_keys(array_intersect($locations, ['Pico', 'Hollywood']));
        foreach ($asks as $a) {
            // The search is an artist's whole name: only that artist counts, so
            // "Drake" isn't covered by a Nick Drake record.
            $m = $a['exact'] ? 0 : 1;
            $stock = $a['stock'][$m];
            // Half-typed ("fleetw") and we do have what it was heading for.
            if (!$stock && $a['prefix'] && !$a['last_known'] && !$a['listings'][$m]) continue;
            // Sealed copies in both stores already: no filter would ever show it.
            if ($stores && !array_diff($stores, array_keys($a['sealed'][$m]))) continue;
            $listings = $this->tidyListings($a['listings'][$m]);
            $isMusic = (!$a['non_music'] || $a['exact']) && !($a['other'] && !$a['ever'] && !$listings);
            $soldQty = 0;
            $soldBy = [];
            foreach ($a['ids'][$m] as $id => $family) {
                $n = $sold[$id] ?? 0;
                $soldQty += $n;
                if ($n > 0) $soldBy[$family] = ($soldBy[$family] ?? 0) + $n;
            }
            $rows[] = [
                'term' => $a['upc_name'] ? $a['upc_name'] : $a['label'],
                'upc' => $a['upc'] !== '' ? $a['label'] : null,
                'web' => $a['web'],
                'pos' => $a['pos'],
                'pos_by' => $a['pos_by'],
                'last' => $a['last'] ? date('Y-m-d', $a['last']) : null,
                'stock' => (object) $stock,
                'sealed' => (object) $a['sealed'][$m],
                'music' => $isMusic,
                'carried' => $a['ever'],
                'sold' => (int) round($soldQty),
                'sold_by' => (object) array_map(function ($n) { return (int) round($n); }, $soldBy),
                // Format each search named, per list; a barcode is one exact format.
                'asked' => ['web' => (object) $a['asked']['web'], 'pos' => (object) $a['asked']['pos']],
                'upc_format' => $a['upc_format'],
                'listings' => $listings,
            ];
        }
        usort($rows, function ($x, $y) {
            return [$y['web'] + $y['pos'], $y['last']] <=> [$x['web'] + $x['pos'], $x['last']];
        });

        return [
            'days' => $days,
            'web_error' => $webError,
            'web_as_of' => $webAsOf,
            'locations' => $locations,
            'rows' => $rows,
            'ms' => $ms,
            'loaded_at' => now()->setTimezone('America/Los_Angeles')->format('M j, g:i A'),
        ];
    }

    // ── Wishlists (WishlistDemandService) ─────────────────────────────

    /** The words that identify a want, sorted, or '' when there are none. */
    public function wantKey(string $artist, string $title): string
    {
        // "(2LP/Deluxe)" and "[LP]" are how we list it, not what it's called.
        $clean = trim(preg_replace('/[(\[][^)\]]*[)\]]?/', ' ', $title));
        $noise = $this->words(implode(' ', WantStock::NOISE) . ' deluxe');
        $titleWords = array_diff($this->words($clean !== '' ? $clean : $title), $noise);
        $words = array_merge($this->words(preg_replace('/\s*\(\d+\)$/', '', $artist)), $titleWords);
        $words = array_values(array_diff(array_unique($words), self::SKIP_WORDS));
        sort($words, SORT_STRING);
        return implode(' ', $words);
    }

    /**
     * Distributor titles for each want: ['key' => wantKey(), 'title' =>].
     * With no title, only records by exactly that artist.
     */
    public function listingsFor(int $business_id, array $wants): array
    {
        $asks = [];
        $byWord = [];
        foreach ($wants as $w) {
            $k = $w['key'];
            if (isset($asks[$k])) continue;
            $words = explode(' ', $k);
            $asks[$k] = ['words' => $words, 'exact' => false, 'upc_format' => null, 'upc_name' => null, 'listings' => [[], []]];
            $long = $words[0];
            foreach ($words as $x) {
                if (strlen($x) > strlen($long)) $long = $x;
            }
            $byWord[$long][] = $k;
        }
        $this->matchDistributors($asks, $byWord, [], $business_id);
        return array_map(function ($w) use ($asks) {
            return $this->tidyListings($asks[$w['key']]['listings'][$w['title'] === '' ? 0 : 1]);
        }, $wants);
    }

    // ── The two want-lists ────────────────────────────────────────────

    /**
     * When the website doesn't answer, the last list that loaded is used.
     *
     * @return array [why today's list is missing or null, date of the older list used instead or null]
     */
    protected function addWebsiteSearches(array &$asks, int $days): array
    {
        $lastKey = 'search_demand_web_' . $days;
        $resp = WebsiteBridge::admin('GET', '/search-log/top-queries?' . http_build_query([
            'page' => 1,
            'limit' => self::MAX_WEB_QUERIES,
            'startDate' => now()->subDays($days)->format('Y-m-d'),
        ]), null, 45);
        if (empty($resp['success']) || !isset($resp['data']) || !is_array($resp['data'])) {
            $error = (string) ($resp['message'] ?? 'Could not load website searches.');
            \Log::warning('search demand: website searches did not load: ' . $error);
            $last = Cache::get($lastKey);
            $searches = $last['searches'] ?? [];
            $asOf = $last['at'] ?? null;
        } else {
            $error = $asOf = null;
            $searches = array_map(function ($q) {
                return [(string) ($q['_id'] ?? ''), (int) ($q['count'] ?? 0), strtotime((string) ($q['latestSearch'] ?? '')) ?: 0];
            }, $resp['data']);
            Cache::put($lastKey, [
                'at' => now()->setTimezone('America/Los_Angeles')->format('M j, g:i A'),
                'searches' => $searches,
            ], now()->addDays(7));
        }
        foreach ($searches as [$text, $count, $latest]) {
            $this->addAsk($asks, $text, 'web', $count, $latest);
        }
        return [$error, $asOf];
    }

    protected function addRegisterMisses(array &$asks, int $business_id, int $days): void
    {
        if (!Schema::hasTable('pos_search_misses')) return;
        $rows = DB::table('pos_search_misses')
            ->where('business_id', $business_id)
            ->where('created_at', '>=', now()->subDays($days)->startOfDay())
            ->groupBy('term', 'location_id')
            ->selectRaw('term, location_id, COUNT(*) as hits, MAX(created_at) as last_at')
            ->get();
        foreach ($rows as $r) {
            $this->addAsk($asks, (string) $r->term, 'pos', (int) $r->hits, strtotime((string) $r->last_at) ?: 0, (int) $r->location_id);
        }
    }

    protected function addAsk(array &$asks, string $text, string $source, int $count, int $last, int $locationId = 0): void
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || $count < 1) return;
        // Emails, links and questions typed to the chatbot aren't titles.
        if (preg_match('/@|https?:|www\.|\?/i', $text)) return;

        $upc = '';
        $words = [];
        $digits = preg_replace('/[\s\-]+/', '', $text);
        if (ctype_digit($digits) && strlen($digits) >= 5) {
            // 11-14 digits is a barcode. 5-10 is an item number or a phone number.
            if (strlen($digits) < 11 || strlen($digits) > 14) return;
            $upc = $this->ica->upcKey($digits);
            if ($upc === '') return;
            $key = '#' . $upc;
            $text = $digits;
        } else {
            $words = array_values(array_diff(array_unique($this->words($text)), self::SKIP_WORDS));
            // Nothing left ("vinyl"), one stray letter, or a whole sentence.
            if (!$words || strlen(implode('', $words)) < 3 || count($words) > 8) return;
            $sorted = $words;
            sort($sorted, SORT_STRING);
            $key = implode(' ', $sorted);
        }

        if (!isset($asks[$key])) {
            $asks[$key] = ['label' => mb_substr($text, 0, 80), 'words' => $words, 'upc' => $upc, 'web' => 0, 'pos' => 0,
                'pos_by' => [], 'last' => 0, 'top' => 0,
                'asked' => ['web' => [], 'pos' => []],
                'non_music' => (bool) preg_match(self::NON_MUSIC, strtolower(preg_replace('/[^a-zA-Z0-9]+/', ' ', $text)))];
        }
        // Show the spelling most people used.
        if ($count > $asks[$key]['top']) {
            $asks[$key]['top'] = $count;
            $asks[$key]['label'] = mb_substr($text, 0, 80);
        }
        $asks[$key][$source] += $count;
        if ($upc === '') {
            $named = array_keys(array_filter(self::FORMAT_WORDS, function ($re) use ($text) { return preg_match($re, $text); }));
            // "vinyl or cd" doesn't settle it.
            if (count($named) === 1) {
                $asks[$key]['asked'][$source][$named[0]] = ($asks[$key]['asked'][$source][$named[0]] ?? 0) + $count;
            }
        }
        $asks[$key]['last'] = max($asks[$key]['last'], $last);
        if ($source === 'pos' && $locationId) {
            $asks[$key]['pos_by'][$locationId] = ($asks[$key]['pos_by'][$locationId] ?? 0) + $count;
        }
    }

    // ── Matching ──────────────────────────────────────────────────────

    protected function matchProducts(array &$asks, array $byWord, array $byPrefix, array $byUpc, int $business_id): void
    {
        $qty = [];
        $stockRows = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->where('p.business_id', $business_id)
            ->where('p.is_inactive', 0)
            ->where('vld.qty_available', '>', 0)
            ->groupBy('vld.product_id', 'vld.location_id')
            ->selectRaw('vld.product_id, vld.location_id, SUM(vld.qty_available) as qty')
            ->cursor();
        foreach ($stockRows as $s) {
            $qty[(int) $s->product_id][(int) $s->location_id] = (float) $s->qty;
        }

        $catKind = []; // category id => [music format or null, is sealed]
        $catName = [];
        foreach (DB::table('categories')->where('business_id', $business_id)->select('id', 'name')->get() as $c) {
            $family = $this->ica->formatFamily($c->name);
            $music = $family !== null
                && !preg_match('/clean|player|storage|sleeve|accessor|equipment|turntable|frame|video|vhs|book/i', $c->name);
            $catKind[(int) $c->id] = [$music ? $family : null, stripos($c->name, 'sealed') !== false];
            $catName[(int) $c->id] = (string) $c->name;
        }

        $products = DB::table('products')
            ->where('business_id', $business_id)
            ->select('id', 'artist', 'name', 'sku', 'category_id', 'sub_category_id')
            ->cursor();
        foreach ($products as $p) {
            $id = (int) $p->id;
            [$music, $sealed] = $catKind[(int) $p->category_id] ?? [null, false];
            $stock = $qty[$id] ?? [];

            if ($byUpc) {
                foreach (preg_split('/[,\s;|]+/', (string) $p->sku) as $tok) {
                    if (strlen($tok) < 11 || !ctype_digit($tok)) continue;
                    foreach ($byUpc[$this->ica->upcKey($tok)] ?? [] as $k) {
                        $named = $p->artist && stripos($p->name, $p->artist) !== 0;
                        $asks[$k]['upc_name'] = ($named ? $p->artist . ' - ' : '') . $p->name;
                        $asks[$k]['exact'] = true;
                        if ($music) $asks[$k]['upc_format'] = $music;
                        $this->addProduct($asks[$k], [0, 1], $id, $music, $sealed, $stock);
                    }
                }
            }

            // The genre counts too, so a search for "jazz" is covered by the jazz bin.
            $have = array_flip($this->words($p->artist . ' ' . $p->name . ' ' . ($catName[(int) $p->sub_category_id] ?? '')));
            $artistForms = null;
            foreach ($have as $w => $_) {
                $w = (string) $w;
                foreach ($byWord[$w] ?? [] as $k) {
                    foreach ($asks[$k]['words'] as $need) {
                        if (!isset($have[$need])) continue 2;
                    }
                    if ($artistForms === null) $artistForms = $this->artistForms((string) $p->artist, (string) $p->name);
                    $isArtist = isset($artistForms[$k]);
                    if ($isArtist && $artistForms[$k] && $music) $asks[$k]['exact'] = true;
                    $this->addProduct($asks[$k], $isArtist ? [0, 1] : [1], $id, $music, $sealed, $stock);
                }
                if (isset($byPrefix[$w])) {
                    foreach ($byPrefix[$w] as $k) $asks[$k]['last_known'] = true;
                }
                if ($music && $stock) {
                    for ($n = strlen($w) - 1; $n >= 4; $n--) {
                        foreach ($byPrefix[substr($w, 0, $n)] ?? [] as $k) {
                            if ($asks[$k]['prefix']) continue;
                            $words = $asks[$k]['words'];
                            array_pop($words);
                            foreach ($words as $need) {
                                if (!isset($have[$need])) continue 2;
                            }
                            $asks[$k]['prefix'] = true;
                        }
                    }
                }
            }
        }
    }

    protected function addProduct(array &$ask, array $modes, int $id, ?string $music, bool $sealed, array $stock): void
    {
        if (!$music) {
            $ask['other'] = true;
            return;
        }
        $ask['ever'] = true;
        foreach ($modes as $m) {
            if (count($ask['ids'][$m]) < 400) $ask['ids'][$m][$id] = $music;
            foreach ($stock as $loc => $n) {
                $ask['stock'][$m][$loc] = ($ask['stock'][$m][$loc] ?? 0) + $n;
                if ($sealed) $ask['sealed'][$m][$loc] = ($ask['sealed'][$m][$loc] ?? 0) + $n;
            }
        }
    }

    /**
     * Names this title answers to, as ask keys => is it the artist (true) or
     * just the album title (false): the artist column, each artist in an
     * "A & B feat. C" credit, the title, and either half of a name typed as
     * "ARTIST - TITLE".
     */
    protected function artistForms(string $artist, string $name): array
    {
        $artists = [$artist];
        foreach (preg_split('/\s*(?:,|&|\/|\+|\bfeat\b\.?|\bfeaturing\b|\bft\b\.?|\bwith\b|\band\b)\s*/i', $artist) as $x) $artists[] = $x;
        $titles = [$name, preg_replace('/[(\[].*$/', '', $name)];
        $halves = preg_match('/\s[\-\/–—]\s/u', $name) ? preg_split('/\s[\-\/–—]\s/u', $name) : [];
        if (trim($artist) === '') $artists = array_merge($artists, $halves);
        else $titles = array_merge($titles, $halves);

        $out = [];
        foreach ([[$titles, false], [$artists, true]] as [$list, $isArtist]) {
            foreach ($list as $x) {
                $w = array_values(array_diff(array_unique($this->words($x)), self::SKIP_WORDS));
                if (!$w) continue;
                sort($w, SORT_STRING);
                $out[implode(' ', $w)] = $isArtist;
            }
        }
        return $out;
    }

    protected function matchDistributors(array &$asks, array $byWord, array $byUpc, int $business_id): void
    {
        foreach ($this->ica->allFeedListings($business_id) as $e) {
            if ($e['in_stock'] === false) continue;
            $format = $this->ica->formatFamily($e['format'] ?? null) ?: $this->ica->formatFamily($e['title'] ?? null);
            if ($format === null) continue;
            $upc = $this->ica->upcKey($e['upc'] ?? null);
            foreach ($upc !== '' ? ($byUpc[$upc] ?? []) : [] as $k) {
                $asks[$k]['exact'] = true;
                if (!$asks[$k]['upc_format']) $asks[$k]['upc_format'] = $format;
                if (!$asks[$k]['upc_name']) $asks[$k]['upc_name'] = trim(ucwords($e['artist_norm']) . ' - ' . $e['title'], ' -');
                $this->addListing($asks[$k]['listings'][0], $e, $format, $upc);
            }
            // Feed artists come normalized with "destiny's" split as "destiny s".
            $artist = preg_replace('/ s\b/', 's', (string) $e['artist_norm']);
            // An apostrophe anywhere else ("Pi'erre Bourne") arrives as "bourne pi
            // erre", so each pair of artist words is also tried as one word.
            $variants = [$artist];
            $parts = explode(' ', $artist);
            for ($i = 0; $i < count($parts) - 1 && count($parts) <= 5; $i++) {
                $joined = $parts;
                $joined[$i] .= $joined[$i + 1];
                unset($joined[$i + 1]);
                $variants[] = implode(' ', $joined);
            }
            $have = array_flip($this->words(implode(' ', $variants) . ' ' . $e['title']));
            $forms = null;
            foreach ($have as $w => $_) {
                foreach ($byWord[(string) $w] ?? [] as $k) {
                    foreach ($asks[$k]['words'] as $need) {
                        if (!isset($have[$need])) continue 2;
                    }
                    if ($forms === null) {
                        $forms = [];
                        foreach ($variants as $v) $forms += array_filter($this->artistForms($v, (string) $e['title']));
                        $forms += $this->artistForms($artist, (string) $e['title']);
                    }
                    if (isset($forms[$k])) {
                        if ($forms[$k]) $asks[$k]['exact'] = true;
                        $this->addListing($asks[$k]['listings'][0], $e, $format, $upc);
                    }
                    $this->addListing($asks[$k]['listings'][1], $e, $format, $upc);
                }
            }
        }
    }

    /** Keep the cheapest distributor per barcode (or per title + format). */
    protected function addListing(array &$list, array $e, string $format, string $upc): void
    {
        $key = $upc !== '' ? $upc : $format . '|' . strtolower((string) $e['title']);
        if (isset($list[$key])) {
            $list[$key]['n']++;
            if ($list[$key]['cost'] <= $e['cost']) return;
        } elseif (count($list) >= 300) {
            return;
        }
        $list[$key] = [
            'n' => $list[$key]['n'] ?? 1,
            'upc' => preg_replace('/\D+/', '', (string) ($e['upc'] ?? '')),
            'artist' => ucwords((string) $e['artist_norm']),
            'title' => (string) $e['title'],
            'format' => $format,
            'supplier_key' => $e['supplier_key'],
            'supplier' => $e['supplier_label'],
            'cost' => round((float) $e['cost'], 2),
            'url' => $e['url'] ?? null,
        ];
    }

    /**
     * The titles worth showing: the ones most distributors list (a fair stand-in
     * for "the main album"), vinyl first when tied.
     */
    protected function tidyListings(array $list): array
    {
        $rank = ['lp' => 0, 'cd' => 1, 'cassette' => 2];
        $list = array_values($list);
        usort($list, function ($a, $b) use ($rank) {
            return [$b['n'], $rank[$a['format']], $a['cost']] <=> [$a['n'], $rank[$b['format']], $b['cost']];
        });
        $total = count($list);
        $kept = [];
        $list = array_values(array_filter($list, function ($l) use (&$kept) {
            return ($kept[$l['format']] = ($kept[$l['format']] ?? 0) + 1) <= self::MAX_LISTINGS;
        }));
        foreach ($list as &$l) {
            unset($l['n']);
            $l['total'] = $total;
        }
        return $list;
    }

    /** Units sold per product in the last year, all stores. One grouped query beats thousands of ids. */
    protected function soldLastYear(int $business_id): array
    {
        $out = [];
        $rows = DB::table('transactions as t')
            ->join('transaction_sell_lines as tsl', 't.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->where('t.transaction_date', '>=', now()->subYear()->toDateTimeString())
            ->groupBy('tsl.product_id')
            ->selectRaw('tsl.product_id, SUM(tsl.quantity - tsl.quantity_returned) as sold')
            ->cursor();
        foreach ($rows as $r) $out[(int) $r->product_id] = (float) $r->sold;
        return $out;
    }

    /** Every location by id; short names for the two stores. */
    protected function locations(int $business_id): array
    {
        $out = [];
        foreach (DB::table('business_locations')->where('business_id', $business_id)->orderBy('id')->pluck('name', 'id') as $id => $name) {
            $out[(int) $id] = stripos($name, 'pico') !== false ? 'Pico' : (stripos($name, 'hollywood') !== false ? 'Hollywood' : (string) $name);
        }
        return $out;
    }

    /** Lowercase ASCII words; doubled letters count once so "chilli" finds "chili". */
    protected function words($s): array
    {
        $s = (string) $s;
        if (preg_match('/[^\x00-\x7F]/', $s)) {
            $s = \Illuminate\Support\Str::ascii(str_replace(['’', '‘', '`'], "'", $s));
        }
        $s = str_replace("'", '', strtolower($s));
        $s = preg_replace('/([a-z])\1+/', '$1', $s);
        return preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
    }
}
