<?php

namespace App\Http\Controllers;

use App\Services\Ebay\EbayListingService;
use Illuminate\Http\Request;

class EbayListingController extends Controller
{
    protected function guardListing(Request $request)
    {
        $user = auth()->user();
        if (!$user || (!$user->can('product.update') && !$user->can('superadmin'))) {
            abort(403, 'Unauthorized action.');
        }
    }

    protected function businessId(Request $request)
    {
        return (int) $request->session()->get('user.business_id');
    }

    public function list(Request $request, $id)
    {
        $this->guardListing($request);
        $service = new EbayListingService($this->businessId($request));
        if ($request->has('bin')) {
            $bin = mb_substr(trim((string) $request->input('bin')), 0, 80);
            if ($bin === '') {
                return response()->json(['success' => false, 'msg' => 'Enter a bin number so packers can find it when it sells.']);
            }
            \App\Product::where('business_id', $this->businessId($request))->where('id', (int) $id)->update(['bin_position' => $bin]);
        }
                $result = $service->listProduct((int) $id, $request->input('location_id') ? (int) $request->input('location_id') : null);
        return response()->json($result);
    }

    public function bulkList(Request $request)
    {
        $this->guardListing($request);
        $service = new EbayListingService($this->businessId($request));
        $result = $service->bulkList($request->input('product_ids', []));
        return response()->json($result);
    }

    public function preflight(Request $request, $id)
    {
        $this->guardListing($request);
        $service = new EbayListingService($this->businessId($request));
        return response()->json($service->preflight((int) $id, $request->query('location_id') ? (int) $request->query('location_id') : null));
    }

