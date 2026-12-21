<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One record per customer (Sarah, 2026-10-20: "make sure all customers have
 * 1 record w all their history on it"). Customers sharing an email are
 * merged into the one with the most sales (oldest on a tie): every row that
 * points at a duplicate (sales, store credit log, pickups, preorders, ...)
 * is moved to the kept record, store credit and points are added together,
 * and the duplicate is soft-deleted. Every change is saved to
 * storage/app/customer-merges/ so a merge can be undone.
 */
class CustomerMergeController extends Controller
{
    const SUM = ['balance', 'lifetime_purchases', 'loyalty_points', 'total_rp', 'total_rp_expired', 'total_rp_used'];
    /** Copied onto the kept record only when it has none. */
    const FILL = ['email', 'mobile', 'dob', 'address_line_1', 'city', 'state', 'zip_code', 'favorite_genres'];

    private function guard()
    {
        if (!auth()->user()->can('customer.update')) abort(403, 'Unauthorized action.');
    }

    /** Tables (other than contacts) with a contact_id column. */
    private function refTables(): array
    {
        // MySQL returns information_schema names in upper case, so alias them
        $rows = DB::select("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME = 'contact_id' AND TABLE_NAME <> 'contacts'", [DB::getDatabaseName()]);
        return array_values(array_unique(array_map(fn($r) => (string) $r->t, $rows)));
    }

    /** [email => [contact rows, kept first]] */
    private function groups(int $biz): array
    {
        $rows = DB::table('contacts')->where('business_id', $biz)->whereNull('deleted_at')
            ->whereIn('type', ['customer', 'both'])->where(function ($q) { $q->whereNull('is_default')->orWhere('is_default', 0); })
            ->whereNotNull('email')->where('email', '!=', '')->where('email', 'not like', '%@nivessa.com')
            ->whereIn(DB::raw('LOWER(TRIM(email))'), function ($q) use ($biz) {
                $q->select(DB::raw('LOWER(TRIM(email))'))->from('contacts')->where('business_id', $biz)->whereNull('deleted_at')
                    ->whereIn('type', ['customer', 'both'])->whereNotNull('email')->where('email', '!=', '')
                    ->groupBy(DB::raw('LOWER(TRIM(email))'))->havingRaw('COUNT(*) > 1');
            })
            ->get(['id', 'name', 'email', 'mobile', 'contact_id', 'balance', 'created_at']);
        if ($rows->isEmpty()) return [];
        $sales = DB::table('transactions')->whereIn('contact_id', $rows->pluck('id'))->groupBy('contact_id')
            ->select('contact_id', DB::raw('COUNT(*) n'))->pluck('n', 'contact_id');
        $out = [];
        foreach ($rows->groupBy(fn($r) => strtolower(trim($r->email))) as $email => $g) {
            $g = $g->map(function ($r) use ($sales) { $r->sales = (int) ($sales[$r->id] ?? 0); return $r; })
                ->sort(fn($a, $b) => [$b->sales, $a->id] <=> [$a->sales, $b->id])->values();
            if ($g->count() > 1) $out[$email] = $g->all();
        }
        ksort($out);
        return $out;
    }

    public function index(Request $request)
    {
        $this->guard();
        $groups = $this->groups((int) $request->session()->get('user.business_id'));
        $undo = collect(glob(storage_path('app/customer-merges/*.json')) ?: [])->sort()->last();
        return view('contact.merge_customers', ['groups' => $groups, 'phoneGroups' => $this->phoneGroups((int) $request->session()->get('user.business_id')), 'tables' => $this->refTables(), 'lastRun' => $undo ? basename($undo) : null]);
    }

    public function merge(Request $request)
    {
        $this->guard();
        @set_time_limit(0);
        $biz = (int) $request->session()->get('user.business_id');
        $tables = $this->refTables();
        // Never remove a record without moving its sales (Sarah, 2026-10-20)
        if (!in_array('transactions', $tables, true)) {
            return redirect('/admin/merge-customers')->with('status', ['success' => 0, 'msg' => 'Stopped: could not find the sales table, nothing was merged.']);
        }
        $log = ['at' => date('c'), 'by' => auth()->user()->id, 'merges' => []];
        $done = 0;
        foreach ($this->groups($biz) as $email => $g) {
            $keep = array_shift($g);
            $log['merges'][] = $this->mergeInto($keep->id, array_map(fn($d) => $d->id, $g), $tables, 'same email');
            $done++;
        }
        $this->saveLog($log);
        return redirect('/admin/merge-customers')->with('status', ['success' => 1, 'msg' => "Merged {$done} customers. Each now has one record with all their history."]);
    }

    private function saveLog(array $log): string
    {
        $dir = storage_path('app/customer-merges');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $name = date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 6) . '.json';
        file_put_contents($dir . '/' . $name, json_encode($log));
        return $name;
    }

    /**
     * Move everything from $dupIds onto $keepId: every row pointing at a
     * duplicate moves over, credit and points are added together, a missing
     * email/phone is filled from the duplicate, the duplicate is soft-deleted.
     * Returns the undo entry.
     */
    private function mergeInto(int $keepId, array $dupIds, array $tables, string $why, ?string $name = null): array
    {
        return DB::transaction(function () use ($keepId, $dupIds, $tables, $why, $name) {
            $entry = ['keep' => $keepId, 'dups' => []];
            $keepRow = (array) DB::table('contacts')->where('id', $keepId)->lockForUpdate()->first();
            $entry['email'] = $keepRow['email'] ?? null;
            $add = array_fill_keys(self::SUM, 0);
            $fill = [];
            foreach ($dupIds as $dupId) {
                $dupRow = (array) DB::table('contacts')->where('id', $dupId)->lockForUpdate()->first();
                $moved = [];
                foreach ($tables as $t) {
                    $ids = DB::table($t)->where('contact_id', $dupId)->pluck('id')->all();
                    if ($ids) {
                        DB::table($t)->whereIn('id', $ids)->update(['contact_id' => $keepId]);
                        $moved[$t] = $ids;
                    }
                }
                foreach (self::SUM as $c) if (array_key_exists($c, $dupRow)) $add[$c] += (float) $dupRow[$c];
                foreach (self::FILL as $c) {
                    if (array_key_exists($c, $keepRow) && trim((string) $keepRow[$c]) === '' && trim((string) ($dupRow[$c] ?? '')) !== '' && !isset($fill[$c])) $fill[$c] = $dupRow[$c];
                }
                DB::table('contacts')->where('id', $dupId)->update([
                    'deleted_at' => now(),
                    'balance_notes' => trim(($dupRow['balance_notes'] ?? '') . "\n" . date('Y-m-d H:i') . ' merged into ' . ($keepRow['contact_id'] ?? '#' . $keepId) . ' (' . $why . ')'),
                ] + array_fill_keys(array_values(array_intersect(self::SUM, array_keys($dupRow))), 0));
                $entry['dups'][] = ['id' => $dupId, 'row' => $dupRow, 'moved' => $moved];
            }
            $upd = $fill;
            foreach (self::SUM as $c) if (array_key_exists($c, $keepRow) && $add[$c] != 0) $upd[$c] = (float) $keepRow[$c] + $add[$c];
            if ($name !== null && trim($name) !== '' && trim($name) !== (string) $keepRow['name']) {
                $upd += array_intersect_key($this->nameFields(trim($name)), $keepRow);
            }
            $codes = implode(', ', array_map(fn($d) => $d['row']['contact_id'] ?? ('#' . $d['id']), $entry['dups']));
            $upd['balance_notes'] = trim(($keepRow['balance_notes'] ?? '') . "\n" . date('Y-m-d H:i') . ' merged in ' . $codes . ' (' . $why . '); credit and points added');
            DB::table('contacts')->where('id', $keepId)->update($upd);
            $entry['keep_before'] = array_intersect_key($keepRow, array_flip(array_merge(self::SUM, self::FILL, ['balance_notes', 'name', 'first_name', 'middle_name', 'last_name', 'prefix'])));
            return $entry;
        });
    }

    /** name + first/last split, for a cashier-picked spelling. */
    private function nameFields(string $name): array
    {
        $parts = preg_split('/\s+/', $name);
        $first = array_shift($parts);
        return ['name' => $name, 'prefix' => null, 'first_name' => $first, 'middle_name' => null, 'last_name' => $parts ? implode(' ', $parts) : null];
    }

    private function customer(int $biz, $id)
    {
        return DB::table('contacts')->where('business_id', $biz)->where('id', (int) $id)->whereNull('deleted_at')
            ->whereIn('type', ['customer', 'both'])->first();
    }

    private static function digits($phone): string
    {
        $d = preg_replace('/\D/', '', (string) $phone);
        if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
        return $d;
    }

    /** Customer page "Merge duplicate": search for the other record. */
    public function candidates(Request $request, $id)
    {
        $this->guard();
        $biz = (int) $request->session()->get('user.business_id');
        $me = $this->customer($biz, $id);
        if (!$me) return ['success' => false, 'msg' => 'Customer not found.'];
        $q = trim((string) $request->input('q', ''));
        $base = DB::table('contacts')->where('business_id', $biz)->whereNull('deleted_at')->whereIn('type', ['customer', 'both'])
            ->where('id', '!=', $me->id)->where(function ($w) { $w->whereNull('is_default')->orWhere('is_default', 0); });
        if ($q === '') {
            // Suggestions: same phone or same email
            $d = self::digits($me->mobile);
            $base->where(function ($w) use ($me, $d) {
                $any = false;
                if (strlen($d) >= 7) { $w->orWhere('mobile', 'like', '%' . substr($d, -7) . '%'); $any = true; }
                if (trim((string) $me->email) !== '') { $w->orWhere(DB::raw('LOWER(TRIM(email))'), strtolower(trim($me->email))); $any = true; }
                if (!$any) $w->whereRaw('1 = 0');
            });
        } else {
            $d = self::digits($q);
            $base->where(function ($w) use ($q, $d) {
                $w->where('name', 'like', '%' . $q . '%')->orWhere('email', 'like', '%' . $q . '%')->orWhere('contact_id', $q);
                if (strlen($d) >= 4) $w->orWhere('mobile', 'like', '%' . $d . '%');
            });
        }
        $rows = $base->orderBy('name')->limit(25)->get(['id', 'name', 'contact_id', 'mobile', 'email', 'balance', 'loyalty_points', 'created_at']);
        if ($q === '') {
            $md = self::digits($me->mobile);
            $rows = $rows->filter(fn($r) => (strlen($md) >= 7 && self::digits($r->mobile) === $md) || (trim((string) $me->email) !== '' && strtolower(trim((string) $r->email)) === strtolower(trim($me->email))))->values();
        }
        $sales = $rows->isEmpty() ? collect() : DB::table('transactions')->whereIn('contact_id', $rows->pluck('id'))->groupBy('contact_id')
            ->select('contact_id', DB::raw('COUNT(*) n'))->pluck('n', 'contact_id');
        return ['success' => true, 'suggested' => $q === '', 'data' => $rows->map(fn($r) => [
            'id' => $r->id, 'name' => $r->name, 'code' => $r->contact_id, 'mobile' => $r->mobile, 'email' => $r->email,
            'credit' => (float) $r->balance, 'points' => (int) $r->loyalty_points, 'sales' => (int) ($sales[$r->id] ?? 0),
            'added' => $r->created_at ? date('m/d/y', strtotime($r->created_at)) : '',
        ])->all()];
    }

    /**
     * Merge chosen records into one. keep_id = record that stays (its
     * customer code), dup_ids = records folded into it, name = spelling to keep.
     */
    public function mergeSelected(Request $request)
    {
        $this->guard();
        $biz = (int) $request->session()->get('user.business_id');
        $keep = $this->customer($biz, $request->input('keep_id'));
        $dupIds = array_values(array_unique(array_map('intval', (array) $request->input('dup_ids', []))));
        $dups = array_filter(array_map(fn($i) => $this->customer($biz, $i), $dupIds));
        $back = $request->input('back') === 'admin' ? '/admin/merge-customers' : null;
        $fail = function ($msg) use ($request, $back) {
            if ($request->expectsJson() || $request->ajax()) return ['success' => false, 'msg' => $msg];
            return redirect($back ?: '/contacts')->with('status', ['success' => 0, 'msg' => $msg]);
        };
        if (!$keep) return $fail('Customer to keep not found.');
        if (!$dups || count($dups) !== count($dupIds)) return $fail('Customer to merge in not found (maybe already merged).');
        if (in_array($keep->id, $dupIds, true)) return $fail('Pick two different customers.');
        if ($keep->is_default || collect($dups)->contains(fn($d) => $d->is_default)) return $fail('The Walk-In Customer can\'t be merged.');
        $tables = $this->refTables();
        if (!in_array('transactions', $tables, true)) return $fail('Stopped: could not find the sales table, nothing was merged.');
        $entry = $this->mergeInto($keep->id, array_map(fn($d) => $d->id, $dups), $tables, 'merged by ' . trim(auth()->user()->first_name . ' ' . auth()->user()->last_name), $request->input('name'));
        $file = $this->saveLog(['at' => date('c'), 'by' => auth()->user()->id, 'merges' => [$entry]]);
        $after = DB::table('contacts')->where('id', $keep->id)->first(['name', 'contact_id', 'balance', 'loyalty_points']);
        $msg = 'Merged into ' . $after->name . ' (' . $after->contact_id . '). Store credit $' . number_format((float) $after->balance, 2) . ', ' . (int) $after->loyalty_points . ' points.';
        if ($request->expectsJson() || $request->ajax()) return ['success' => true, 'msg' => $msg, 'url' => url('/contacts/' . $keep->id), 'undo' => $file];
        return redirect($back ?: '/contacts/' . $keep->id)->with('status', ['success' => 1, 'msg' => $msg]);
    }

    /** Customers sharing a phone number: [digits => [rows, kept first]] */
    private function phoneGroups(int $biz): array
    {
        $rows = DB::table('contacts')->where('business_id', $biz)->whereNull('deleted_at')->whereIn('type', ['customer', 'both'])
            ->where(function ($q) { $q->whereNull('is_default')->orWhere('is_default', 0); })
            ->whereNotNull('mobile')->where('mobile', '!=', '')
            ->get(['id', 'name', 'email', 'mobile', 'contact_id', 'balance', 'loyalty_points', 'created_at']);
        $by = [];
        foreach ($rows as $r) { $d = self::digits($r->mobile); if (strlen($d) >= 10 && !preg_match('/^(\d)\1+$/', $d)) $by[$d][] = $r; }
        $by = array_filter($by, fn($g) => count($g) > 1 && count($g) <= 6);
        if (!$by) return [];
        $ids = collect($by)->flatten(1)->pluck('id');
        $sales = DB::table('transactions')->whereIn('contact_id', $ids)->groupBy('contact_id')->select('contact_id', DB::raw('COUNT(*) n'))->pluck('n', 'contact_id');
        foreach ($by as $d => $g) {
            $by[$d] = collect($g)->map(function ($r) use ($sales) { $r->sales = (int) ($sales[$r->id] ?? 0); return $r; })
                ->sort(fn($a, $b) => [$b->sales, $a->id] <=> [$a->sales, $b->id])->values()->all();
        }
        ksort($by);
        return $by;
    }

    /** Undo the latest merge run from its saved file. */
    public function undo(Request $request)
    {
        $this->guard();
        $file = collect(glob(storage_path('app/customer-merges/*.json')) ?: [])->sort()->last();
        $pick = basename((string) $request->input('file', ''));
        if ($pick !== '' && preg_match('/^[\w\-]+\.json$/', $pick) && is_file(storage_path('app/customer-merges/' . $pick))) $file = storage_path('app/customer-merges/' . $pick);
        if (!$file) return redirect('/admin/merge-customers');
        $log = json_decode(file_get_contents($file), true);
        foreach (array_reverse($log['merges'] ?? []) as $m) {
            DB::transaction(function () use ($m) {
                foreach ($m['dups'] as $d) {
                    foreach ($d['moved'] as $t => $ids) DB::table($t)->whereIn('id', $ids)->update(['contact_id' => $d['id']]);
                    $restore = array_intersect_key($d['row'], array_flip(array_merge(self::SUM, ['balance_notes', 'deleted_at'])));
                    DB::table('contacts')->where('id', $d['id'])->update($restore);
                }
                DB::table('contacts')->where('id', $m['keep'])->update($m['keep_before']);
            });
        }
        rename($file, $file . '.undone');
        return redirect('/admin/merge-customers')->with('status', ['success' => 1, 'msg' => $pick !== '' ? 'Undid that merge.' : 'Undid the last merge.']);
    }
}
