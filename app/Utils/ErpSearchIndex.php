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
