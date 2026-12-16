<?php
// READ-ONLY verify: Profit by Channel + Old Stock Plan. Compiles the views,
// computes the numbers, and renders both pages as an admin (array session, no writes).
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
foreach (['Http/Controllers/ChannelProfitController.php', 'Http/Controllers/OldStockPlanController.php', 'Http/Controllers/ReportsHubController.php'] as $f) { $o = []; exec('php -l ' . escapeshellarg(app_path($f)) . ' 2>&1', $o, $rc); echo "[lint] $f exit=$rc " . implode(' ', $o) . "\n"; }
foreach (['report/channel_profit.blade.php', 'report/old_stock_plan.blade.php', 'report/dead_stock_report.blade.php', 'report/sales_by_channel.blade.php'] as $f) {
    try { $c = app('blade.compiler')->compileString(file_get_contents(resource_path('views/' . $f))); $tmp = tempnam(sys_get_temp_dir(), 'bl') . '.php'; file_put_contents($tmp, $c); $o = []; exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc); unlink($tmp); echo "[blade] $f exit=$rc " . implode(' ', $o) . "\n"; } catch (\Throwable $e) { echo "[blade] $f THREW " . $e->getMessage() . "\n"; }
}
$bid = (int) DB::table('business')->value('id');
$t0 = microtime(true);
$d = App\Http\Controllers\ChannelProfitController::compute($bid);
echo "== channel profit computed in " . round(microtime(true) - $t0, 1) . "s; warehouse cost ratio=" . round(($d['warehouse_ratio'] ?? 0) * 100, 1) . "% whatnot fee rate=" . round(($d['wn_fee_rate'] ?? 0) * 100, 1) . "%\n";
$p = function ($label, $t) { foreach ($t as $ch => $r) printf("%s | %-9s | rev=%8.0f | orders=%5d | units=%6.0f | avg=%6.2f | cogs=%8.0f (est %7.0f) | gp=%8.0f | margin=%5.1f%% | fees=%6.0f%s | host=%5.0f | net=%8.0f\n", $label, $ch, $r['revenue'], $r['orders'], $r['units'], $r['avg_order'], $r['cogs'], $r['cogs_est'], $r['gp'], $r['margin'], $r['fees'], $r['fees_est'] ? 'e' : ' ', $r['host_pay'], $r['net']); };
$p('LAST3 ' . implode(',', $d['last3']), $d['total_last3']);
foreach ($d['months'] as $m) { $p($m, $d['rows'][$m] ?? []); }
foreach ($d['whatnot'] as $m => $w) echo "WHATNOT $m shows=" . ($w['shows'] ?? '-') . " hours=" . ($w['hours'] ?? '-') . " rev/show=" . ($w['rev_per_show'] !== null ? round($w['rev_per_show']) : '-') . " rev/hr=" . ($w['rev_per_hour'] !== null ? round($w['rev_per_hour']) : '-') . " net/hr=" . ($w['net_per_hour'] !== null ? round($w['net_per_hour']) : '-') . "\n";
foreach ($d['months'] as $m) { foreach ($d['rows'][$m] ?? [] as $ch => $r) echo "COVER $m $ch " . round($r['coverage']) . "% fee_note=" . $r['fee_note'] . "\n"; }
echo "== old stock plan\n";
foreach (App\Http\Controllers\OldStockPlanController::stores($bid) as $loc => $name) {
    $t0 = microtime(true);
    $items = App\Http\Controllers\OldStockPlanController::items($bid, $loc);
    $b = []; $bins = 0; $never = 0; $noArr = 0; $secs = [];
    foreach ($items as $it) { $k = $it['bucket']; if (!isset($b[$k])) $b[$k] = [0, 0, 0, 0]; $b[$k][0]++; $b[$k][1] += $it['qty']; $b[$k][2] += $it['qty'] * $it['price']; $b[$k][3] += $it['qty'] * $it['cost']; if ($it['bin'] !== '') $bins++; if (!$it['last_sold']) $never++; if (!$it['arrived']) $noArr++; $secs[$it['section']] = ($secs[$it['section']] ?? 0) + $it['qty'] * $it['price']; }
    echo "$name (loc $loc): " . count($items) . " items in " . round(microtime(true) - $t0, 1) . "s; with bin=$bins never_sold_here=$never no_arrival_record=$noArr\n";
    foreach ($b as $k => $v) printf("  %-8s items=%6d units=%6.0f value=$%9.0f cost=$%8.0f\n", $k, $v[0], $v[1], $v[2], $v[3]);
    arsort($secs); foreach (array_slice($secs, 0, 8, true) as $s => $v) printf("  top section %-45s $%8.0f\n", $s, $v);
    foreach (array_slice($items, 0, 3) as $it) echo "  sample: " . json_encode($it) . "\n";
}
echo "== render pages as admin\n";
config(['session.driver' => 'array']);
$admin = null;
foreach (App\User::where('business_id', $bid)->whereNull('deleted_at')->orderBy('id')->get() as $u) { if ($u->hasRole('Admin#' . $bid)) { $admin = $u; break; } }
echo "admin user id=" . ($admin->id ?? 'none') . "\n";
foreach (['/reports/channel-profit', '/reports/dead-stock/aging-plan', '/reports/dead-stock/aging-plan?location_id=2&bucket=bargain', '/reports/dead-stock/aging-plan?location_id=1&export=csv', '/reports/dead-stock'] as $url) {
    try {
        app('auth')->guard()->setUser($admin);
        $req = Illuminate\Http\Request::create($url, 'GET');
        $t0 = microtime(true);
        $res = $kernel->handle($req);
        $body = method_exists($res, 'getContent') ? (string) $res->getContent() : '';
        if ($body === '' && $res instanceof Symfony\Component\HttpFoundation\StreamedResponse) { ob_start(); $res->sendContent(); $body = ob_get_clean(); }
        $title = preg_match('/<title>([^<]*)/', $body, $mm) ? trim($mm[1]) : '';
        echo "$url => " . $res->getStatusCode() . " len=" . strlen($body) . " " . round(microtime(true) - $t0, 1) . "s title=$title\n";
        if ($res->getStatusCode() >= 300) echo "   " . substr(strip_tags($body), 0, 300) . " loc=" . $res->headers->get('Location') . "\n";
        if (strpos($url, 'csv') !== false) echo "   " . implode("\n   ", array_slice(explode("\n", $body), 0, 3)) . "\n";
        if (preg_match('/Exception|Undefined|ErrorException/', $body, $em)) echo "   ERROR TEXT FOUND: " . substr($body, max(0, strpos($body, $em[0]) - 200), 500) . "\n";
    } catch (\Throwable $e) { echo "$url THREW " . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . "\n"; }
}
echo "DONE\n";
