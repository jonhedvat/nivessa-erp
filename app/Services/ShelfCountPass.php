<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * A sealed section being counted by scanning (Sarah 12/24): every scan is kept
 * on the server, so a count can stop and pick up again later, on any device,
 * with more than one person scanning. Stock is NOT lowered while the count is
 * open. "Finished" applies the scans and takes out whatever nobody scanned
 * (ShelfCountController::finish).
 *
 * One file per store + section. Each title keeps the ERP stock its count was
 * taken against ('erp'), so copies sold or received after the scan still add up:
 * real copies = counted + (ERP now - ERP then).
 */
class ShelfCountPass
{
    /** Nobody scanned in this long: the next scan starts a new count. */
    const STALE_DAYS = 14;

    protected $path;

    public function __construct(int $business_id, int $loc, string $kind, int $sub)
    {
        $dir = storage_path('app/shelf-pass');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $this->path = $dir . '/' . $business_id . '-' . $loc . '-' . preg_replace('/[^a-z0-9-]/', '', $kind) . '-' . $sub . '.json';
    }

    /** Read, change and write the file with nobody else in between. $fn gets the pass by reference. */
    protected function locked(callable $fn)
    {
        $h = fopen($this->path . '.lock', 'c');
        if (!$h || !flock($h, LOCK_EX)) throw new \RuntimeException('Could not lock the shelf count.');
        try {
            $pass = $this->read();
            $before = json_encode($pass);
            $out = $fn($pass);
            $after = json_encode($pass);
            if ($after !== $before) {
                if (!$pass) { @unlink($this->path); }
                else {
                    $tmp = $this->path . '.tmp';
                    if (file_put_contents($tmp, $after) === false || !rename($tmp, $this->path)) throw new \RuntimeException('Could not save the shelf count.');
                }
            }
            return $out;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    protected function read(): ?array
    {
        if (!is_file($this->path)) return null;
        $p = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($p) || empty($p['items'])) return null;
        return ($p['last'] ?? '') >= now()->subDays(self::STALE_DAYS)->toDateTimeString() ? $p : null;
    }

    public function get(): ?array
    {
        return $this->read();
    }

    /** Copies there now, given a count taken when the ERP said $erp. */
    public static function target(int $qty, float $erp, float $now): int
    {
        return max(0, (int) round($qty + $now - $erp));
    }

    /** Stock at this store now: [product id => qty]. */
    public static function stock(int $loc, array $pids): array
    {
        $out = [];
        foreach (array_chunk($pids, 2000) as $ch) {
            foreach (DB::table('variation_location_details')->where('location_id', $loc)->whereIn('product_id', $ch)
                ->groupBy('product_id')->select('product_id', DB::raw('SUM(qty_available) as q'))->get() as $r) $out[(int) $r->product_id] = (float) $r->q;
        }
        return $out;
    }

    /** Page opened: bring every count up to today's stock (sales and arrivals since), then return the pass. */
    public function open(int $loc): ?array
    {
        return $this->locked(function (&$pass) use ($loc) {
            if (!$pass) return null;
            $now = self::stock($loc, array_keys($pass['items']));
            foreach ($pass['items'] as $pid => &$i) {
                $n = $now[$pid] ?? 0.0;
                if (abs($n - $i['erp']) < 0.01) continue;
                $i['qty'] = self::target((int) $i['qty'], (float) $i['erp'], $n);
                $i['erp'] = $n;
                $i['c'] = '';
            }
            unset($i);
            return $pass;
        });
    }

    /**
     * Save one title. $qty null = not counted after all. $base = what the page
     * last knew was saved: when someone else changed it in between, only this
     * page's own change is added. $client = the open page, so a retried save
     * isn't added twice. Returns the saved count.
     */
    public function put(int $pid, ?int $qty, int $base, ?float $erp, float $liveErp, string $client, string $by): ?int
    {
        return $this->locked(function (&$pass) use ($pid, $qty, $base, $erp, $liveErp, $client, $by) {
            $at = now()->toDateTimeString();
            if (!$pass) {
                if ($qty === null) return null;
                $pass = ['started' => $at, 'items' => []];
            }
            $cur = $pass['items'][$pid] ?? null;
            if ($qty === null) {
                unset($pass['items'][$pid]);
                if (!$pass['items']) $pass = null;
                return null;
            }
            $new = $cur && ($cur['c'] ?? '') !== $client ? (int) $cur['qty'] + $qty - $base : $qty;
            $pass['items'][$pid] = ['qty' => max(0, $new), 'erp' => $cur ? (float) $cur['erp'] : ($erp !== null ? $erp : $liveErp), 'at' => $at, 'by' => $by, 'c' => $client];
            $pass['last'] = $at;
            $pass['by'] = $by;
            return max(0, $new);
        });
    }

    /** $pid's count of $qty was put in the ERP as $applied; a scan made meanwhile stays to be saved. */
    public function markSaved(int $pid, int $qty, int $applied, float $liveErp): void
    {
        $this->locked(function (&$pass) use ($pid, $qty, $applied, $liveErp) {
            if (!$pass || !isset($pass['items'][$pid])) return;
            $i = &$pass['items'][$pid];
            $same = (int) $i['qty'] === $qty;
            $i['qty'] = max(0, (int) $i['qty'] + $applied - $qty);
            $i['erp'] = $liveErp;
            $i['c'] = '';
            if ($same) $i['saved'] = true; else unset($i['saved']);
        });
    }

    public function close(): void
    {
        $this->locked(function (&$pass) { $pass = null; });
    }
}
