<?php

namespace App\Http\Controllers;

use App\Services\BasementEvents;
use App\Services\WebsiteBridge;
use Illuminate\Http\Request;

/** The POS "Basement event" pop-up: availability check and photo upload. */
class BasementEventController extends Controller
{
    public function check(Request $request)
    {
        $this->guard();
        $d = BasementEvents::clean($request->all());
        if (!is_array($d)) {
            return response()->json(['success' => false, 'message' => $d]);
        }
        $r = BasementEvents::check((int) $request->session()->get('user.business_id'), $d);
        return response()->json(['success' => true, 'taken' => $r['taken'], 'warning' => $r['warning']]);
    }

    public function photo(Request $request)
    {
        $this->guard();
        $file = $request->file('image');
        if (!$file || !$file->isValid() || strpos((string) $file->getMimeType(), 'image/') !== 0) {
            return response()->json(['success' => false, 'message' => 'Pick an image file.']);
        }
        $r = WebsiteBridge::adminUpload('POST', '/upload/venue-image', [], ['image' => $file]);
        $url = (string) ($r['data']['path'] ?? '');
        return response()->json(empty($r['success']) || $url === ''
            ? ['success' => false, 'message' => 'The photo did not upload.']
            : ['success' => true, 'url' => $url]);
    }

    protected function guard(): void
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
    }
}
