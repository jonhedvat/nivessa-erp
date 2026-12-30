<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Signs someone out of the ERP on every computer and phone at once
 * (Sarah, 2026-12-29: closing your register must end all your logins so the
 * next person can't ring on your screen).
 *
 * users.session_epoch goes up by one; each login stores the number it
 * started with (EventServiceProvider), and EndStaleSessions signs out any
 * login whose number no longer matches. Until the migration runs, only
 * "remember me" cookies are cancelled.
 */
class StaffSessions
{
    const KEY = 'session_epoch';

    /** End every login this person has, including "remember me" ones. */
    public static function endAll(int $userId): void
    {
        $set = ['remember_token' => Str::random(60)];
        if (Schema::hasColumn('users', 'session_epoch')) {
            $set['session_epoch'] = DB::raw('session_epoch + 1');
        }
        DB::table('users')->where('id', $userId)->update($set);
    }

    public static function epoch($user): int
    {
        return (int) ($user->session_epoch ?? 0);
    }

    public static function isStale($user, $session): bool
    {
        return $user && self::epoch($user) !== (int) $session->get(self::KEY, 0);
    }

    /** What an open page sends to ask "am I still signed in?". */
    public static function pageToken($user): string
    {
        return Crypt::encryptString($user->id . '|' . self::epoch($user));
    }

    public static function pageTokenIsLive(string $token): bool
    {
        list($id, $epoch) = array_pad(explode('|', Crypt::decryptString($token)), 2, 0);
        $row = DB::table('users')->where('id', (int) $id)->first();
        return $row && self::epoch($row) === (int) $epoch;
    }
}
