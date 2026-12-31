<?php

namespace App\Http\Controllers\WebsiteAdmin;

use App\Contact;
use App\CustomerWant;
use App\Http\Controllers\Controller;
use App\Services\WantStock;
use App\Services\WebsiteBridge;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Who wants what (Sarah, 2026-12-29). Website rows (hearts and requests) come
 * from the nivessa.com API; Customer Wants are the ones staff take in store.
 */
class WishlistsController extends Controller
{
    use WaContentHelpers;

    const PER_PAGE = 50;

    public function index(Request $request)
    {
        $this->guardStaff();
        $tab = (string) $request->input('tab', 'waiting');
        if (!in_array($tab, ['waiting', 'here', 'emailed', 'closed'], true)) {
            $tab = 'waiting';
        }
        $from = (string) $request->input('from', '');
        $q = trim((string) $request->input('q', ''));

        $resp = WebsiteBridge::erp('GET', '/wishlists', null, 30);
        $rows = array_merge(!empty($resp['success']) ? ($resp['rows'] ?? []) : [], $this->inStoreRows($request));

        $artists = self::artistDemand($rows);
        $artist = (string) $request->input('artist', '');

        $rows = array_filter($rows, function ($r) use ($from, $q, $artist) {
            if ($artist !== '' && WantStock::artistKey($r['artist'] ?? '') !== $artist) {
                return false;
            }
            if ($from === 'store' && $r['kind'] !== 'store') {
                return false;
            }
            if ($from === 'request' && $r['kind'] !== 'request') {
                return false;
            }
            if ($from === 'heart' && $r['kind'] !== 'heart') {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $hay = mb_strtolower(implode(' ', [$r['name'] ?? '', $r['email'] ?? '', $r['artist'] ?? '', $r['title'] ?? '', $r['notes'] ?? '', $r['phone'] ?? '']));
            foreach (preg_split('/\s+/', mb_strtolower($q)) as $word) {
                if (mb_strpos($hay, $word) === false) {
                    return false;
                }
            }
            return true;
        });

        $byTab = ['waiting' => [], 'here' => [], 'emailed' => [], 'closed' => []];
        foreach ($rows as $r) {
            $byTab[self::tabOf($r)][] = $r;
        }
        $list = $byTab[$tab];
        // Asked in store first, then newest (Sarah, 2026-12-30).
        usort($list, function ($a, $b) {
            return [$b['kind'] === 'store', strtotime($b['createdAt'] ?? '') ?: 0] <=> [$a['kind'] === 'store', strtotime($a['createdAt'] ?? '') ?: 0];
        });
        $page = max(1, (int) $request->input('page', 1));
        $shown = $this->withStock(array_slice($list, ($page - 1) * self::PER_PAGE, self::PER_PAGE), $request);
        $pager = new LengthAwarePaginator(
            $shown, count($list), self::PER_PAGE, $page,
            ['path' => url('/wishlists'), 'query' => array_filter(['tab' => $tab, 'from' => $from, 'q' => $q, 'artist' => $artist])]
        );

        return view('website_admin.content.wishlists', [
            'rows' => $pager,
            'counts' => array_map('count', $byTab),
            'tab' => $tab,
            'from' => $from,
            'q' => $q,
            'artist' => $artist,
            'artists' => $artists,
            'site' => rtrim((string) ($resp['site'] ?? 'https://nivessa.com'), '/'),
            'bridgeError' => empty($resp['success']) ? ($resp['message'] ?? 'Could not load website wishlists.') : null,
        ]);
    }

    /**
     * Artists with 2+ requests not closed yet, most customers first (Sarah, 2026-12-30).
     * [artistKey => ['name' =>, 'requests' =>, 'customers' =>]]
     */
    protected static function artistDemand(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $key = WantStock::artistKey($r['artist'] ?? '');
            if ($key === '' || self::tabOf($r) === 'closed') {
                continue;
            }
            $who = mb_strtolower(trim((string) ($r['email'] ?? ''))) ?: 'c' . ($r['contactId'] ?? $r['customerId'] ?? $r['id']);
            $by[$key]['name'] = $by[$key]['name'] ?? trim((string) $r['artist']);
            $by[$key]['requests'] = ($by[$key]['requests'] ?? 0) + 1;
            $by[$key]['who'][$who] = true;
        }
        $out = [];
        foreach ($by as $key => $a) {
            if ($a['requests'] > 1) {
                $out[$key] = ['name' => $a['name'], 'requests' => $a['requests'], 'customers' => count($a['who'])];
            }
        }
        uasort($out, function ($a, $b) {
            return [$b['customers'], $b['requests'], $a['name']] <=> [$a['customers'], $a['requests'], $b['name']];
        });
        return $out;
    }

