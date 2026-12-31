<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Do we have it?" for wishlist rows (Sarah, 2026-12-30): live ERP units per
 * location. Same strict match the website uses for its emails (whole artist
 * name plus every word asked for), but over every location, so copies that
 * aren't sold on nivessa.com (Discogs Warehouse) count too.
 */
class WantStock
{
    const SMALL = ['the', 'and', 'a', 'of'];
    const NOISE = [
        'lp', 'lps', '2lp', '3lp', '2xlp', '3xlp', 'vinyl', 'cd', 'cds', '2cd', '2xcd', 'cassette', 'tape',
        '180g', '180', 'gram', 'gm', 'heavyweight', 'colored', 'coloured', 'color', 'reissue', 'remastered',
        'remaster', 'edition', 'limited', 'ltd', 'new', 'sealed', 'used', 'import', 'album',
    ];
    const NO_ARTIST = ['', 'unknown', 'unknown artist', 'various', 'various artists', 'va', 'n a', 'na'];

    /**
     * @param array $wants list of ['artist' =>, 'title' =>, 'format' => Vinyl|CD|Cassette|VHS|DVD / Blu-ray|'' for any]
     * @param callable $formatOf category name => one of those formats, or ''
     * @return array same keys as $wants: ['total' => units, 'stores' => [name => units], 'names' => [item names]]
     */
    public static function forWants(int $businessId, array $wants, callable $formatOf): array
    {
        $out = [];
        $byWord = []; // longest word asked for => wants, so most products are skipped at once
        foreach ($wants as $k => $w) {
            $out[$k] = ['total' => 0, 'stores' => [], 'names' => []];
            $title = array_diff(self::words($w['title'] ?? ''), self::SMALL, self::NOISE);
            $all = array_values(array_unique(array_merge(array_diff(self::words($w['artist'] ?? ''), self::SMALL), $title)));
            if (!$all) {
                continue;
            }
            $key = array_reduce($all, function ($best, $word) {
                return strlen($word) > strlen($best) ? $word : $best;
            }, '');
            $byWord[$key][] = ['k' => $k, 'words' => $all, 'set' => array_flip($all), 'hasTitle' => (bool) $title, 'format' => (string) ($w['format'] ?? '')];
        }
        if (!$byWord) {
            return $out;
        }

        $locations = DB::table('business_locations')->where('business_id', $businessId)->pluck('name', 'id')->all();
        $formats = [];
        $rows = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $businessId)
            ->where('p.is_inactive', 0)
            ->where('vld.qty_available', '>', 0)
            ->select('p.artist', 'p.name', 'c.name as cat', 'sc.name as sub', 'vld.location_id', 'vld.qty_available as qty')
            ->cursor();
        foreach ($rows as $r) {
            $artist = self::words(preg_replace('/\s*\(\d+\)$/', '', (string) $r->artist));
            $known = !in_array(implode(' ', $artist), self::NO_ARTIST, true);
            $artist = $known ? array_diff($artist, self::SMALL) : [];
            $name = self::words($r->name);
            $have = array_flip(array_merge($artist, $name));
            foreach ($have as $word => $_) {
                foreach ($byWord[$word] ?? [] as $w) {
                    if (!self::fits($w, $artist, $name, $have)) {
                        continue;
                    }
                    if ($w['format'] !== '') {
                        $cat = $r->cat . '|' . $r->sub;
                        if (!isset($formats[$cat])) {
                            $formats[$cat] = $formatOf((string) $r->cat) ?: $formatOf((string) $r->sub);
                        }
                        if ($formats[$cat] !== $w['format']) {
                            continue;
                        }
                    }
                    $store = (string) ($locations[$r->location_id] ?? 'Other');
                    $hit = &$out[$w['k']];
                    $hit['total'] += (float) $r->qty;
                    $hit['stores'][$store] = ($hit['stores'][$store] ?? 0) + (float) $r->qty;
                    if (!in_array($r->name, $hit['names'], true)) {
                        $hit['names'][] = (string) $r->name;
                    }
                    unset($hit);
                }
            }
        }
        foreach ($out as &$hit) {
            ksort($hit['stores']);
        }
        unset($hit);
        return $out;
    }

    /** "The Beatles", "Beatles, The" and "beatles" are one artist. '' = no real artist name. */
    public static function artistKey($artist): string
    {
        $words = self::words(preg_replace('/\s*\(\d+\)$/', '', (string) $artist));
        if (in_array(implode(' ', $words), self::NO_ARTIST, true)) {
            return '';
        }
        $words = array_diff($words, ['the', 'and']) ?: $words;
        sort($words, SORT_STRING);
        return implode(' ', $words);
    }

    protected static function fits(array $w, array $artist, array $name, array $have): bool
    {
        foreach ($artist as $word) {
            if (!isset($w['set'][$word])) {
                return false; // by someone else
            }
        }
        $rest = array_diff($w['words'], $artist);
        if ($rest) {
            return !array_diff($rest, $name);
        }
        // Self-titled album asked for: the item can't have other title words.
        return !$w['hasTitle'] || !array_diff($name, $artist, self::SMALL, self::NOISE);
    }

    /** @return string[] lowercase plain-letter words; always strings, "1984" included */
    protected static function words($s): array
    {
        $s = str_replace('&', ' and ', (string) $s);
        // Str::ascii is slow, and this runs on every product in stock.
        if (preg_match('/[^\x00-\x7F]/', $s)) {
            $s = Str::ascii($s);
        }
        $s = strtolower($s);
        return preg_split('/[^a-z0-9]+/', str_replace("'", '', $s), -1, PREG_SPLIT_NO_EMPTY);
    }
}
