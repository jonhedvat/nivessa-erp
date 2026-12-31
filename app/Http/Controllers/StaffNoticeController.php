<?php

namespace App\Http\Controllers;

use DB;
use Illuminate\Http\Request;

/** Staff pop-up that has to be acknowledged once per login (Sarah 2026-12-31). */
class StaffNoticeController extends Controller
{
    const CURRENT = 'pay-rates-2027-01-01';

    /** True while this person still has to acknowledge the current notice. */
    public static function pendingFor($userId)
    {
        try {
            $done = DB::table('staff_notice_acks')
                ->where('user_id', (int) $userId)->where('notice_key', self::CURRENT)->exists();
        } catch (\Throwable $e) {
            return false; // never let the pop-up take a page down
        }
        return !$done;
    }

    public function acknowledge(Request $request)
    {
        $signature = trim((string) $request->input('signature'));
        if (mb_strlen($signature) < 2 || mb_strlen($signature) > 120) {
            return response()->json(['success' => false], 422);
        }
        // First signature stands; signing again never overwrites it.
        DB::table('staff_notice_acks')->insertOrIgnore([
            'user_id' => (int) auth()->id(), 'notice_key' => self::CURRENT,
            'signature' => $signature, 'acknowledged_at' => now()->toDateTimeString(),
        ]);
        return response()->json(['success' => true]);
    }

    /**
     * Admins: clear a signature made by mistake (someone signed on a coworker's
     * open login). The pop-up comes back for that login. The row is kept, voided.
     */
    public function clear($userId)
    {
        $n = DB::table('staff_notice_acks')
            ->where('user_id', (int) $userId)->where('notice_key', self::CURRENT)
            ->update(['notice_key' => self::CURRENT . ':void-' . time()]);
        \Log::info('staff notice signature cleared', ['user_id' => (int) $userId, 'by' => (int) auth()->id(), 'rows' => $n]);
        return redirect('/admin/staff-notice')->with('status', [
            'success' => $n ? 1 : 0,
            'msg' => $n ? 'Signature cleared. The message will show again on that login.' : 'There was no signature to clear.',
        ]);
    }

    /** Admins: who has and hasn't acknowledged it. */
    public function index(Request $request)
    {
        $people = DB::table('users as u')
            ->leftJoin('staff_notice_acks as a', function ($j) {
                $j->on('a.user_id', '=', 'u.id')->where('a.notice_key', self::CURRENT);
            })
            ->where('u.business_id', $request->session()->get('user.business_id'))
            ->where('u.user_type', 'user')
            ->where('u.allow_login', 1)
            ->where('u.status', 'active')
            ->whereNull('u.deleted_at')
            ->orderByRaw('a.acknowledged_at IS NOT NULL')
            ->orderBy('u.first_name')
            ->get(['u.id', 'u.first_name', 'u.last_name', 'a.signature', 'a.acknowledged_at']);

        return view('admin.staff_notice', ['people' => $people]);
    }
}