    /** Adds 'have' = live units, in total and per store, to the rows on this page. */
    protected function withStock(array $rows, Request $request): array
    {
        $stock = WantStock::forWants(
            (int) $request->session()->get('user.business_id'),
            array_map(function ($r) {
                return ['artist' => $r['artist'] ?? '', 'title' => $r['title'] ?? '', 'format' => self::websiteFormat((string) ($r['format'] ?? ''))];
            }, $rows),
            function ($category) {
                return self::websiteFormat($category);
            }
        );
        foreach ($rows as $i => $r) {
            $rows[$i]['have'] = $stock[$i];
        }
        return $rows;
    }

    /** Website wishlist for the customer pulled up at the register, matched by email. */
    public function forContact($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $contact = Contact::where('business_id', $business_id)->findOrFail($id);
        $email = trim((string) $contact->email);
        if ($email === '' || strpos($email, '@') === false) {
            return response()->json(['rows' => []]);
        }
        $resp = WebsiteBridge::erp('GET', '/wishlists?email=' . rawurlencode($email), null, 8);
        $rows = array_values(array_filter($resp['rows'] ?? [], function ($r) {
            return in_array($r['status'], ['open', 'notified'], true);
        }));
        return response()->json(['rows' => array_map(function ($r) {
            return [
                'label' => self::label($r),
                'format' => $r['format'] ?? '',
                'in_stock' => !empty($r['match']),
                'preorder' => !empty($r['match']['preorder']),
            ];
        }, array_slice($rows, 0, 50))]);
    }

    public function setStatus($id, Request $request)
    {
        $this->guardStaff();
        $status = $request->input('status') === 'open' ? 'open' : 'done';
        return $this->bridgeBack(
            WebsiteBridge::erp('PATCH', '/wishlists/request/' . $id, ['status' => $status]),
            $status === 'done' ? 'Closed. They won\'t be emailed about it.' : 'Open again. They\'ll be emailed when it comes in.'
        );
    }

    public static function label(array $r): string
    {
        $artist = trim((string) ($r['artist'] ?? ''));
        $title = trim((string) ($r['title'] ?? ''));
        if ($title === '') {
            return $artist !== '' ? $artist . ', anything by them' : '';
        }
        // Many listings already start with the artist's name.
        if ($artist === '' || mb_stripos($title, $artist) === 0) {
            return $title;
        }
        return $artist . ', ' . $title;
    }

    /** Staff type "LP", "45", "cd"; the website groups them as Vinyl, CD... Blank = any. */
    protected static function websiteFormat(string $format): string
    {
        $f = mb_strtolower($format);
        if (preg_match('/vinyl|\blp\b|\b45\b|7"|12"/', $f)) {
            return 'Vinyl';
        }
        if (preg_match('/cassette|tape/', $f)) {
            return strpos($f, 'vhs') !== false ? 'VHS' : 'Cassette';
        }
        if (preg_match('/dvd|blu/', $f)) {
            return 'DVD / Blu-ray';
        }
        if (strpos($f, 'vhs') !== false) {
            return 'VHS';
        }
        return preg_match('/\bcds?\b/', $f) ? 'CD' : '';
    }

    protected static function tabOf(array $r): string
    {
        if (!in_array($r['status'], ['open', 'notified'], true)) {
            return 'closed';
        }
        if (!empty($r['match'])) {
            return 'here';
        }
        return $r['status'] === 'notified' ? 'emailed' : 'waiting';
    }

    /** Customer Wants in the same shape as the website rows. */
    protected function inStoreRows(Request $request): array
    {
        $wants = CustomerWant::with(['contact', 'location'])
            ->where('business_id', $request->session()->get('user.business_id'))
            ->orderByDesc('created_at')
            ->limit(3000)
            ->get();
        if ($wants->isEmpty()) {
            return [];
        }
        $resp = WebsiteBridge::erp('POST', '/wishlists/match', ['wants' => $wants->map(function ($w) {
            return ['artist' => (string) $w->artist, 'title' => (string) $w->title, 'format' => self::websiteFormat((string) $w->format)];
        })->values()->all()], 20);
        $matches = $resp['matches'] ?? [];

        $rows = [];
        foreach ($wants->values() as $i => $w) {
            $c = $w->contact;
            $rows[] = [
                'id' => $w->id,
                'kind' => 'store',
                'contactId' => $w->contact_id,
                'name' => $c ? (trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')) ?: (string) $c->name) : '',
                'email' => $c->email ?? '',
                'phone' => $w->phone ?: ($c->mobile ?? ''),
                'artist' => (string) $w->artist,
                'title' => (string) $w->title,
                'format' => (string) $w->format,
                'notes' => (string) $w->notes,
                'store' => $w->location->name ?? '',
                'status' => $w->status === 'active' ? 'open' : 'done',
                'createdAt' => $w->created_at ? $w->created_at->toIso8601String() : null,
                'match' => $w->status === 'active' ? ($matches[$i] ?? null) : null,
            ];
        }
        return $rows;
    }
}