    public function readiness(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            abort(403, 'Unauthorized action.');
        }
        $service = new EbayListingService($this->businessId($request));
        return response()->json($service->readiness());
    }

    /**
     * Web photo candidates for a product with no photo: Discogs covers for the
     * artist/title, then eBay listing photos. Staff approve one at a time.
     */
    public function photoCandidates(Request $request, $id)
    {
        $this->guardListing($request);
        $bid = $this->businessId($request);
        $p = \App\Product::where('business_id', $bid)->findOrFail((int) $id);
        $artist = trim((string) ($p->artist ?? ''));
        $title = trim((string) $p->name);
        if ($artist !== '') { // names often repeat the artist: "Artist - Artist – Title"
            $title = trim(preg_replace('/^(' . preg_quote($artist, '/') . '\s*[-–—:]\s*)+/iu', '', $title)) ?: $title;
        }
        $catName = (string) \App\Category::where('id', $p->category_id)->value('name');
        $out = [];
        $seen = [];
        $custom = trim((string) $request->query('q', ''));
        $add = function ($url, $source, $label) use (&$out, &$seen) {
            $url = trim((string) $url);
            if (stripos($url, 'http://') === 0) $url = 'https://' . substr($url, 7);
            $url = preg_replace('#/s-l\d+\.(jpg|jpeg|png|webp)#i', '/s-l1600.$1', $url); // eBay thumbs -> full size
            if ($url === '' || isset($seen[$url]) || !$this->allowedPhotoHost($url)) return;
            if (preg_match('/spacer\.gif|\/images\/default/i', $url)) return;
            $seen[$url] = true;
            $out[] = ['url' => $url, 'source' => $source, 'title' => mb_substr((string) $label, 0, 120)];
        };

        $isMusic = preg_match('/vinyl|\bcds?\b|cassette|7"|45|\blp/i', $catName);

        if ($custom !== '') {
            // Pasted image link from anywhere on the web.
            if (preg_match('#^https?://\S+$#i', $custom) && !preg_match('#discogs\.com/.*(release|master)/#i', $custom)) {
                if ($this->publicHostIp($custom)) {
                    $out[] = ['url' => $custom, 'source' => 'Link', 'title' => 'Pasted link'];
                }
                return response()->json(['candidates' => $out, 'query' => $custom]);
            }
            try {
                $d = new \App\Services\DiscogsService($bid);
                // Discogs release link or number: every photo of that release.
                if (preg_match('#release/(\d+)#i', $custom, $mm) || preg_match('/^r?(\d{3,})$/i', $custom, $mm)) {
                    $res = $d->getReleaseById((int) $mm[1]);
                    $data = json_decode(json_encode($res['data'] ?? []), true) ?: [];
                    $label = trim(($data['artists_sort'] ?? '') . ' - ' . ($data['title'] ?? ''), ' -');
                    foreach (($data['images'] ?? []) as $n => $img) {
                        $add($img['uri'] ?? '', 'Discogs', $label . ' (photo ' . ($n + 1) . ')');
                    }
                } elseif (preg_match('#master/(\d+)#i', $custom, $mm) && ($rid = $d->getMasterMainRelease((int) $mm[1]))) {
                    $data = json_decode(json_encode($d->getReleaseById((int) $rid)['data'] ?? []), true) ?: [];
                    foreach (($data['images'] ?? []) as $n => $img) {
                        $add($img['uri'] ?? '', 'Discogs', ($data['title'] ?? '') . ' (photo ' . ($n + 1) . ')');
                    }
                } else {
                    $data = json_decode(json_encode($d->getRelease($custom)['data'] ?? []), true) ?: [];
                    foreach (array_slice($data['results'] ?? [], 0, 10) as $r) {
                        $add($r['cover_image'] ?? '', 'Discogs', ($r['title'] ?? '') . (!empty($r['format']) ? ' (' . implode(', ', (array) $r['format']) . ')' : ''));
                    }
                }
            } catch (\Throwable $e) {
            }
            if (!preg_match('#discogs\.com|^r?\d{3,}$#i', $custom)) {
                try {
                    $e = new \App\Services\EbayService($bid);
                    if ($e->isConfigured()) {
                        $res = $e->browseSearch(['q' => mb_substr($custom, 0, 100), 'limit' => 15]);
                        foreach (($res['itemSummaries'] ?? []) as $it) {
                            $add($it['image']['imageUrl'] ?? '', 'eBay', $it['title'] ?? '');
                        }
                    }
                } catch (\Throwable $e) {
                }
            }
            return response()->json(['candidates' => $out, 'query' => $custom]);
        }

        if ($isMusic || $artist !== '') {
            try {
                $d = new \App\Services\DiscogsService($bid);
                $res = $artist !== '' ? $d->getRelease(null, $artist, $title) : $d->getRelease($title);
                $data = json_decode(json_encode($res['data'] ?? []), true) ?: [];
                $rows = $data['results'] ?? [];
                if (!$rows && $artist !== '') {
                    $data = json_decode(json_encode($d->getRelease($artist . ' ' . $title)['data'] ?? []), true) ?: [];
                    $rows = $data['results'] ?? [];
                }
                // Covers in the product's own format (Vinyl / CD / Cassette) first.
                $fmt = preg_match('/cassette/i', $catName) ? 'cassette' : (preg_match('/\bcds?\b/i', $catName) ? 'cd' : (preg_match('/vinyl|7"|45|\blp/i', $catName) ? 'vinyl' : ''));
                if ($fmt !== '') {
                    usort($rows, function ($a, $b) use ($fmt) {
                        $hit = function ($r) use ($fmt) { return stripos(implode(' ', (array) ($r['format'] ?? [])), $fmt) !== false ? 0 : 1; };
                        return $hit($a) - $hit($b);
                    });
                }
                foreach (array_slice($rows, 0, 8) as $r) {
                    $add($r['cover_image'] ?? '', 'Discogs', ($r['title'] ?? '') . (!empty($r['format']) ? ' (' . implode(', ', (array) $r['format']) . ')' : ''));
                }
            } catch (\Throwable $e) {
            }
        }
        try {
            $e = new \App\Services\EbayService($bid);
            if ($e->isConfigured()) {
                $q = trim($artist . ' ' . $title . ($isMusic ? ' ' . preg_replace('/\s*-.*$/', '', $catName) : ''));
                $res = $e->browseSearch(['q' => mb_substr($q, 0, 100), 'limit' => 12]);
                foreach (($res['itemSummaries'] ?? []) as $it) {
                    $add($it['image']['imageUrl'] ?? '', 'eBay', $it['title'] ?? '');
                }
            }
        } catch (\Throwable $e) {
        }

        return response()->json(['candidates' => $out, 'query' => trim($artist . ' - ' . $title, ' -')]);
    }

    /** Save an approved web photo as the product's photo. */
    public function usePhoto(Request $request, $id)
    {
        $this->guardListing($request);
        $bid = $this->businessId($request);
        $p = \App\Product::where('business_id', $bid)->findOrFail((int) $id);
        $url = trim((string) $request->input('url'));
        $ip = $this->publicHostIp($url);
        if (!$ip) {
            return response()->json(['success' => false, 'msg' => 'That link is not a public web address.'], 422);
        }
        $parts = parse_url($url);
        $port = (int) ($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => [$parts['host'] . ':' . $port . ':' . $ip], // pin the checked IP
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'NivessaPlaylist/1.0 +https://playlist.nivessa.com',
        ]);
        $bytes = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!$bytes || $code !== 200 || strlen($bytes) > 12 * 1024 * 1024) {
            return response()->json(['success' => false, 'msg' => 'Could not download that photo. Try another.'], 422);
        }
        $info = @getimagesizefromstring($bytes);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if (!$info || !$ext || $info[0] < 150 || $info[1] < 150) {
            return response()->json(['success' => false, 'msg' => 'That photo is too small or not a JPG/PNG/GIF. Try another.'], 422);
        }
        $name = time() . '_' . $p->id . '_web.' . $ext;
        $dir = public_path('uploads/' . config('constants.product_img_path'));
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if (file_put_contents($dir . '/' . $name, $bytes) === false) {
            return response()->json(['success' => false, 'msg' => 'Could not save the photo on the server.'], 500);
        }
        $p->image = $name;
        $p->save();
        return response()->json(['success' => true, 'msg' => 'Photo saved to the product.']);
    }

    /** Resolved public IPv4 for an http(s) URL, or null for private/internal hosts. */
    private function publicHostIp($url)
    {
        if (!preg_match('#^https?://#i', (string) $url)) return null;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost') return null;
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
        return $ip;
    }

    private function allowedPhotoHost($url)
    {
        if (stripos((string) $url, 'https://') !== 0) return false;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return in_array($host, ['i.discogs.com', 'img.discogs.com', 'i.ebayimg.com'], true);
    }
}
