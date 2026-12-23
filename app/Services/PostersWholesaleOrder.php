<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * PostersWholesale orders (Purchases > Import PostersWholesale Invoice, 12/23/26).
 *
 * The order page has no barcodes or item numbers, only names ("5X Radiohead Ok
 * Computer [HG]"), and one name can cover two designs ("Deftones"). For each
 * line we look the name up in posterswholesale.com's public search. When exactly
 * ONE of their posters has that name we know its item number and photo; when
 * several do, we don't guess. Then the line is matched to one of our posters:
 *   1. a poster an earlier import made from the same line or item number,
 *   2. a SKU that starts with the item number ("52632F MX5014"),
 *   3. the same name, ignoring filler words, at about the same cost (keeps
 *      12x12 prints and signed / vintage posters from matching).
 * Anything looser is only offered as a choice on the review.
 */
class PostersWholesaleOrder
{
    const KEY = 'posterswholesale';
    const SITE = 'https://www.posterswholesale.com';
    const PRICE = 12.00;      // what nearly every 24x36 poster sells for
    const COST_SLACK = 0.30;

    public static function categoryId($business_id)
    {
        $id = DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')
            ->where('parent_id', 0)->where('name', 'Posters')->value('id');
        return $id ? (int) $id : null;
    }

    /** Poster genres: id => name. */
    public static function genres($business_id)
    {
        $cat = self::categoryId($business_id);
        if (!$cat) return [];
        return DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')
            ->where('parent_id', $cat)->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function stripBrackets($s)
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\[[^\]]*\]/', ' ', (string) $s)));
    }

    private static function norm($s)
    {
        return mb_strtolower(self::stripBrackets(html_entity_decode((string) $s, ENT_QUOTES)));
    }

    /** Words that identify a poster, sorted: "Weeknd, The - Trilogy [HG]" => [trilogy, weeknd]. */
    public static function tokens($name)
    {
        $s = self::norm($name);
        $s = preg_replace('/\btyler,?\s+t\.?c\b\.?/u', 'tyler the creator', $s);
        $s = preg_replace('/\bldr\b/u', 'lana del rey', $s);
        $s = preg_replace('/\(?\b24\s*x\s*36\b\)?/u', ' ', $s); // the normal size
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $s), 'strlen'));
        $filler = ['the', 'and', 'of', 'a', 'an', 'poster', 'posters', 'music', 'album', 'cover', 'rock', 'n', 'roll', 'hip', 'hop',
            'rap', 'pop', 'indie', 'r', 'b', 'alternative', 'one', 'sheet', 'movie', 'original'];
        $keep = array_values(array_diff($words, $filler));
        $keep = array_values(array_unique($keep ?: $words));
        sort($keep);
        return $keep;
    }

    // Words both names share. Long words may differ by two letters: our staff
    // typed "CHRONOKOPIA" for Chromakopia.
    private static function overlap(array $a, array $b)
    {
        $n = 0;
        foreach ($a as $x) {
            foreach ($b as $i => $y) {
                if ($x === $y || (strlen($x) >= 7 && strlen($y) >= 7 && levenshtein($x, $y) <= 2)) {
                    $n++;
                    unset($b[$i]);
                    break;
                }
            }
        }
        return $n;
    }

    /**
     * Each order line name => ['item' => '55307', 'photo' => url] when
     * exactly one supplier poster has that name, else null. Remembered for a
     * week. Stops after ~25s; names not reached are simply left unidentified.
     */
    public static function supplierLookup(array $titles)
    {
        $out = []; $todo = [];
        foreach (array_unique($titles) as $t) {
            $hit = Cache::get(self::cacheKey($t));
            if (is_array($hit)) $out[$t] = $hit['found']; else $todo[] = $t;
        }
        $deadline = microtime(true) + 25;
        foreach (array_chunk($todo, 5) as $chunk) {
            if (microtime(true) > $deadline) break;
            $mh = curl_multi_init(); $chs = [];
            foreach ($chunk as $t) {
                $ch = curl_init(self::SITE . '/store/Search.aspx?SearchTerms=' . rawurlencode(mb_substr(self::stripBrackets($t), 0, 100)));
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 12,
                    CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (NivessaPlaylist order import)', 'Accept: text/html']]);
                curl_multi_add_handle($mh, $ch);
                $chs[] = [$t, $ch];
            }
            do {
                $st = curl_multi_exec($mh, $running);
                if ($running) curl_multi_select($mh, 0.5);
            } while ($running && $st === CURLM_OK);
            foreach ($chs as $pair) {
                list($t, $ch) = $pair;
                $html = (string) curl_multi_getcontent($ch);
                if ((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && $html !== '') {
                    $found = self::pickResult($html, $t);
                    Cache::put(self::cacheKey($t), ['found' => $found], now()->addDays(7));
                    $out[$t] = $found;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        return $out;
    }

    private static function cacheKey($title)
    {
        return 'posterswholesale-lookup:' . md5(self::norm($title));
    }

    /** The one search result with exactly this name; null for none or several. */
    public static function pickResult($html, $title)
    {
        $want = self::norm($title);
        $hits = [];
        foreach (array_slice(explode("class='CategoryProductThumbnail'", $html), 1) as $block) {
            $alt = preg_match("~alt='([^']*)'~", $block, $m) ? $m[1] : '';
            $name = preg_match('~caption-name[^>]*><a[^>]*>([^<]*)~', $block, $m) ? $m[1] : '';
            if (self::norm($alt) !== $want && self::norm($name) !== $want) continue;
            $item = preg_match('~Item #: </span>\s*([^<]*)<~', $block, $m) ? trim(html_entity_decode($m[1])) : '';
            $src = preg_match("~src='([^']+)'~", $block, $m) ? html_entity_decode($m[1]) : '';
            $src = preg_replace('~\?.*$~', '', preg_replace('~^/resize~i', '', $src));
            $hits[$item . '|' . strtolower($src)] = ['item' => $item, 'photo' => $src !== '' && $src[0] === '/' ? self::SITE . $src : null];
        }
        return count($hits) === 1 ? array_values($hits)[0] : null;
    }

    // Posters category, plus the batch filed under Art & Photography as
    // "Blond (Poster)" with the artist in its own column.
    private static function posters($business_id, $cat)
    {
        $art = DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')
            ->where('parent_id', 0)->where('name', 'Art & Photography')->pluck('id')->all();
        return DB::table('variations as v')->join('products as p', 'v.product_id', '=', 'p.id')
            ->where('p.business_id', $business_id)->whereNull('v.deleted_at')
            ->where(function ($q) use ($cat, $art) {
                $q->where('p.category_id', $cat);
                if ($art) $q->orWhere(function ($q2) use ($art) { $q2->whereIn('p.category_id', $art)->where('p.name', 'like', '%poster%'); });
            })
            ->orderBy('p.id')
            ->get(['v.id as variation_id', 'v.product_id', 'v.sub_sku', 'v.default_purchase_price', 'v.sell_price_inc_tax',
                'p.name as product_name', 'p.artist', 'p.is_inactive', 'p.category_id', 'p.sub_category_id', 'p.added_via', 'p.product_description',
                DB::raw('(SELECT COALESCE(SUM(d.qty_available), 0) FROM variation_location_details d WHERE d.variation_id = v.id) as stock')])
            ->map(function ($r) {
                $artist = trim((string) $r->artist);
                $r->tok = self::tokens($artist !== '' && stripos($r->product_name, $artist) === false ? $artist . ' ' . $r->product_name : $r->product_name);
                return $r;
            })->all();
    }

    /**
     * Adds to every line: item_no, photo, match (our product, only when sure),
     * candidates (similar posters of ours) and new (the product to create).
     */
    public static function resolve($business_id, array $lines)
    {
        $cat = self::categoryId($business_id);
        $posters = $cat ? self::posters($business_id, $cat) : [];
        $lookup = self::supplierLookup(array_column($lines, 'catno'));
        $artists = self::knownArtists($business_id, array_column($lines, 'catno'));

        // "Led Zeppelin [HG]" and "Led Zeppelin [Pyramid International]" on one
        // order are two designs: keep the bracket in those names.
        $names = array_count_values(array_map(function ($l) { return self::norm($l['catno']); }, $lines));
        $used = [];

        foreach ($lines as &$l) {
            $raw = $l['catno'];
            $cost = (float) $l['unit_price'];
            $found = $lookup[$raw] ?? null;
            $item = $found['item'] ?? '';
            $tok = self::tokens($raw);

            $best = null; $bestScore = null; $cands = [];
            foreach ($posters as $r) {
                $ours = $r->added_via === self::KEY . '_invoice';
                $desc = (string) $r->product_description;
                $rank = 0;
                if ($ours && $item !== '' && preg_match('/item #' . preg_quote($item, '/') . '(?!\d)/', $desc)) $rank = 4;
                elseif ($ours && stripos($desc, ': ' . $raw . ' - ') !== false && ($item === '' || strpos($desc, 'item #') === false)) $rank = 4;
                elseif ($item !== '' && preg_match('/^' . preg_quote($item, '/') . '(?!\d)/', (string) $r->sub_sku)) $rank = 3;

                $n = self::overlap($tok, $r->tok);
                $min = min(count($tok), count($r->tok));
                $max = max(count($tok), count($r->tok));
                if (!$rank && $n === $max && abs((float) $r->default_purchase_price - $cost) <= self::COST_SLACK) {
                    // Same name, but filed under a different supplier item number: another design.
                    $other = $item !== '' && ((preg_match('/^(\d{4,5})[A-Za-z ]/', (string) $r->sub_sku, $m) && $m[1] !== $item)
                        || ($ours && strpos($desc, 'item #') !== false));
                    // A second design with this name on the order must not share a product.
                    $twin = $ours && $names[self::norm($raw)] > 1;
                    if (!$other && !$twin) $rank = 2;
                }
                if ($rank && !isset($used[$r->product_id])) {
                    $score = [$rank, (int) !$r->is_inactive, (int) ($r->stock > 0), (int) $r->product_id];
                    if ($bestScore === null || $score > $bestScore) { $best = $r; $bestScore = $score; }
                }
                if ($rank || (!$r->is_inactive && $min > 0 && $n / $min >= 0.6)) {
                    $cands[] = [($rank ?: 0) * 10 + $n / $max, $r];
                }
            }
            if ($best) $used[$best->product_id] = true;
            usort($cands, function ($a, $b) { return $b[0] <=> $a[0] ?: $b[1]->product_id <=> $a[1]->product_id; });
            $cands = array_column(array_slice($cands, 0, 6), 1);
            if ($best && !in_array($best, $cands, true)) array_unshift($cands, $best);

            $l['match'] = $best;
            $l['item_no'] = $item;
            $l['photo'] = $found['photo'] ?? null;
            $l['candidates'] = array_map(function ($r) {
                return ['variation_id' => (int) $r->variation_id, 'product_id' => (int) $r->product_id, 'name' => $r->product_name,
                    'sku' => $r->sub_sku, 'stock' => (float) $r->stock, 'sell' => round((float) $r->sell_price_inc_tax, 2)];
            }, $cands);

            $artist = $artists[$raw] ?? null;
            $name = self::newName($raw, $artist, $names[self::norm($raw)] > 1);
            $l['new'] = [
                'name' => $name, 'artist' => $artist, 'sku' => '',
                'category_id' => $cat, 'category_name' => 'Posters',
                'sub_category_id' => $cat ? self::genreFor($business_id, $cat, $tok, $artist, $posters) : null,
                'sell_price' => $cost * 2 <= self::PRICE ? self::PRICE : DistributorInvoiceImport::suggestPrice($cost, 'Posters', 2),
            ];
            // Kept on the new product, so a reorder finds it again.
            $l['description'] = $raw . ' - ' . ($l['format'] ?: 'Poster') . ($item !== '' ? ', item #' . $item : '');
        }
        unset($l);
        return $lines;
    }

    /** "Smiths, The The Queen Is Dead Album Cover [HG]" => "The Smiths - The Queen Is Dead Poster". */
    public static function newName($raw, $artist, $keepBracket = false)
    {
        $t = rtrim(self::stripBrackets($raw), " .");
        $t = trim(preg_replace('/\s*\(24\s*x\s*36\)/i', '', $t));
        $t = preg_replace('/(?:\s+(?:hip-hop|r&b|rap|pop|indie|rock n roll|rock|alternative))*\s+music\s+poster$/i', '', $t);
        $t = preg_replace('/\s+poster$/i', '', $t);
        $t = preg_replace('/\s+album(?:\s+cover)?$/i', '', $t);
        $t = preg_replace('/^([^,]+), The\b/i', 'The $1', $t);
        if ($artist && stripos($t, $artist) === 0) {
            $rest = trim(preg_replace('/^[\s\-:,]+/', '', mb_substr($t, mb_strlen($artist))));
            // "The Velvet Underground & Nico" stays as it is.
            if ($rest === '' || $rest[0] !== '&') $t = $rest === '' ? $artist : $artist . ' - ' . $rest;
        }
        if ($keepBracket && preg_match('/\[([^\]]+)\]/', $raw, $m)) $t .= ' (' . trim($m[1]) . ')';
        return $t . ' Poster';
    }

    /**
     * Line name => artist we carry whose name the line starts with (longest
     * wins). Two or more products needed, so a stray artist value doesn't count.
     */
    private static function knownArtists($business_id, array $titles)
    {
        $byPrefix = [];
        foreach (array_unique($titles) as $raw) {
            $t = preg_replace('/^([^,]+), The\b/i', 'The $1', self::stripBrackets($raw));
            $dash = preg_split('/\s+-\s+/', $t, 2);
            $words = preg_split('/\s+/', $dash[0]);
            for ($n = min(6, count($words)); $n >= 1; $n--) {
                $p = rtrim(implode(' ', array_slice($words, 0, $n)), ' .,:');
                if (mb_strlen($p) > 1 && !in_array(mb_strtolower($p), ['the', 'back'], true)) $byPrefix[$raw][] = $p;
            }
        }
        $all = array_values(array_unique(array_merge([], ...array_values($byPrefix))));
        if (!$all) return [];
        $have = [];
        foreach (array_chunk($all, 200) as $chunk) {
            $rows = DB::table('products')->where('business_id', $business_id)->whereIn('artist', $chunk)
                ->groupBy('artist')->havingRaw('COUNT(*) >= 2')->get(['artist', DB::raw('COUNT(*) as n')]);
            foreach ($rows as $r) $have[mb_strtolower(trim($r->artist))] = true;
        }
        $out = [];
        foreach ($byPrefix as $raw => $prefixes) {
            foreach ($prefixes as $p) {
                if (isset($have[mb_strtolower($p)])) { $out[$raw] = $p; break; }
            }
        }
        // Films whose first word is also a band.
        foreach (array_keys($out) as $raw) {
            if (preg_match('/^(pulp fiction|goodfellas|spirited away|superman|dracula)\b/i', $raw)) unset($out[$raw]);
        }
        return $out;
    }

    /** Genre our similar posters are filed under, else the artist's genre. */
    private static function genreFor($business_id, $cat, array $tok, $artist, array $posters)
    {
        $votes = [];
        foreach ($posters as $r) {
            if (!$r->sub_category_id) continue;
            $n = self::overlap($tok, $r->tok);
            $min = min(count($tok), count($r->tok));
            if ($n === $min && ($n >= 2 || count($tok) === 1 || count($r->tok) === 1)) {
                $votes[(int) $r->sub_category_id] = ($votes[(int) $r->sub_category_id] ?? 0) + $n;
            }
        }
        $genres = self::genres($business_id);
        // "Posters" is a leftover genre that says nothing.
        foreach (array_keys($votes) as $id) {
            if (!isset($genres[$id]) || strcasecmp($genres[$id], 'Posters') === 0) unset($votes[$id]);
        }
        if ($votes) { arsort($votes); return (int) key($votes); }
        return $artist ? DistributorInvoiceImport::genreSubCategoryFor($business_id, $cat, $artist) : null;
    }

    /**
     * Give just-created posters the supplier's photo (their terms allow it for
     * reselling) and tell nivessa.com. Runs after the response is sent; fills
     * empty photos only. $created rows carry the order line name in 'catno'.
     */
    public static function addPhotos(array $created)
    {
        @set_time_limit(600);
        $n = 0;
        try {
            $lookup = self::supplierLookup(array_column($created, 'catno'));
            $pc = app(\App\Http\Controllers\ProductController::class);
            foreach ($created as $c) {
                $url = $lookup[$c['catno']]['photo'] ?? null;
                if (!$url) continue;
                $file = $pc->downloadRemoteProductImage($url);
                if (!$file) continue;
                $set = DB::table('products')->where('id', $c['product_id'])
                    ->where(function ($q) { $q->whereNull('image')->orWhere('image', ''); })
                    ->update(['image' => $file, 'product_custom_field1' => $url, 'updated_at' => now()]);
                if ($set) { $pc->notifyWebsiteProductImageRefresh($c['product_id']); $n++; }
            }
        } catch (\Throwable $e) {
            Log::warning('[posterswholesale] photos: ' . $e->getMessage());
        }
        return $n;
    }
}
