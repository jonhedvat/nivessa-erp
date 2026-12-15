<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Cover art for new releases from the distributor (Sarah 11/30/26: RSD titles
 * showed no photo because Discogs/iTunes/Deezer/MusicBrainz don't list new
 * vinyl yet). AMS serves its jacket images publicly by barcode:
 *   https://ams.dmmserver.com/media/356/<first 8 of EAN-13>/<EAN-13>.jpg
 * A barcode AMS doesn't carry returns a ~2 KB blank, which we skip.
 *
 * Only ever FILLS an empty products.image; never replaces a cover someone set.
 * Each change is logged to storage/app/admin-snapshots/distributor-covers_*.json.
 */
class DistributorCovers
{
    const MIN_BYTES = 6000; // AMS's "no image" blank is ~2.1 KB

    /** Set by --fresh: retry barcodes that missed in the last 3 days. */
    public static $ignoreMissCache = false;
    protected static $lastLookupFailed = false;

    public static function ean13($code)
    {
        $d = preg_replace('/\D/', '', (string) $code);
        if (strlen($d) === 12) return '0' . $d;
        if (strlen($d) === 13) return $d;
        return null;
    }

    public static function amsUrl($code)
    {
        $e = self::ean13($code);
        return $e ? 'https://ams.dmmserver.com/media/356/' . substr($e, 0, 8) . '/' . $e . '.jpg' : null;
    }

