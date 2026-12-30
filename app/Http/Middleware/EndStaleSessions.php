<?php

namespace App\Http\Middleware;

use App\Services\StaffSessions;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/** Signs out logins that were ended by closing the register. See StaffSessions. */
class EndStaleSessions
{
    public function handle($request, Closure $next)
    {
        // The time clock never needs an ERP login, so it keeps working.
        if ($request->is('clock', 'clock/*') || !$request->hasSession()) {
            return $next($request);
        }
        if (!StaffSessions::isStale(Auth::user(), $request->session())) {
            return $next($request);
        }

        // Not Auth::logout(): that would also cancel "remember me" on the
        // login this person may have just started on another computer.
        $request->session()->invalidate();
        Cookie::queue(Cookie::forget(Auth::guard()->getRecallerName()));

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['success' => false, 'signed_out' => true, 'msg' => 'You were signed out because this register was closed. Please sign in again.'], 401);
        }
        return redirect('/login')->with('register_closed', true);
    }
}
