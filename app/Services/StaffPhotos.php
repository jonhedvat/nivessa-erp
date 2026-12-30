<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Employee faces from the About Us page on nivessa.com, so staff can see
 * whose login a screen is on (Sarah, 2026-12-29). A photo added there shows
 * up here within a few hours. If the site has none, uses the photo on their
 * ERP profile, else null (callers show initials).
 *
 * People are matched by first name, and only when exactly one active login
 * has that name, so nobody gets someone else's face.
 */
class StaffPhotos
{
    const SITE = 'https://nivessa.com';
    const FILE = 'staff-photos.json';
    const HOURS = 6;
    // Site name (lowercase) => ERP first name, where they differ.
    const ALIASES = ['zak' => 'zakary', 'audio andy' => 'andy'];
    // About Us keeps these two off the page or without a photo on purpose.
    const SKIP = ['davis', 'goldnbrown'];

    private static $map = null;

    public static function url($userId): ?string
    {
        if (self::$map === null) {
            try {
                self::$map = self::build();
            } catch (\Throwable $e) {
                \Log::warning('staff photos failed: ' . $e->getMessage());
                self::$map = [];
            }
        }
        return self::$map[(int) $userId] ?? null;
    }

    /** Round face (or colored initials) for next to a name. Size in px. */
    public static function face($userId, $name, int $size = 40): string
    {
        $colors = \App\Http\Controllers\TeamProgressController::AVATAR_COLORS;
        return '<span class="staff-face" title="' . e($name) . '" style="position:relative;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;overflow:hidden;vertical-align:middle;'
            . 'border-radius:50%;width:' . $size . 'px;height:' . $size . 'px;font-size:' . (int) round($size * 0.4) . 'px;font-weight:700;line-height:1;color:#fff;background:'
            . $colors[((int) $userId) % count($colors)] . '">' . e(self::initials($name)) . self::img($userId, $name) . '</span>';
    }

    /** The photo alone, covering its initials circle. Empty when none. */
    public static function img($userId, $name): string
    {
        $url = self::url($userId);
        return $url === null ? '' : '<img src="' . e($url) . '" alt="' . e($name) . '" onerror="this.remove()" '
            . 'style="position:absolute;top:0;left:0;width:100%;height:100%;max-width:none;margin:0;border:0;border-radius:50%;object-fit:cover;object-position:50% 20%">';
    }

    public static function initials($name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name));
        return mb_strtoupper(mb_substr($parts[0] ?? '?', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
    }

    private static function build(): array
    {
        $users = DB::table('users')->where('business_id', 1)->whereNull('deleted_at')
            ->where('status', 'active')->where('allow_login', 1)
            ->get(['id', 'first_name', 'username']);
        $byName = [];
        foreach ($users as $u) {
            $byName[self::first($u->first_name)][] = (int) $u->id;
        }

        $map = [];
        $media = DB::table('media')->where('model_type', \App\User::class)
            ->whereIn('model_id', $users->pluck('id'))->get(['model_id', 'file_name']);
        foreach ($media as $m) {
            $map[(int) $m->model_id] = asset('/uploads/media/' . rawurlencode($m->file_name));
        }
        foreach (self::sitePhotos() as $name => $url) {
            $ids = $byName[self::ALIASES[$name] ?? self::first($name)] ?? [];
            if (count($ids) === 1) {
                $map[$ids[0]] = $url;
            }
        }
        return $map;
    }

    private static function first($name): string
    {
        return mb_strtolower(preg_split('/\s+/', trim((string) $name))[0] ?? '');
    }

    /** [lowercase site name => photo URL], re-read from the site every few hours. */
    private static function sitePhotos(): array
    {
        $disk = Storage::disk('local');
        $saved = $disk->exists(self::FILE) ? (json_decode($disk->get(self::FILE), true) ?: []) : [];
        if (($saved['next'] ?? 0) > time()) {
            return $saved['photos'] ?? [];
        }

        // Hold off other page loads, and retry in 10 minutes if this fails.
        $photos = $saved['photos'] ?? [];
        $disk->put(self::FILE, json_encode(['next' => time() + 600, 'photos' => $photos]));

        $ctx = stream_context_create(['http' => ['timeout' => 3, 'header' => "User-Agent: Mozilla/5.0 (Nivessa ERP)\r\n"]]);
        $data = json_decode((string) @file_get_contents(self::SITE . '/api/v1/pages/slug/about-us', false, $ctx), true);
        $fresh = [];
        foreach ($data['data']['content']['sections'] ?? [] as $section) {
            $team = $section['data'] ?? [];
            if (empty($team['members']) || !is_array($team['members'])) {
                continue;
            }
            $people = $team['members'];
            if (!empty($team['founder']['name'])) {
                $people[] = $team['founder'];
            }
            foreach ($people as $p) {
                $name = mb_strtolower(trim((string) ($p['name'] ?? '')));
                $src = trim((string) ($p['photo'] ?? $p['image'] ?? ''));
                if ($name === '' || $src === '' || strpos($src, 'default-member') !== false || in_array($name, self::SKIP, true)) {
                    continue;
                }
                if ($src[0] === '/') {
                    $src = self::SITE . $src;
                }
                if (strpos($src, 'https://') === 0) {
                    $fresh[$name] = $src;
                }
            }
        }
        if ($fresh) {
            $photos = $fresh;
            $disk->put(self::FILE, json_encode(['next' => time() + self::HOURS * 3600, 'photos' => $photos]));
        }
        return $photos;
    }
}
