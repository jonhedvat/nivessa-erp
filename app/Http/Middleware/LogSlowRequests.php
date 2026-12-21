<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Logs any page that took over 10 seconds, after the answer has been sent, so
 * an ERP slowdown can be traced to the page that caused it (Sarah 2026-12-21).
 * Path only, never the query string. See storage/logs/slow-*.log.
 */
class LogSlowRequests
{
    const SECONDS = 10;

    public function handle($request, Closure $next)
    {
        return $next($request);
    }

    public function terminate($request, $response)
    {
        try {
            $took = microtime(true) - (float) $request->server('REQUEST_TIME_FLOAT', microtime(true));
            if ($took < self::SECONDS) {
                return;
            }
            $line = sprintf("[%s] page %.1fs %s /%s user=%s load=%.1f\n", date('Y-m-d H:i:s'), $took,
                $request->method(), ltrim($request->path(), '/'), auth()->id() ?: '-', sys_getloadavg()[0]);
            @file_put_contents(storage_path('logs/slow-' . date('Y-m') . '.log'), $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Never let logging break a page.
        }
    }
}
