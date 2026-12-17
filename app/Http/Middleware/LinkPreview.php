<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Link previews for ERP links sent in iMessage, Slack, etc. (Sarah 12/16/26).
 * Preview bots are never signed in, so they used to get the login page
 * ("Login - ERP"). For a known preview bot asking for a page while signed
 * out, answer with just the page's name and a thumbnail. No data: the name
 * of the page and the month range in the link only.
 */
class LinkPreview
{
    const BOTS = '/facebookexternalhit|Facebot|Twitterbot|Slackbot|WhatsApp|LinkedInBot|Discordbot|TelegramBot|SkypeUriPreview|Applebot|redditbot|Embedly|Pinterest|vkShare|Google-PageRenderer|iMessage/i';

    // path prefix => [title, image]
    const PAGES = [
        'reports/channel-profit'     => ['Profit by Channel Report', 'channel-profit'],
        'accounting'                 => ['Accounting', 'accounting'],
        'website-orders'             => ['Orders', 'orders'],
        'reports/profit-loss'        => ['Profit & Loss', 'profit-loss'],
        'reports/cash-flow'          => ['Cash Flow', 'cash-flow'],
        'reports/lfl-sales'          => ['Like-for-Like Sales', 'lfl'],
        'reports/revenue-drivers'    => ['Revenue Drivers', 'revenue-drivers'],
        'reports/underpriced-sealed' => ['Underpriced Sealed', 'underpriced'],
        'reports/expense-report'     => ['Expense Report', 'expenses'],
        'reports/dead-stock'         => ['Old Stock', 'dead-stock'],
        'window-display'             => ['Window Display', 'window'],
        'tasks'                      => ['Tasks', 'tasks'],
        'payroll'                    => ['Payroll', 'payroll'],
        'reports'                    => ['Reports', 'reports'],
    ];

    public function handle($request, Closure $next)
    {
        // Thumbnail with the page's own name for pages without a fixed one.
        if ($request->isMethod('GET') && $request->path() === 'og-image.png') {
            return self::image((string) $request->query('t', 'Nivessa ERP'));
        }
        // Global middleware (no session yet): preview bots never sign in, and the
        // bot check alone decides. Only page names come back, never data.
        if (!$request->isMethod('GET') || !preg_match(self::BOTS, (string) $request->userAgent()) || $request->is('img/*', 'css/*', 'js/*', 'api/*')) {
            return $next($request);
        }
        $path = trim($request->path(), '/');
        $title = null; $img = 'erp';
        foreach (self::PAGES as $p => $v) {
            if ($path === $p || strpos($path, $p . '/') === 0) { $title = $v[0]; $img = $v[1]; break; }
        }
        if ($title === null) {
            if ($path === '' || $path === 'login' || $path === 'home') {
                $title = 'Nivessa ERP';
            } else {
                $seg = preg_replace('/[^a-z0-9 ]/i', ' ', (string) last(array_filter(explode('/', $path), function ($s) { return !ctype_digit($s); })));
                $title = ucwords(trim(preg_replace('/\s+/', ' ', $seg))) ?: 'Nivessa ERP';
            }
        }
        $desc = 'Nivessa ERP';
        $mf = function ($m) { return preg_match('/^\d{4}-\d{2}$/', (string) $m) ? \Carbon\Carbon::parse($m . '-01')->format('M Y') : null; };
        $f = $mf($request->query('from')); $t = $mf($request->query('to'));
        if ($f && $t) $desc = ($f === $t ? $f : $f . ' to ' . $t) . ' · Nivessa ERP';
        $e = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
        $full = $title === 'Nivessa ERP' ? $title : $title . ' - Nivessa ERP';
        $image = $img === 'erp' && $title !== 'Nivessa ERP'
            ? url('/og-image.png') . '?t=' . rawurlencode($title) . '&v=1'
            : url('/img/og/' . $img . '.png') . '?v=4';
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $e($full) . '</title>'
            . '<meta property="og:type" content="website"><meta property="og:site_name" content="Nivessa ERP">'
            . '<meta property="og:title" content="' . $e($full) . '"><meta property="og:description" content="' . $e($desc) . '">'
            . '<meta property="og:url" content="' . $e($request->fullUrl()) . '">'
            . '<meta property="og:image" content="' . $e($image) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">'
            . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="' . $e($full) . '"><meta name="twitter:image" content="' . $e($image) . '">'
            . '<meta name="robots" content="noindex, nofollow"></head><body>' . $e($full) . '</body></html>';
        return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8')->header('X-Robots-Tag', 'noindex');
    }

    /** Draw the preview card (same look as public/img/og/*.png), cached on disk. */
    public static function image(string $t)
    {
        $t = trim(preg_replace('/[^A-Za-z0-9 &\'-]/', ' ', $t));
        $t = substr(preg_replace('/\s+/', ' ', $t), 0, 48) ?: 'Nivessa ERP';
        $file = storage_path('app/og/' . md5($t . '|v1') . '.png');
        if (!is_file($file)) {
            @mkdir(dirname($file), 0775, true);
            $fd = resource_path('fonts/');
            $im = imagecreatetruecolor(1200, 630);
            $cream = imagecolorallocate($im, 253, 245, 231); $brown = imagecolorallocate($im, 59, 46, 42);
            $mid = imagecolorallocate($im, 107, 91, 79); $yel = imagecolorallocate($im, 255, 238, 148);
            imagefilledrectangle($im, 0, 0, 1200, 630, $cream);
            $logo = @imagecreatefrompng(public_path('img/nivessa-logo.png'));
            if ($logo) {
                $lw = 340; $lh = (int) round(imagesy($logo) * $lw / imagesx($logo));
                imagealphablending($im, true);
                imagecopyresampled($im, $logo, 80, 70, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
            }
            $size = 81; // points; GD uses pt (about 108px)
            while ($size > 45) {
                $b = imagettfbbox($size, 0, $fd . 'Poppins-Bold.ttf', $t);
                if ($b[2] - $b[0] <= 1040) break;
                $size -= 3;
            }
            imagettftext($im, $size, 0, 80, 215 + (int) round($size * 1.25), $brown, $fd . 'Poppins-Bold.ttf', $t);
            imagettftext($im, 37, 0, 80, 215 + (int) round($size * 1.25) + 90, $mid, $fd . 'Poppins-Regular.ttf', 'Nivessa Records');
            imagefilledrectangle($im, 0, 520, 1200, 630, $brown);
            $x = 80;
            foreach (str_split('NIVESSA ERP') as $ch) {
                $bb = imagettftext($im, 31, 0, $x, 590, $yel, $fd . 'Poppins-SemiBold.ttf', $ch);
                $x = $bb[2] + 6;
            }
            imagepng($im, $file, 6);
            imagedestroy($im);
        }
        return response()->file($file, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=604800']);
    }
}
