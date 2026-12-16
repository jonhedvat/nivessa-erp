<?php

namespace App\Services;

use App\Http\Controllers\DiscogsInventoryImportController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Discogs -> ERP inventory sync (Jon 12/14). Walks the seller's For Sale listings
 * newest first and creates the ERP product for any listing the ERP doesn't have
 * (same as the admin import page: Discogs Warehouse, DG-{listing id}, kallax from
 * the Discogs location). Only adds; never edits or deletes.
 *
 * Used by the nightly full run (nivessa:discogs-inventory-sync) and the kallax
 * page's "Sync from Discogs" button (newest few pages). A full run also saves how
 * many listings Discogs has per location, so each kallax page can show
 * "Discogs has N here, ERP has M".
 */
class DiscogsInventorySyncService
{
    const COUNTS_FILE = 'discogs-kallax-counts.json';
    // A full pass that the shared account's rate limit cuts short picks up here next run (Jon 12/14).
    const PROGRESS_FILE = 'discogs-kallax-sync-progress.json';

    public static function username(DiscogsService $svc, string $fallback = 'nivessa'): string
    {
        $u = (string) Cache::get('discogs_seller_username', '');
        if ($u !== '') return $u;
        $u = $svc->identityUsername();
        if ($u !== '') { Cache::put('discogs_seller_username', $u, now()->addDays(7)); return $u; }
        return $fallback;
    }

