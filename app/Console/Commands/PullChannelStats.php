<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Once a night after close: one small read-only call to the website for
 * refunds, cancellations and shipping per month (website + Discogs), saved
 * to storage so Profit by Channel never calls the website on a page view
 * (Sarah 12/16/26: "it can read it. just dont jam the site").
 */
class PullChannelStats extends Command
{
    protected $signature = 'channel-stats:pull';
    protected $description = 'Save website refunds, cancellations and shipping per month for Profit by Channel';

    const FILE = 'channel-stats.json';

    public function handle()
    {
        $base = rtrim((string) config('nivessa.website_api_url', 'https://nivessa.com'), '/');
        $key = trim((string) config('nivessa.website_api_key'));
        if ($key === '') { $this->error('no website api key'); return 1; }
        $ch = curl_init($base . '/api/v1/order/channel-stats?months=12');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 40,
            CURLOPT_HTTPHEADER => ['X-API-Key: ' . $key, 'Accept: application/json', 'User-Agent: NivessaERP/1.0'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = is_string($body) ? json_decode($body, true) : null;
        if ($code !== 200 || empty($j['success']) || !isset($j['rows'])) {
            $this->error('HTTP ' . $code . ' ' . substr((string) $body, 0, 200));
            return 1;
        }
        $j['saved_at'] = now()->toDateTimeString();
        \Storage::disk('local')->put(self::FILE, json_encode($j));
        $this->info('saved ' . count($j['rows']) . ' rows');
        return 0;
    }

    public static function load(): ?array
    {
        try {
            if (!\Storage::disk('local')->exists(self::FILE)) return null;
            $j = json_decode(\Storage::disk('local')->get(self::FILE), true);
            if (!is_array($j)) return null;
            $out = ['saved_at' => $j['saved_at'] ?? null, 'web' => [], 'discogs' => []];
            foreach ($j['rows'] as $r) $out[$r['channel']][$r['month']] = $r;
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
