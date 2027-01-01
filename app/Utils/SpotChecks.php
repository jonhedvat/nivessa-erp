<?php

namespace App\Utils;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Spot Checks (Sarah 2026-12-31): every couple of weeks a manager grades each
 * store section (StoreSections). Everyone on the section gets an alert in the
 * left menu and sees the grades and comments.
 */
class SpotChecks
{
    const SETTINGS = 'spot_check_settings.json';
    const DEFAULT_WEEKS = 2;
    const WEEK_CHOICES = [1, 2, 3, 4];

    /** Graded 1 to 10: key => [label, what a 10 looks like]. */
    const SCORES = [
        'cleanliness'     => ['Cleanliness', '10 = spotless'],
        'alphabetization' => ['Alphabetization', '10 = all in order'],
        'tabs'            => ['Missing / needed tabs', '10 = no tabs missing'],
        'browse'          => ['Ease of browse (space)', '10 = easy to flip through'],
    ];
    const FULLNESS = ['full' => 'Too full', 'right' => 'Just right', 'lack' => 'Lack of product'];

    public static function weeks()
    {
        $d = Storage::exists(self::SETTINGS) ? json_decode(Storage::get(self::SETTINGS), true) : [];
        $w = (int) ($d['weeks'] ?? 0);
        return in_array($w, self::WEEK_CHOICES, true) ? $w : self::DEFAULT_WEEKS;
    }

    public static function setWeeks($weeks)
    {
        Storage::put(self::SETTINGS, json_encode(['weeks' => (int) $weeks]));
    }

    /** Checks this person hasn't opened yet. Never breaks a page (it runs in the menu). */
    public static function unseenCount($businessId, $userId)
    {
        try {
            return (int) DB::table('spot_check_people as p')
                ->join('spot_checks as s', 's.id', '=', 'p.spot_check_id')
                ->where('s.business_id', (int) $businessId)->whereNull('s.deleted_at')
                ->where('p.user_id', (int) $userId)->whereNull('p.seen_at')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** How many sections at a store are due. Never breaks a page. */
    public static function dueCount($businessId, $store)
    {
        try {
            return count(array_filter(self::sections($businessId, $store), function ($s) {
                return $s['due'];
            }));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** A store's sections with their latest check, next due date and whether it is due. */
    public static function sections($businessId, $store)
    {
        $store = StoreSections::storeKey($store);
        $ids = DB::table('spot_checks')->where('business_id', (int) $businessId)->where('store', $store)
            ->whereNull('deleted_at')->groupBy('section_id')->selectRaw('MAX(id) as id')->pluck('id')->all();
        $last = [];
        foreach (self::load($ids) as $c) {
            $last[$c->section_id] = $c;
        }
        $days = self::weeks() * 7;
        $out = [];
        foreach (StoreSections::forStore($businessId, $store) as $s) {
            $c = $last[$s['id']] ?? null;
            $next = $c ? Carbon::parse($c->created_at)->startOfDay()->addDays($days) : null;
            $out[] = [
                'id' => $s['id'],
                'name' => $s['name'],
                'rules' => (array) ($s['rules'] ?? []),
                'requirements' => (string) ($s['requirements'] ?? ''),
                'people' => array_values(array_map('intval', (array) ($s['employee_ids'] ?? []))),
                'last' => $c,
                'next' => $next,
                'due' => !$next || $next->lte(Carbon::today()),
            ];
        }
        return $out;
    }

    /** Load checks newest first, with notes decoded, average and who was told. */
    public static function load(array $ids)
    {
        if (!$ids) {
            return [];
        }
        $rows = DB::table('spot_checks as s')->leftJoin('users as u', 'u.id', '=', 's.checked_by')
            ->whereIn('s.id', $ids)->whereNull('s.deleted_at')->orderByDesc('s.id')
            ->get(['s.*', 'u.first_name as by_first', 'u.last_name as by_last']);
        $told = DB::table('spot_check_people as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.spot_check_id', $ids)
            ->get(['p.spot_check_id', 'p.user_id', 'p.seen_at', 'u.first_name', 'u.last_name'])->groupBy('spot_check_id');
        $out = [];
        foreach ($rows as $r) {
            $r->notes = json_decode((string) $r->notes, true) ?: [];
            $r->avg = self::average($r);
            $r->by = trim($r->by_first . ' ' . $r->by_last);
            $r->told = $told->get($r->id, collect());
            $out[] = $r;
        }
        return $out;
    }

    public static function average($check)
    {
        $sum = 0;
        foreach (array_keys(self::SCORES) as $k) {
            $sum += (int) $check->$k;
        }
        return round($sum / count(self::SCORES), 1);
    }

    /** user id => name. */
    public static function names($businessId, array $ids)
    {
        $out = [];
        foreach (DB::table('users')->where('business_id', (int) $businessId)->whereIn('id', $ids ?: [0])
            ->orderBy('first_name')->get(['id', 'first_name', 'last_name']) as $u) {
            $out[(int) $u->id] = trim($u->first_name . ' ' . $u->last_name);
        }
        return $out;
    }

    /**
     * Save one section's grades and alert everyone on it. With $id it changes
     * that check, and everyone is alerted again.
     */
    public static function save($businessId, $store, array $section, array $data, $by, $id = null)
    {
        return DB::transaction(function () use ($businessId, $store, $section, $data, $by, $id) {
            $now = Carbon::now()->toDateTimeString();
            $row = $data + [
                'section_name' => mb_substr($section['name'], 0, 80),
                'requirements' => ($section['requirements'] ?? '') !== '' ? $section['requirements'] : null,
                'checked_by' => (int) $by,
                'updated_at' => $now,
            ];
            if ($id) {
                DB::table('spot_checks')->where('id', $id)->update($row);
            } else {
                $id = DB::table('spot_checks')->insertGetId($row + [
                    'business_id' => (int) $businessId,
                    'store' => StoreSections::storeKey($store),
                    'section_id' => $section['id'],
                    'created_at' => $now,
                ]);
            }
            DB::table('spot_check_people')->where('spot_check_id', $id)->delete();
            foreach (array_unique(array_map('intval', (array) ($section['employee_ids'] ?? []))) as $uid) {
                DB::table('spot_check_people')->insert(['spot_check_id' => $id, 'user_id' => $uid]);
            }
            return (int) $id;
        });
    }
}
