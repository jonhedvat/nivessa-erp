<?php

namespace App\Utils;

use Illuminate\Support\Facades\Cache;

// Pages the "Search ERP" box (top of the sidebar) can find. Built per user from
// the same sidebar menu they see, the reports list, and the extra pages in
// resources/data/erp_search.json, so nobody is offered a page they can't open.
// To teach it new wording, add words to that file. It also learns: the page
// people pick for a search comes up first next time.
class ErpSearchIndex
{
    const PICKS_FILE = 'app/erp-search-picks.json';
    const MAX_QUERIES = 2000;

    // Same page, same key: path + query + hash without the domain.
    public static function pathOf($url)
    {
        $p = parse_url((string) $url);
        $path = '/' . trim((string) ($p['path'] ?? ''), '/');
        return $path . (!empty($p['query']) ? '?' . $p['query'] : '') . (!empty($p['fragment']) ? '#' . $p['fragment'] : '');
    }

    public static function normalize($q)
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $q)));
    }

    // [['t' title, 's' section, 'u' path, 'k' keywords, 'd' description, 'p' team visits, 'm' my visits, 'l' learned searches], ...]
    public static function forUser($menu, $user)
    {
        $data = json_decode((string) @file_get_contents(resource_path('data/erp_search.json')), true) ?: [];
        $keywords = $data['keywords'] ?? [];
        $pages = [];
        $add = function ($title, $section, $url, $extra = '', $desc = '') use (&$pages, $keywords) {
            // Drop count badges like <span class="label">3</span>.
            $title = trim(html_entity_decode(strip_tags(preg_replace('/<span\b.*?<\/span>/is', '', (string) $title)), ENT_QUOTES));
            $path = self::pathOf($url);
            if ($title === '' || $path === '/' || strpos($path, '/#') === 0) {
                return;
            }
            if (isset($pages[$path])) {
                // Already listed: keep the first name, remember the other one.
                $pages[$path]['k'] = trim($pages[$path]['k'] . ', ' . $title, ', ');
                if ($pages[$path]['d'] === '') {
                    $pages[$path]['d'] = $desc;
                }
                return;
            }
            $pages[$path] = [
                't' => $title, 's' => $section, 'u' => $path,
                'k' => trim(($keywords[$path] ?? '') . ', ' . $extra, ', '), 'd' => $desc,
            ];
        };

        foreach ($menu ? $menu->getItems() : [] as $item) {
            $childs = (array) $item->getChilds();
            if (!$childs) {
                $add($item->title, '', $item->getUrl());
                continue;
            }
            $section = trim(strip_tags(preg_replace('/<span\b.*?<\/span>/is', '', (string) $item->title)));
            foreach ($childs as $c) {
                $add($c->title, $section, $c->getUrl());
            }
        }

        $isAdmin = $user->hasRole('Admin#' . session('business.id'));
        foreach (\App\Http\Controllers\ReportsHubController::catalog() as $section) {
            foreach ($section['reports'] as $r) {
                if (!empty($r['admin_only']) && !$isAdmin) {
                    continue;
                }
                try {
                    $add($r['name'], 'Reports', action($r['action']), '', $r['desc'] ?? '');
                } catch (\Throwable $e) {
                    // Report whose page no longer exists.
                }
            }
        }

        foreach ($data['extras'] ?? [] as $x) {
            if (!empty($x['a']) && !$isAdmin) {
                continue;
            }
            if (!empty($x['g']) && !$isAdmin && !array_filter($x['g'], function ($g) use ($user) { return $user->can($g); })) {
                continue;
            }
            $add($x['t'], $x['s'], $x['u'], $x['k'] ?? '');
        }

        $visits = NavUsage::visits($user->id);
        $learned = [];
        foreach (self::picks() as $q => $hits) {
            foreach ((array) $hits as $path => $n) {
                if (isset($pages[$path])) {
                    $learned[$path][$q] = (int) $n;
                }
            }
        }
        foreach ($pages as $path => $p) {
            // Pages split only by ?type= or #part share one visit count, so don't
            // credit both with it.
            $key = NavUsage::keyFor(parse_url($path, PHP_URL_PATH));
            $pages[$path]['p'] = $visits['all'][$key] ?? 0;
            $pages[$path]['m'] = strpos($path, '#') === false && strpos($path, 'close_register') === false ? ($visits['mine'][$key] ?? 0) : 0;
            if (!empty($learned[$path])) {
                arsort($learned[$path]);
                $pages[$path]['l'] = array_slice($learned[$path], 0, 12, true);
            }
        }
        $pages = array_values($pages);
        // The AI guess picks from this same list, so it can't suggest a page
        // this person has no access to.
        Cache::put('erp-search-pages:' . $user->id, array_map(function ($p) {
            return ['t' => $p['t'], 's' => $p['s'], 'u' => $p['u'], 'k' => mb_substr($p['k'] !== '' ? $p['k'] : $p['d'], 0, 160)];
        }, $pages), 86400);
        return $pages;
    }

    // Artists we carry whose name looks like a typo of a page word ("prince" is
    // one letter from "price"), so the box looks up stock for them first.
    // Only the look-alikes are sent to the browser. Worked out once a day.
    public static function lookalikeArtists(array $pages, $businessId)
    {
        $vocab = [];
        foreach ($pages as $p) {
            foreach (explode(' ', self::plain($p['t'] . ' ' . $p['k'])) as $w) {
                if ($w !== '') {
                    $vocab[$w] = true;
                }
            }
        }
        ksort($vocab);
        $key = 'erp-search-artists:' . $businessId . ':' . md5(implode(' ', array_keys($vocab)));
        return Cache::remember($key, 86400, function () use ($vocab, $businessId) {
            $names = Cache::remember('erp-search-artist-names:' . $businessId, 86400, function () use ($businessId) {
                return \DB::table('products')->where('business_id', $businessId)->whereNotNull('artist')->where('artist', '!=', '')
                    ->groupBy('artist')->havingRaw('COUNT(*) >= 3')->pluck('artist')->all();
            });
            $byLetter = [];
            foreach (array_keys($vocab) as $w) {
                $w = (string) $w; // "2024" comes back as a number
                if (strlen($w) >= 4) {
                    $byLetter[$w[0]][] = $w;
                }
            }
            $seen = [];
            $out = [];
            foreach ($names as $name) {
                // "Last, First" is typed "First Last".
                $parts = explode(',', $name);
                $name = self::plain(count($parts) === 2 ? $parts[1] . ' ' . $parts[0] : $name);
                $words = explode(' ', $name);
                if (count($words) > 3) {
                    continue;
                }
                foreach ($words as $w) {
                    if (!isset($seen[$w])) {
                        $seen[$w] = self::looksLikeTypo($w, $byLetter);
                    }
                    if ($seen[$w]) {
                        $out[$name] = true;
                        break;
                    }
                }
            }
            return array_map('strval', array_keys($out));
        });
    }

    // Same typo distance as near() in erp-search.js. A word that is a page word,
    // or the start of one, is not a typo.
    private static function looksLikeTypo($w, array $byLetter)
    {
        $len = strlen($w);
        if ($len < 4) {
            return false;
        }
        $max = $len >= 7 ? 2 : 1;
        $sorted = count_chars($w, 1);
        $close = false;
        foreach ($byLetter[$w[0]] ?? [] as $v) {
            if (strpos($v, $w) === 0) {
                return false;
            }
            $d = levenshtein($w, $v);
            if ($d <= $max || ($d === 2 && count_chars($v, 1) == $sorted)) {
                $close = true;
            }
        }
        return $close;
    }

    // Same as norm() in erp-search.js.
    private static function plain($s)
    {
        $s = str_replace(["'", '’', '&'], ['', '', ' and '], mb_strtolower((string) $s));
        return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    public static function pagesFor($userId)
    {
        return Cache::get('erp-search-pages:' . $userId, []);
    }

    public static function picks()
    {
        $file = storage_path(self::PICKS_FILE);
        return is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
    }

    public static function recordPick($q, $path)
    {
        $fh = @fopen(storage_path(self::PICKS_FILE), 'c+');
        if (!$fh) {
            return;
        }
        flock($fh, LOCK_EX);
        $data = json_decode((string) stream_get_contents($fh), true) ?: [];
        $hits = $data[$q] ?? [];
        $hits[$path] = ($hits[$path] ?? 0) + 1;
        unset($data[$q]); // re-add at the end so the oldest searches drop off first
        $data[$q] = $hits;
        if (count($data) > self::MAX_QUERIES) {
            $data = array_slice($data, -self::MAX_QUERIES, null, true);
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data));
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}
