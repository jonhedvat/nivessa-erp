<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The inventory part of a #shift-notes post, filled in by the ERP (Sarah
 * 12/28/26: "can this be automatic for inventory ppl?"): what they counted,
 * what is not finished, which order lists are ready for Jon, what arrived and
 * what they could not find. Shown on every shift note, and posted by itself at
 * clock-out when the person has not posted one for that work yet.
 *
 * Read only, except for one small log of copied order lists and received
 * orders (nothing else in the ERP says who did those).
 */
class InventoryShiftNote
{
    const LOG_FILE = 'inventory-shift-log.json';
    const LOG_DAYS = 14;

    const KINDS = ['vinyl-new' => 'Sealed vinyl', 'vinyl-used' => 'Used vinyl', 'cd-new' => 'Sealed CDs', 'cd-used' => 'Used CDs', 'kallax' => 'Kallax'];
    const FORMATS = ['vinyl' => 'vinyl', 'cd' => 'CD', 'cassette' => 'cassette', 'comics' => 'comics', 'other' => 'other'];

    // ---- Things only the click knows --------------------------------------

    /** $type: 'list' (order list copied) or 'received' (order marked Received). Never throws. */
    public static function log(string $type, int $businessId, int $userId, array $row): void
    {
        try {
            $path = storage_path('app/' . self::LOG_FILE);
            $h = @fopen($path . '.lock', 'c');
            if (!$h || !flock($h, LOCK_EX)) return;
            try {
                $cut = now()->subDays(self::LOG_DAYS)->toDateTimeString();
                $rows = array_values(array_filter(self::readLog(), function ($r) use ($cut) { return ($r['at'] ?? '') >= $cut; }));
                $rows[] = ['type' => $type, 'business_id' => $businessId, 'user_id' => $userId, 'at' => now()->toDateTimeString()] + $row;
                if (file_put_contents($path . '.tmp', json_encode($rows)) !== false) rename($path . '.tmp', $path);
            } finally {
                flock($h, LOCK_UN);
                fclose($h);
            }
        } catch (\Throwable $e) {
            \Log::warning('inventory shift log failed: ' . $e->getMessage());
        }
    }

    protected static function readLog(): array
    {
        $j = json_decode((string) @file_get_contents(storage_path('app/' . self::LOG_FILE)), true);
        return is_array($j) ? $j : [];
    }

    // ---- What they did ----------------------------------------------------

