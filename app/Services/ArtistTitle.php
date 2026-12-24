<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Title and artist as two separate things for search results (Sarah
 * 2026-12-24). Display only: nothing is saved to the product.
 *
 *   artist filled in, name "Pink Floyd - The Wall"  -> "The Wall" / "Pink Floyd"
 *   artist blank, name "STICKY FINGERS / ROLLING STONES" -> split only when one
 *   side is clearly an artist we already have on other products; if not sure,
 *   the name is left whole and the artist stays blank.
 */
class ArtistTitle
{
    /** Adds show_title and show_artist to each row (needs name + artist). */
    public static function fill($rows, int $businessId, int $max = 300): void
    {
        $unsure = [];
        $n = 0;
        foreach ($rows as $r) {
            if (++$n > $max) break;
            // Names pasted from Discogs have an invisible mark before the dash.
            $name = trim((string) preg_replace('/[\x{200E}\x{200F}]/u', '', (string) $r->name)) ?: trim((string) $r->name);
            $artist = trim((string) $r->artist);
            if (preg_match('#^(n/?a|unknown|none|no artist)$#i', $artist)) $artist = '';
            $parts = self::parts($name);
            $r->show_title = $name;
            $r->show_artist = $artist;
            if (count($parts) < 2) continue;
            if ($artist === '') { $unsure[] = [$r, $parts]; continue; }
            if (self::same($parts[0], $artist)) $r->show_title = self::rest($name, $parts, true);
            elseif (self::same($parts[count($parts) - 1], $artist)) $r->show_title = self::rest($name, $parts, false);
        }
        if (!$unsure) return;

        // How many products already carry each side as their artist.
        $want = [];
        foreach ($unsure as [$r, $parts]) {
            foreach ([$parts[0], $parts[count($parts) - 1]] as $p) foreach (self::spellings($p) as $s) $want[$s] = true;
        }
        $counts = [];
        foreach (DB::table('products')->where('business_id', $businessId)->whereIn('artist', array_map('strval', array_keys($want)))
            ->groupBy('artist')->select('artist', DB::raw('COUNT(*) as n'))->get() as $c) {
            $k = self::key($c->artist);
            $counts[$k] = ($counts[$k] ?? 0) + (int) $c->n;
        }
        foreach ($unsure as [$r, $parts]) {
            $last = $parts[count($parts) - 1];
            $a = $counts[self::key($parts[0])] ?? 0;
            $b = $counts[self::key($last)] ?? 0;
            if (max($a, $b) < 3 || max($a, $b) < 3 * min($a, $b)) continue;
            $first = $a > $b;
            $r->show_artist = ProductNameNormalizer::flipLastFirst($first ? $parts[0] : $last);
            $r->show_title = self::rest($r->show_title, $parts, $first);
        }
    }

    protected static function parts(string $name): array
    {
        return array_values(array_filter(array_map('trim', preg_split('#\s+[-–—/|]\s+#u', $name) ?: []), 'strlen'));
    }

    /** The name without its first (or last) part; separators inside the title stay. */
    protected static function rest(string $name, array $parts, bool $dropFirst): string
    {
        $out = $dropFirst
            ? mb_substr($name, mb_strpos($name, $parts[0]) + mb_strlen($parts[0]))
            : mb_substr($name, 0, mb_strrpos($name, $parts[count($parts) - 1]));
        $out = trim(preg_replace('#^\s*[-–—/|]\s+|\s+[-–—/|]\s*$#u', '', $out));
        return $out !== '' ? $out : $name;
    }

    protected static function spellings(string $s): array
    {
        $f = ProductNameNormalizer::flipLastFirst($s);
        $bare = trim(preg_replace('/^the\s+/i', '', $f));
        return array_values(array_unique([$s, $f, $bare, 'The ' . $bare]));
    }

    /** Same artist however typed: "ROLLING STONES", "Stones, The Rolling", "The Rolling Stones (2)". */
    protected static function key($s): string
    {
        $s = ProductNameNormalizer::flipLastFirst(ProductNameNormalizer::stripMarkers((string) $s));
        return preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower(preg_replace('/^the\s+/i', '', trim($s))));
    }

    protected static function same(string $a, string $b): bool
    {
        $k = self::key($a);
        return $k !== '' && $k === self::key($b);
    }
}