    /** Download the cover; returns the JPEG bytes or null when AMS has none. */
    public static function download($code)
    {
        $url = self::amsUrl($code);
        if (!$url) return null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
        ]);
        $bytes = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($code !== 200 || $bytes === false || strlen($bytes) < self::MIN_BYTES) return null;
        if (stripos($type, 'image') === false || strncmp($bytes, "\xFF\xD8", 2) !== 0) return null;
        return $bytes;
    }

    /**
     * Fallback when AMS has no jacket (Sarah 12/14/26): look the EXACT barcode up
     * in Deezer, iTunes, MusicBrainz/Cover Art Archive and Discogs. A cover is
     * only used when the source lists that same barcode AND its album title
     * matches the product name, so a wrong or reused barcode can't attach the
     * wrong record. Returns ['bytes' => jpeg, 'source' => name] or null.
     */
    public static function fallback($code, $name, $businessId = null)
    {
        $e = self::ean13($code);
        if (!$e) return null;
        // Remember a miss for 3 days so the nightly run stays quick.
        $missKey = 'distributor-covers:fallback-miss:' . $e;
        if (!self::$ignoreMissCache && \Illuminate\Support\Facades\Cache::has($missKey)) return null;
        self::$lastLookupFailed = false;
        $found = self::fallbackLookup($e, $name, $businessId);
        if (!$found && !self::$lastLookupFailed) \Illuminate\Support\Facades\Cache::put($missKey, 1, now()->addDays(3));
        return $found;
    }

    protected static function fallbackLookup($e, $name, $businessId)
    {
        $upc = substr($e, 0, 1) === '0' ? substr($e, 1) : $e;
        $codes = array_values(array_unique([$upc, $e]));

        // Deezer: album by UPC.
        foreach ($codes as $c) {
            $j = self::getJson('https://api.deezer.com/album/upc:' . $c);
            if ($j && empty($j['error']) && !empty($j['title']) && self::titleMatches($j['title'], $name)) {
                $img = $j['cover_xl'] ?? ($j['cover_big'] ?? null);
                if ($img && ($b = self::fetchImage($img))) return ['bytes' => $b, 'source' => 'Deezer'];
            }
        }
        // iTunes: album lookup by UPC.
        foreach ($codes as $c) {
            $j = self::getJson('https://itunes.apple.com/lookup?entity=album&upc=' . $c);
            foreach (($j['results'] ?? []) as $r) {
                if (($r['wrapperType'] ?? '') !== 'collection' || empty($r['artworkUrl100'])) continue;
                if (!self::titleMatches($r['collectionName'] ?? '', $name)) continue;
                $img = str_replace('100x100bb', '1000x1000bb', $r['artworkUrl100']);
                if ($b = self::fetchImage($img)) return ['bytes' => $b, 'source' => 'iTunes'];
            }
        }
        // MusicBrainz release with this barcode -> Cover Art Archive front.
        $j = self::getJson('https://musicbrainz.org/ws/2/release?fmt=json&limit=10&query=' . urlencode('barcode:' . $upc . ' OR barcode:' . $e));
        usleep(1100000); // MusicBrainz allows 1 request/second
        foreach (($j['releases'] ?? []) as $r) {
            $bc = preg_replace('/\D/', '', (string) ($r['barcode'] ?? ''));
            if (!$bc || !in_array($bc, $codes, true)) continue;
            if (!self::titleMatches($r['title'] ?? '', $name)) continue;
            if ($b = self::fetchImage('https://coverartarchive.org/release/' . $r['id'] . '/front-500')) return ['bytes' => $b, 'source' => 'MusicBrainz'];
        }
        // Discogs barcode search (needs the business's token).
        if ($businessId) {
            try {
                $svc = new DiscogsService($businessId);
                if ($svc->isConfigured()) {
                    // Other ERP jobs share this Discogs account, so a 429 is common:
                    // Discogs only clears it after ~60s, so wait it out (twice max).
                    for ($try = 0; $try < 3; $try++) {
                        $res = $svc->searchByBarcode($upc);
                        usleep(1100000); // stay under Discogs' ~60/min
                        if (empty($res['error']) || stripos((string) ($res['message'] ?? ''), '429') === false) break;
                        sleep(65);
                    }
                    if (!empty($res['error'])) throw new \RuntimeException('Discogs: ' . ($res['message'] ?? 'error'));
                    foreach ((array) (($res['data']->results ?? []) ?: []) as $r) {
                        $t = (string) ($r->title ?? ''); // "Artist - Title"
                        $album = strpos($t, ' - ') !== false ? substr($t, strpos($t, ' - ') + 3) : $t;
                        if (!self::titleMatches($album, $name)) continue;
                        $img = (string) ($r->cover_image ?? '');
                        if ($img === '' || stripos($img, 'spacer.gif') !== false) continue;
                        if ($b = self::fetchImage($img)) return ['bytes' => $b, 'source' => 'Discogs'];
                    }
                }
            } catch (\Throwable $ex) { self::$lastLookupFailed = true; Log::warning('[distributor-covers] ' . $ex->getMessage()); }
        }
        return null;
    }

    /** Words of the source's album title must appear in our product name. */
    public static function titleMatches($sourceTitle, $productName)
    {
        $norm = function ($s) {
            $s = mb_strtolower(preg_replace('/[\(\[][^\)\]]*[\)\]]/', ' ', (string) $s));
            $s = str_replace('&', ' and ', $s);
            return trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s)));
        };
        $t = $norm($sourceTitle);
        $p = ' ' . $norm($productName) . ' ';
        if ($t === '') return false;
        if (strpos($p, ' ' . $t . ' ') !== false) return true;
        $stop = ['the', 'and', 'of', 'a', 'an', 'to', 'in', 'on', 'lp', 'cd', 'vinyl', 'edition', 'deluxe', 'remastered', 'reissue'];
        $words = array_values(array_filter(explode(' ', $t), function ($w) use ($stop) { return !in_array($w, $stop, true); }));
        if (!$words) return false;
        $hit = 0;
        foreach ($words as $w) if (strpos($p, ' ' . $w . ' ') !== false) $hit++;
        // Product names are sometimes cut short ("Seventh Son of A"), so allow
        // a missing trailing word on longer titles.
        return $hit === count($words) || (count($words) >= 3 && $hit >= count($words) - 1 && $hit >= 2);
    }

    protected static function getJson($url)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => 'NivessaPlaylist/1.0 (+https://playlist.nivessa.com)',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !$body) return null;
        $j = json_decode($body, true);
        return is_array($j) ? $j : null;
    }

    /** Download an image; returns bytes only for a real JPEG/PNG of decent size. */
    protected static function fetchImage($url)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT => 'NivessaPlaylist/1.0 (+https://playlist.nivessa.com)',
        ]);
        $bytes = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || $bytes === false || strlen($bytes) < self::MIN_BYTES) return null;
        $isJpeg = strncmp($bytes, "\xFF\xD8", 2) === 0;
        $isPng = strncmp($bytes, "\x89PNG", 4) === 0;
        if (!$isJpeg && !$isPng) return null;
        if ($isPng && function_exists('imagecreatefromstring')) {
            $im = @imagecreatefromstring($bytes);
            if (!$im) return null;
            ob_start(); imagejpeg($im, null, 90); $bytes = ob_get_clean(); imagedestroy($im);
        }
        return $bytes;
    }

    /**
     * Give product ids with no image their distributor cover.
     * Returns ['filled' => [[id, name, file]], 'missing' => [[id, name, sku]]].
     */
    public static function fill(array $productIds, $dry = false)
    {
        $out = ['filled' => [], 'missing' => []];
        if (!$productIds) return $out;
        $rows = DB::table('products')->whereIn('id', $productIds)
            ->where(function ($q) { $q->whereNull('image')->orWhere('image', ''); })
            ->get(['id', 'name', 'sku', 'business_id']);
        $dir = public_path('uploads/' . config('constants.product_img_path', 'img'));
        if (!$dry && !is_dir($dir)) @mkdir($dir, 0775, true);
        foreach ($rows as $r) {
            $bytes = null;
            $source = 'AMS';
            try { $bytes = self::download($r->sku); } catch (\Throwable $e) { $bytes = null; }
            if (!$bytes) {
                try { $fb = self::fallback($r->sku, $r->name, $r->business_id ?? null); } catch (\Throwable $e) { $fb = null; }
                if ($fb) { $bytes = $fb['bytes']; $source = $fb['source']; }
            }
            if (!$bytes) { $out['missing'][] = ['id' => (int) $r->id, 'name' => $r->name, 'sku' => $r->sku]; continue; }
            $file = 'cover_' . $r->id . '_' . self::ean13($r->sku) . '.jpg';
            if (!$dry) {
                if (@file_put_contents($dir . '/' . $file, $bytes) === false) { $out['missing'][] = ['id' => (int) $r->id, 'name' => $r->name, 'sku' => $r->sku]; continue; }
                // Fill only if still empty (never overwrite a cover set meanwhile).
                $n = DB::table('products')->where('id', $r->id)
                    ->where(function ($q) { $q->whereNull('image')->orWhere('image', ''); })
                    ->update(['image' => $file, 'updated_at' => now()]);
                if (!$n) continue;
            }
            $out['filled'][] = ['id' => (int) $r->id, 'name' => $r->name, 'file' => $file, 'source' => $source];
        }
        if (!$dry && $out['filled']) {
            Storage::disk('local')->put('admin-snapshots/distributor-covers_' . now()->format('Ymd_His') . '.json', json_encode([
                'action' => 'distributor_covers', 'timestamp' => now()->toDateTimeString(),
                'before' => 'image was empty for every product below',
                'filled' => $out['filled'],
            ], JSON_PRETTY_PRINT));
        }
        return $out;
    }

    /** Best effort right after an invoice import creates products: never throws. */
    public static function forNewProducts(array $created)
    {
        try {
            $ids = array_values(array_filter(array_map(function ($c) { return (int) ($c['product_id'] ?? 0); }, $created)));
            return self::fill($ids);
        } catch (\Throwable $e) {
            Log::warning('[distributor-covers] ' . $e->getMessage());
            return ['filled' => [], 'missing' => []];
        }
    }
}