    /**
     * @param  array  $opt  commit, max_pages (0 = all), retries, retry_sleep, page_sleep_us, log (callable)
     */
    public static function run(int $businessId, int $userId, array $opt = []): array
    {
        @ini_set('memory_limit', '1024M');
        $commit = !empty($opt['commit']);
        $maxPages = max(0, (int) ($opt['max_pages'] ?? 0));
        $retries = max(1, (int) ($opt['retries'] ?? 12));
        $retrySleep = max(1, (int) ($opt['retry_sleep'] ?? 65));
        $pageSleep = max(0, (int) ($opt['page_sleep_us'] ?? 2000000));
        $log = $opt['log'] ?? function ($m) {};

        $out = ['seen' => 0, 'missing' => 0, 'created' => 0, 'failed' => 0, 'samples' => [], 'created_locations' => [],
            'location_counts' => [], 'pages' => 0, 'pages_read' => 0, 'complete' => false, 'error' => null, 'username' => ''];
        $svc = new DiscogsService($businessId);
        if (!$svc->isConfigured()) { $out['error'] = 'Discogs token not configured.'; return $out; }
        $username = self::username($svc, (string) ($opt['username'] ?? 'nivessa'));
        $out['username'] = $username;

        $ctl = app(DiscogsInventoryImportController::class);
        $known = $ctl->loadImportedListingIdsFromDb();
        $log('Discogs user ' . $username . '; ERP already has ' . count($known) . ' listings.');
        $locationId = $commit ? $ctl->ensureLocationByName($businessId, 'Discogs Warehouse', $userId) : 0;
        $mapper = new DiscogsReleaseImportMapper();
        $page = 1; $pages = 1;
        // Full pass: resume a pass that stopped in the last 36 hours. New listings are always on the
        // first pages, so those are re-read first (adding, not counting), then it jumps ahead.
        $resumeFrom = 0; $skipCountUntil = 0; $prog = null;
        if (!$maxPages && $commit) {
            $prog = self::readJson(self::PROGRESS_FILE);
            if ($prog && !empty($prog['next_page']) && strtotime($prog['started'] ?? '') > time() - 36 * 3600) {
                $resumeFrom = (int) $prog['next_page'];
                $out['location_counts'] = (array) ($prog['counts'] ?? []);
                $out['seen_before'] = (int) ($prog['seen'] ?? 0);
                $skipCountUntil = 5;
                $log("Resuming the full pass at page {$resumeFrom} (started {$prog['started']}).");
            }
        }
        $started = !empty($prog['started']) && $resumeFrom ? $prog['started'] : now()->toDateTimeString();
        do {
            // Staff listing/adding on Discogs right now get the shared budget
            // first (Sarah 12/16: list button stuck on "Discogs is busy").
            for ($w = 0; $w < 120 && (int) \Cache::get('discogs-interactive-until', 0) > time(); $w++) {
                if ($w === 0) $log("page {$page}: staff are using Discogs, pausing");
                sleep(5);
            }
            $resp = null;
            for ($try = 0; $try < $retries; $try++) {
                $resp = $svc->fetchInventoryPage($username, $page, 100, 'For Sale');
                if (empty($resp['error'])) break;
                if ($try === 0 || $try % 4 === 3) $log("page {$page}: " . $resp['error'] . ' (waiting)');
                if ($try < $retries - 1) sleep(!empty($resp['retry']) ? $retrySleep : min(10, $retrySleep));
            }
            if (!empty($resp['error'])) { $out['error'] = "Stopped at page {$page}: " . $resp['error']; $log($out['error']); break; }
            $pages = (int) ($resp['pagination']['pages'] ?? $pages);
            $out['pages'] = $pages; $out['pages_read'] = $page;
            $counting = !$resumeFrom || $page >= $resumeFrom;
            foreach ((array) ($resp['listings'] ?? []) as $row) {
                $out['seen']++;
                $loc = trim((string) ($row['location'] ?? ''));
                if ($counting) $out['location_counts'][$loc] = ($out['location_counts'][$loc] ?? 0) + 1;
                $lid = (int) ($row['id'] ?? 0);
                if ($lid <= 0 || isset($known[$lid])) continue;
                $out['missing']++;
                if (count($out['samples']) < 15) $out['samples'][] = $lid . ' | ' . ($row['release']['description'] ?? '') . ' | ' . $loc . ' | $' . ($row['price']['value'] ?? '');
                if (!$commit) continue;
                try {
                    if ($ctl->createProductFromListing($businessId, $userId, $locationId, $row, $mapper, false)) {
                        $out['created']++; $known[$lid] = true;
                        $out['created_locations'][$loc] = ($out['created_locations'][$loc] ?? 0) + 1;
                    }
                } catch (\Throwable $e) {
                    $out['failed']++;
                    Log::warning('Discogs inventory sync row failed', ['listing_id' => $lid, 'error' => $e->getMessage()]);
                }
            }
            if ($page % 25 === 0) $log("page {$page}/{$pages}: seen {$out['seen']}, missing {$out['missing']}, created {$out['created']}");
            $page++;
            // After re-reading the newest pages, jump to where the stopped pass left off.
            if ($resumeFrom && $page > $skipCountUntil && $page < $resumeFrom) $page = $resumeFrom;
            if ($pageSleep) usleep($pageSleep);
        } while ($page <= $pages && (!$maxPages || $page <= $maxPages));

        $out['complete'] = $out['error'] === null && $out['pages_read'] >= $pages && $pages > 0;
        if (!$maxPages && $commit) {
            if ($out['complete']) {
                // A complete pass knows how many listings Discogs has in every location.
                Storage::put(self::COUNTS_FILE, json_encode(['at' => now()->toDateTimeString(), 'started' => $started,
                    'total' => array_sum($out['location_counts']), 'counts' => $out['location_counts']]));
                Storage::delete(self::PROGRESS_FILE);
            } elseif ($out['pages_read'] > 0) {
                Storage::put(self::PROGRESS_FILE, json_encode(['started' => $started, 'next_page' => $out['pages_read'] + 1,
                    'counts' => $out['location_counts'], 'seen' => ($out['seen_before'] ?? 0) + $out['seen']]));
                $log('Saved progress: next run continues at page ' . ($out['pages_read'] + 1) . '.');
            }
        }
        Cache::put('discogs_inventory_sync_last', ['at' => now()->toDateTimeString(), 'created' => $out['created'], 'seen' => $out['seen'],
            'complete' => $out['complete'], 'max_pages' => $maxPages, 'error' => $out['error']], now()->addDays(30));
        return $out;
    }

    protected static function readJson(string $file): ?array
    {
        try {
            if (!Storage::exists($file)) return null;
            $d = json_decode((string) Storage::get($file), true);
            return is_array($d) ? $d : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Discogs listing counts per raw location from the last complete pass, or null. */
    public static function lastCounts(): ?array
    {
        try {
            if (!Storage::exists(self::COUNTS_FILE)) return null;
            $d = json_decode((string) Storage::get(self::COUNTS_FILE), true);
            return is_array($d) ? $d : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