    /** Everything this person did with inventory between two times, or null when nothing. Never throws. */
    public static function build(int $businessId, int $userId, string $from, string $to): ?array
    {
        try {
            $first = trim((string) DB::table('users')->where('id', $userId)->value('first_name'));
            $out = ['titles' => 0, 'sections' => [], 'open' => [], 'lists' => [], 'received' => [], 'packages' => [], 'to_price' => 0, 'missing_titles' => 0, 'missing_copies' => 0];
            if ($first !== '') {
                self::counts($out, $businessId, $first, $from, $to);
                self::missing($out, $businessId, $first, $from, $to);
            }
            self::logged($out, $businessId, $userId, $from, $to);
            self::packages($out, $businessId, $userId, $from, $to);
            return $out['titles'] || $out['open'] || $out['lists'] || $out['received'] || $out['packages'] ? $out : null;
        } catch (\Throwable $e) {
            \Log::warning('inventory shift summary failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Written during or after these hours? Skips reading the big files at every register close. */
    protected static function touchedSince(string $path, string $from): bool
    {
        return is_file($path) && filemtime($path) >= strtotime($from);
    }

    protected static function counts(array &$out, int $businessId, string $first, string $from, string $to): void
    {
        $mine = function ($r) use ($first, $from, $to) {
            return ($r['at'] ?? '') >= $from && ($r['at'] ?? '') <= $to && strcasecmp(trim((string) ($r['by'] ?? '')), $first) === 0;
        };

        // Sealed sections scanned but not finished.
        $openKeys = [];
        foreach (glob(storage_path('app/shelf-pass/' . $businessId . '-*.json')) ?: [] as $f) {
            if (!self::touchedSince($f, $from) || !preg_match('/^\d+-(\d+)-(.+)-(\d+)\.json$/', basename($f), $m)) continue;
            $pass = (new ShelfCountPass($businessId, (int) $m[1], $m[2], (int) $m[3]))->get();
            $n = $pass ? count(array_filter($pass['items'], $mine)) : 0;
            if (!$n) continue;
            $openKeys[$m[1] . ':' . $m[2] . '|' . $m[3]] = true;
            $out['open'][] = ['name' => self::sectionName($m[2], (int) $m[3]), 'scanned' => count($pass['items'])];
        }

        if (!self::touchedSince(storage_path('app/reorder-' . $businessId . '.json'), $from)) return;
        $state = app(ReorderService::class)->loadState($businessId);
        foreach ($state['counts'] as $key => $c) {
            if (!$mine($c)) continue;
            $out['titles']++;
            $bin = (string) ($c['bin_key'] ?? '');
            if ($bin === '' || isset($openKeys[explode(':', $key)[0] . ':' . $bin])) continue;
            list($kind, $sub) = array_pad(explode('|', $bin, 2), 2, '');
            $label = explode(' / ', (string) ($c['bin'] ?? ''), 2);
            $group = self::KINDS[$kind] ?? $label[0];
            $name = $kind === 'kallax' ? $sub : ($sub === '0' ? '' : ($label[1] ?? ''));
            if ($group !== '') $out['sections'][$group][$name] = true;
        }
        foreach ($state['family_counts'] ?? [] as $rows) {
            foreach ((array) $rows as $key => $c) {
                if (!is_array($c) || !$mine($c)) continue;
                $out['titles']++;
                $out['sections'][strpos($key, 'magazines') === 0 ? 'Magazines' : 'Comics'][''] = true;
            }
        }
        foreach ($out['sections'] as $group => $names) {
            $names = array_map('strval', array_keys($names));
            natcasesort($names);
            $out['sections'][$group] = array_values(array_filter($names, 'strlen'));
        }
    }

    protected static function sectionName(string $kind, int $sub): string
    {
        $group = self::KINDS[$kind] ?? (string) DB::table('categories')->where('id', (int) substr($kind, 4))->value('name');
        $name = $sub ? (string) DB::table('categories')->where('id', $sub)->value('name') : '';
        return trim($group . ' ' . $name);
    }

    protected static function missing(array &$out, int $businessId, string $first, string $from, string $to): void
    {
        if (!self::touchedSince(storage_path('app/shelf-missing-' . $businessId . '.json'), $from)) return;
        foreach (app(ReorderService::class)->loadMissing($businessId) as $r) {
            if (($r['at'] ?? '') < $from || ($r['at'] ?? '') > $to || strcasecmp(trim((string) ($r['by'] ?? '')), $first) !== 0) continue;
            $out['missing_titles']++;
            $out['missing_copies'] += (int) round((float) ($r['units'] ?? 0));
        }
    }

    protected static function logged(array &$out, int $businessId, int $userId, string $from, string $to): void
    {
        foreach (self::readLog() as $r) {
            if ((int) ($r['user_id'] ?? 0) !== $userId || (int) ($r['business_id'] ?? 0) !== $businessId || ($r['at'] ?? '') < $from || ($r['at'] ?? '') > $to) continue;
            if ($r['type'] === 'list') {
                // Copied again after a change: the last copy is the one in the cart.
                $out['lists'][$r['supplier'] . '|' . $r['format'] . '|' . $r['location_id']] = [
                    'name' => trim($r['supplier'] . ' ' . (self::FORMATS[$r['format']] ?? '')), 'titles' => (int) $r['titles']];
            } elseif ($r['type'] === 'received') {
                $out['received'][(int) $r['purchase_id']] = trim((string) $r['name']);
            }
        }
        $out['lists'] = array_values($out['lists']);
        $out['received'] = array_values($out['received']);
    }

    protected static function packages(array &$out, int $businessId, int $userId, string $from, string $to): void
    {
        if (!\Schema::hasTable('receiving_packages')) return;
        $rows = DB::table('receiving_packages')->where('business_id', $businessId)->where('received_by', $userId)
            ->whereBetween('created_at', [$from, $to])->get(['id', 'package_type', 'distributor', 'status']);
        $types = ['mail' => 'envelope', 'box' => 'box', 'bag' => 'bag', 'retail_delivery' => 'delivery', 'listening_event' => 'listening party box'];
        $open = [];
        foreach ($rows as $r) {
            $name = trim($r->distributor . ' ' . ($types[$r->package_type] ?? 'package'));
            $out['packages'][$name] = ($out['packages'][$name] ?? 0) + 1;
            if ($r->status === 'open') $open[] = $r->id;
        }
        if ($open) {
            $out['to_price'] = (int) DB::table('receiving_items')->whereIn('receiving_package_id', $open)->where('status', '!=', 'priced')->count();
        }
    }

    // ---- How it reads -----------------------------------------------------

    /** The note, one line per fact: [emoji, text]. Text uses Slack *bold*. */
    public static function lines(?array $i): array
    {
        if (!$i) return [];
        $s = function ($n, $word) { return $n . ' ' . $word . ($n === 1 ? '' : 's'); };
        $lines = [];
        if ($i['titles']) {
            $bits = [];
            foreach ($i['sections'] as $group => $names) {
                $more = count($names) - 8;
                $bits[] = $group . ($names ? ': ' . implode(', ', array_slice($names, 0, 8)) . ($more > 0 ? ' and ' . $more . ' more' : '') : '');
            }
            $lines[] = ['1234', 'Counted *' . $s($i['titles'], 'title') . '*' . ($bits ? ' (' . implode(' · ', $bits) . ')' : '')];
        }
        foreach ($i['open'] as $o) $lines[] = ['hourglass_flowing_sand', 'Not finished: *' . $o['name'] . '* (' . $s($o['scanned'], 'title') . ' scanned so far)'];
        if ($i['missing_copies']) $lines[] = ['mag', 'Could not find *' . ($i['missing_copies'] === 1 ? '1 copy' : $i['missing_copies'] . ' copies') . '* of ' . $s($i['missing_titles'], 'title')];
        if ($i['lists']) {
            $lines[] = ['shopping_trolley', 'Ready for Jon to review: *' . implode(', ', array_map(function ($l) use ($s) { return $l['name'] . ' cart (' . $s($l['titles'], 'title') . ')'; }, $i['lists'])) . '*'];
        }
        $in = array_map(function ($n) { return $n . ' order'; }, $i['received']);
        foreach ($i['packages'] as $name => $n) $in[] = $n . ' ' . $name . ($n > 1 ? (substr($name, -1) === 'x' ? 'es' : 's') : '');
        if ($in) $lines[] = ['inbox_tray', 'Arrived: *' . implode(', ', $in) . '*' . ($i['to_price'] ? ' (' . $s($i['to_price'], 'item') . ' still to price)' : '')];
        return $lines;
    }

    // ---- At clock-out -----------------------------------------------------

    /**
     * They just clocked out: post the inventory work that is not in a shift
     * note yet. Runs after the response, so clocking out is never slower.
     */
    public static function onClockOut($punch, string $outAt): void
    {
        try {
            if (!config('nivessa.shift_notes_enabled')) return;
            app()->terminating(function () use ($punch, $outAt) {
                try {
                    $user = \App\User::find($punch->user_id);
                    if (!$user) return;
                    $from = self::lastNoteAt((int) $user->id, (string) $punch->clock_in_at, $outAt) ?: (string) $punch->clock_in_at;
                    $did = self::build((int) $punch->business_id, (int) $user->id, $from, $outAt);
                    // A title or two while helping someone is not an inventory shift.
                    if (!$did || ($did['titles'] < 5 && !$did['open'] && !$did['lists'] && !$did['received'] && !$did['packages'])) return;
                    app(\App\Http\Controllers\CashRegisterController::class)->postClockOutNote(
                        $user, (int) $punch->business_id, TimeClockService::storeName((int) $punch->business_id, $punch->location_id), $from, $outAt);
                } catch (\Throwable $e) {
                    \Log::warning('clock-out shift note failed: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            \Log::warning('clock-out shift note failed: ' . $e->getMessage());
        }
    }

    /** End of the last note this person posted since clocking in (End Shift or register close), or null. */
    public static function lastNoteAt(int $userId, string $in, string $out): ?string
    {
        $last = null;
        foreach (array_unique([substr($in, 0, 10), substr($out, 0, 10)]) as $day) {
            foreach (glob(storage_path('app/shift-notes/' . $day . '/*.json')) ?: [] as $f) {
                if (!preg_match('/^(register|endshift)-(\d+)-/', basename($f), $m)) continue;
                if ($m[1] === 'endshift' && (int) $m[2] !== $userId) continue;
                if ($m[1] === 'register' && (int) DB::table('cash_registers')->where('id', (int) $m[2])->value('user_id') !== $userId) continue;
                $d = json_decode((string) @file_get_contents($f), true);
                $end = (string) ($d['shift_end'] ?? '');
                if (!empty($d['posted_to_slack']) && $end >= $in && $end <= $out && $end > (string) $last) $last = $end;
            }
        }
        return $last;
    }
}
