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
     * Give product ids with no image their distributor cover.
     * Returns ['filled' => [[id, name, file]], 'missing' => [[id, name, sku]]].
     */
    public static function fill(array $productIds, $dry = false)
    {
        $out = ['filled' => [], 'missing' => []];
        if (!$productIds) return $out;
        $rows = DB::table('products')->whereIn('id', $productIds)
            ->where(function ($q) { $q->whereNull('image')->orWhere('image', ''); })
            ->get(['id', 'name', 'sku']);
        $dir = public_path('uploads/' . config('constants.product_img_path', 'img'));
        if (!$dry && !is_dir($dir)) @mkdir($dir, 0775, true);
        foreach ($rows as $r) {
            $bytes = null;
            try { $bytes = self::download($r->sku); } catch (\Throwable $e) { $bytes = null; }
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
            $out['filled'][] = ['id' => (int) $r->id, 'name' => $r->name, 'file' => $file];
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
