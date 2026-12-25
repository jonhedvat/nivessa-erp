<?php

namespace App\Services;

/**
 * What used copies of an album are listed for on eBay right now (Buy It Now, US
 * dollars). eBay doesn't give us sold prices, so these are ASKING prices.
 * Used by the buy form's price estimate (Sarah 2026-12-24).
 */
class EbayUsedMusicPrice
{
    const CATEGORY = ['vinyl' => '176985', 'cd' => '176984'];

    /** Not a plain copy of the album. */
    const NOISE = '/\b(signed|autograph(ed)?|lot of|job lot|bundle|box ?set|cover only|sleeve only|jacket only|no (record|vinyl|disc|lp)|empty|poster|t-?shirt|frame[d]?|clock|promo|test press(ing)?|sealed|coaster|8[- ]?track|reel|you pick|choose|pick)\b/i';

    /** @return array{n:int,avg:float,median:float,p25:float}|null null = fewer than 3 matching listings */
    public function lookup(int $businessId, string $artist, string $title, string $format): ?array
    {
        $artist = trim(preg_replace('/\s*\(\d+\)$/', '', $artist));
        if (preg_match('/^various/i', $artist)) $artist = '';
        $q = trim(preg_replace('/[^\p{L}\p{N}\'\s]+/u', ' ', $artist . ' ' . $title));
        $q = trim(preg_replace('/\s+/u', ' ', $q));
        $tokens = $this->tokens($q);
        if (!$tokens) return null;
        $key = 'ebay-used-music2:' . $format . ':' . md5(mb_strtolower($q));
        $prices = \Cache::get($key);
        if ($prices === null) {
            $ebay = new EbayService($businessId);
            if (!$ebay->isConfigured()) return null;
            $res = $ebay->browseSearch([
                'q' => mb_substr($q, 0, 95),
                'category_ids' => self::CATEGORY[$format],
                'limit' => 100,
                'filter' => 'buyingOptions:{FIXED_PRICE},conditions:{USED},priceCurrency:USD,price:[1..]',
            ]);
            if (!isset($res['itemSummaries']) && !isset($res['total'])) return null; // failed: don't cache
            $wrong = $format === 'cd' ? '/\b(vinyl|lp|cassette)\b/i' : '/\b(cd|cassette|45 ?rpm|7"|7 ?inch)\b/i';
            $prices = [];
            foreach ((array) ($res['itemSummaries'] ?? []) as $it) {
                $t = (string) ($it['title'] ?? '');
                $p = (float) ($it['price']['value'] ?? 0);
                if ($p <= 0 || preg_match(self::NOISE, $t) || preg_match($wrong, $t)) continue;
                $have = $this->tokens($t);
                if (count(array_intersect($tokens, $have)) < ceil(count($tokens) * 0.8)) continue;
                $prices[] = $p;
            }
            sort($prices);
            \Cache::put($key, $prices, now()->addDays(3));
        }
        $n = count($prices);
        if ($n < 3) return null;
        // Drop the top and bottom 10% so one $500 dream listing doesn't move the average.
        $cut = (int) floor($n * 0.1);
        $mid = array_slice($prices, $cut, $n - 2 * $cut);
        return [
            'n' => $n,
            'avg' => round(array_sum($mid) / count($mid), 2),
            'median' => round($n % 2 ? $prices[intdiv($n, 2)] : ($prices[$n / 2 - 1] + $prices[$n / 2]) / 2, 2),
            'p25' => round($prices[(int) floor(($n - 1) * 0.25)], 2),
        ];
    }

    protected function tokens(string $s): array
    {
        $s = mb_strtolower(str_replace("'", '', \Illuminate\Support\Str::ascii($s)));
        $w = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique(array_diff($w, ['the', 'a', 'an', 'and', 'of', 'original', 'motion', 'picture', 'soundtrack'])));
    }
}
