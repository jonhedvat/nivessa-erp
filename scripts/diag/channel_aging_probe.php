<?php
// READ-ONLY verify: Profit by Channel web/Discogs vs website order records, causes of the gap. No writes.
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$o = []; exec('php -l ' . escapeshellarg(app_path('Http/Controllers/ChannelProfitController.php')) . ' 2>&1', $o, $rc); echo "[lint] exit=$rc " . implode(' ', $o) . "\n";
try { $c = app('blade.compiler')->compileString(file_get_contents(resource_path('views/report/channel_profit.blade.php'))); $tmp = tempnam(sys_get_temp_dir(), 'bl') . '.php'; file_put_contents($tmp, $c); $o = []; exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc); unlink($tmp); echo "[blade] exit=$rc " . implode(' ', $o) . "\n"; } catch (\Throwable $e) { echo "[blade] THREW " . $e->getMessage() . "\n"; }
$bid = (int) DB::table('business')->value('id');
$F = '2026-09-01'; $T = '2026-12-01';
$rec = App\Http\Controllers\ChannelProfitController::orderRecords($F, $T);
echo "== order records endpoint: " . ($rec === null ? 'FAILED' : 'ok') . "\n";
foreach ((array) $rec as $ch => $ms) foreach ($ms as $m => $r) echo "REC $ch $m " . json_encode($r) . "\n";
$d = App\Http\Controllers\ChannelProfitController::compute($bid);
echo "== report after fix (web/discogs/stores) + ERP booked\n";
foreach (['2026-09', '2026-10', '2026-11'] as $m) { foreach (['web', 'discogs', 'pico', 'hollywood', 'whatnot'] as $ch) { $r = $d['rows'][$m][$ch] ?? null; if ($r) printf("NEW %s %-9s rev=%9.2f orders=%4d units=%5.0f cogs=%7.0f gp=%7.0f from_orders=%s\n", $m, $ch, $r['revenue'], $r['orders'], $r['units'], $r['cogs'], $r['gp'], $r['from_orders'] ? 'y' : 'n'); } foreach ($d['erp_booked'][$m] ?? [] as $b => $x) printf("ERP %s %-12s rev=%9.2f orders=%4d units=%5.0f\n", $m, $b, $x['revenue'], $x['orders'], $x['units']); }
$n = "LOWER(CONCAT(COALESCE(t.staff_note,''),' ',COALESCE(t.additional_notes,'')))";
echo "== web: duplicate ERP bookings of the same website order (same order id + store + amount), not cancelled\n";
foreach (DB::select("SELECT m, COUNT(*) grp, SUM(c-1) extra, ROUND(SUM((c-1)*amt)) extra_rev FROM (SELECT DATE_FORMAT(MIN(t.transaction_date),'%Y-%m') m, REGEXP_SUBSTR(LOWER(t.additional_notes),'website order [0-9a-f]+') oid, t.location_id, ROUND(t.total_before_tax,2) amt, COUNT(*) c FROM transactions t WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND t.transaction_date<? AND $n LIKE '%website order%' AND COALESCE(t.web_order_status,'') NOT IN ('cancelled','refunded','refund_pending') GROUP BY oid, t.location_id, amt HAVING c>1 AND oid IS NOT NULL) z GROUP BY m", [$bid, $F, $T]) as $x) echo "DUP $x->m groups=$x->grp extra_sales=$x->extra extra_rev=$x->extra_rev\n";
foreach (DB::select("SELECT REGEXP_SUBSTR(LOWER(t.additional_notes),'website order [0-9a-f]+') oid, COUNT(*) c, ROUND(SUM(t.total_before_tax)) rev, GROUP_CONCAT(DISTINCT COALESCE(t.web_order_status,'-')) ws FROM transactions t WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND t.transaction_date<? AND $n LIKE '%website order%' GROUP BY oid HAVING c>2 ORDER BY rev DESC LIMIT 8", [$bid, $F, $T]) as $x) echo "  multi: $x->oid sales=$x->c rev=$x->rev statuses=$x->ws\n";
echo "== web: distinct website orders in ERP vs sales\n";
foreach (DB::select("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m, COUNT(*) sales, COUNT(DISTINCT REGEXP_SUBSTR(LOWER(t.additional_notes),'website order [0-9a-f]+')) orders_ids, SUM(t.additional_notes NOT LIKE '%ebsite order%') note_elsewhere FROM transactions t WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.transaction_date>=? AND t.transaction_date<? AND $n LIKE '%website order%' GROUP BY m", [$bid, $F, $T]) as $x) echo "  $x->m sales=$x->sales distinct_order_ids=$x->orders_ids note_only_in_staff_note=$x->note_elsewhere\n";
echo "== discogs: lines per order + cheap lines, by month (loc 15 synced)\n";
foreach (DB::select("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m, COUNT(DISTINCT t.id) n, COUNT(*) lines_n, SUM(l.unit_price<1) under1, ROUND(SUM(l.quantity*l.unit_price)) rev, ROUND(SUM(t2.dup)) dup_lines FROM transactions t JOIN transaction_sell_lines l ON l.transaction_id=t.id LEFT JOIN (SELECT l2.id lid, (SELECT COUNT(*) FROM transaction_sell_lines l3 WHERE l3.transaction_id=l2.transaction_id AND l3.id<l2.id AND l3.unit_price=l2.unit_price AND COALESCE(l3.product_name,'')=COALESCE(l2.product_name,'') AND COALESCE(l3.sell_line_note,'')=COALESCE(l2.sell_line_note,'')) > 0 dup FROM transaction_sell_lines l2) t2 ON t2.lid=l.id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.source='discogs' AND t.transaction_date>=? AND t.transaction_date<? GROUP BY m", [$bid, $F, $T]) as $x) echo "  $x->m orders=$x->n lines=$x->lines_n under\$1=$x->under1 rev=$x->rev repeated_lines=$x->dup_lines\n";
foreach (DB::select("SELECT t.id, t.import_external_id e, COUNT(*) lines_n, ROUND(SUM(l.unit_price)) rev, ROUND(t.total_before_tax) tbt FROM transactions t JOIN transaction_sell_lines l ON l.transaction_id=t.id WHERE t.business_id=? AND t.type='sell' AND t.status='final' AND t.source='discogs' AND t.transaction_date>='2026-11-01' AND t.transaction_date<'2026-12-01' GROUP BY t.id, e, tbt ORDER BY lines_n DESC LIMIT 6", [$bid]) as $x) echo "  big Nov order $x->e lines=$x->lines_n line_rev=$x->rev total=$x->tbt\n";
echo "== render\n";
config(['session.driver' => 'array']);
$admin = App\User::find(1); app('auth')->guard()->setUser($admin);
\Cache::forget('channel_profit_v3_' . $bid . '_' . date('Y-m-d'));
$res = $kernel->handle(Illuminate\Http\Request::create('/reports/channel-profit?refresh=1', 'GET'));
$body = (string) $res->getContent();
echo "/reports/channel-profit => " . $res->getStatusCode() . " len=" . strlen($body) . " has_recon=" . (strpos($body, 'order records vs what the ERP') !== false ? 'y' : 'n') . " err=" . (preg_match('/ErrorException|Undefined (index|variable)/', $body) ? 'y' : 'n') . "\n";
echo "DONE\n";
