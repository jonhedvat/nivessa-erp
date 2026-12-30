<?php

namespace App\Http\Controllers;

use App\Services\StaffSessions;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;

class StillSignedInController extends Controller
{
    public function __invoke(Request $request)
    {
        try {
            $live = StaffSessions::pageTokenIsLive((string) $request->query('t'));
        } catch (DecryptException $e) {
            $live = true; // unreadable token: never kick someone out over it
        }
        return response()->json(['live' => $live])->header('Cache-Control', 'no-store');
    }
}
