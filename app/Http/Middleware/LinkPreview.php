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
        $image = url('/img/og/' . $img . '.png') . '?v=4';
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $e($full) . '</title>'
            . '<meta property="og:type" content="website"><meta property="og:site_name" content="Nivessa ERP">'
            . '<meta property="og:title" content="' . $e($full) . '"><meta property="og:description" content="' . $e($desc) . '">'
            . '<meta property="og:url" content="' . $e($request->fullUrl()) . '">'
            . '<meta property="og:image" content="' . $e($image) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">'
            . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="' . $e($full) . '"><meta name="twitter:image" content="' . $e($image) . '">'
            . '<meta name="robots" content="noindex, nofollow"></head><body>' . $e($full) . '</body></html>';
        return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8')->header('X-Robots-Tag', 'noindex');
    }
}
